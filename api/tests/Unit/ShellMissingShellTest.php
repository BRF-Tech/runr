<?php

namespace Tests\Unit;

use App\Services\Shell\ShellPtyProcess;
use PHPUnit\Framework\TestCase;

/**
 * The debug shell names an image without /bin/sh plainly: kubectl's output of the container
 * runtime's exec error ends the session with api.shell.no_shell (exec-dotnet's chiseled run image:
 * the e2e's exec-ws-shell on a dotnet function got an empty terminal).
 */
class ShellMissingShellTest extends TestCase
{
    public function test_the_runtimes_exec_error_of_a_missing_shell(): void
    {
        // runc through kubectl (containerd), as on a Kind node; docker exec prints the same runc text
        $this->assertTrue(ShellPtyProcess::isMissingShell(
            'error: Internal error occurred: error executing command in container: failed to exec in container: failed to start exec "4f2c": '
            .'OCI runtime exec failed: exec failed: unable to start container process: exec: "/bin/sh": stat /bin/sh: no such file or directory: unknown'
        ));
        $this->assertTrue(ShellPtyProcess::isMissingShell("OCI runtime exec failed: exec failed: unable to start container process: exec: \"/bin/sh\": stat /bin/sh: no such file or directory\r\n"));
        $this->assertTrue(ShellPtyProcess::isMissingShell('exec: "/bin/sh": executable file not found in $PATH'));
    }

    public function test_a_shells_own_output_is_none(): void
    {
        $this->assertFalse(ShellPtyProcess::isMissingShell('/app $ '));
        $this->assertFalse(ShellPtyProcess::isMissingShell("/bin/sh: ls-la: not found\r\n/app $ "));
        $this->assertFalse(ShellPtyProcess::isMissingShell("cat: /data/x: No such file or directory\r\n"));
        $this->assertFalse(ShellPtyProcess::isMissingShell(''));
    }
}
