<?php
namespace OcDeployer;

final class GitDiagnostics {
    private const REMOTE = 'https://github.com/ocmod-space/opencart.git';
    private $root;

    public function __construct(string $root) {
        $this->root = $root;
    }

    private function git(array $args, bool $network = false): array {
        $environment = [
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'LC_ALL' => 'C',
            'HOME' => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_CEILING_DIRECTORIES' => dirname($this->root),
            'GIT_OPTIONAL_LOCKS' => '0',
            'GIT_ALLOW_PROTOCOL' => $network ? 'https' : '',
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_NO_REPLACE_OBJECTS' => '1',
        ];
        $command = array_merge(['git', '--no-pager', '-c', 'core.fsmonitor=false', '-c', 'core.untrackedCache=false',
            '-c', 'core.hooksPath=/dev/null', '-c', 'http.followRedirects=false',
            '-c', 'http.lowSpeedLimit=1', '-c', 'http.lowSpeedTime=10'], $args);
        $streams = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']];
        $process = @proc_open($command, $streams, $pipes, $network ? '/' : $this->root, $environment);

        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot start Git. Check process permissions.');
        }

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }

    private function read(array $args): string {
        [$code, $output] = $this->git($args);

        if ($code !== 0 || $output === false) {
            throw new \RuntimeException('Git could not read repository data. Check repository integrity and access.');
        }

        return $output;
    }

    private static function display(string $value): string {
        return '"' . addcslashes($value, "\000..\037\177..\377\\\"") . '"';
    }

    public function report(bool $check, ?string $target): int {
        if (PHP_VERSION_ID < 70400 || !function_exists('proc_open')) {
            throw new \RuntimeException('PHP 7.4+ and proc_open are required. Check the CLI runtime.');
        }

        [$code, $version] = $this->git(['--version']);

        if ($code !== 0) {
            throw new \RuntimeException('Cannot run Git. Check the executable and process permissions.');
        }

        $version = trim($version);

        if ($check) {
            echo 'PASS PHP ', PHP_VERSION, ' CLI and ', self::display($version), " available.\n";
        }

        if (!file_exists($this->root . '/.git') && !is_link($this->root . '/.git')) {
            echo $check ? 'WARN ' : '', "No Git installation in the deployer directory. Verify the destination.\n";

            if ($target !== null) {
                return $this->remoteTarget($target, self::REMOTE);
            }

            return 0;
        }

        if (rtrim($this->read(['rev-parse', '--show-toplevel']), "\n") !== $this->root) {
            throw new \RuntimeException('Repository root mismatch. Check the installation directory.');
        }

        // External clean/process filters could execute programs during worktree inspection.
        [$filters] = $this->git(['config', '--get-regexp', '^filter\..*\.(clean|process)$']);

        if ($filters !== 1) {
            throw new \RuntimeException('Cannot inspect configured content filters safely. Review Git configuration.');
        }

        [$partial] = $this->git(['config', '--get-regexp', '^(extensions\.partialclone|remote\..*\.promisor)$']);

        if ($partial !== 1) {
            throw new \RuntimeException('Partial clone configuration detected. Inspect a complete local clone.');
        }

        $status = $this->read(['status', '--porcelain=v2', '--branch', '-z', '--untracked-files=all',
            '--ignore-submodules=dirty', '--ahead-behind', '--no-renames']);
        $headers = [];
        $dirty = false;

        foreach (explode("\0", $status) as $record) {
            if (strpos($record, '# branch.') === 0) {
                [$key, $value] = explode(' ', substr($record, 9), 2);
                $headers[$key] = $value;
            } elseif ($record !== '') {
                $dirty = $dirty || $record[0] !== '?';

                if ($record[0] === '?') {
                    echo 'Untracked ', self::display(substr($record, 2)), "\n";
                } else {
                    $fields = explode(' ', $record, $record[0] === 'u' ? 11 : 9);
                    echo 'Index/worktree ', $fields[1], ' ', self::display(end($fields)), "\n";
                }
            }
        }

        if (!isset($headers['head'], $headers['oid'])) {
            throw new \RuntimeException('Incomplete Git status. Check Git version and repository state.');
        }

        $branch = $headers['head'];
        echo 'Branch ', self::display($branch), '  Commit ', self::display($headers['oid']), "\n";
        echo 'Upstream ', self::display($headers['upstream'] ?? '(none)'), '  Ahead/behind ',
        self::display($headers['ab'] ?? '(unknown)'), "\n";
        $remote = null;
        $remotes = trim($this->read(['remote']));
        [$code, $configured] = $this->git(['config', '--get', 'branch.' . $branch . '.remote']);
        $selected = $code === 0 ? rtrim($configured, "\n") : 'origin';

        foreach ($remotes === '' ? [] : explode("\n", $remotes) as $name) {
            $url = rtrim($this->read(['remote', 'get-url', '--', $name]), "\n");
            echo 'Remote ', self::display($name), ' ', $url === self::REMOTE ? self::REMOTE : '(URL withheld)', "\n";

            if ($name === $selected) {
                $remote = $url;
            }
        }

        $busy = false;

        foreach (['MERGE_HEAD', 'CHERRY_PICK_HEAD', 'REVERT_HEAD', 'rebase-merge', 'rebase-apply',
            'sequencer', 'BISECT_START'] as $marker) {
            $path = rtrim($this->read(['rev-parse', '--git-path', $marker]), "\n");

            if (file_exists($path[0] === '/' ? $path : $this->root . '/' . $path)) {
                echo "In progress: ", $marker, "\n";
                $busy = true;
            }
        }

        if ($check) {
            echo $dirty
                ? "WARN Tracked changes present. Review before deployment.\n"
                : "PASS No tracked changes. Nested submodule contents excluded.\n";

            if (($headers['ab'] ?? '') !== '+0 -0' || $branch === '(detached)') {
                echo "WARN Review the reported upstream and commit before selecting a target.\n";
            }

            echo $busy ? "FAIL Finish or resolve the Git operation first.\n" : "PASS No pending Git operation.\n";
        }

        $result = 0;

        if ($target !== null) {
            $result = $this->target($target, $remote);
        }

        return ($check && $busy) ? 1 : $result;
    }

    private function target(string $target, ?string $remote): int {
        if (strpos($target, 'refs/') !== 0) {
            $matches = 0;

            foreach (['refs/heads/', 'refs/tags/', 'refs/remotes/'] as $prefix) {
                [$found] = $this->git(['show-ref', '--verify', '--quiet', $prefix . $target]);

                if ($found === 0) {
                    $matches++;
                }
            }

            if ($matches > 1) {
                throw new \RuntimeException('Ambiguous local target. Specify a full ref.');
            }
        }

        [$code, $oid] = $this->git(['rev-parse', '--verify', '--quiet', '--end-of-options', $target . '^{commit}']);

        if ($code !== 0) {
            return $this->remoteTarget($target, $remote);
        }

        $oid = trim($oid);
        echo 'PASS Local target commit ', $oid, "\n";

        return $this->collisions($oid);
    }

    private function collisions(string $oid): int {
        [$code, $paths] = $this->git(['ls-tree', '-rz', $oid]);

        if ($code !== 0) {
            echo "WARN Target tree unavailable. Collision check incomplete.\n";

            return 0;
        }

        $tracked = array_fill_keys(explode("\0", $this->read(['ls-files', '-z'])), true);
        $others = explode("\0", $this->read(['ls-files', '--others', '-z']));
        $tracked_directories = [];

        foreach (array_keys($tracked) as $tracked_path) {
            $parent = dirname((string)$tracked_path);

            while ($parent !== '.' && $parent !== '' && !isset($tracked_directories[$parent])) {
                $tracked_directories[$parent] = true;
                $parent = dirname($parent);
            }
        }

        $collision = false;
        $submodules = false;

        foreach (explode("\0", rtrim($paths, "\0")) as $entry) {
            if ($entry === '') {
                continue;
            }

            [$metadata, $path] = explode("\t", $entry, 2);

            if (strpos($metadata, '160000 ') === 0) {
                $submodules = true;
            }

            $part = '';

            foreach (explode('/', $path) as $segment) {
                $part = $part === '' ? $segment : $part . '/' . $segment;
                $local = $this->root . '/' . $part;

                if ($part !== $path && !is_link($local) && is_dir($local)) {
                    continue;
                }

                if ($part === $path && is_dir($local) && !is_link($local)) {
                    $contains_local_files = false;

                    foreach ($others as $other) {
                        if (strpos($other, $part . '/') === 0) {
                            $contains_local_files = true;
                            break;
                        }
                    }

                    if ($contains_local_files) {
                        echo 'FAIL Target path collision ', self::display($part), ". Preserve local contents first.\n";
                        $collision = true;
                        break;
                    }

                    if (isset($tracked_directories[$part])) {
                        break;
                    }
                }

                if (!isset($tracked[$part]) && (is_link($local) || file_exists($local))) {
                    echo 'FAIL Target path collision ', self::display($part), ". Preserve local contents first.\n";
                    $collision = true;
                }

                break;
            }
        }

        if ($submodules) {
            echo "WARN Target includes submodules. Nested collision check incomplete.\n";
        } elseif (!$collision) {
            echo "PASS No local untracked path collisions with the inspected tree.\n";
        }

        return $collision ? 1 : 0;
    }

    private function remoteTarget(string $target, ?string $remote): int {
        if ($remote !== self::REMOTE) {
            throw new \RuntimeException('Target unavailable locally. No approved remote selected. Check the ref.');
        }

        $refs = strpos($target, 'refs/') === 0 ? [$target] : ['refs/heads/' . $target, 'refs/tags/' . $target];
        $is_oid = preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/iD', $target) === 1;
        $patterns = $is_oid ? ['refs/heads/*', 'refs/tags/*'] : $refs;

        if (!$is_oid) {
            foreach ($refs as $ref) {
                $patterns[] = $ref . '^{}';
            }
        }

        [$code, $output] = $this->git(array_merge(['ls-remote', '--exit-code', '--', self::REMOTE], $patterns), true);

        if ($code !== 0) {
            throw new \RuntimeException('Cannot resolve advertised target. Check the ref and approved remote access.');
        }

        $matches = [];
        $peeled = [];

        foreach (explode("\n", trim($output)) as $line) {
            $fields = explode("\t", $line);

            if (
                count($fields) !== 2 ||
                !preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/D', $fields[0])
            ) {
                continue;
            }

            [$oid, $ref] = $fields;

            if ($is_oid && strtolower($target) === $oid) {
                $matches[$target] = $oid;
            } elseif (!$is_oid && in_array($ref, $refs, true)) {
                $matches[$ref] = $oid;
            } elseif (substr($ref, -3) === '^{}') {
                $peeled[substr($ref, 0, -3)] = $oid;
            }
        }

        if (count($matches) !== 1) {
            throw new \RuntimeException('Target missing from advertised refs or ambiguous. Verify the ref or commit.');
        }

        $ref = array_key_first($matches);
        $oid = $peeled[$ref] ?? $matches[$ref];
        echo 'PASS Advertised remote ref ', self::display((string)$ref), ' ', $oid, "\n";

        if (file_exists($this->root . '/.git')) {
            [$code, $commit] = $this->git(['rev-parse', '--verify', '--quiet', $oid . '^{commit}']);

            if ($code === 0) {
                return $this->collisions(trim($commit));
            }
        }

        echo "WARN Target tree unavailable locally. Collision check incomplete.\n";

        return 0;
    }
}
