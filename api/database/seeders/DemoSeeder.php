<?php

namespace Database\Seeders;

use App\Models\KnativeRegion;
use App\Models\User;
use App\Services\Helpers\KnativeVersionHelper;
use Database\Seeders\Concerns\DemoProjectsTrait;
use Illuminate\Database\Seeder;

class DemoSeeder extends Seeder
{
    use DemoProjectsTrait;

    public function run(): void
    {
        $this->call([
            AdminSeeder::class,
            SettingsSeeder::class,
            MlRuntimeSeeder::class,
        ]);

        $this->seedDemoEolRuntimes();
        $region = $this->seedDemoRegion();
        $this->seedDemoProjects($region);
    }

    /**
     * The demo region: no cluster behind it (is_demo), its components ready at the versions this
     * release installs (the newest Knative it carries, on the Kubernetes minor that Knative needs).
     */
    private function seedDemoRegion(): KnativeRegion
    {
        $charts = array_values(KnativeVersionHelper::FALLBACK_CHART_VERSIONS);
        usort($charts, 'version_compare');
        $serving = (string) end($charts);
        // every Knative minor of the fallback charts has its Kubernetes minimum (ci/check-knative-releases.sh)
        $kubernetes = 'v1.'.KnativeVersionHelper::KNATIVE_K8S_COMPAT[(int) explode('.', $serving)[1]];

        return KnativeRegion::firstOrCreate(
            ['name' => 'demo-region'],
            [
                'kubeconfig' => 'demo',
                'total_cpu_m' => 8000,
                'total_memory_mb' => 16384,
                'is_active' => true,
                'is_demo' => true,
                'knative_status' => 'ready',
                'knative_status_message' => 'Demo region',
                'knative_status_checked_at' => now(),
                'external_ip' => '203.0.113.42',
                'selected_workers' => ['demo-worker-3'],
                'project_namespace' => 'demo-region',
                // Component statuses
                'knative_operator_status' => 'ready',
                'knative_operator_status_message' => 'Knative Operator is ready.',
                'knative_operator_namespace' => 'knative-operator',
                'knative_serving_status' => 'ready',
                'knative_serving_status_message' => 'Knative Serving is ready.',
                'knative_serving_namespace' => 'knative-serving',
                'knative_serving_ingress_class' => 'traefik',
                'knative_serving_version' => $serving,
                'kubernetes_version' => $kubernetes,
                // Redis
                'redis_mode' => 'managed',
                'redis_address' => 'redis://runr-redis-master.runr-system:6379',
                'knative_redis_status' => 'ready',
                'knative_redis_status_message' => 'Redis configured successfully.',
                // Registry
                'registry_mode' => 'internal',
                'registry_address' => '10.96.100.50:5000',
                'registry_storage_type' => 'pvc',
                'registry_storage_config' => [
                    'storage_class' => 'standard',
                    'size' => '10Gi',
                ],
                'registry_status' => 'ready',
                'registry_status_message' => 'Zot registry is running.',
                'registry_namespace' => 'runr-registry',
                'knative_settings' => [
                    'namespace' => 'runr-projects',
                    'knative_domain' => 'demo-region.runr.sh',
                    'request_timeout' => 300,
                ],
            ]
        );
    }

    /**
     * The demo projects (DemoProjectsTrait): versions and a deployment history each. A second run
     * (runr:install --demo again) keeps the projects the region has.
     */
    private function seedDemoProjects(KnativeRegion $region): void
    {
        if ($region->projects()->exists()) {
            return;
        }

        $admin = User::where('username', 'admin')->firstOrFail();
        $this->seedDemoProjectSet($region, $admin->id, $admin->username);
    }
}
