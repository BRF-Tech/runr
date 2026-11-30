<?php

namespace Tests\Feature;

use App\Http\Resources\KnativeRegionResource;
use App\Models\Deployment;
use App\Models\ExecutorImage;
use App\Models\KnativeRegion;
use App\Models\MetricSnapshot;
use App\Models\Project;
use App\Models\User;
use App\Services\Helpers\KnativeVersionHelper;
use Database\Seeders\Concerns\DemoProjectsTrait;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * The public demo is seeded again every night: what it shows must be current on the day it is
 * seeded (the demo showed Node.js 18 as "8 weeks to its end of life", runtimes the
 * release no longer offers, a history that ended days before and no metrics at all). The
 * runtimes are the catalog's (executor:sync runs before the demo data), the history ends in the
 * hours before the seeding and the metrics history reaches past the next seeding; the links into
 * the demo region are marked for the console's demo screen (KnativeRegionResource demo_domain).
 */
class DemoSeederCurrentDataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.admin.password' => 'demo-test-password']);
    }

    /** A catalog as executor:sync leaves it: the default version of each runtime and older ones. */
    private function catalog(): void
    {
        $rows = [
            ['python', '3.13', false, now()->addYears(3), 1],
            ['python', '3.14', true, now()->addYears(4), 2],
            ['nodejs', '22.23', false, now()->addDays(40), 1],
            ['nodejs', '24.22', true, now()->addYears(2), 2],
            ['php', '8.2', false, now()->addDays(20), 1],
            ['php', '8.5', true, now()->addYears(3), 2],
            // ended: never a sample's version
            ['php', '8.1', false, now()->subYear(), 0],
        ];
        foreach ($rows as [$runtime, $version, $default, $eol, $order]) {
            ExecutorImage::create([
                'runtime' => $runtime, 'version' => $version, 'docker_image' => "ghcr.io/brf-tech/runr/exec-{$runtime}:{$version}",
                'is_default' => $default, 'is_active' => true, 'eol_at' => $eol->toDateString(), 'sort_order' => $order,
            ]);
        }
    }

    private function project(string $name): Project
    {
        return Project::query()->where('name', $name)->firstOrFail();
    }

    public function test_the_samples_run_the_catalogs_versions_and_the_end_of_life_cards_real_ones(): void
    {
        $this->catalog();
        (new DemoSeeder)->run();

        foreach (['demo-xaas-http', 'demo-xaas-schedule', 'demo-xaas-queue'] as $name) {
            $this->assertSame('3.14', $this->project($name)->runtime_version, $name);
        }
        foreach (['demo-faas-http', 'demo-faas-schedule'] as $name) {
            $this->assertSame('24.22', $this->project($name)->runtime_version, $name);
        }
        // the version before the newest
        $this->assertSame('22.23', $this->project('demo-faas-queue')->runtime_version);

        // Red: Python 3.9, past its real end of life
        $eol = $this->project('demo-xaas-eol');
        $this->assertSame(['python', '3.9'], [$eol->runtime, $eol->runtime_version]);
        $this->assertSame('2025-10-31', ExecutorImage::eolMap()['python:3.9']);

        // Yellow: the catalog's version whose end of life comes first (PHP 8.2 in 20 days)
        $sunsetting = $this->project('demo-faas-sunsetting');
        $this->assertSame(['php', '8.2'], [$sunsetting->runtime, $sunsetting->runtime_version]);
        $this->assertStringContainsString('so the card is yellow', $sunsetting->description);
        $this->assertStringContainsString(now()->addDays(20)->format('j F Y'), $sunsetting->description);

        // No made-up end of life: Node.js 18 is not in the catalog the demo writes
        $this->assertFalse(ExecutorImage::query()->where('runtime', 'nodejs')->where('version', '18')->exists());
    }

    public function test_without_a_catalog_the_samples_run_the_releases_defaults_and_node_22_ends_in_april_2027(): void
    {
        (new DemoSeeder)->run();

        $this->assertSame('3.14', $this->project('demo-xaas-http')->runtime_version);
        $this->assertSame('24.14', $this->project('demo-faas-http')->runtime_version);
        $sunsetting = $this->project('demo-faas-sunsetting');
        $this->assertSame(['nodejs', '22'], [$sunsetting->runtime, $sunsetting->runtime_version]);
        $this->assertSame('2027-04-30', ExecutorImage::eolMap()['nodejs:22']);
        $this->assertStringContainsString('30 April 2027', $sunsetting->description);
    }

    public function test_every_history_ends_in_the_hours_before_the_seeding(): void
    {
        (new DemoSeeder)->run();

        foreach (Project::query()->get() as $project) {
            $deployments = Deployment::query()->where('project_id', $project->id)->get();
            $newest = $deployments->max('created_at');
            $this->assertTrue($newest->isPast(), $project->name);
            $this->assertTrue($newest->gt(now()->subHours(7)), "{$project->name}: its newest deployment is from {$newest}");
            $this->assertTrue($deployments->every(fn (Deployment $d) => ($d->ended_at ?? $d->created_at)->isPast()), $project->name);
            // and it started twelve days earlier
            $this->assertTrue($deployments->min('created_at')->lt(now()->subDays(11)), $project->name);
        }
    }

    public function test_every_project_has_a_metrics_history_for_each_range_of_the_console_until_after_the_next_seeding(): void
    {
        (new DemoSeeder)->run();
        $this->actingAs(User::query()->where('username', 'admin')->firstOrFail(), 'sanctum');

        // the ranges of useHistoricalMetrics.js: [hours back, granularity, at least this many samples]
        $ranges = [[1, '1m', 55], [24, '5m', 280], [24 * 7, '1h', 160], [24 * 90, '1d', 10]];
        foreach (Project::query()->get() as $project) {
            foreach ($ranges as [$hours, $granularity, $least]) {
                $data = $this->getJson("/api/projects/{$project->id}/metrics/history?".http_build_query([
                    'from' => now()->subHours($hours)->toIso8601String(), 'to' => now()->toIso8601String(), 'granularity' => $granularity,
                ]))->assertOk()->json('data');
                $this->assertGreaterThanOrEqual($least, count($data), "{$project->name} {$granularity}");
            }

            // The next nightly seeding comes before the samples run out: the charts stay current all day
            $last = MetricSnapshot::query()->where('project_id', $project->id)->where('granularity', '1m')->max('recorded_at');
            $this->assertTrue(now()->addHours(24)->lt($last), $project->name);

            $summary = $this->getJson("/api/projects/{$project->id}/metrics/summary?period=7d")->assertOk()->json('metrics');
            $this->assertGreaterThan(0, $summary['sample_count'], $project->name);
        }

        // HTTP traffic: requests every minute of the last hour, a pod serving them
        $http = MetricSnapshot::query()->where('project_id', $this->project('demo-xaas-http')->id)
            ->where('granularity', '1m')->whereBetween('recorded_at', [now()->subHour(), now()])->get();
        $this->assertTrue($http->every(fn (MetricSnapshot $s) => (float) $s->rps > 0 && $s->pod_count >= 1));
        // A schedule's runs: the hourly one ran 24 times in the last day, a cold start each
        $schedule = MetricSnapshot::query()->where('project_id', $this->project('demo-xaas-schedule')->id)
            ->where('granularity', '5m')->whereBetween('recorded_at', [now()->subDay(), now()])->sum('cold_starts');
        $this->assertContains((int) $schedule, [23, 24, 25]);
        // Every sample belongs to the deployment that served at its time
        $live = $this->project('demo-faas-http')->deployments()->where('status', 'active')->sole();
        $this->assertSame($live->id, MetricSnapshot::query()->where('project_id', $live->project_id)->orderByDesc('recorded_at')->value('deployment_id'));
    }

    public function test_a_second_seeding_draws_the_same_curves(): void
    {
        (new DemoSeeder)->run();
        $region = KnativeRegion::query()->where('is_demo', true)->sole();
        $project = $this->project('demo-faas-http');
        $first = MetricSnapshot::query()->where('project_id', $project->id)->where('granularity', '1h')
            ->orderBy('recorded_at')->limit(24)->pluck('rps', 'recorded_at')->all();

        MetricSnapshot::query()->where('project_id', $project->id)->delete();
        (new class
        {
            use DemoProjectsTrait;

            public function again(Project $project, KnativeRegion $region): void
            {
                $this->seedDemoMetrics($project, $region);
            }
        })->again($project, $region);

        $second = MetricSnapshot::query()->where('project_id', $project->id)->where('granularity', '1h')
            ->orderBy('recorded_at')->limit(24)->pluck('rps', 'recorded_at')->all();
        $this->assertSame($first, $second);
    }

    public function test_the_demo_region_runs_the_knative_and_kubernetes_of_the_release_and_marks_its_domain(): void
    {
        (new DemoSeeder)->run();
        $region = KnativeRegion::query()->where('is_demo', true)->sole();

        $newest = array_values(KnativeVersionHelper::FALLBACK_CHART_VERSIONS);
        usort($newest, 'version_compare');
        $this->assertSame(end($newest), $region->knative_serving_version);
        $minor = (int) explode('.', $region->knative_serving_version)[1];
        $this->assertSame('v1.'.KnativeVersionHelper::KNATIVE_K8S_COMPAT[$minor], $region->kubernetes_version);

        // GET /settings (the console's guard reads it): the demo region's function domain
        $this->actingAs(User::query()->where('username', 'admin')->firstOrFail(), 'sanctum');
        $regions = collect($this->getJson('/api/settings')->assertOk()->json('regions'));
        $this->assertSame('demo-region.runr.sh', $regions->firstWhere('is_demo', true)['demo_domain']);

        // Any other region: none, its links open
        $other = KnativeRegion::create(['name' => 'eu-1', 'project_namespace' => 'eu-1', 'is_active' => true]);
        $this->assertNull((new KnativeRegionResource($other))->toArray(Request::create('/'))['demo_domain']);
    }
}
