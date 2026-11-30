<?php

namespace Database\Seeders\Concerns;

use App\Models\Deployment;
use App\Models\KnativeRegion;
use App\Models\MetricSnapshot;
use App\Models\Project;
use App\Services\Helpers\ResourceReservation;
use Illuminate\Support\Str;

/**
 * The demo projects' metrics history (the project page's Metrics History tab): samples at every
 * granularity the console reads (useHistoricalMetrics.js: 1m for the last hour, 5m for six and 24
 * hours, 1h for 7 and 30 days, 1d for 90 days), from the project's first deployment on. The demo
 * region runs nothing (SnapshotMetricsJob skips it), so these are the only samples it gets.
 *
 * They reach DEMO_METRICS_AHEAD_HOURS past the seeding: the console asks for the samples up to
 * now, so the later ones come into view as the day goes on and the charts stay current until the
 * next seeding (the public demo is seeded again every night). Nothing else reads ahead of now;
 * the downsampling and the pruning (PruneMetricSnapshotsJob) only touch samples days old.
 *
 * The values follow the project's trigger: HTTP traffic on a daily curve (quieter at night and at
 * the weekend), a queue consumer's messages a little behind it, a schedule's runs at its times
 * with a cold start each. The jitter is a function of the time, so a second seeding draws the
 * same curve.
 */
trait DemoMetricsTrait
{
    /** How far past the seeding the samples reach: further than the next nightly seeding. */
    private const DEMO_METRICS_AHEAD_HOURS = 26;

    /**
     * granularity => [step in minutes, how far before the seeding it starts in minutes (null:
     * at the first deployment)]: what the console's ranges ask for (useHistoricalMetrics.js).
     */
    private const DEMO_METRIC_TIERS = [
        '1m' => [1, 60],
        '5m' => [5, 24 * 60],
        '1h' => [60, null],
        '1d' => [1440, null],
    ];

    protected function seedDemoMetrics(Project $project, KnativeRegion $region): void
    {
        $deployments = Deployment::query()->where('project_id', $project->id)
            ->where('status', '!=', 'failed')->orderBy('created_at')->get(['id', 'created_at']);
        if ($deployments->isEmpty()) {
            return;
        }

        $config = ResourceReservation::configOf($project->loadMissing(['xaasConfig', 'faasConfig', 'containerConfig']));
        $profile = [
            'trigger' => (string) ($config->trigger_type ?? 'http'),
            'period' => $this->demoSchedulePeriod((string) ($config->schedule ?? '')),
            'cpu' => $this->demoCpuCores((string) ($config->cpu ?? '')),
            'memory' => (int) ($config?->memory_mb ?: 256),
            // per project: its own traffic level and latency
            'seed' => crc32($project->name) % 1000,
        ];

        // Plain timestamps in the loop (some 2,500 samples a project): [created_at, id] of the
        // deployments in order, the one serving at a time is the last that started before it
        $served = $deployments->map(fn (Deployment $d) => [$d->created_at->getTimestamp(), $d->id])->all();
        $first = $served[0][0];
        $now = now()->getTimestamp();
        $end = $now + self::DEMO_METRICS_AHEAD_HOURS * 3600;
        $seededAt = now();

        $rows = [];
        foreach (self::DEMO_METRIC_TIERS as $granularity => [$step, $back]) {
            $from = max($first, $back === null ? $first : $now - $back * 60);
            $seconds = $step * 60;
            $live = -1;
            // the buckets start at whole multiples of the step (UTC)
            for ($at = $from - $from % $seconds; $at < $end; $at += $seconds) {
                while ($live + 1 < count($served) && $served[$live + 1][0] <= $at) {
                    $live++;
                }
                if ($live < 0) {
                    continue;
                }
                $rows[] = [
                    'id' => (string) Str::ulid(),
                    'project_id' => $project->id,
                    'deployment_id' => $served[$live][1],
                    'region_id' => $region->id,
                    // the application's time zone, as Eloquent writes a date
                    'recorded_at' => date('Y-m-d H:i:s', $at),
                    'granularity' => $granularity,
                    ...$this->demoMetricSample($profile, $at, $step),
                    'metadata' => $step > 1 ? json_encode(['samples' => $step]) : null,
                    'created_at' => $seededAt,
                ];
                if (count($rows) === 500) {
                    MetricSnapshot::query()->insert($rows);
                    $rows = [];
                }
            }
        }
        if ($rows !== []) {
            MetricSnapshot::query()->insert($rows);
        }
    }

    /**
     * One sample: the average over the bucket of $step minutes that starts at $at (a timestamp).
     *
     * @param  array{trigger: string, period: int, cpu: float, memory: int, seed: int}  $p
     * @return array{cpu_cores: float, memory_mb: float, rps: float, concurrency: float, pod_count: int, cold_starts: int}
     */
    private function demoMetricSample(array $p, int $at, int $step): array
    {
        // 0 at 03:00 UTC, 1 at 15:00 UTC; the weekend is quieter
        $hour = ($at % 86400) / 3600;
        $daily = 0.5 + 0.5 * sin(2 * M_PI * ($hour - 9) / 24);
        $week = (int) gmdate('N', $at) >= 6 ? 0.65 : 1.0;
        // a jitter in [-1, 1) that only depends on the time, smaller over longer buckets
        $noise = $this->demoNoise($p['seed'], intdiv($at, 60 * $step));
        $jitter = 1 + 0.25 / sqrt($step) * $noise;

        if ($p['trigger'] === 'schedule') {
            // the runs in the bucket: one request each, a cold start each, about two minutes of a pod
            $minute = intdiv($at, 60);
            $runs = intdiv($minute + $step - 1, $p['period']) - intdiv($minute - 1, $p['period']);
            $busy = min(1.0, $runs * 2 / $step);

            return [
                'cpu_cores' => round($runs > 0 ? $p['cpu'] * 0.35 * $busy * $jitter : 0, 6),
                'memory_mb' => round($runs > 0 ? $p['memory'] * 0.4 * $busy : 0, 2),
                'rps' => round($runs / ($step * 60), 3),
                'concurrency' => round($runs > 0 ? $busy : 0, 3),
                'pod_count' => $runs > 0 ? 1 : 0,
                'cold_starts' => $runs,
            ];
        }

        // requests (http) or messages (queue) per second at the busiest hour
        $peak = 1.5 + $p['seed'] % 7;
        $rps = $p['trigger'] === 'queue'
            ? $peak * 0.5 * (0.25 + 0.75 * $daily) * $week * $jitter
            : $peak * (0.12 + 0.88 * $daily) * $week * $jitter;
        $latency = 0.06 + ($p['seed'] % 5) * 0.02;
        $pods = max(1, (int) ceil($rps / 15));
        // a cold start now and then at night, when the replicas scale down between requests
        $coldStarts = (int) round($step / 360 * (1 - $daily) * max(0, 1 + $noise));

        return [
            'cpu_cores' => round(min($pods * $p['cpu'], $pods * 0.006 + $rps * 0.012), 6),
            'memory_mb' => round($pods * $p['memory'] * (0.38 + 0.12 * $daily + 0.02 * $noise), 2),
            'rps' => round($rps, 3),
            'concurrency' => round($rps * $latency, 3),
            'pod_count' => $pods,
            'cold_starts' => $coldStarts,
        ];
    }

    /** A number in [-1, 1) for a project and a bucket: the same for the same arguments. */
    private function demoNoise(int $seed, int $bucket): float
    {
        $x = sin($seed * 12.9898 + ($bucket % 100000) * 78.233) * 43758.5453;

        return ($x - floor($x)) * 2 - 1;
    }

    /** Minutes between a schedule's runs: the crons of the demo projects (every N minutes, hourly, daily). */
    private function demoSchedulePeriod(string $cron): int
    {
        return match (true) {
            preg_match('/^\*\/(\d+) \* \* \* \*$/', trim($cron), $m) === 1 => max(1, (int) $m[1]),
            preg_match('/^\d+ \* \* \* \*$/', trim($cron)) === 1 => 60,
            preg_match('/^\d+ \d+ \* \* \*$/', trim($cron)) === 1 => 1440,
            default => 60,
        };
    }

    /** A CPU limit ("250m", "1") in cores; a quarter of a core when the project sets none. */
    private function demoCpuCores(string $cpu): float
    {
        if (preg_match('/^(\d+)m$/', $cpu, $m) === 1) {
            return (int) $m[1] / 1000;
        }

        return is_numeric($cpu) && (float) $cpu > 0 ? (float) $cpu : 0.25;
    }
}
