<?php
namespace OcDeployer;

final class GitDiagnostics {
    private $root;
    private $deployer_name;

    public function __construct(string $root, string $deployer_name = 'oc.deployer.php') {
        $this->root = $root;
        $this->deployer_name = basename($deployer_name);
    }

    private function git(array $arguments): array {
        $environment = [
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'LC_ALL' => 'C',
            'HOME' => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_OPTIONAL_LOCKS' => '0',
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_NO_REPLACE_OBJECTS' => '1',
        ];
        $command = array_merge([
            'git', '--no-pager', '-c', 'core.fsmonitor=false', '-c', 'core.untrackedCache=false',
            '-c', 'core.hooksPath=/dev/null',
        ], $arguments);
        $streams = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']];
        $process = @proc_open($command, $streams, $pipes, $this->root, $environment);

        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot start Git. Check the executable and process permissions.');
        }

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }

    private function read(array $arguments, string $message): string {
        [$code, $output] = $this->git($arguments);

        if ($code !== 0 || $output === false) {
            throw new \RuntimeException($message);
        }

        return $output;
    }

    private static function display(string $value): string {
        return '"' . addcslashes($value, "\000..\037\177..\377\\\"") . '"';
    }

    public function report(?array &$changes = null): int {
        if (PHP_VERSION_ID < 70400 || !function_exists('proc_open')) {
            throw new \RuntimeException('PHP 7.4+ and proc_open are required.');
        }

        $root = realpath($this->root);

        if ($root === false || $root !== $this->root || !is_dir($root)) {
            throw new \RuntimeException('Run oc.deployer from the real OpenCart document root.');
        }

        [$git_code, $version] = $this->git(['--version']);

        if ($git_code !== 0) {
            throw new \RuntimeException('Cannot run Git. Check the executable and process permissions.');
        }

        echo 'PASS PHP ', PHP_VERSION, ' CLI and ', self::display(trim($version)), " available.\n";

        if (!file_exists($root . '/.git') && !is_link($root . '/.git')) {
            echo "WARN No local shop snapshot exists.\n";

            return 0;
        }

        $worktree = rtrim($this->read(['rev-parse', '--show-toplevel'], 'Cannot identify the local Git repository.'), "\r\n");

        if ($worktree !== $root) {
            throw new \RuntimeException('Local Git worktree root does not match the deployer directory.');
        }

        $branch = trim($this->read(['symbolic-ref', '--quiet', '--short', 'HEAD'], 'Local Git HEAD is detached.'));
        $commit = trim($this->read(['rev-parse', '--verify', 'HEAD^{commit}'], 'Local Git history has no snapshot yet.'));
        $status = $this->read(
            ['status', '--porcelain=v1', '-z', '--untracked-files=all', '--ignored=traditional'],
            'Cannot inspect local shop files.'
        );
        $records = explode("\0", $status);
        $changes = [];

        for ($index = 0, $record_count = count($records); $index < $record_count; $index++) {
            $record = $records[$index];

            if ($record === '') {
                continue;
            }

            $entry = ['status' => substr($record, 0, 2), 'path' => substr($record, 3)];

            if (strpos($entry['status'], 'R') !== false || strpos($entry['status'], 'C') !== false) {
                $index++;
                $entry['original_path'] = $records[$index] ?? '';
            }

            if ($entry['path'] === 'version.json' || $entry['path'] === $this->deployer_name ||
                ($entry['original_path'] ?? null) === $this->deployer_name) {
                continue;
            }

            $changes[] = $entry;
        }

        echo 'Local branch ', self::display($branch), '  Commit ', $commit, "\n";
        echo $changes === []
            ? "PASS Local shop snapshot is current.\n"
            : 'WARN ' . count($changes) . ' local file change' . (count($changes) === 1 ? '' : 's') .
                (count($changes) === 1 ? " is" : " are") .
                " not in the latest snapshot. Use Backup to save them.\n";
        echo "GitHub is used only as the OpenCart source. No remote writes are performed.\n";

        return 0;
    }
}
