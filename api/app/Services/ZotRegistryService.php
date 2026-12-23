<?php

namespace App\Services;

use App\Models\KnativeRegion;
use App\Services\Concerns\KnativeClusterTrait;
use App\Services\Concerns\ZotManifestTrait;
use App\Services\Concerns\ZotPrepullTrait;
use App\Services\Helpers\DedicatedWorkers;
use App\Services\Helpers\RunrClusterIdentity;
use App\Services\Manifests\ZotManifests;
use App\Services\RegionReconcile\HelmReleaseUpgrade;
use App\Services\Runtimes\RuntimeRegistry;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

class ZotRegistryService
{
    use KnativeClusterTrait, ZotManifestTrait, ZotPrepullTrait;

    private const ZOT_HELM_REPO_NAME = 'zot';

    private const ZOT_HELM_REPO_URL = 'https://zotregistry.dev/helm-charts';

    private const ZOT_HELM_CHART = 'zot/zot';

    // Pinned: values (persistence bool + pvc.*) follow this chart version (zot v2.1.24)
    public const ZOT_CHART_VERSION = '0.2.2';

    public const ZOT_RELEASE_NAME = 'runr-zot';

    public const ZOT_DEFAULT_NS = 'runr-registry';

    // The chart's ConfigMap ({release}-config, mountConfig + configFiles) and its key
    public const ZOT_CONFIG_MAP = 'runr-zot-config';

    public const ZOT_CONFIG_KEY = 'config.json';

    // Pod template annotation that restarts Zot after RunR changed its config.json
    public const CONFIG_HASH_ANNOTATION = 'runr.sh/zot-config-sha256';

    // Group of the registry's volume on a PVC (patchZotPermissions())
    private const ZOT_FS_GROUP = 1000;

    // Seconds between two looks at the test PVC of testPvcBound()
    private const PVC_TEST_POLL_SECONDS = 3;

    /**
     * Install Zot registry in mirror (pull-through cache) mode.
     *
     * @return array{address: string}
     */
    public function install(string $kubeconfig, array $config): array
    {
        $ns = $config['namespace'] ?? self::ZOT_DEFAULT_NS;
        $storageType = $config['storage_type'];
        $workersOnly = ! empty($config['workers_only']);
        $k8s = new KubernetesClient($kubeconfig);

        $this->ensureNamespace($k8s, $ns);

        $values = match ($storageType) {
            'pvc' => $this->buildZotPvcValues(
                $config['storage_config']['storageClass'] ?? '',
                $config['storage_config']['size'],
                $workersOnly,
            ),
            's3' => $this->buildZotS3Values($config['storage_config'], $workersOnly),
        };

        // Existing StatefulSet: volumeClaimTemplates are immutable → keep them as created
        if ($storageType === 'pvc') {
            $existing = $k8s->getResourceStatus('apps/v1', 'StatefulSet', self::ZOT_RELEASE_NAME, $ns);
            $values = ZotManifests::preserveExistingPvc($values, $existing);
            if ($existing && ($values['pvc']['storage'] ?? null) !== $config['storage_config']['size']) {
                Log::warning('Zot PVC already exists — keeping its size/class (volumeClaimTemplates are immutable)', [
                    'namespace' => $ns, 'size' => $values['pvc']['storage'] ?? null,
                ]);
            }
        }

        $helm = new HelmService;
        $helm->repoAdd(self::ZOT_HELM_REPO_NAME, self::ZOT_HELM_REPO_URL);
        $helm->repoUpdate();

        $result = $helm->install(
            release: self::ZOT_RELEASE_NAME,
            chart: self::ZOT_HELM_CHART,
            namespace: $ns,
            setValues: [],
            kubeconfigYaml: $kubeconfig,
            version: self::ZOT_CHART_VERSION,
            valuesArray: $values,
        );

        if (! $result->success) {
            throw new \RuntimeException('Zot Helm install failed: '.$result->error);
        }

        // Zot chart ignores securityContext/initContainers values — patch StatefulSet directly
        if ($storageType === 'pvc') {
            $this->patchZotPermissions($k8s, $ns);
        }

        $this->waitForZotReady($k8s, $ns);

        // Use ClusterIP instead of DNS — kubelet image pull can't resolve svc.cluster.local
        $svc = $k8s->getResourceStatus('v1', 'Service', self::ZOT_RELEASE_NAME, $ns);
        $clusterIp = $svc['spec']['clusterIP'] ?? null;
        $address = $clusterIp
            ? "{$clusterIp}:5000"
            : self::ZOT_RELEASE_NAME.'.'.$ns.'.svc.cluster.local:5000';

        // Deploy DaemonSet to configure containerd on selected worker nodes for HTTP registry access.
        // DaemonSet only writes hosts.toml (hot-reload) + sets config_path in config.toml (no restart;
        // k3s/rke2: config untouched). Admin must run the command the DaemonSet log prints after
        // "containerd restart required" (registry:rolling-restart, --in-place on a shared cluster).
        $this->deployRegistryMirror($k8s, $ns, $address, $workersOnly, $kubeconfig);

        // Pre-pull required images on selected worker nodes
        $this->prepullImages($k8s, $ns, $workersOnly);

        Log::info('Zot registry installed', ['namespace' => $ns, 'address' => $address]);

        return ['address' => $address];
    }

    /**
     * Moves one region's internal registry to the pinned chart, and so to its Zot version, when an
     * operator asks for it (registry:upgrade-zot): it restarts the registry, so region:reconcile
     * never does this. The release keeps the values it was installed with
     * (HelmService::upgradeToChart()): placement and volume as they are, not as the region's
     * settings would build them now — a worker selected later must not pull a node-bound volume
     * away from its node. config.json goes in as it runs, with what region:reconcile and the
     * operator made of it, or the upgrade would put back the one of the install.
     *
     * @return string what was done (in dry-run: would be done), or why nothing had to be
     *
     * @throws \RuntimeException the registry cannot be upgraded, or the upgrade failed
     */
    public function upgrade(KnativeRegion $region, bool $dryRun = false): string
    {
        if ($region->registry_mode !== 'internal' || ! $region->has_registry || ! $region->kubeconfig) {
            throw new \RuntimeException("Region {$region->name} has no internal registry");
        }

        $ns = $region->registry_namespace ?: self::ZOT_DEFAULT_NS;
        $release = $ns.'/'.self::ZOT_RELEASE_NAME;
        $helm = app(HelmService::class);

        $running = $helm->deployedChartVersion(self::ZOT_RELEASE_NAME, $ns, $region->kubeconfig, 'zot');
        $recovered = '';

        // helm list hides a release whose last operation is pending: an upgrade a killed helm
        // process left behind goes back to the revision before it (HelmService::recoverInterrupted)
        if ($running === null) {
            if ($dryRun) {
                $pending = HelmReleaseUpgrade::pending($helm, self::ZOT_RELEASE_NAME, $ns, $region->kubeconfig);
                if ($pending !== null) {
                    return "would roll back the interrupted {$pending} of Helm release {$release} once it is "
                        .intdiv(HelmService::INTERRUPTED_AFTER_SECONDS, 60).' minutes old, then upgrade it to chart zot-'.self::ZOT_CHART_VERSION;
                }
            } elseif (($line = $helm->recoverInterrupted(self::ZOT_RELEASE_NAME, $ns, $region->kubeconfig)) !== null) {
                $recovered = "{$line}; ";
                $running = $helm->deployedChartVersion(self::ZOT_RELEASE_NAME, $ns, $region->kubeconfig, 'zot');
            }
        }

        if ($running === null) {
            throw new \RuntimeException("{$recovered}helm list -n {$ns} shows no deployed zot release ".self::ZOT_RELEASE_NAME);
        }
        if (version_compare($running, self::ZOT_CHART_VERSION, '>=')) {
            return "{$recovered}up to date: Helm release {$release} runs chart zot-{$running}, the pinned chart is zot-".self::ZOT_CHART_VERSION;
        }

        $k8s = new KubernetesClient($region->kubeconfig);
        [$kind, $workload] = $this->zotWorkload($k8s, $ns);
        if (! $workload) {
            throw new \RuntimeException("Zot StatefulSet/Deployment {$release} not found");
        }
        $cm = $k8s->getResourceStatus('v1', 'ConfigMap', self::ZOT_CONFIG_MAP, $ns);
        $config = $cm['data'][self::ZOT_CONFIG_KEY] ?? null;
        if (! is_string($config)) {
            throw new \RuntimeException("ConfigMap {$ns}/".self::ZOT_CONFIG_MAP.' with '.self::ZOT_CONFIG_KEY.' not found');
        }

        // The running config.json, brought to what the pinned Zot needs: a Zot of 2.1.21 or older
        // has none of it (region:reconcile leaves its config alone), and on the pinned one a build
        // could not push and Docker-format images would not sync
        // (ZotManifests::SYNC_ERRORS_SURFACE_SINCE)
        try {
            $synced = ZotManifests::reconcileSyncConfig($config, true);
        } catch (\JsonException $e) {
            throw new \RuntimeException("ConfigMap {$ns}/".self::ZOT_CONFIG_MAP.': '.self::ZOT_CONFIG_KEY." is not valid JSON ({$e->getMessage()})");
        }
        $config = $synced ?? $config;

        $what = "Helm release {$release} (chart zot-{$running} → zot-".self::ZOT_CHART_VERSION.', image before: '.(self::zotImage($workload) ?? 'unknown')
            ."): {$kind} {$release} restarts, and pulls through the registry wait until it is back"
            .($synced !== null ? "; config.json takes this release's sync upstreams and http.compat" : '');
        if ($dryRun) {
            return "would upgrade {$what}";
        }

        // The chart renders the pod's securityContext from this value: left empty, the upgrade
        // takes away the fsGroup of patchZotPermissions() and the patch below restarts Zot again
        $values = [
            'configFiles' => [self::ZOT_CONFIG_KEY => $config],
            ...($kind === 'StatefulSet' ? ['podSecurityContext' => ['fsGroup' => self::ZOT_FS_GROUP]] : []),
        ];

        $helm->repoAdd(self::ZOT_HELM_REPO_NAME, self::ZOT_HELM_REPO_URL);
        $helm->repoUpdate();

        $upgrade = fn () => $helm->upgradeToChart(self::ZOT_RELEASE_NAME, self::ZOT_HELM_CHART, $ns, $region->kubeconfig, self::ZOT_CHART_VERSION, $values);
        $result = $upgrade();
        if (HelmService::operationInProgress($result) && ($line = $helm->recoverInterrupted(self::ZOT_RELEASE_NAME, $ns, $region->kubeconfig)) !== null) {
            $recovered .= "{$line}; ";
            $result = $upgrade();
        }

        if (! $result->success) {
            throw new \RuntimeException("{$recovered}Zot Helm upgrade failed: ".trim($result->error));
        }

        if ($kind === 'StatefulSet') {
            $this->patchZotPermissions($k8s, $ns);
        }
        $this->waitForZotReady($k8s, $ns);

        return "{$recovered}upgraded {$what}";
    }

    /**
     * Test PVC provisioning by creating a test PVC and checking it becomes Bound: a consumer pod
     * mounts it (a WaitForFirstConsumer class binds only once that pod is scheduled), and the claim
     * gets knative.registry_pvc_test_seconds to bind — the pod's image pull and the provisioner
     * (often a helper pod of its own) take minutes on a busy cluster or slow storage. A claim that
     * does not bind is reported with what the test saw (pvcTestSeen()).
     *
     * @return array{success: bool, message: string}
     */
    public function testPvcBound(string $kubeconfig, string $storageClass, string $size, string $ns): array
    {
        $k8s = new KubernetesClient($kubeconfig);
        $this->ensureNamespace($k8s, $ns);

        $pvcManifest = $this->buildTestPvcManifest($storageClass, $size, $ns);
        $pvcName = $pvcManifest['metadata']['name'];
        $podManifest = $this->buildPvcConsumerPodManifest($pvcName, $ns);
        $podName = $podManifest['metadata']['name'];
        $seconds = max(0, (int) config('knative.registry_pvc_test_seconds', 180));

        try {
            $k8s->applyResource($pvcManifest, $ns);
            $k8s->applyResource($podManifest, $ns);

            $bound = $this->waitPvcBound($k8s, $pvcName, $ns, $seconds);
            $seen = $bound ? '' : $this->pvcTestSeen($k8s, $pvcName, $podName, $ns);

            try {
                $k8s->deleteResource('v1', 'Pod', $podName, $ns);
            } catch (\Throwable) {
            }
            $this->cleanupPvc($k8s, $pvcName, $ns);

            if (! $bound) {
                return ['success' => false, 'message' => "PVC provisioning failed: StorageClass '{$storageClass}' did not provision a volume within {$seconds}s ({$seen})"];
            }

            return ['success' => true, 'message' => 'PVC provisioning successful'];
        } catch (\Throwable $e) {
            try {
                $k8s->deleteResource('v1', 'Pod', $podName, $ns);
            } catch (\Throwable) {
            }
            $this->cleanupPvc($k8s, $pvcName, $ns);

            return ['success' => false, 'message' => 'PVC test error: '.$e->getMessage()];
        }
    }

    /**
     * Test S3 connectivity from inside the cluster.
     *
     * @return array{success: bool, message: string}
     */
    public function testS3FromPod(string $kubeconfig, array $s3Config, string $ns): array
    {
        $k8s = new KubernetesClient($kubeconfig);
        $this->ensureNamespace($k8s, $ns);

        $manifest = $this->buildS3TestPodManifest($s3Config, $ns);
        $podName = $manifest['metadata']['name'];

        return $this->runTestPod($k8s, $manifest, $podName, $ns, 'S3_OK', 'S3 connection failed');
    }

    /**
     * Test external registry connectivity from inside the cluster.
     *
     * @return array{success: bool, message: string}
     */
    public function testExternalRegistry(string $kubeconfig, string $url, ?string $user, ?string $pass, string $ns): array
    {
        $k8s = new KubernetesClient($kubeconfig);
        $this->ensureNamespace($k8s, $ns);

        $manifest = $this->buildRegistryTestPodManifest($url, $user, $pass, $ns);
        $podName = $manifest['metadata']['name'];

        return $this->runTestPod($k8s, $manifest, $podName, $ns, 'REGISTRY_OK', 'Registry unreachable');
    }

    /**
     * Uninstall Zot registry from a region.
     */
    public function uninstall(KnativeRegion $region): void
    {
        if ($region->registry_mode !== 'internal' || ! $region->kubeconfig) {
            $region->update([
                'registry_mode' => null, 'registry_address' => null,
                'registry_username' => null, 'registry_password' => null,
                'registry_storage_type' => null, 'registry_storage_config' => null,
                'registry_status' => null, 'registry_status_message' => null,
            ]);

            return;
        }

        $ns = $region->registry_namespace ?? self::ZOT_DEFAULT_NS;

        try {
            $k8s = new KubernetesClient($region->kubeconfig);

            try {
                $k8s->deleteResource('apps/v1', 'DaemonSet', 'runr-registry-mirror', $ns);
            } catch (\Throwable) {
            }

            $helm = new HelmService;
            $helm->uninstall(self::ZOT_RELEASE_NAME, $ns, $region->kubeconfig);

            $this->deleteNamespaceIfManaged($k8s, $ns);
        } catch (\Throwable $e) {
            Log::debug('Zot cleanup error', ['error' => $e->getMessage()]);
        }

        $region->update([
            'registry_mode' => null, 'registry_address' => null,
            'registry_username' => null, 'registry_password' => null,
            'registry_storage_type' => null, 'registry_storage_config' => null,
            'registry_status' => null, 'registry_status_message' => null,
        ]);

        Log::info('Zot registry removed', ['region' => $region->name]);
    }

    /**
     * Detect an existing Zot registry on the cluster.
     *
     * @return array{address: string}|null
     */
    public function detectExisting(string $kubeconfig, string $ns = self::ZOT_DEFAULT_NS): ?array
    {
        $k8s = new KubernetesClient($kubeconfig);

        if (! $k8s->getClusterResource('v1', 'Namespace', $ns)) {
            return null;
        }

        if ($this->zotReadyReplicas($k8s, $ns) === 0) {
            return null;
        }

        $svc = $k8s->getResourceStatus('v1', 'Service', self::ZOT_RELEASE_NAME, $ns);
        $clusterIp = $svc['spec']['clusterIP'] ?? null;
        $address = $clusterIp
            ? "{$clusterIp}:5000"
            : self::ZOT_RELEASE_NAME.'.'.$ns.'.svc.cluster.local:5000';

        return ['address' => $address];
    }

    // ── Sync upstreams (pull-through cache) ─────────────────────────────────

    /**
     * Whether the region's Zot syncs ghcr.io on demand into {zot}/ghcr.io/ — builds then take
     * their FROM images through it (KnativeRegion::buildBaseImageRef()). Read from the chart's
     * ConfigMap on every build, so a region whose Zot was not reconciled yet (or whose config
     * cannot be read) keeps pulling from ghcr.io directly instead of failing on a missing upstream.
     */
    public function syncsGhcr(KnativeRegion $region, KubernetesClient $k8s): bool
    {
        if ($region->registry_mode !== 'internal' || ! $region->has_registry) {
            return false;
        }

        try {
            $cm = $k8s->getResourceStatus('v1', 'ConfigMap', self::ZOT_CONFIG_MAP, $region->registry_namespace ?: self::ZOT_DEFAULT_NS);
        } catch (\Throwable) {
            return false;
        }

        return ZotManifests::hasGhcrUpstream($cm['data'][self::ZOT_CONFIG_KEY] ?? null);
    }

    /**
     * Brings the running Zot's config.json in $ns to RunR's sync upstreams
     * (ZotManifests::reconcileSyncConfig(): only RunR's entries/keys change) and restarts Zot —
     * only when the config changed. manifestCheckInterval is written only for a Zot image that
     * knows the key (older ones refuse to start on it), Docker Hub's content filter and http.compat
     * only for one that needs them (ZotManifests::surfacesSyncErrors(): an older one is not
     * restarted for them; upgrade() writes them with the new version), the ghcr.io retries only
     * along with another change (ZotManifests::GHCR_MAX_RETRIES). The restart adds the
     * toleration of the dedicated-worker taint to a Zot without it, as an install of this release
     * has it.
     *
     * @return string|null what changed (in dry-run: would change), "skipped: …", null = up to date
     */
    public function reconcileSyncConfig(KubernetesClient $k8s, string $ns, bool $dryRun): ?string
    {
        $cmRef = "ConfigMap {$ns}/".self::ZOT_CONFIG_MAP;
        $cm = $k8s->getResourceStatus('v1', 'ConfigMap', self::ZOT_CONFIG_MAP, $ns);
        $json = $cm['data'][self::ZOT_CONFIG_KEY] ?? null;
        if (! is_string($json)) {
            return "skipped: {$cmRef} with ".self::ZOT_CONFIG_KEY.' not found';
        }

        [$kind, $workload] = $this->zotWorkload($k8s, $ns);
        if (! $workload) {
            return "skipped: Zot StatefulSet/Deployment {$ns}/".self::ZOT_RELEASE_NAME.' not found';
        }

        $image = self::zotImage($workload);
        $interval = ZotManifests::supportsManifestCheckInterval($image);

        try {
            $new = ZotManifests::reconcileSyncConfig($json, $interval, ZotManifests::surfacesSyncErrors($image));
        } catch (\JsonException $e) {
            throw new \RuntimeException("{$cmRef}: ".self::ZOT_CONFIG_KEY." is not valid JSON ({$e->getMessage()})");
        }

        if ($new === null) {
            return null;
        }

        $what = "{$cmRef}: sync upstreams ghcr.io (→ {registry}/ghcr.io/, on demand, "
            .ZotManifests::GHCR_MAX_RETRIES.' retries '.ZotManifests::GHCR_RETRY_DELAY.' apart'
            .($interval ? ', manifestCheckInterval '.ZotManifests::GHCR_MANIFEST_CHECK_INTERVAL : '; Zot older than '.ZotManifests::MANIFEST_CHECK_INTERVAL_SINCE.': no manifestCheckInterval')
            .') + Docker Hub';
        $workloadRef = "{$kind} {$ns}/".self::ZOT_RELEASE_NAME;
        // the restart also gives Zot the toleration of the dedicated-worker taint, as Zot installed
        // by this release has it: its volume may be bound to a node selected as a dedicated worker
        $tolerations = (array) ($workload['spec']['template']['spec']['tolerations'] ?? []);
        $tolerated = DedicatedWorkers::tolerated($tolerations);
        $withToleration = $tolerated ? '' : ' with the toleration of '.DedicatedWorkers::taint();

        if ($dryRun) {
            return "would update {$what}, then restart {$workloadRef}{$withToleration}";
        }

        if (! $k8s->mergePatch('v1', 'ConfigMap', self::ZOT_CONFIG_MAP, $ns, ['data' => [self::ZOT_CONFIG_KEY => $new]])) {
            throw new \RuntimeException("merge patch of {$cmRef} was rejected");
        }

        // A new pod reads the ConfigMap as it is now; the annotation only changes with the config
        $restart = ['spec' => ['template' => ['metadata' => ['annotations' => [self::CONFIG_HASH_ANNOTATION => hash('sha256', $new)]]]]];
        if (! $tolerated) {
            $restart['spec']['template']['spec']['tolerations'] = DedicatedWorkers::withToleration($tolerations);
        }
        if (! $k8s->mergePatch('apps/v1', $kind, self::ZOT_RELEASE_NAME, $ns, $restart)) {
            throw new \RuntimeException("{$cmRef} updated, but the restart of {$workloadRef} was rejected — restart it to load the new config");
        }

        return "updated {$what}; restarted {$workloadRef}{$withToleration}";
    }

    /**
     * Has the region's Zot fetch the base images of function builds (RuntimeRegistry::
     * buildBaseImages(), through the ghcr.io / Docker Hub pull-through cache) before a build needs
     * them: Zot fetches an image it does not hold before it answers the build, minutes for a large
     * one, and a build waiting on that could run past its deadline. Images Zot holds already
     * (tags/list) are skipped; the rest go to one Job (ZotManifests::prewarmJob()) named after the
     * list, so a second run while it runs or after it succeeded starts nothing new; a Job that
     * failed is deleted and started again.
     *
     * @return string|null what was started (dry run: would be), "skipped: …", null = nothing to do
     */
    public function prewarmBuildBaseImages(KubernetesClient $k8s, KnativeRegion $region, bool $dryRun): ?string
    {
        if (! $this->syncsGhcr($region, $k8s)) {
            return 'skipped: the registry has no ghcr.io upstream (builds pull their base images from ghcr.io)';
        }

        $ns = $region->registry_namespace ?: self::ZOT_DEFAULT_NS;
        $prefix = rtrim((string) $region->registry_address, '/').'/';
        $missing = [];
        foreach (app(RuntimeRegistry::class)->buildBaseImages() as $image) {
            $local = $region->buildBaseImageRef($image, true);
            // Only images the builds take through this registry, by tag
            if (! str_starts_with($local, $prefix) || str_contains($local, '@')) {
                continue;
            }
            $path = substr($local, strlen($prefix));
            $colon = strrpos($path, ':');
            if ($colon === false || str_contains(substr($path, $colon), '/')) {
                continue;
            }
            [$repo, $tag] = [substr($path, 0, $colon), substr($path, $colon + 1)];
            if (! isset($missing["{$repo}:{$tag}"]) && ! $this->holdsTag($k8s, $ns, $repo, $tag)) {
                $missing["{$repo}:{$tag}"] = [$repo, $tag];
            }
        }

        if ($missing === []) {
            return null;
        }

        $list = implode(', ', array_keys($missing));
        $name = ZotManifests::PREWARM_JOB_PREFIX.substr(hash('sha256', $region->registry_address."\n".$list), 0, 10);
        $job = $k8s->getResourceStatus('batch/v1', 'Job', $name, $ns);
        // running or done: nothing new; failed: started again (it stays until its TTL otherwise)
        if ($job && ! self::jobFailed($job)) {
            return null;
        }
        $what = count($missing)." build base image(s) into the registry (Job {$ns}/{$name}".($job ? ', again: the previous run failed' : '')."): {$list}";
        if ($dryRun) {
            return "would fetch {$what}";
        }

        if ($job && ! $k8s->deleteResource('batch/v1', 'Job', $name, $ns, 'Background')) {
            throw new \RuntimeException("the failed Job {$ns}/{$name} could not be deleted");
        }
        if (! $k8s->createResource(ZotManifests::prewarmJob($name, $ns, (string) $region->registry_address, array_values($missing)), $ns)) {
            throw new \RuntimeException("Job {$ns}/{$name} could not be created");
        }

        return "fetching {$what}";
    }

    /** A Job that gave up: its Failed condition (backoff limit or deadline reached). */
    private static function jobFailed(array $job): bool
    {
        foreach ($job['status']['conditions'] ?? [] as $condition) {
            if (($condition['type'] ?? '') === 'Failed' && ($condition['status'] ?? '') === 'True') {
                return true;
            }
        }

        return false;
    }

    /** Whether Zot holds repository:tag (tags/list — it does not fetch from upstream). */
    private function holdsTag(KubernetesClient $k8s, string $ns, string $repo, string $tag): bool
    {
        try {
            $response = $k8s->serviceProxyRequest('GET', $ns, self::ZOT_RELEASE_NAME, 5000, "v2/{$repo}/tags/list");
        } catch (\Throwable) {
            return false;
        }

        return $response->successful() && in_array($tag, (array) ($response->json('tags') ?? []), true);
    }

    /**
     * Zot workload: StatefulSet (PVC) or Deployment (S3).
     *
     * @return array{0: string, 1: ?array} [kind, object]
     */
    private function zotWorkload(KubernetesClient $k8s, string $ns): array
    {
        foreach (['StatefulSet', 'Deployment'] as $kind) {
            $obj = $k8s->getResourceStatus('apps/v1', $kind, self::ZOT_RELEASE_NAME, $ns);
            if ($obj) {
                return [$kind, $obj];
            }
        }

        return ['StatefulSet', null];
    }

    /** Image of the zot container (the chart names it after the chart: "zot"). */
    private static function zotImage(array $workload): ?string
    {
        $containers = $workload['spec']['template']['spec']['containers'] ?? [];
        $zot = collect($containers)->firstWhere('name', 'zot') ?? ($containers[0] ?? null);

        return $zot['image'] ?? null;
    }

    // ── Private helpers ─────────────────────────────────────────────────────

    private function runTestPod(KubernetesClient $k8s, array $manifest, string $podName, string $ns, string $successMarker, string $failPrefix): array
    {
        try {
            $k8s->applyResource($manifest, $ns);

            $completed = $this->waitFor(function () use ($k8s, $ns, $podName) {
                $status = $k8s->getResourceStatus('v1', 'Pod', $podName, $ns);
                if (! $status) {
                    return false;
                }
                $phase = $status['status']['phase'] ?? 'Pending';

                return in_array($phase, ['Succeeded', 'Failed']);
            }, 30);

            $logs = '';
            try {
                $logs = $k8s->getPodLogs($podName, $ns);
            } catch (\Throwable) {
            }
            try {
                $k8s->deleteResource('v1', 'Pod', $podName, $ns);
            } catch (\Throwable) {
            }

            if (! $completed) {
                return ['success' => false, 'message' => 'Timeout: test pod did not complete within 30s'];
            }

            if (str_contains($logs, $successMarker)) {
                return ['success' => true, 'message' => 'Connection successful'];
            }

            return ['success' => false, 'message' => "{$failPrefix}: {$logs}"];
        } catch (\Throwable $e) {
            try {
                $k8s->deleteResource('v1', 'Pod', $podName, $ns);
            } catch (\Throwable) {
            }

            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    private function waitForZotReady(KubernetesClient $k8s, string $ns): void
    {
        $ready = $this->waitFor(fn () => $this->zotReadyReplicas($k8s, $ns) > 0, 120);

        if (! $ready) {
            throw new \RuntimeException('Zot deployment did not become ready within 120s');
        }
    }

    /**
     * Ready replicas of Zot: StatefulSet (PVC, persistence: true) or Deployment (S3, persistence: false).
     */
    private function zotReadyReplicas(KubernetesClient $k8s, string $ns): int
    {
        foreach (['StatefulSet', 'Deployment'] as $kind) {
            $obj = $k8s->getResourceStatus('apps/v1', $kind, self::ZOT_RELEASE_NAME, $ns);
            if ($obj) {
                return (int) ($obj['status']['readyReplicas'] ?? 0);
            }
        }

        return 0;
    }

    private function deployRegistryMirror(KubernetesClient $k8s, string $ns, string $address, bool $workersOnly = false, ?string $kubeconfig = null): void
    {
        // k3s/rke2 read hosts.toml from their own agent dir — pick the DaemonSet variant per node runtime
        $nodes = $k8s->listClusterResources('v1', 'Node')['items'] ?? [];
        $flavor = ZotManifests::mirrorFlavorForNodes($nodes, $workersOnly);
        $inPlace = $this->mirrorRestartInPlace($nodes, $kubeconfig);
        $manifest = $this->buildRegistryMirrorDaemonSet($address, self::ZOT_RELEASE_NAME, $ns, $workersOnly, $flavor, $inPlace);
        $k8s->applyResource($manifest, $ns);

        $ready = $this->waitFor(function () use ($k8s, $ns) {
            $ds = $k8s->getResourceStatus('apps/v1', 'DaemonSet', 'runr-registry-mirror', $ns);
            if (! $ds) {
                return false;
            }

            $desired = $ds['status']['desiredNumberScheduled'] ?? 0;
            $ready = $ds['status']['numberReady'] ?? 0;

            return $desired > 0 && $ready >= $desired;
        }, 120);

        if (! $ready) {
            Log::warning('Registry mirror DaemonSet not fully ready within 120s');
        }
    }

    /**
     * A containerd restart after the mirror changed config.toml cannot drain the nodes when RunR
     * runs in this cluster or the cluster has a single schedulable node → the log suggests --in-place.
     */
    private function mirrorRestartInPlace(array $nodes, ?string $kubeconfig): bool
    {
        $schedulable = app(KnativeNodeService::class)->schedulableCapacity($nodes)['nodes'];
        if (count($schedulable) <= 1) {
            return true;
        }

        return $kubeconfig !== null && app(RunrClusterIdentity::class)->isRunrClusterKubeconfig($kubeconfig);
    }

    /**
     * Patch Zot StatefulSet with fsGroup + init container for PVC permission fix.
     * Zot Helm chart does not support these values natively.
     */
    private function patchZotPermissions(KubernetesClient $k8s, string $ns): void
    {
        $k8s->mergePatch('apps/v1', 'StatefulSet', self::ZOT_RELEASE_NAME, $ns, [
            'spec' => ['template' => ['spec' => [
                'securityContext' => ['fsGroup' => self::ZOT_FS_GROUP],
                'initContainers' => [[
                    'name' => 'fix-permissions',
                    'image' => 'ghcr.io/brf-tech/runr/reqs/busybox:latest',
                    'command' => ['sh', '-c', 'chown -R 1000:1000 /var/lib/registry'],
                    'volumeMounts' => [['name' => self::ZOT_RELEASE_NAME.'-pvc', 'mountPath' => '/var/lib/registry']],
                    'securityContext' => ['runAsUser' => 0],
                ]],
            ]]],
        ]);
    }

    /** Whether the test PVC is Bound within $seconds, looked at every PVC_TEST_POLL_SECONDS. */
    private function waitPvcBound(KubernetesClient $k8s, string $pvcName, string $ns, int $seconds): bool
    {
        $waited = 0;
        while (true) {
            try {
                $pvc = $k8s->getResourceStatus('v1', 'PersistentVolumeClaim', $pvcName, $ns);
                if (($pvc['status']['phase'] ?? '') === 'Bound') {
                    return true;
                }
            } catch (\Throwable) {
                // a busy API server may not answer one look: the next one asks again
            }
            if ($waited >= $seconds) {
                return false;
            }
            $step = min(self::PVC_TEST_POLL_SECONDS, $seconds - $waited);
            Sleep::for($step)->seconds();
            $waited += $step;
        }
    }

    /**
     * What the PVC test saw of a claim that did not bind, e.g. "PVC Pending, consumer pod Pending
     * (ImagePullBackOff), last event ProvisioningFailed: …": the claim's phase, the consumer pod's
     * phase with why it waits (its container's waiting reason, else why it is not scheduled), and
     * the claim's newest Warning event, else its newest event (WaitForFirstConsumer,
     * ExternalProvisioning, …).
     */
    private function pvcTestSeen(KubernetesClient $k8s, string $pvcName, string $podName, string $ns): string
    {
        $get = function (string $kind, string $name) use ($k8s, $ns): ?array {
            try {
                return $k8s->getResourceStatus('v1', $kind, $name, $ns);
            } catch (\Throwable) {
                return null;
            }
        };
        $pvc = $get('PersistentVolumeClaim', $pvcName);
        $pod = $get('Pod', $podName);
        try {
            $events = $k8s->listEvents($ns, 'PersistentVolumeClaim', $pvcName);
        } catch (\Throwable) {
            $events = [];
        }

        $podState = 'not found';
        if ($pod) {
            $waiting = self::podWaitingReason($pod);
            $podState = ($pod['status']['phase'] ?? 'Pending').($waiting !== null ? " ({$waiting})" : '');
        }

        $at = fn (array $e): string => (string) ($e['lastTimestamp'] ?? $e['eventTime'] ?? $e['firstTimestamp'] ?? $e['metadata']['creationTimestamp'] ?? '');
        $newest = collect($events)->sortByDesc($at)->values();
        $event = $newest->first(fn (array $e) => ($e['type'] ?? '') === 'Warning') ?? $newest->first();
        $eventText = $event
            ? 'last event '.($event['reason'] ?? '?').(($event['message'] ?? '') !== '' ? ': '.Str::limit(trim((string) $event['message']), 160) : '')
            : 'no event of the PVC';

        return 'PVC '.($pvc ? ($pvc['status']['phase'] ?? 'Pending') : 'not found').", consumer pod {$podState}, {$eventText}";
    }

    /** Why a pod waits: a container's waiting reason (ContainerCreating, ImagePullBackOff, …), else why it is not scheduled. */
    private static function podWaitingReason(array $pod): ?string
    {
        foreach ($pod['status']['containerStatuses'] ?? [] as $container) {
            if (($container['state']['waiting']['reason'] ?? '') !== '') {
                return (string) $container['state']['waiting']['reason'];
            }
        }
        foreach ($pod['status']['conditions'] ?? [] as $condition) {
            if (($condition['type'] ?? '') === 'PodScheduled' && ($condition['status'] ?? '') === 'False') {
                return ($condition['reason'] ?? '') !== '' ? (string) $condition['reason'] : 'not scheduled';
            }
        }

        return null;
    }

    private function cleanupPvc(KubernetesClient $k8s, string $name, string $ns): void
    {
        try {
            $k8s->deleteResource('v1', 'PersistentVolumeClaim', $name, $ns);
        } catch (\Throwable) {
        }
    }
}
