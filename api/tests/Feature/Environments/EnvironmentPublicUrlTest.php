<?php

namespace Tests\Feature\Environments;

use App\Models\KnativeRegion;
use App\Models\Project;
use App\Models\User;
use App\Services\Environments\DeployTarget;
use App\Services\Environments\EnvironmentManager;
use App\Services\ProjectDomainService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\ActsWithRoles;
use Tests\Concerns\BuildsTriggerFixtures;
use Tests\TestCase;

/**
 * An environment's url and default_url (GET …/environments) exist only when its workload has a
 * public URL, by the one rule (App\Support\Projects\PublicEndpoint) of the project's endpoint_url
 * and of custom domains: a schedule project runs a CronJob, a queue project a
 * cluster-local service, an internal one has no public route — their environments used to show
 * https://<workload>.<function domain>, a link that goes nowhere in a real installation.
 */
class EnvironmentPublicUrlTest extends TestCase
{
    use ActsWithRoles, BuildsTriggerFixtures, RefreshDatabase;

    private KnativeRegion $eu;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(fn () => Http::response(['items' => []]));
        $this->eu = $this->triggerRegion(name: 'eu');
        $this->eu->forceFill(['knative_settings' => ['knative_domain' => 'eu.example.com']])->saveQuietly();
        $this->owner = $this->userWithRole('owner');
    }

    /** A project of the region with a staging environment. */
    private function projectWithStaging(string $trigger, string $name): Project
    {
        $project = $this->triggerProject($this->eu->fresh(), $trigger, $name);
        app(EnvironmentManager::class)->create($project, ['name' => 'staging']);

        return $project->fresh();
    }

    /** @return array<string, array{url: string|null, default_url: string|null}> by environment name */
    private function urls(Project $project): array
    {
        return collect($this->actingAs($this->owner, 'sanctum')->getJson("/api/projects/{$project->id}/environments")->assertOk()->json('data'))
            ->mapWithKeys(fn (array $e) => [$e['name'] => ['url' => $e['url'], 'default_url' => $e['default_url']]])
            ->all();
    }

    private function endpointUrl(Project $project): ?string
    {
        return $this->actingAs($this->owner, 'sanctum')->getJson("/api/projects/{$project->id}")->assertOk()->json('data.endpoint_url');
    }

    public function test_the_environments_of_an_http_project_have_their_urls(): void
    {
        $project = $this->projectWithStaging('http', 'shop');

        $this->assertSame([
            'staging' => ['url' => 'https://shop-staging.eu.example.com', 'default_url' => 'https://shop-staging.eu.example.com'],
            'production' => ['url' => 'https://shop.eu.example.com', 'default_url' => 'https://shop.eu.example.com'],
        ], $this->urls($project));
        $this->assertSame('https://shop.eu.example.com', $this->endpointUrl($project));
    }

    public function test_the_environments_of_a_schedule_project_have_no_url(): void
    {
        $project = $this->projectWithStaging('schedule', 'nightly');

        $none = ['url' => null, 'default_url' => null];
        $this->assertSame(['staging' => $none, 'production' => $none], $this->urls($project), 'a CronJob has no public URL');
        $this->assertNull($this->endpointUrl($project));
    }

    public function test_the_environments_of_a_queue_project_have_no_url(): void
    {
        $project = $this->projectWithStaging('queue', 'orders');

        $none = ['url' => null, 'default_url' => null];
        $this->assertSame(['staging' => $none, 'production' => $none], $this->urls($project), 'a cluster-local service has no public URL');
        $this->assertNull($this->endpointUrl($project));
    }

    public function test_the_environments_of_an_internal_project_have_no_url(): void
    {
        $project = $this->projectWithStaging('http', 'billing');
        $project->forceFill(['access_mode' => Project::ACCESS_INTERNAL])->saveQuietly();

        $none = ['url' => null, 'default_url' => null];
        $this->assertSame(['staging' => $none, 'production' => $none], $this->urls($project), 'internal: no public route');
        $this->assertNull($this->endpointUrl($project));
    }

    public function test_an_http_trigger_behind_a_queue_trigger_keeps_the_url(): void
    {
        $project = $this->projectWithStaging('http', 'events');
        $as = $this->actingAs($this->owner, 'sanctum');
        $as->postJson("/api/projects/{$project->id}/triggers", ['type' => 'queue', 'config' => ['stream' => 'jobs']])->assertCreated();
        // the queue trigger first: the single-trigger field says queue, the service stays public
        $as->patchJson("/api/projects/{$project->id}/triggers/queue", ['position' => 0])->assertOk()->assertJsonPath('data.primary', true);
        $this->assertSame('queue', $project->fresh()->containerConfig->trigger_type);

        $this->assertSame('https://events-staging.eu.example.com', $this->urls($project)['staging']['url']);
        $this->assertSame('https://events.eu.example.com', $this->endpointUrl($project), 'the HTTP trigger still serves the public service');
    }

    /**
     * The project's endpoint_url, its environments' urls and custom domains follow one rule: a
     * workload has a URL exactly when it may have custom domains (on a region with a cluster).
     */
    public function test_one_rule_for_the_project_its_environments_and_custom_domains(): void
    {
        $internal = $this->projectWithStaging('http', 'intra');
        $internal->forceFill(['access_mode' => Project::ACCESS_INTERNAL])->saveQuietly();
        $mixed = $this->projectWithStaging('http', 'mixed');
        $this->addTrigger($mixed, 'queue', ['stream' => 'jobs'], ['position' => -1]);
        $mixed->containerConfig->updateQuietly(['trigger_type' => 'queue', 'queue_stream' => 'jobs']);

        $projects = [
            $this->projectWithStaging('http', 'web'),
            $this->projectWithStaging('schedule', 'cron'),
            $this->projectWithStaging('queue', 'worker'),
            $internal->fresh(),
            $mixed->fresh(),
        ];

        $domains = app(ProjectDomainService::class);
        foreach ($projects as $project) {
            $urls = $this->urls($project);
            $eligible = $domains->ineligibilityReason($project->fresh()) === null;
            $staging = $project->environments()->where('name', 'staging')->sole();
            $stagingEligible = $domains->ineligibilityReason(DeployTarget::environment($project->fresh(), $staging)) === null;

            $this->assertSame($eligible, $this->endpointUrl($project) !== null, "{$project->slug}: endpoint_url and custom domains");
            $this->assertSame($eligible, $urls['production']['url'] !== null, "{$project->slug}: production's url");
            $this->assertSame($stagingEligible, $urls['staging']['url'] !== null, "{$project->slug}: staging's url");
            $this->assertSame($stagingEligible, $urls['staging']['default_url'] !== null, "{$project->slug}: staging's default_url");
        }
    }
}
