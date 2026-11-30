<?php

namespace Tests\Unit;

use App\Console\Commands\E2eTestCommand;
use PHPUnit\Framework\TestCase;

/**
 * A build of an e2e case that a package registry on the internet failed is built once more
 * (waitSingleBuild): faas-java's Maven fetch from Maven Central came back 429 on a hosted CI
 * runner while the same image and pom built everywhere else. A failure of RunR's own region
 * registry, or of the case's code, is not built again.
 */
class E2eUpstreamRefusalTest extends TestCase
{
    public function test_a_registry_on_the_internet_refusing_or_failing_counts(): void
    {
        $maven = "[ERROR] Failed to read artifact descriptor for redis.clients:jedis:jar:8.0.2\n"
            ."[ERROR] \tCaused by: The following artifacts could not be resolved: redis.clients:jedis:pom:8.0.2 (absent): Could not transfer artifact redis.clients:jedis:pom:8.0.2 from/to central (https://repo.maven.apache.org/maven2): HTTP Status: 429\n"
            .'error building image: error building stage: failed to execute command: waiting for process to exit: exit status 1';
        $this->assertSame(
            'The following artifacts could not be resolved: redis.clients:jedis:pom:8.0.2 (absent): Could not transfer artifact redis.clients:jedis:pom:8.0.2 from/to central (https://repo.maven.apache.org/maven2): HTTP Status: 429',
            E2eTestCommand::upstreamRefusal($maven),
        );

        foreach ([
            'Could not transfer artifact redis.clients:jedis:pom:8.0.2 from/to central (https://repo.maven.apache.org/maven2): HTTP Status: 403',
            'Could not transfer artifact org.json:json:jar:20260719 from/to central (https://repo.maven.apache.org/maven2): status code: 503, reason phrase: Service Unavailable (503)',
            'Could not transfer artifact redis.clients:jedis:pom:8.0.2 from/to central (https://repo.maven.apache.org/maven2): Connect to repo.maven.apache.org:443 [repo.maven.apache.org/199.232.16.215] failed: Connection timed out',
            "ERROR: Could not install packages due to an OSError: HTTPSConnectionPool(host='files.pythonhosted.org', port=443): Max retries exceeded with url: /packages/redis-6.0.0.tar.gz",
            'npm error code E429',
            'npm error code ECONNRESET',
            'error NU1301: Unable to load the service index for source https://api.nuget.org/v3/index.json.',
            'go: github.com/redis/go-redis/v9@v9.7.0: reading https://proxy.golang.org/github.com/redis/go-redis/v9/@v/v9.7.0.mod: 502 Bad Gateway',
        ] as $line) {
            $this->assertNotNull(E2eTestCommand::upstreamRefusal("{$line}\nerror building image: exit status 1"), $line);
        }
    }

    public function test_the_region_registry_and_the_cases_own_errors_do_not_count(): void
    {
        foreach ([
            'error pushing image: failed to push to destination 10.96.80.74:5000/runr-builds/faas-java:v1: Patch "http://10.96.80.74:5000/v2/runr-builds/faas-java/blobs/uploads/x": dial tcp 10.96.80.74:5000: connect: connection refused',
            'GET http://zot.runr-registry.svc:5000/v2/: unexpected status code 503 Service Unavailable',
            'Could not find artifact redis.clients:jedis:jar:99.0.0 in central (https://repo.maven.apache.org/maven2)',
            'Main.java:7: error: cannot find symbol',
            'ERROR: Could not find a version that satisfies the requirement nosuchpackage==9.9 (from versions: none)',
            'error building image: error building stage: failed to execute command: waiting for process to exit: exit status 1',
        ] as $line) {
            $this->assertNull(E2eTestCommand::upstreamRefusal($line), $line);
        }
    }
}
