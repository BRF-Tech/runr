<?php

namespace App\Services\RegionReconcile\Steps;

use App\Models\Gateway;
use App\Models\Project;
use App\Services\Environments\EnvironmentScope;
use App\Services\GatewayService;
use App\Services\InternalNetwork\InternalNetworkManifests as M;
use App\Services\InternalNetwork\InternalNetworkService;
use App\Services\KubernetesClient;
use App\Services\Manifests\ProjectDomainManifests;
use App\Services\Observability\TenantScope;
use App\Services\RegionReconcile\ClusterGroup;
use App\Services\RegionReconcile\ReconcileStep;
use App\Services\RegionReconcile\ReconcileTarget;
use Illuminate\Support\Facades\Log;

/**
 * Every gateway of the cluster's regions gets the routes of this release (docs/api-product.md),
 * without waiting for its next deploy or route change: the routes of a gateway are rebuilt when
 * what RunR would apply differs from what its IngressRoute carries (GatewayService::routing(),
 * label runr.dev/routing-revision) — an IngressRoute of an earlier release has none. That brings
 * the Host rewrite per route (gw-host-<route>), the forwardAuth Middlewares of key / JWT routes,
 * the direct routes of access mode allowlist and "only through the gateway", the metering proxy
 * and one Method() matcher per method; a route to an environment (docs/environments.md) is built
 * for the environment's workload.
 *
 * Gateways of every organization on the region: a central region's gateways live in the central
 * database and in the schema of each organization that uses the region (TenantScope::each), an
 * organization's own region's in its schema. After gateway-auth (GatewayAuthStep): a gateway whose
 * metering proxy is still rolling out gets its routes unmetered, and GatewayAuthHealthJob meters
 * them once it is ready.
 *
 * The workload of a gateway-only route keeps its own address closed: a Knative Service that is not
 * cluster-local, or in access mode allowlist still has the allowlist route of its public host, gets
 * its project's network written again from the database (closeOwnAddresses()). 0.6.0 to 0.7.11 opened
 * it with a change of the project's network until its next deploy; a write the
 * region missed after its retries gave up leaves it open too.
 */
final class GatewayRoutesStep implements ReconcileStep
{
    public function name(): string
    {
        return 'gateway-routes';
    }

    public function run(ClusterGroup $cluster, bool $dryRun): array
    {
        $service = app(GatewayService::class);
        $lines = [];
        $failures = [];
        $seen = [];

        foreach ($cluster->targets as $target) {
            $visit = function () use ($cluster, $service, $target, $dryRun, &$lines, &$failures, &$seen) {
                $gateways = Gateway::query()->where('knative_region_id', $target->region->id)->with(['routes.project', 'knativeRegion'])->get();
                foreach ($gateways as $gateway) {
                    $key = (TenantScope::current() ?? '_').'|'.$gateway->id;
                    if (isset($seen[$key]) || ! $gateway->knativeRegion || ! $gateway->knativeRegion->kubeconfig || $gateway->knativeRegion->is_demo) {
                        continue;
                    }
                    $seen[$key] = true;
                    $label = "gateway {$gateway->subdomain} ({$gateway->id}".(TenantScope::current() ? ', organization '.TenantScope::current() : '').')';

                    // before the routes: a failure here is a warning, the routes still go on
                    array_push($lines, ...$this->closeOwnAddresses($cluster->k8s, $gateway, $label, $dryRun));

                    try {
                        $wanted = $service->routing($cluster->k8s, $gateway)['revision'];
                        if ($service->appliedRoutingRevision($cluster->k8s, $gateway) === $wanted) {
                            continue;
                        }
                        if ($dryRun) {
                            $lines[] = "would rebuild the routes of {$label}";

                            continue;
                        }
                        $service->syncToCluster($gateway);
                        $gateway->refresh();
                        $lines[] = $gateway->status === 'error'
                            ? "warning: the routes of {$label} were rebuilt, the gateway shows: {$gateway->status_message}"
                            : "rebuilt the routes of {$label}";
                    } catch (\Throwable $e) {
                        $failures[] = "{$label}: {$e->getMessage()}";
                        Log::warning('Gateway routes not rebuilt by region:reconcile', ['gateway' => $gateway->id, 'error' => $e->getMessage()]);
                    }
                }
            };

            $this->inScopes($target, $visit);
        }

        if ($failures !== []) {
            throw new \RuntimeException(implode('; ', $failures));
        }

        return $lines;
    }

    /**
     * The gateway's gateway-only routes whose workload serves its own address: the Knative Service
     * without the cluster-local label, or in access mode allowlist with the allowlist route of its
     * public host, which reaches the Service past its label. Their project's network is written
     * again (InternalNetworkService::apply(): the label and the access routes by the one rule,
     * clusterLocal(), for the project and its environments). A workload that is not deployed is
     * left to its first deploy; one that could not be read or written is a warning line, so the
     * region's other steps go on and the next run tries again.
     *
     * @return list<string>
     */
    private function closeOwnAddresses(KubernetesClient $k8s, Gateway $gateway, string $label, bool $dryRun): array
    {
        $network = app(InternalNetworkService::class);
        $lines = [];
        foreach ($gateway->routes as $route) {
            if (! $route->gateway_only) {
                continue;
            }
            $workload = $route->target();
            $region = $workload?->knativeRegion;
            if ($workload === null || ! $region || ! $region->kubeconfig || $region->is_demo) {
                continue;
            }
            $ns = $region->project_namespace ?? $region->name;
            $what = "the own address of {$workload->slug} (route {$route->path} of {$label})";

            try {
                $ksvc = $k8s->getResourceOrFail('serving.knative.dev/v1', 'Service', $workload->slug, $ns);
                if ($ksvc === null) {
                    continue;
                }
                $open = ($ksvc['metadata']['labels'][M::VISIBILITY_LABEL] ?? null) !== InternalNetworkService::visibility(true);
                $accessRoute = $workload->accessMode() === Project::ACCESS_ALLOWLIST
                    && $k8s->getResourceOrFail(ProjectDomainManifests::TRAEFIK_API, 'IngressRoute', M::accessName($workload->slug), $ns) !== null;
                if (! $open && ! $accessRoute) {
                    continue;
                }
                if ($dryRun) {
                    $lines[] = "would close {$what}";

                    continue;
                }
                $network->apply(EnvironmentScope::base($workload));
                $lines[] = "closed {$what}";
            } catch (\Throwable $e) {
                $lines[] = "warning: {$what} serves and was not closed: {$e->getMessage()}; the next run tries again, a deploy of the project closes it too";
                Log::warning('Own address of a gateway-only workload not closed by region:reconcile', ['route' => $route->id, 'error' => $e->getMessage()]);
            }
        }

        return $lines;
    }

    /**
     * Run $visit where the region's gateways live: every schema for a central region (the platform's
     * own and each organization's that uses it), the organization's schema for its own region.
     */
    private function inScopes(ReconcileTarget $target, \Closure $visit): void
    {
        if ($target->scope === 'central') {
            TenantScope::each(fn () => $visit());

            return;
        }

        $target->run($visit);
    }
}
