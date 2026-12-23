<?php

namespace Tests\Feature;

use App\Models\KnativeRegion;
use App\Services\Contracts\KnativeConstants;
use App\Services\HelmResult;
use App\Services\HelmService;
use App\Services\KubernetesClient;
use App\Services\RegionReconcile\ClusterGroup;
use App\Services\RegionReconcile\ReconcileTarget;
use App\Services\RegionReconcile\RegionReconciler;
use App\Services\RegionReconcile\Steps\TraefikImageStep;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

/**
 * region:reconcile moves the Traefik of existing regions from Docker Hub to the reqs mirror
 * (TraefikImageStep): a Helm upgrade of RunR's traefik release with its values reused and only
 * the image keys set, at the chart version it runs — the same Traefik version from another
 * registry, or on the pinned chart a later patch release of its minor, never another version.
 */
class TraefikImageReconcileStepTest extends TestCase
{
    use RefreshDatabase;

    private ?string $traefikImage = 'docker.io/traefik:v3.8.3';

    private string $releaseName = 'traefik';

    private ?string $chart = null;

    /** @var list<list<string>> argv of every helm command */
    private array $helm = [];

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake(function (Request $request) {
            if (parse_url($request->url(), PHP_URL_PATH) !== '/apis/apps/v1/namespaces/knative-serving/deployments/traefik' || $this->traefikImage === null) {
                return Http::response(['kind' => 'Status', 'code' => 404], 404);
            }

            return Http::response([
                'metadata' => [
                    'name' => 'traefik',
                    'annotations' => ['meta.helm.sh/release-name' => $this->releaseName, 'meta.helm.sh/release-namespace' => 'knative-serving'],
                ],
                'spec' => ['template' => ['spec' => ['containers' => [['name' => 'traefik', 'image' => $this->traefikImage]]]]],
            ]);
        });

        $this->app->instance(HelmService::class, new class(fn (array $argv) => $this->helmRun($argv)) extends HelmService
        {
            public function __construct(private \Closure $runner) {}

            protected function run(array $command): HelmResult
            {
                return ($this->runner)($command);
            }
        });
    }

    /** helm list answers like helm 3.16; upgrade / repo add / repo update succeed */
    private function helmRun(array $argv): HelmResult
    {
        $this->helm[] = $argv;

        return ($argv[1] ?? '') === 'list'
            ? new HelmResult(true, json_encode([['name' => 'traefik', 'namespace' => 'knative-serving', 'status' => 'deployed', 'chart' => $this->chart ?? 'traefik-43.3.1', 'app_version' => 'v3.8.3']]), '', 0)
            : new HelmResult(true, '', '', 0);
    }

    private function cluster(): ClusterGroup
    {
        $region = KnativeRegion::create([
            'name' => 'eu-1',
            'project_namespace' => 'eu-1',
            'kubeconfig' => Yaml::dump([
                'apiVersion' => 'v1',
                'kind' => 'Config',
                'current-context' => 'c',
                'clusters' => [['name' => 'c', 'cluster' => ['server' => 'https://cluster.test:6443', 'insecure-skip-tls-verify' => true]]],
                'users' => [['name' => 'u', 'user' => ['token' => 'admin']]],
                'contexts' => [['name' => 'c', 'context' => ['cluster' => 'c', 'user' => 'u']]],
            ], 10, 2),
            'is_active' => true,
            'knative_serving_status' => 'ready',
        ]);

        return new ClusterGroup('uid-c', [new ReconcileTarget($region)], new KubernetesClient($region->kubeconfig));
    }

    /** @return list<list<string>> */
    private function upgrades(): array
    {
        return array_values(array_filter($this->helm, fn ($argv) => ($argv[1] ?? '') === 'upgrade'));
    }

    /** @return array<string, string> --set-json key => value of an upgrade */
    private function setJson(array $argv): array
    {
        $set = [];
        foreach ($argv as $i => $arg) {
            if ($arg === '--set-json') {
                [$key, $value] = explode('=', $argv[$i + 1], 2);
                $set[$key] = $value;
            }
        }

        return $set;
    }

    public function test_docker_hub_traefik_moves_to_the_mirror_at_its_chart_version(): void
    {
        $lines = (new TraefikImageStep)->run($this->cluster(), false);

        $this->assertSame(['upgraded Helm release knative-serving/traefik (chart traefik-43.3.1, values reused): '
            .'image docker.io/traefik:v3.8.3 → ghcr.io/brf-tech/runr/reqs/traefik:v3.8.3 — the Traefik pods roll once'], $lines);

        $this->assertCount(1, $upgrades = $this->upgrades());
        $argv = $upgrades[0];
        $this->assertSame(['traefik', 'traefik/traefik'], [$argv[2], $argv[3]]);
        $this->assertContains('--reuse-values', $argv);
        $this->assertSame('43.3.1', $argv[array_search('--version', $argv, true) + 1]);
        $this->assertSame([
            'image.registry' => '"ghcr.io"',
            'image.repository' => '"brf-tech/runr/reqs/traefik"',
            'image.tag' => '"v3.8.3"',
        ], $this->setJson($argv));
    }

    public function test_dry_run_changes_nothing(): void
    {
        $lines = (new TraefikImageStep)->run($this->cluster(), true);

        $this->assertStringStartsWith('would upgrade Helm release knative-serving/traefik (chart traefik-43.3.1, values reused): image docker.io/traefik:v3.8.3 → ', $lines[0]);
        $this->assertSame([], $this->upgrades());
    }

    public function test_a_traefik_on_the_mirror_is_up_to_date(): void
    {
        $this->traefikImage = 'ghcr.io/brf-tech/runr/reqs/traefik:v3.8.3';

        $this->assertSame([], (new TraefikImageStep)->run($this->cluster(), false));
        $this->assertSame([], $this->helm);
    }

    public function test_another_traefik_version_is_left_alone(): void
    {
        $this->traefikImage = 'docker.io/traefik:v3.5.3';

        $this->assertSame(['left alone: Traefik knative-serving/traefik runs docker.io/traefik:v3.5.3, another Traefik version than ghcr.io/brf-tech/runr/reqs/traefik:v3.8.3'],
            (new TraefikImageStep)->run($this->cluster(), false));
        $this->assertSame([], $this->upgrades());
    }

    /** The versions are no Traefik's: the pin's own moves would rewrite real ones */
    public function test_an_earlier_patch_release_on_the_pinned_chart_moves_to_the_wanted_one(): void
    {
        config(['knative.traefik_image' => 'registry.example.com/traefik:v9.4.10']);
        $this->traefikImage = 'registry.example.com/traefik:v9.4.9';

        $lines = (new TraefikImageStep)->run($this->cluster(), false);

        $this->assertSame(['upgraded Helm release knative-serving/traefik (chart traefik-'.KnativeConstants::TRAEFIK_CHART_VERSION.', values reused): '
            .'image registry.example.com/traefik:v9.4.9 → registry.example.com/traefik:v9.4.10 — the Traefik pods roll once'], $lines);
        $this->assertCount(1, $upgrades = $this->upgrades());
        $this->assertContains('--reuse-values', $upgrades[0]);
        $this->assertContains(HelmService::WAIT, $upgrades[0]);
        $this->assertSame('"v9.4.10"', $this->setJson($upgrades[0])['image.tag']);
    }

    public function test_a_later_patch_another_minor_or_another_chart_is_left_alone(): void
    {
        $cluster = $this->cluster();
        config(['knative.traefik_image' => 'registry.example.com/traefik:v9.4.2']);

        foreach (['v9.4.3', 'v9.3.9', 'v9.5.0', 'v8.4.1', 'latest'] as $running) {
            $this->traefikImage = "registry.example.com/traefik:{$running}";
            $this->assertStringStartsWith('left alone: ', (new TraefikImageStep)->run($cluster, false)[0], $running);
        }

        $this->chart = 'traefik-39.0.0';
        $this->traefikImage = 'registry.example.com/traefik:v9.4.1';
        $this->assertStringStartsWith('left alone: ', (new TraefikImageStep)->run($cluster, false)[0]);
        $this->assertSame([], $this->upgrades());
    }

    public function test_runrs_mirror_under_the_namespace_up_to_0_5_0_moves_to_ghcr_io_brf_tech(): void
    {
        $cluster = $this->cluster();

        // the same version: to the image of this release
        $this->traefikImage = 'ghcr.io/runrsh/reqs/traefik:v3.8.3';
        $this->assertSame(['upgraded Helm release knative-serving/traefik (chart traefik-43.3.1, values reused): '
            .'image ghcr.io/runrsh/reqs/traefik:v3.8.3 → ghcr.io/brf-tech/runr/reqs/traefik:v3.8.3 — the Traefik pods roll once'],
            (new TraefikImageStep)->run($cluster, false));

        // another version (an older chart's): the namespace moves, the version stays
        $older = 'v3.6.9';
        $this->helm = [];
        $this->traefikImage = "ghcr.io/runrsh/reqs/traefik:{$older}";
        $this->assertSame(['upgraded Helm release knative-serving/traefik (chart traefik-43.3.1, values reused): '
            ."image ghcr.io/runrsh/reqs/traefik:{$older} → ghcr.io/brf-tech/runr/reqs/traefik:{$older} — the Traefik pods roll once"],
            (new TraefikImageStep)->run($cluster, false));
        $this->assertSame([
            'image.registry' => '"ghcr.io"',
            'image.repository' => '"brf-tech/runr/reqs/traefik"',
            'image.tag' => '"'.$older.'"',
        ], $this->setJson($this->upgrades()[0]));

        // moved: nothing left to do
        $this->helm = [];
        $this->traefikImage = "ghcr.io/brf-tech/runr/reqs/traefik:{$older}";
        $this->assertSame(["left alone: Traefik knative-serving/traefik runs ghcr.io/brf-tech/runr/reqs/traefik:{$older}, another Traefik version than ghcr.io/brf-tech/runr/reqs/traefik:v3.8.3"],
            (new TraefikImageStep)->run($cluster, false));
        $this->assertSame([], $this->upgrades());
    }

    public function test_a_traefik_that_is_not_runrs_or_missing_is_not_touched(): void
    {
        $this->releaseName = 'ingress';
        $this->assertSame([], (new TraefikImageStep)->run($this->cluster(), false));

        $this->traefikImage = null;
        $this->assertSame([], (new TraefikImageStep)->run($this->cluster(), false));

        $this->assertSame([], $this->helm);
    }

    public function test_the_configured_image_wins(): void
    {
        config(['knative.traefik_image' => 'registry.example.com:5000/mirror/traefik:v3.8.3']);

        (new TraefikImageStep)->run($this->cluster(), false);

        $this->assertSame([
            'image.registry' => '"registry.example.com:5000"',
            'image.repository' => '"mirror/traefik"',
            'image.tag' => '"v3.8.3"',
        ], $this->setJson($this->upgrades()[0]));
    }

    public function test_step_is_part_of_region_reconcile(): void
    {
        $steps = array_map(fn ($s) => $s->name(), app(RegionReconciler::class)->steps());

        $this->assertContains('traefik-image', $steps);
        $this->assertSame(array_search('ingress-trust', $steps) + 1, array_search('traefik-chart', $steps));
        $this->assertSame(array_search('traefik-chart', $steps) + 1, array_search('traefik-image', $steps));
    }
}
