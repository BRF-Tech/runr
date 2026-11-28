<?php

namespace App\Services\Shell;

use App\Services\Kubeconfigs\KubeconfigFile;
use App\Services\Sandboxes\Exec\KubectlBinary;
use React\EventLoop\LoopInterface;

class ShellPtyProcess
{
    private $process;

    private array $pipes = [];

    private ?string $kubeconfigPath = null;

    private ?KubeconfigFile $kubeconfigFile = null;

    /** The kubeconfig as it came, for shell:keep-alive, when kubectl's goes through a pin proxy */
    private ?KubeconfigFile $clientKubeconfig = null;

    private bool $closed = false;

    public function __construct(
        private LoopInterface $loop,
    ) {}

    public function spawn(array $config): bool
    {
        // kubectl's file (KubeconfigFile: an organization's region through its pin proxy); the
        // keep-alive subprocess connects with RunR's own client, which reads the pin itself
        try {
            $this->kubeconfigFile = KubeconfigFile::write((string) $config['kubeconfig'], 'runr-shell-');
            $this->kubeconfigPath = $this->kubeconfigFile->path;
            if ($this->kubeconfigFile->pinned()) {
                $this->clientKubeconfig = KubeconfigFile::plain((string) $config['kubeconfig'], 'runr-shell-client-');
            }
        } catch (\Throwable $e) {
            logger()->warning('[shell] kubeconfig not written: '.$e->getMessage());
            $this->cleanup();

            return false;
        }

        $cmd = implode(' ', array_map('escapeshellarg', self::argv($config, $this->kubeconfigPath)));

        $env = ['TERM' => 'xterm-256color', 'PATH' => getenv('PATH')];

        $this->process = proc_open($cmd, [['pty'], ['pty'], ['pty']], $this->pipes, '/tmp', $env);

        if (! is_resource($this->process)) {
            $this->cleanup();

            return false;
        }

        stream_set_blocking($this->pipes[1], false);
        stream_set_blocking($this->pipes[2], false);

        return true;
    }

    /**
     * `kubectl exec -it … -- /bin/sh` with the kubectl of the region's Kubernetes minor
     * ($config['kubernetes_version'], the version the region recorded: KubectlBinary).
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function argv(array $config, string $kubeconfigPath): array
    {
        $args = [KubectlBinary::for($config['kubernetes_version'] ?? null), 'exec', '-it', $config['pod'], '-n', $config['namespace']];
        if (! empty($config['container'])) {
            $args[] = '-c';
            $args[] = $config['container'];
        }
        $args[] = "--kubeconfig={$kubeconfigPath}";
        $args[] = '--';
        $args[] = '/bin/sh';

        return $args;
    }

    /**
     * Whether kubectl's output says the container has no /bin/sh to run: the container runtime's
     * exec error (runc: `exec: "/bin/sh": stat /bin/sh: no such file or directory`; an image
     * without it: `executable file not found`), as exec-dotnet's chiseled run image gives it.
     */
    public static function isMissingShell(string $output): bool
    {
        return preg_match('~exec(?:ute)?[^\n]*/bin/sh[^\n]*(?:no such file or directory|not found)|executable file not found[^\n]*/bin/sh|/bin/sh[^\n]*executable file not found~i', $output) === 1;
    }

    public function onOutput(callable $callback): void
    {
        $this->loop->addReadStream($this->pipes[1], function ($stream) use ($callback) {
            $data = @fread($stream, 65536);
            if ($data === false || $data === '') {
                $this->close();

                return;
            }
            $callback($data);
        });
    }

    public function write(string $data): void
    {
        if (! $this->closed && isset($this->pipes[0]) && is_resource($this->pipes[0])) {
            @fwrite($this->pipes[0], $data);
        }
    }

    public function resize(int $cols, int $rows): void
    {
        if ($this->closed || ! isset($this->pipes[0])) {
            return;
        }

        // TIOCSWINSZ via stty on the PTY master
        $fd = $this->pipes[0];
        if (is_resource($fd) && function_exists('proc_get_status')) {
            $pid = proc_get_status($this->process)['pid'] ?? null;
            if ($pid) {
                @exec("stty -F /proc/{$pid}/fd/0 rows {$rows} cols {$cols} 2>/dev/null");
            }
        }
    }

    /** The kubeconfig for RunR's own client (shell:keep-alive) */
    public function getKubeconfigPath(): ?string
    {
        return $this->clientKubeconfig->path ?? $this->kubeconfigPath;
    }

    public function isRunning(): bool
    {
        if ($this->closed || ! is_resource($this->process)) {
            return false;
        }
        $status = proc_get_status($this->process);

        return $status['running'] ?? false;
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;

        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                $this->loop->removeReadStream($pipe);
                @fclose($pipe);
            }
        }

        if (is_resource($this->process)) {
            @proc_terminate($this->process, 9);
            @proc_close($this->process);
        }

        $this->cleanup();
    }

    private function cleanup(): void
    {
        $this->kubeconfigFile?->close();
        $this->clientKubeconfig?->close();
        $this->kubeconfigFile = $this->clientKubeconfig = null;
        if ($this->kubeconfigPath && file_exists($this->kubeconfigPath)) {
            @unlink($this->kubeconfigPath);
        }
    }
}
