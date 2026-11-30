<?php

namespace Tests\Unit;

use App\Services\Manifests\BuildManifests;
use PHPUnit\Framework\TestCase;

/**
 * The build_error of a failed build: the lines of its log that say what went wrong. A Java build's
 * runr-deps (Maven 3.10.2) that Maven Central answered 429 ended in Maven's footer; matching
 * "error" in lower case only kept the footer's two lines and Kaniko's last one, so the version
 * said "To see the full stack trace of the errors, re-run Maven with the -e switch" and nothing
 * about the 429.
 */
class BuildFailureSummaryTest extends TestCase
{
    /** The end of the Kaniko log of that build, as Maven 3.10.2 writes it (runr-deps runs it with --quiet). */
    private const MAVEN_429 = "\e[36mINFO\e[0m[0021] Running: [/bin/sh -c mkdir -p /build/out && /opt/runr/bin/runr-deps /build/code/pom.xml /build/out && /opt/runr/bin/runr-build /build/code /build/out]\n"
        ."[ERROR] Failed to execute goal on project function: Could not collect dependencies for project sh.runr:function:jar:1.0.0\n"
        ."[ERROR] Failed to read artifact descriptor for redis.clients:jedis:jar:8.0.2\n"
        ."[ERROR] \tCaused by: The following artifacts could not be resolved: redis.clients:jedis:pom:8.0.2 (absent): Could not transfer artifact redis.clients:jedis:pom:8.0.2 from/to central (https://repo.maven.apache.org/maven2): HTTP Status: 429\n"
        ."[ERROR] -> [Help 1]\n"
        ."[ERROR] \n"
        ."[ERROR] To see the full stack trace of the errors, re-run Maven with the -e switch.\n"
        ."[ERROR] Re-run Maven using the -X switch to enable full debug logging.\n"
        ."[ERROR] \n"
        ."[ERROR] For more information about the errors and possible solutions, please read the following articles:\n"
        ."[ERROR] [Help 1] http://cwiki.apache.org/confluence/display/MAVEN/DependencyResolutionException\n"
        ."error building image: error building stage: failed to execute command: waiting for process to exit: exit status 1\n";

    public function test_a_failed_maven_step_keeps_its_cause_and_drops_the_footer(): void
    {
        $summary = BuildManifests::failureSummary(self::MAVEN_429);

        $this->assertSame(
            "[ERROR] Failed to read artifact descriptor for redis.clients:jedis:jar:8.0.2\n"
            ."[ERROR] \tCaused by: The following artifacts could not be resolved: redis.clients:jedis:pom:8.0.2 (absent): Could not transfer artifact redis.clients:jedis:pom:8.0.2 from/to central (https://repo.maven.apache.org/maven2): HTTP Status: 429\n"
            .'error building image: error building stage: failed to execute command: waiting for process to exit: exit status 1',
            $summary,
        );
        $this->assertStringNotContainsString('full stack trace', $summary);
    }

    public function test_an_upper_case_error_of_another_tool_counts(): void
    {
        $log = "\e[36mINFO\e[0m[0004] Running: [/bin/sh -c pip install -r requirements.txt]\n"
            ."Collecting nosuchpackage==9.9\n"
            ."ERROR: Could not find a version that satisfies the requirement nosuchpackage==9.9 (from versions: none)\n"
            ."ERROR: No matching distribution found for nosuchpackage==9.9\n"
            ."error building image: error building stage: failed to execute command: waiting for process to exit: exit status 1\n";

        $this->assertSame(
            "ERROR: Could not find a version that satisfies the requirement nosuchpackage==9.9 (from versions: none)\n"
            ."ERROR: No matching distribution found for nosuchpackage==9.9\n"
            .'error building image: error building stage: failed to execute command: waiting for process to exit: exit status 1',
            BuildManifests::failureSummary($log),
        );
    }

    public function test_kaniko_lines_keep_their_colours_off_and_warnings_count(): void
    {
        $log = "\e[36mINFO\e[0m[0000] Retrieving image manifest 10.43.0.5:5000/ghcr.io/brf-tech/runr/exec-python:3.14\n"
            ."\e[33mWARN\e[0m[0031] Retrying operation after 16s due to GET http://10.43.0.5:5000/v2/ghcr.io/brf-tech/runr/exec-python/manifests/3.14: unexpected status code 503 Service Unavailable\n"
            ."\e[31mFATA\e[0m[0047] unable to complete operation after 5 attempts, last error: GET http://10.43.0.5:5000/v2/: unexpected status code 503\n";

        $this->assertSame(
            "WARN[0031] Retrying operation after 16s due to GET http://10.43.0.5:5000/v2/ghcr.io/brf-tech/runr/exec-python/manifests/3.14: unexpected status code 503 Service Unavailable\n"
            .'FATA[0047] unable to complete operation after 5 attempts, last error: GET http://10.43.0.5:5000/v2/: unexpected status code 503',
            BuildManifests::failureSummary($log),
        );
    }

    public function test_a_log_without_an_error_gives_its_last_lines(): void
    {
        $log = "line one\nline two\n\nline three\nline four\n";

        $this->assertSame("line two\nline three\nline four", BuildManifests::failureSummary($log));
        $this->assertSame('', BuildManifests::failureSummary("\n\n"));
    }

    public function test_the_summary_is_at_most_1000_characters(): void
    {
        $this->assertSame(1000, mb_strlen(BuildManifests::failureSummary('error: '.str_repeat('ü', 2000))));
    }
}
