<?php

namespace Tests\Unit;

use App\Console\Commands\E2eTestCommand;
use PHPUnit\Framework\TestCase;

/**
 * The shell tests (exec-ws-shell) run on a ready HTTP function: Python's, which has a shell, before
 * a runtime that sorts first and may have none (exec-dotnet's chiseled run image: runs
 * 46132781808 of BRF-Tech/runr-runtimes, "Shell: marker not found").
 */
class E2eShellCandidateTest extends TestCase
{
    private static function fn(string $runtime, string $trigger = 'http', ?bool $ready = true, ?string $project = 'p', bool $released = false): array
    {
        return ['name' => "xaas-{$runtime}-{$trigger}", 'config' => ['service_type' => 'xaas', 'runtime' => $runtime, 'trigger_type' => $trigger],
            'projectId' => $project, 'released' => $released, 'steps' => ['version' => true, 'deploy' => true, 'ready' => $ready, 'verify' => null]];
    }

    public function test_python_comes_before_a_runtime_that_sorts_first(): void
    {
        $tests = [self::fn('dotnet'), self::fn('dotnet', 'schedule'), self::fn('python'), self::fn('python', 'queue')];

        $this->assertSame(2, E2eTestCommand::shellCandidateKey($tests));
    }

    public function test_without_a_ready_python_function_the_first_ready_http_one(): void
    {
        $tests = ['a' => self::fn('ruby', 'schedule'), 'b' => self::fn('ruby'), 'c' => self::fn('python', ready: false), 'd' => self::fn('go')];

        $this->assertSame('b', E2eTestCommand::shellCandidateKey($tests));
    }

    public function test_none_without_a_ready_http_function_whose_project_is_there(): void
    {
        $tests = [self::fn('python', ready: false), self::fn('python', project: null), self::fn('python', released: true), self::fn('python', 'queue')];

        $this->assertNull(E2eTestCommand::shellCandidateKey($tests));
        $this->assertNull(E2eTestCommand::shellCandidateKey([]));
    }
}
