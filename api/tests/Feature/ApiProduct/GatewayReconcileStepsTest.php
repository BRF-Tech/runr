<?php

namespace Tests\Feature\ApiProduct;

use App\Models\Gateway;
use App\Models\GatewayRoute;
use App\Models\KnativeRegion;
use App\Services\GatewayService;
use App\Services\KubernetesClient;
use App\Services\Manifests\GatewayAuthManifests;
use App\Services\RegionReconcile\ClusterGroup;
use App\Services\RegionReconcile\ReconcileTarget;
use App\Services\RegionReconcile\RegionReconciler;
use App\Services\RegionReconcile\Steps\GatewayAuthStep;
use App\Services\RegionReconcile\Steps\GatewayRoutesStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\ActsWithRoles;
use Tests\Feature\ApiProduct\Concerns\BuildsGateways;
use Tests\TestCase;

/**
 * region:reconcile and the gateways (docs/api-product.md#region-requirements-and-operation): the
 * gateway-auth Deployment is applied again when its spec changed, not only its image
 * (GatewayAuthStep), and every gateway whose IngressRoute does not carry the routing revision this
 * release builds — one of an earlier release — is rebuilt without waiting for a deploy
 * (GatewayRoutesStep).
 */
class GatewayReconcileStepsTest extends TestCase
{
    use ActsWithRoles, BuildsGateways, RefreshDatabase;

    private KnativeRegion $reg;

    private Gateway $gw;

    private GatewayRoute $rt;

    protected function setUp(): void
    {
        parent::setUp();
        config(['api_product.callback_url' => 'https://runr.example.com']);

        $this->reg = $this->region();
        $this->gw = $this->gateway($this->userWithRole('owner', ['username' => 'jane']), $this->reg);
        $this->rt = $this->route($this->gw, $this->project($this->reg));
        $this->fakeCluster();
    }

    private function cluster(): ClusterGroup
    {
        return new ClusterGroup('test', [new ReconcileTarget($this->reg->fresh(), 'central')], new KubernetesClient($this->reg->kubeconfig));
    }

    /** The gateway's IngressRoute in the region, with the routing revision $revision (null: none). */
    private function appliedIngressRoute(?string $revision): void
    {
        $labels = ['runr/gateway-id' => $this->gw->id] + ($revision !== null ? [GatewayService::ROUTING_LABEL => $revision] : []);
        $this->k8sResponses["GET /namespaces/fn/ingressroutes/gw-{$this->gw->id}"] = [200, ['metadata' => ['name' => "gw-{$this->gw->id}", 'labels' => $labels]]];
    }

    public function test_the_routes_step_runs_after_gateway_auth(): void
    {
        $steps = array_map(fn ($s) => $s->name(), app(RegionReconciler::class)->steps());

        $this->assertContains('gateway-routes', $steps);
        $this->assertGreaterThan(array_search('gateway-auth', $steps, true), array_search('gateway-routes', $steps, true));
    }

    public function test_a_gateway_of_an_earlier_release_is_rebuilt(): void
    {
        $this->appliedIngressRoute(null);

        $this->assertSame(["would rebuild the routes of gateway jane ({$this->gw->id})"], (new GatewayRoutesStep)->run($this->cluster(), true));
        $this->assertNull($this->k8sCall('PATCH', "/ingressroutes/gw-{$this->gw->id}"), 'a dry run writes nothing');

        $this->assertSame(["rebuilt the routes of gateway jane ({$this->gw->id})"], (new GatewayRoutesStep)->run($this->cluster(), false));

        $ingress = $this->k8sCall('PATCH', "/namespaces/fn/ingressroutes/gw-{$this->gw->id}")['body'];
        $this->assertNotEmpty($ingress['metadata']['labels'][GatewayService::ROUTING_LABEL]);
        // the routes of this release: the Host rewrite per route
        $this->assertSame("gw-host-{$this->rt->id}", last($ingress['spec']['routes'][0]['middlewares'])['name']);
        $this->assertNotNull($this->k8sCall('PATCH', "/namespaces/fn/middlewares/gw-host-{$this->rt->id}"));
    }

    /** The gateway's IngressRoute of this release: the routes are current, the step writes no route. */
    private function currentRoutes(): void
    {
        $this->appliedIngressRoute(app(GatewayService::class)->routing(new KubernetesClient($this->reg->kubeconfig), $this->gw->fresh(['routes.project']))['revision']);
    }

    /** What the region answers for the route's Knative Service, with $labels. */
    private function serviceLabels(array $labels): string
    {
        $slug = $this->rt->project->slug;
        $key = "GET /apis/serving.knative.dev/v1/namespaces/fn/services/{$slug}";
        $this->k8sResponses[$key][1]['metadata']['labels'] = $labels;

        return $slug;
    }

    /**
     * The own address of a gateway-only workload that serves is closed by the region Job of the
     * upgrade (0.6.0 to 0.7.11 opened it with a change of the project's network until its next
     * deploy): its network is written again from the database, a closed one is left
     * alone, and one the step could not read is a warning, not a stop.
     */
    public function test_the_own_address_of_a_gateway_only_workload_that_serves_is_closed(): void
    {
        $this->rt->update(['gateway_only' => true]);
        $slug = $this->serviceLabels([]);
        $this->currentRoutes();
        $what = "the own address of {$slug} (route /orders of gateway jane ({$this->gw->id}))";

        $this->assertSame(["would close {$what}"], (new GatewayRoutesStep)->run($this->cluster(), true));
        $this->assertNull($this->k8sCall('PATCH', "/services/{$slug}"), 'a dry run writes nothing');

        $this->assertSame(["closed {$what}"], (new GatewayRoutesStep)->run($this->cluster(), false));
        $patch = $this->k8sCall('PATCH', "/apis/serving.knative.dev/v1/namespaces/fn/services/{$slug}");
        $this->assertSame('cluster-local', $patch['body']['metadata']['labels']['networking.knative.dev/visibility']);

        // closed: left alone
        $this->serviceLabels(['networking.knative.dev/visibility' => 'cluster-local']);
        $this->calls = [];
        $this->assertSame([], (new GatewayRoutesStep)->run($this->cluster(), false));
        $this->assertNull($this->k8sCall('PATCH', "/services/{$slug}"));

        // a read that fails: a warning line first, the step goes on with the routes (no stop)
        $this->k8sResponses["GET /apis/serving.knative.dev/v1/namespaces/fn/services/{$slug}"] = [500, ['kind' => 'Status', 'message' => 'etcdserver: request timed out']];
        $lines = (new GatewayRoutesStep)->run($this->cluster(), false);
        $this->assertStringStartsWith("warning: {$what} serves and was not closed", $lines[0]);
        $this->assertCount(1, array_filter($lines, fn ($l) => str_contains($l, 'own address')));
    }

    /**
     * In access mode allowlist the allowlist route of the public host reaches the Service past its
     * label: a gateway-only workload that still has it is closed too (the route goes, its
     * ipAllowList stays for the gateway route).
     */
    public function test_a_gateway_only_workload_in_access_mode_allowlist_loses_the_allowlist_route_of_its_public_host(): void
    {
        $this->rt->update(['gateway_only' => true]);
        $this->rt->project->forceFill(['access_mode' => 'allowlist', 'allowed_cidrs' => ['203.0.113.0/24']])->saveQuietly();
        $slug = $this->serviceLabels(['networking.knative.dev/visibility' => 'cluster-local']);
        $this->currentRoutes();

        $this->assertSame(["closed the own address of {$slug} (route /orders of gateway jane ({$this->gw->id}))"], (new GatewayRoutesStep)->run($this->cluster(), false));
        $this->assertNotNull($this->k8sCall('DELETE', "/ingressroutes/runr-access-{$slug}"));
        $this->assertNull($this->k8sCall('DELETE', "/middlewares/runr-access-{$slug}"), 'its ipAllowList stays for the gateway route');

        // without it: left alone
        $this->k8sResponses["GET /namespaces/fn/ingressroutes/runr-access-{$slug}"] = [404, ['kind' => 'Status', 'code' => 404]];
        $this->calls = [];
        $this->assertSame([], (new GatewayRoutesStep)->run($this->cluster(), false));
    }

    public function test_a_current_gateway_is_left_alone(): void
    {
        $revision = app(GatewayService::class)->routing(new KubernetesClient($this->reg->kubeconfig), $this->gw->fresh(['routes.project']))['revision'];
        $this->appliedIngressRoute($revision);

        $this->assertSame([], (new GatewayRoutesStep)->run($this->cluster(), false));
        $this->assertNull($this->k8sCall('PATCH', "/ingressroutes/gw-{$this->gw->id}"));
    }

    public function test_a_key_route_of_an_earlier_release_gets_its_check_and_the_metering_proxy(): void
    {
        $this->rt->update(['auth_mode' => 'key']);
        $this->gatewayAuthDeployment(true);
        $this->gatewayAuthProxy(true);
        $this->appliedIngressRoute('an-earlier-revision');

        (new GatewayRoutesStep)->run($this->cluster(), false);

        $rule = $this->k8sCall('PATCH', "/namespaces/fn/ingressroutes/gw-{$this->gw->id}")['body']['spec']['routes'][0];
        $this->assertSame("gw-auth-{$this->rt->id}", $rule['middlewares'][0]['name']);
        $this->assertSame(GatewayAuthManifests::PROXY_NAME, $rule['services'][0]['name']);
    }

    public function test_gateway_auth_is_applied_again_when_its_spec_changed_with_the_same_image(): void
    {
        $this->rt->update(['auth_mode' => 'key']);
        // a Deployment of an earlier release: the image of this one, no spec revision
        $this->k8sResponses['GET /namespaces/fn/deployments/runr-gateway-auth'] = [200, [
            'metadata' => ['name' => 'runr-gateway-auth', 'generation' => 1],
            'spec' => ['template' => ['spec' => ['containers' => [['image' => 'ghcr.io/brf-tech/runr/gateway-auth:1.1.3']]]]],
        ]];

        $lines = (new GatewayAuthStep)->run($this->cluster(), false);

        $this->assertSame(['gateway-auth in fn: Deployment, Services and metering proxy of this release'], $lines);
        $this->assertNotNull($this->k8sCall('PATCH', '/namespaces/fn/services/runr-gateway-auth-proxy'));
        $deployment = $this->k8sCall('PATCH', '/namespaces/fn/deployments/runr-gateway-auth')['body'];
        $revision = $deployment['metadata']['annotations'][GatewayAuthManifests::SPEC_ANNOTATION];

        // applied: the next run finds it current
        $this->calls = [];
        $this->k8sResponses['GET /namespaces/fn/deployments/runr-gateway-auth'][1]['metadata']['annotations'] = [GatewayAuthManifests::SPEC_ANNOTATION => $revision];
        $this->assertSame([], (new GatewayAuthStep)->run($this->cluster(), false));
        $this->assertNull($this->k8sCall('PATCH', '/namespaces/fn/deployments/runr-gateway-auth'));
    }
}
