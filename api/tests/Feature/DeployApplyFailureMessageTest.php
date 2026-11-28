<?php

namespace Tests\Feature;

use App\Models\ContainerConfig;
use App\Models\Deployment;
use App\Models\KnativeRegion;
use App\Models\Project;
use App\Models\Version;
use App\Services\KnativeDeployService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A manifest the cluster refuses fails the deployment with what the cluster answered (a webhook's
 * refusal, a validation error), not only with the manifest's name: the console's deployment
 * message and the e2e suites' "K8s rejected: …" line come from it.
 */
class DeployApplyFailureMessageTest extends TestCase
{
    use RefreshDatabase;

    private const KUBECONFIG = "apiVersion: v1\nkind: Config\ncurrent-context: c\nclusters:\n- name: k\n  cluster:\n    server: https://k8s.test\n    insecure-skip-tls-verify: true\ncontexts:\n- name: c\n  context: {cluster: k, user: u}\nusers:\n- name: u\n  user: {token: abc}\n";

    private const REFUSAL = 'admission webhook "validation.webhook.serving.knative.dev" denied the request: '
        .'validation failed: must not set the field(s): spec.template.spec.runtimeClassName';

    public function test_a_refused_service_fails_the_deployment_with_the_cluster_s_answer(): void
    {
        $region = KnativeRegion::create(['name' => 'op', 'project_namespace' => 'op', 'kubeconfig' => self::KUBECONFIG, 'is_active' => true]);
        $project = Project::create(['name' => 'svc-refused', 'service_type' => 'caas']);
        $project->forceFill(['knative_region_id' => $region->id])->saveQuietly();
        ContainerConfig::create([
            'project_id' => $project->id,
            'image' => 'nginx:1.27-alpine',
            'cpu' => '250m',
            'memory_mb' => 128,
            'timeout_seconds' => 30,
            'trigger_type' => 'http',
        ]);
        $version = Version::create(['project_id' => $project->id, 'number' => 1, 'created_by' => 'dev', 'build_status' => 'ready']);
        $project = $project->fresh();
        $service = "/apis/serving.knative.dev/v1/namespaces/op/services/{$project->slug}";

        Http::fake(function (Request $request) use ($service) {
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            if ($request->method() === 'PATCH' && $path === $service) {
                return Http::response(['kind' => 'Status', 'status' => 'Failure', 'message' => self::REFUSAL, 'code' => 400], 400);
            }
            if (in_array($request->method(), ['GET', 'DELETE'], true)) {
                return Http::response(['kind' => 'Status', 'code' => 404], 404);
            }

            return Http::response(['kind' => 'Status'], 200);
        });

        $deployment = Deployment::create(['project_id' => $project->id, 'version_id' => $version->id, 'status' => 'pending']);
        app(KnativeDeployService::class)->deploy($project, $version, $deployment);

        $deployment->refresh();
        $this->assertSame('failed', $deployment->status);
        $this->assertSame("Failed to apply Service: {$project->slug} (HTTP 400: ".self::REFUSAL.')', $deployment->knative_message);
    }
}
