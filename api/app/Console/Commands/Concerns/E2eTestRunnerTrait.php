<?php

namespace App\Console\Commands\Concerns;

use App\Models\Deployment;
use App\Models\Version;
use App\Services\Runtimes\RuntimeRegistry;

trait E2eTestRunnerTrait
{
    use E2eTestDataTrait;

    private function buildTestMatrix(array $images, string $regionId): array
    {
        $triggers = ['http', 'schedule', 'queue'];
        $codeMap = self::xaasEchoCode();
        $tests = [];

        // XaaS: default images × 3 triggers
        $defaults = [];
        foreach ($images as $img) {
            if (($img['eol_at'] ?? null) && $img['eol_at'] <= now()->toDateString()) {
                continue;
            }
            if (! ($img['is_default'] ?? false)) {
                continue;
            }
            if (! isset($codeMap[$img['runtime']])) {
                continue;
            }
            $defaults[$img['runtime']] = $img;
        }

        foreach ($defaults as $runtime => $img) {
            foreach ($triggers as $trigger) {
                $tests[] = $this->makeTestEntry(
                    "xaas-{$runtime}-{$img['version']}-{$trigger}",
                    [
                        'service_type' => 'xaas',
                        'runtime' => $runtime,
                        'runtime_version' => $img['version'],
                        'trigger_type' => $trigger,
                        'code' => $codeMap[$runtime],
                    ],
                    $regionId
                );
            }
        }

        // FaaS: default images × HTTP only (dependency build test)
        $faasMap = self::faasFiles();
        foreach ($defaults as $runtime => $img) {
            if (! isset($faasMap[$runtime])) {
                continue;
            }
            $tests[] = $this->makeTestEntry(
                "faas-{$runtime}-{$img['version']}-http",
                [
                    'service_type' => 'faas',
                    'runtime' => $runtime,
                    'runtime_version' => $img['version'],
                    'trigger_type' => 'http',
                    'faas_files' => $faasMap[$runtime]['files'],
                ],
                $regionId
            );
        }

        // ML runtimes (--ml, RUNR_E2E_ML=1): one function of each, over HTTP. Off by default: their
        // images (pytorch 0.4 GiB, tensorflow 0.5 GiB compressed) would share the region registry's
        // 1 GiB volume with the rest of the run
        if ($this->option('ml') || getenv('RUNR_E2E_ML') === '1') {
            foreach (self::mlTestConfigs($images) as $name => $config) {
                $tests[] = $this->makeTestEntry($name, $config, $regionId);
            }
        }

        // CaaS: nginx × HTTP only
        $tests[] = $this->makeTestEntry(
            'caas-nginx-http',
            [
                'service_type' => 'caas',
                'trigger_type' => 'http',
                'image' => 'ghcr.io/brf-tech/runr/reqs/nginx:1.27-alpine',
            ],
            $regionId
        );

        return $tests;
    }

    /**
     * The ML cases: a function of each ML runtime with a default version (its CPU build; a -gpu
     * version never is the default) that is not end-of-life, over HTTP, with the memory the
     * framework needs to load. Its handler answers 200 only when a matrix product gives the
     * expected sum (mlCode()), so the curl check fails with the framework.
     *
     * @param  list<array<string, mixed>>  $images  the executor images of /api/settings
     * @return array<string, array<string, mixed>> test name => test config
     */
    public static function mlTestConfigs(array $images): array
    {
        $code = self::mlCode();
        $tests = [];
        foreach ($images as $img) {
            if (! ($img['is_default'] ?? false) || ($img['gpu_required'] ?? false) || ! isset($code[$img['runtime'] ?? ''])) {
                continue;
            }
            if (($img['eol_at'] ?? null) && $img['eol_at'] <= now()->toDateString()) {
                continue;
            }
            $tests["ml-{$img['runtime']}-{$img['version']}-http"] = [
                'service_type' => 'xaas',
                'runtime' => $img['runtime'],
                'runtime_version' => $img['version'],
                'trigger_type' => 'http',
                'code' => $code[$img['runtime']],
                'project_config' => ['cpu' => '500m', 'memory_mb' => 1024],
            ];
        }

        return $tests;
    }

    private function makeTestEntry(string $name, array $config, string $regionId): array
    {
        return [
            'name' => $name,
            'config' => $config,
            'regionId' => $regionId,
            'projectId' => null,
            'slug' => null,
            'versionId' => null,
            'steps' => [
                'version' => null,
                'deploy' => null,
                'ready' => null,
                'verify' => null,
            ],
            'startTime' => 0.0,
            'duration' => null,
        ];
    }

    /** Sequential: setup → build → deploy → ready for each test, each timed (finishTest) */
    private function runTestsSequentially(array &$tests): void
    {
        $total = count($tests);
        $this->info('');
        $this->info("── Sequential Build & Deploy ({$total} tests) ──");

        foreach ($tests as $idx => &$test) {
            $test['startTime'] = microtime(true);
            $this->runSingleTest($test, $idx + 1, $total);
            $test = $this->finishTest($test);
        }
        unset($test);
    }

    private function runSingleTest(array &$test, int $num, int $total): void
    {
        // 1. Setup (create project + save code/files)
        $this->setupSingleTest($test);
        if ($test['steps']['version'] !== true) {
            $this->line("  <fg=red>✗</> [{$num}/{$total}] {$test['name']} — version: {$test['steps']['version']}");
            $this->skipRemaining($test, 'deploy');

            return;
        }

        // 2. Build wait (FaaS or compiled runtimes)
        if ($this->needsBuildWait($test) && ! $this->waitSingleBuild($test)) {
            $this->line("  <fg=red>✗</> [{$num}/{$total}] {$test['name']} — build: {$test['steps']['version']}");
            $this->skipRemaining($test, 'deploy');

            return;
        }

        // 3. Deploy
        if (! $this->deploySingleTest($test)) {
            $this->line("  <fg=red>✗</> [{$num}/{$total}] {$test['name']} — deploy: {$test['steps']['deploy']}");
            $this->skipRemaining($test, 'ready');

            return;
        }

        // 4. Wait ready
        $this->waitSingleReady($test);

        $elapsed = round(microtime(true) - $test['startTime'], 1);
        if ($test['steps']['ready'] === true) {
            $this->line("  <fg=green>✓</> [{$num}/{$total}] {$test['name']} ({$elapsed}s)");
        } else {
            $this->line("  <fg=red>✗</> [{$num}/{$total}] {$test['name']} — ready: {$test['steps']['ready']} ({$elapsed}s)");
        }
    }

    private function setupSingleTest(array &$test): void
    {
        try {
            $payload = $this->buildProjectPayload($test['name'], $test['config'], $test['regionId']);
            $project = $this->api()->post('/api/projects', $payload)->json();
            $projectId = $project['data']['id'] ?? $project['id'] ?? null;

            if (! $projectId) {
                $msg = $project['message'] ?? json_encode($project);
                $test['steps']['version'] = "Create failed: {$msg}";

                return;
            }

            $test['projectId'] = $projectId;
            $test['slug'] = $project['data']['slug'] ?? $project['slug'] ?? $test['name'];

            $versionId = $this->saveAndGetVersion($projectId, $test['config'], $project);
            if (! $versionId) {
                $test['steps']['version'] = 'Version create failed';

                return;
            }

            $test['versionId'] = $versionId;
            $test['steps']['version'] = true;
        } catch (\Throwable $e) {
            $test['steps']['version'] = $e->getMessage();
        }
    }

    private function saveAndGetVersion(string $projectId, array $config, array $project): ?string
    {
        $type = $config['service_type'];

        if ($type === 'caas') {
            return $project['data']['latest_version']['id']
                ?? $project['latest_version']['id']
                ?? null;
        }

        if ($type === 'faas') {
            $res = $this->api()->post("/api/projects/{$projectId}/files", [
                'files' => $config['faas_files'],
                'message' => 'e2e initial files',
            ]);

            return $res->json('version.id');
        }

        $res = $this->api()->post("/api/projects/{$projectId}/code", [
            'code' => $config['code'] ?? '',
            'message' => 'e2e initial code',
        ]);

        return $res->json('version.id');
    }

    private function needsBuildWait(array $test): bool
    {
        $isFaas = ($test['config']['service_type'] ?? '') === 'faas';
        $isCompiled = (bool) app(RuntimeRegistry::class)->manifest($test['config']['runtime'] ?? null)?->isCompiled();

        return $isFaas || $isCompiled;
    }

    /**
     * Waits for the build of the case's version. A build a package registry on the internet
     * failed (upstreamRefusal()) is built again from a version saved again, a minute later and, when
     * the registry still refuses (a 429 lasts minutes), once more four minutes after that.
     */
    private function waitSingleBuild(array &$test): bool
    {
        // Compiled custom runtimes may first wait for their runtime image (BuildVersionJob)
        $deadline = time() + 900;
        $waits = [60, 240];
        while (time() < $deadline) {
            $v = Version::find($test['versionId']);
            if (! $v || $v->build_status === 'failed') {
                $refusal = $v ? self::upstreamRefusal((string) $v->build_error) : null;
                if ($refusal !== null && $waits !== []) {
                    $wait = array_shift($waits);
                    $this->line("  <fg=yellow>↻</> {$test['name']} — a package registry failed the build ({$refusal}): building again in {$wait} s");
                    sleep($wait);
                    $versionId = $this->saveAndGetVersion($test['projectId'], $test['config'], []);
                    if ($versionId) {
                        $test['versionId'] = $versionId;
                        $deadline = time() + 900;

                        continue;
                    }
                }
                $test['steps']['version'] = 'Build failed: '.($v->build_error ?? 'not found');

                return false;
            }
            if ($v->build_status === 'ready') {
                return true;
            }
            sleep(3);
        }
        $test['steps']['version'] = 'Build timeout (900s)';

        return false;
    }

    /**
     * The line of a failed build's error (BuildManifests::failureSummary()) that shows a package
     * registry on the internet refusing or failing a download — HTTP 403, 429 or 5xx, a
     * connection that broke or never opened — else null. The cases' dependencies are public and
     * pinned, so such a failure is the registry's or the runner's network, not RunR's: Maven
     * Central answers 429, and 403 to an address it blocked, when a shared egress address of a
     * hosted CI runner is among its heaviest consumers (central.sonatype.org/faq/429-error).
     * A line that names a private or loopback address or a cluster host (the region registry
     * Kaniko pulls from and pushes to) never counts.
     */
    public static function upstreamRefusal(string $buildError): ?string
    {
        $refusal = '/(?:HTTP Status|status code): (?:403|429|5\d\d)\b|Too Many Requests|Service Unavailable|Bad Gateway|Gateway Time-?out|\bE(?:429|50[0234])\b|\b(?:ECONNRESET|ETIMEDOUT|EAI_AGAIN)\b|Connect to \S+.* failed|Connection (?:reset|refused|timed out)|Read timed out|Temporary failure in name resolution|Max retries exceeded|i\/o timeout|\bNU1301\b/i';
        $local = '/\b(?:10|127)(?:\.\d{1,3}){3}\b|\b192\.168(?:\.\d{1,3}){2}\b|\b172\.(?:1[6-9]|2\d|3[01])(?:\.\d{1,3}){2}\b|\.svc\b|cluster\.local|localhost/i';
        foreach (explode("\n", $buildError) as $line) {
            if (preg_match($refusal, $line) === 1 && preg_match($local, $line) !== 1) {
                return mb_substr(trim((string) preg_replace('/^\[ERROR\]\s*(?:Caused by:\s*)?/', '', trim($line))), 0, 300);
            }
        }

        return null;
    }

    private function deploySingleTest(array &$test): bool
    {
        try {
            $res = $this->api()->post("/api/projects/{$test['projectId']}/deploy", [
                'version_id' => $test['versionId'],
            ]);
            // The supply-chain checks of a fresh build are still running (scan / signature of a
            // region that verifies them): the API asks to deploy again once they finished
            $deadline = time() + 1200;
            while ($res->status() === 422 && $res->json('code') === 'supply_chain_scan_pending' && time() < $deadline) {
                sleep(10);
                $res = $this->api()->post("/api/projects/{$test['projectId']}/deploy", [
                    'version_id' => $test['versionId'],
                ]);
            }
            if ($res->successful()) {
                $test['steps']['deploy'] = true;

                return true;
            }
            $test['steps']['deploy'] = trim('Deploy failed: '.$res->status().' '.$res->json('code').' '.mb_substr((string) $res->json('message'), 0, 200));

            return false;
        } catch (\Throwable $e) {
            $test['steps']['deploy'] = $e->getMessage();

            return false;
        }
    }

    private function waitSingleReady(array &$test): void
    {
        $deadline = time() + $this->timeout;
        while (time() < $deadline) {
            try {
                $res = $this->api()->get("/api/projects/{$test['projectId']}");
                $status = $res->json('data.latest_deployment.status');
                if ($status === 'active') {
                    $test['steps']['ready'] = true;

                    return;
                }
                if ($status === 'failed') {
                    // why the cluster refused it (the deployment's Knative message: a Revision's
                    // condition, a pod that does not start), so a failed run says more than that
                    $why = trim((string) Deployment::query()->where('project_id', $test['projectId'])->latest('created_at')->value('knative_message'));
                    $test['steps']['ready'] = 'K8s rejected'.($why !== '' ? ': '.mb_substr($why, 0, 255) : '');

                    return;
                }
            } catch (\Throwable) {
            }
            sleep(5);
        }
        $test['steps']['ready'] = "Timeout ({$this->timeout}s)";
    }

    private function skipRemaining(array &$test, string $fromStep): void
    {
        $steps = ['version', 'deploy', 'ready', 'verify'];
        $skip = false;
        foreach ($steps as $s) {
            if ($s === $fromStep) {
                $skip = true;
            }
            if ($skip && $test['steps'][$s] === null) {
                $test['steps'][$s] = 'skipped';
            }
        }
    }
}
