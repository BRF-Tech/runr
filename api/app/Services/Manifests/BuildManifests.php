<?php

namespace App\Services\Manifests;

use App\Models\Project;
use App\Services\Contracts\KnativeConstants;

/**
 * Resources of the build Job containers (FunctionBuildService, RuntimeImageBuildService) in the project
 * namespace. request == limit, so a build fits a namespace ResourceQuota on limits.* (the
 * organization ceiling, NamespaceQuotaTrait) on its own and never takes a LimitRange default
 * that could be lower than its request.
 */
class BuildManifests
{
    /**
     * Kaniko executor, pinned to a release: with :latest (imagePullPolicy Always) the node
     * re-resolved the image on ghcr.io before every build. Current osscontainertools/kaniko
     * release (2026-09-20, same digest as :latest at the time of pinning).
     */
    public const KANIKO_IMAGE = 'ghcr.io/osscontainertools/kaniko:v1.28.5';

    /**
     * Kaniko flag of every build that pushes to the region registry. Without it Kaniko opens a
     * blob upload in the destination repository before building, to check that it may push —
     * Zot creates the repository for that upload, so a build that failed afterwards left an
     * empty repository in the catalog (kept for good by Zot releases before the pinned one,
     * RegistryImageLifecycleService::pruneEmptyRepositories()).
     */
    public const SKIP_PUSH_PERMISSION_CHECK = '--skip-push-permission-check';

    /**
     * How often a build tries a failed registry operation again: the manifest of a FROM image, the
     * layers it unpacks and the push. Kaniko waits 1, 2, 4, 8 and 16 s before the tries (31 s in
     * all). Without retries the first failed pull of a base image through the region registry
     * ended the build ("unable to complete operation after 0 attempts"): Zot answers 503 or 404
     * while its on-demand fetch from upstream fails, and refuses connections while it restarts.
     */
    public const REGISTRY_RETRIES = 5;

    /** Kaniko flags of REGISTRY_RETRIES (all three are flags of the pinned KANIKO_IMAGE). */
    public static function retryArgs(): array
    {
        return [
            '--image-download-retry='.self::REGISTRY_RETRIES,
            '--image-fs-extract-retry='.self::REGISTRY_RETRIES,
            '--push-retry='.self::REGISTRY_RETRIES,
        ];
    }

    /**
     * Lines of Maven's failure output after its cause that say nothing about it: how to re-run
     * Maven and the help links.
     */
    private const MAVEN_FOOTER = '/^\[ERROR\](?:\s*$| -> \[Help \d+\]$| \[Help \d+\] https?:\/\/| To see the full stack trace of the errors| Re-run Maven using the -X switch| For more information about the errors and possible solutions| After correcting the problems, you can resume the build)/';

    /**
     * What the end of a failed build's log says went wrong (a version's build_error): its last
     * three lines that name an error in any case (Maven's "[ERROR]", pip's "ERROR:", Kaniko's
     * "error building image") or are a Kaniko WARN, else its last three lines, without ANSI
     * colours and Maven's footer, at most 1000 characters. Matching "error" in lower case only
     * dropped Maven's cause ("Caused by: … from/to central …: HTTP Status: 429") and kept its
     * footer ("To see the full stack trace of the errors, …"), which says nothing.
     */
    public static function failureSummary(string $log): string
    {
        $lines = [];
        foreach (explode("\n", (string) preg_replace('/\x1b\[[0-9;]*m/', '', $log)) as $line) {
            $line = rtrim($line);
            if (trim($line) !== '' && ! preg_match(self::MAVEN_FOOTER, $line)) {
                $lines[] = $line;
            }
        }
        $errors = array_filter($lines, fn (string $l) => preg_match('/error|fatal/i', $l) === 1 || str_contains($l, 'WARN'));

        return mb_substr(implode("\n", array_slice($errors ?: $lines, -3)), 0, 1000);
    }

    /** activeDeadlineSeconds of a function build Job (executor.build_deadline_seconds, ≥ 60). */
    public static function deadlineSeconds(): int
    {
        return max(60, (int) config('executor.build_deadline_seconds', 900));
    }

    /** copy-src init container of the build Job. */
    public const INIT_IMAGE = 'ghcr.io/brf-tech/runr/reqs/alpine:3.24';

    /**
     * Kaniko image for a region's build Job (registryImageRef() keeps a Docker Hub short name
     * on the region's registry mirror; a ghcr.io reference stays as it is).
     */
    public static function kanikoImage($region): string
    {
        return $region ? $region->registryImageRef(self::KANIKO_IMAGE) : self::KANIKO_IMAGE;
    }

    /**
     * Labels of a build Job and of its pod. The pod carries runr/project-id like every other
     * project workload: region capacity counts it with the projects, not with the platform
     * (KnativeNodeService).
     */
    public static function labels(Project $project): array
    {
        return ['runr/build' => 'true', 'runr/project-id' => $project->id];
    }

    /** Kaniko build container. */
    public static function kanikoResources(): array
    {
        return self::requestEqualsLimit(KnativeConstants::BUILD_CPU_M, KnativeConstants::BUILD_MEMORY_MB);
    }

    /** copy-src init container (lays out the build context). */
    public static function initResources(): array
    {
        return self::requestEqualsLimit(KnativeConstants::BUILD_INIT_CPU_M, KnativeConstants::BUILD_INIT_MEMORY_MB);
    }

    /** Where Kaniko reads registry credentials (DOCKER_CONFIG/config.json). */
    public const DOCKER_CONFIG_DIR = '/kaniko/.docker';

    /**
     * A Kaniko Job with a kubernetes.io/dockerconfigjson Secret as its docker config: the
     * credentials of a private runtime source for the FROM pulls (docs/runtimes.md#private-sources).
     * The push to the region registry needs none.
     */
    public static function withDockerConfig(array $job, string $secretName): array
    {
        $pod = $job['spec']['template']['spec'];
        foreach ($pod['containers'] as $i => $container) {
            if (($container['name'] ?? null) !== 'kaniko') {
                continue;
            }
            $pod['containers'][$i]['volumeMounts'][] = ['name' => 'runr-docker-config', 'mountPath' => self::DOCKER_CONFIG_DIR, 'readOnly' => true];
            $pod['containers'][$i]['env'][] = ['name' => 'DOCKER_CONFIG', 'value' => self::DOCKER_CONFIG_DIR];
        }
        $pod['volumes'][] = [
            'name' => 'runr-docker-config',
            'secret' => ['secretName' => $secretName, 'items' => [['key' => '.dockerconfigjson', 'path' => 'config.json']]],
        ];
        $job['spec']['template']['spec'] = $pod;

        return $job;
    }

    private static function requestEqualsLimit(int $cpuM, int $memoryMb): array
    {
        $size = ['cpu' => $cpuM.'m', 'memory' => $memoryMb.'Mi'];

        return ['requests' => $size, 'limits' => $size];
    }
}
