<?php

namespace App\Support\Projects;

use App\Models\Project;
use App\Triggers\ProjectTriggers;

/**
 * Whether a workload has a public URL, and whether its own address
 * (https://<workload>.<function domain>) serves it. The one rule of the project's endpoint_url
 * (ProjectResource), its environments' url and default_url (EnvironmentResource), custom domains
 * (ProjectDomainService::ineligibilityReason()) and load test targets (LoadTestService).
 *
 * A workload has a public URL (missing(), has()) when
 *  - it runs a Knative Service: a CaaS, XaaS or FaaS project (Project::SERVICE_TYPES; a row of a
 *    former AI type is never deployed);
 *  - an enabled trigger is an `http` trigger (docs/triggers.md#what-a-project-runs): a schedule
 *    alone runs a CronJob, event triggers alone a cluster-local Service, and a workflow's public
 *    function URL is the workflow engine's, not the project's;
 *  - its access mode is not internal (docs/internal-network.md).
 *
 * Its own address serves that URL (ownUrlMissing(), servesOwnUrl()) unless a gateway route "only
 * through the gateway" leads to the workload (docs/api-product.md#routes,
 * docs/environments.md#gateway-routes): its Knative Service is cluster-local then, and the route's
 * gateway URL is its only public one. An environment's default_url, custom domains and load tests
 * need the own address; the project's endpoint_url and an environment's url are the gateway URL
 * while the workload has a route.
 *
 * The workload is the project's own or an environment's view (EnvironmentProject, DeployTarget):
 * an environment runs the project's triggers and access mode, in its own region, behind its own
 * gateway route.
 */
final class PublicEndpoint
{
    /** Not a CaaS, XaaS or FaaS project: nothing runs a Knative Service for it. */
    public const NO_SERVICE = 'no_knative_service';

    /** No enabled HTTP trigger: a CronJob or a cluster-local Service. */
    public const NOT_HTTP = 'not_http';

    /** Access mode internal: reachable on the region's internal network only. */
    public const INTERNAL = 'internal';

    /** A gateway route "only through the gateway" leads to it: its own address does not serve. */
    public const GATEWAY_ONLY = 'gateway_only';

    /** Why the workload has no public URL (NO_SERVICE, NOT_HTTP or INTERNAL), or null when it has one. */
    public static function missing(Project $workload): ?string
    {
        if (! $workload->isSupportedType()) {
            return self::NO_SERVICE;
        }
        if (! app(ProjectTriggers::class)->plan($workload)->has('http')) {
            return self::NOT_HTTP;
        }
        if ($workload->accessMode() === Project::ACCESS_INTERNAL) {
            return self::INTERNAL;
        }

        return null;
    }

    public static function has(Project $workload): bool
    {
        return self::missing($workload) === null;
    }

    /**
     * Why the workload's own address does not serve (one of the constants), or null when it does:
     * missing()'s reason, else GATEWAY_ONLY while its gateway route is "only through the gateway".
     */
    public static function ownUrlMissing(Project $workload): ?string
    {
        return self::missing($workload) ?? ($workload->gatewayRoute?->gateway_only ? self::GATEWAY_ONLY : null);
    }

    public static function servesOwnUrl(Project $workload): bool
    {
        return self::ownUrlMissing($workload) === null;
    }
}
