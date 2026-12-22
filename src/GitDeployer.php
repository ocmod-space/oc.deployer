<?php
namespace OcDeployer;

final class GitDeployer {
    private const REPOSITORY = 'https://github.com/ocmod-space/opencart.git';
    private const INSTALL_BRANCH = '3.x';
    private $root;
    private $state_dir;
    private $allow_file_remote;
    private $install_repository;
    private $deployer_name;

    public function __construct(
        string $root,
        string $state_dir,
        bool $allow_file_remote = false,
        ?string $install_repository = null,
        string $deployer_name = 'oc.deployer.php'
    ) {
        $this->root = $root;
        $this->state_dir = $state_dir;
        $this->allow_file_remote = $allow_file_remote;
        $this->install_repository = $install_repository ?? self::REPOSITORY;
        $this->deployer_name = basename($deployer_name);
    }

    private function git(array $arguments, ?string $directory = null, bool $allow_local_file = false): array {
        $environment = [
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'LC_ALL' => 'C',
            'HOME' => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_OPTIONAL_LOCKS' => '0',
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_NO_REPLACE_OBJECTS' => '1',
            'GIT_ALLOW_PROTOCOL' => $this->allow_file_remote || $allow_local_file ? 'https:file' : 'https',
        ];
        $command = array_merge([
            'git', '--no-pager', '-c', 'core.fsmonitor=false', '-c', 'core.untrackedCache=false',
            '-c', 'core.hooksPath=/dev/null', '-c', 'credential.helper=', '-c', 'http.followRedirects=false',
            '-c', 'http.lowSpeedLimit=1', '-c', 'http.lowSpeedTime=10',
        ], $arguments);
        $streams = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']];
        $process = @proc_open($command, $streams, $pipes, $directory ?? $this->root, $environment);

        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot start Git. Check process permissions.');
        }

        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return [proc_close($process), $output];
    }

    private function readGit(array $arguments, string $message, ?string $directory = null): string {
        [$code, $output] = $this->git($arguments, $directory);

        if ($code !== 0 || $output === false) {
            throw new \RuntimeException($message);
        }

        return $output;
    }

    private function ensureRepository(): void {
        $root = realpath($this->root);

        if ($root === false || $root !== $this->root || !is_dir($root . '/.git')) {
            throw new \RuntimeException('Run update from the root of a full Git checkout.');
        }

        $worktree = rtrim($this->readGit(['rev-parse', '--show-toplevel'], 'Cannot identify the Git worktree root.'), "\r\n");

        if ($worktree !== $root) {
            throw new \RuntimeException('Git worktree root does not match the deployer directory.');
        }

        $this->ensureStateDirectory();

        if (PHP_VERSION_ID < 70400 || !function_exists('proc_open') || !function_exists('json_encode') || !function_exists('json_decode')) {
            throw new \RuntimeException('PHP 7.4+, proc_open and JSON are required.');
        }

        $filters = $this->git(['config', '--get-regexp', '^filter\.']);

        if ($filters[0] !== 1) {
            throw new \RuntimeException('Configured Git content filters are unsupported for safe updates.');
        }

        $rewrites = $this->git(['config', '--get-regexp', '^url\..*\.insteadof$']);

        if ($rewrites[0] !== 1) {
            throw new \RuntimeException('Git URL rewrite rules are unsupported for safe updates.');
        }

        foreach (['MERGE_HEAD', 'CHERRY_PICK_HEAD', 'REVERT_HEAD', 'rebase-merge', 'rebase-apply', 'sequencer', 'BISECT_START'] as $marker) {
            $path = rtrim($this->readGit(['rev-parse', '--git-path', $marker], 'Cannot inspect Git operation state.'), "\n");

            if (file_exists($path[0] === '/' ? $path : $this->root . '/' . $path)) {
                throw new \RuntimeException('An unfinished Git operation is present: ' . $marker);
            }
        }
    }

    private function ensureStateDirectory(): void {
        $permissions = is_dir($this->state_dir) ? fileperms($this->state_dir) : false;

        if (
            !is_dir($this->state_dir) || realpath($this->state_dir) !== $this->state_dir || is_link($this->state_dir) ||
            $permissions === false || ($permissions & 0077) !== 0 || ($permissions & 0700) !== 0700
        ) {
            throw new \RuntimeException('Deployer state directory must be a private directory with no group or other permissions.');
        }
    }

    private function operationFile(): string {
        return $this->state_dir . '/operation.json';
    }

    private function lock() {
        if (!is_dir($this->state_dir) || realpath($this->state_dir) !== $this->state_dir || is_link($this->state_dir)) {
            throw new \RuntimeException('Deployer state directory is unavailable or unsafe.');
        }

        $path = $this->state_dir . '/operation.lock';

        if (is_link($path)) {
            throw new \RuntimeException('Deployer lock path must not be a symbolic link.');
        }

        if (file_exists($path)) {
            $stat = lstat($path);

            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
                throw new \RuntimeException('Deployer lock path is unsafe.');
            }
        }

        $handle = @fopen($path, 'c');

        if (!is_resource($handle) || !@chmod($path, 0600) || !flock($handle, LOCK_EX | LOCK_NB)) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            throw new \RuntimeException('Another deployer operation is running.');
        }

        return $handle;
    }

    private function readOperation(): ?array {
        $path = $this->operationFile();

        if (!file_exists($path) && !is_link($path)) {
            return null;
        }

        $stat = lstat($path);

        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || ($stat['mode'] & 0077) !== 0) {
            throw new \RuntimeException('Deployer operation record is unsafe. Review it before continuing.');
        }

        $record = json_decode((string)file_get_contents($path), true);

        if (
            !is_array($record) ||
            array_keys($record) !== ['version', 'status', 'branch', 'remote', 'from', 'target', 'backup', 'started_at', 'completed_at'] ||
            $record['version'] !== 1 || !in_array($record['status'], ['started', 'completed'], true) ||
            !is_string($record['backup']) || $record['backup'] === '' ||
            !is_string($record['from']) || !preg_match('/^[0-9a-f]{40,64}$/D', $record['from']) ||
            !is_string($record['target']) || !preg_match('/^[0-9a-f]{40,64}$/D', $record['target'])
        ) {
            throw new \RuntimeException('Deployer operation record is invalid. Review it before continuing.');
        }

        return $record;
    }

    private function writeOperation(array $record): void {
        $temporary = tempnam($this->state_dir, '.operation-');

        if ($temporary === false || realpath(dirname($temporary)) !== $this->state_dir) {
            throw new \RuntimeException('Cannot prepare the private operation record.');
        }

        try {
            $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

            if ($json === false || file_put_contents($temporary, $json . "\n") !== strlen($json) + 1 || !chmod($temporary, 0600)) {
                throw new \RuntimeException('Cannot write the private operation record.');
            }

            $handle = fopen($temporary, 'rb');

            if ($handle === false) {
                throw new \RuntimeException('Cannot verify the operation record.');
            }

            fclose($handle);

            if (!rename($temporary, $this->operationFile())) {
                throw new \RuntimeException('Cannot publish the operation record.');
            }
        } finally {
            if (file_exists($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function branchConfiguration(): array {
        $branch = trim($this->readGit(['symbolic-ref', '--quiet', '--short', 'HEAD'], 'Detached HEAD is pinned. Select a branch before updating.'));
        $remote = trim($this->readGit(['config', '--get', 'branch.' . $branch . '.remote'], 'Current branch has no configured upstream remote.'));
        $merge = trim($this->readGit(['config', '--get', 'branch.' . $branch . '.merge'], 'Current branch has no configured upstream branch.'));

        if ($remote === '' || $remote === '.' || !preg_match('/^[A-Za-z0-9._-]+$/D', $remote) || strpos($merge, 'refs/heads/') !== 0) {
            throw new \RuntimeException('Current branch upstream configuration is not supported.');
        }

        $branch_name = substr($merge, strlen('refs/heads/'));
        [$valid] = $this->git(['check-ref-format', '--branch', $branch_name]);

        if ($valid !== 0) {
            throw new \RuntimeException('Configured upstream branch name is invalid.');
        }

        $url = trim($this->readGit(['remote', 'get-url', '--', $remote], 'Configured upstream remote is unavailable.'));

        if (!$this->approvedRemote($url)) {
            throw new \RuntimeException('Updates are limited to the approved ocmod-space/opencart HTTPS repository.');
        }

        return [$branch, $remote, $branch_name];
    }

    private function approvedRemote(string $url): bool {
        if ($this->allow_file_remote && strpos($url, 'file://') === 0) {
            return true;
        }

        $parts = parse_url($url);

        return is_array($parts) && ($parts['scheme'] ?? '') === 'https' &&
            strtolower($parts['host'] ?? '') === 'github.com' &&
            !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['query']) && !isset($parts['fragment']) &&
            rtrim($parts['path'] ?? '', '/') === '/ocmod-space/opencart.git';
    }

    private function trackedChanges(): void {
        $status = $this->readGit([
            'status', '--porcelain=v1', '-z', '--untracked-files=all', '--ignored=traditional', '--ignore-submodules=none',
        ], 'Cannot inspect the current Git status.');
        $untracked = [];

        foreach (explode("\0", $status) as $record) {
            if ($record === '') {
                continue;
            }

            $code = substr($record, 0, 2);
            $path = substr($record, 3);

            if ($code === '??' || $code === '!!') {
                $untracked[] = rtrim($path, '/');
            } else {
                throw new \RuntimeException('Tracked changes or an unfinished Git operation are present. Commit or resolve them before updating.');
            }
        }

        $this->pending_untracked = $untracked;
    }

    private $pending_untracked = [];

    private function targetPaths(string $from, string $target): array {
        $changed = $this->readGit(['diff', '--name-only', '-z', '--no-renames', $from, $target, '--'], 'Cannot inspect target changes.');
        $paths = array_values(array_filter(explode("\0", $changed), static function (string $path): bool {
            return $path !== '';
        }));

        foreach (array_unique([$this->deployer_name, 'update.php', 'update.config.php', 'config.php', 'admin/config.php']) as $protected) {
            foreach ($paths as $path) {
                if ($this->overlaps($protected, $path)) {
                    throw new \RuntimeException('Target changes a protected deployer or configuration path: ' . $protected);
                }
            }
        }

        foreach ($this->pending_untracked as $user_path) {
            foreach ($paths as $path) {
                if ($this->overlaps($user_path, $path)) {
                    throw new \RuntimeException('Target conflicts with an untracked or ignored user path: ' . $user_path);
                }
            }
        }

        $tree = $this->readGit(['ls-tree', '-rz', $target], 'Cannot inspect target tree.');

        foreach (explode("\0", rtrim($tree, "\0")) as $entry) {
            if ($entry !== '' && strpos($entry, "160000 ") === 0) {
                throw new \RuntimeException('Targets containing Git submodules are not supported by this deployer.');
            }
        }

        return $paths;
    }

    private function overlaps(string $left, string $right): bool {
        return $left === $right || strpos($left, $right . '/') === 0 || strpos($right, $left . '/') === 0;
    }

    private function installTreePaths(string $stage): array {
        $tree = $this->readGit(['ls-tree', '-r', '-z', '--full-tree', 'HEAD'], 'Cannot inspect cloned OpenCart tree.', $stage);
        $paths = [];

        foreach (explode("\0", rtrim($tree, "\0")) as $entry) {
            if ($entry === '') {
                continue;
            }

            $separator = strpos($entry, "\t");

            if ($separator === false) {
                throw new \RuntimeException('Cloned OpenCart tree contains an invalid entry.');
            }

            $metadata = substr($entry, 0, $separator);
            $path = substr($entry, $separator + 1);

            if (strpos($metadata, '160000 ') === 0) {
                throw new \RuntimeException('OpenCart install branch contains an unsupported Git submodule.');
            }

            if (strpos($metadata, '120000 ') === 0) {
                throw new \RuntimeException('OpenCart install branch contains an unsupported symbolic link: ' . $path);
            }

            if (strpos($metadata, '100') !== 0 || $path === '' || $path[0] === '/' || strpos($path, "\0") !== false) {
                throw new \RuntimeException('Cloned OpenCart tree contains an unsupported path.');
            }

            $paths[] = $path;
        }

        return $paths;
    }

    private function checkInstallConflicts(string $root, string $stage, array $paths): void {
        foreach ($paths as $path) {
            $parts = explode('/', $path);
            $current = $root;

            foreach ($parts as $index => $part) {
                $current .= '/' . $part;
                $last = $index === count($parts) - 1;

                if (!file_exists($current) && !is_link($current)) {
                    continue;
                }

                $stat = lstat($current);

                if ($stat === false) {
                    throw new \RuntimeException('Cannot inspect install path: ' . $path);
                }

                $is_directory = ($stat['mode'] & 0170000) === 0040000;

                if ($last || !$is_directory || is_link($current)) {
                    throw new \RuntimeException('Install path conflicts with an existing file or directory: ' . $path);
                }
            }

            $candidate = $stage . '/' . $path;

            if (!is_file($candidate) || is_link($candidate)) {
                throw new \RuntimeException('Staged OpenCart file is missing or unsafe: ' . $path);
            }
        }
    }

    private function ensureInstallParents(string $root, string $stage, string $path): void {
        $parts = explode('/', dirname($path));

        if ($parts === ['.']) {
            return;
        }

        $current = $root;
        $candidate = $stage;

        foreach ($parts as $part) {
            $current .= '/' . $part;
            $candidate .= '/' . $part;

            if (file_exists($current) || is_link($current)) {
                $stat = lstat($current);

                if ($stat === false || ($stat['mode'] & 0170000) !== 0040000 || is_link($current)) {
                    throw new \RuntimeException('Install path conflicts with an existing file or directory: ' . $path);
                }

                continue;
            }

            $mode = fileperms($candidate);

            if ($mode === false || !mkdir($current, $mode & 0777) || !chmod($current, $mode & 0777)) {
                throw new \RuntimeException('Cannot create OpenCart directory for path: ' . $path);
            }
        }
    }

    private function removeEmptyDirectories(string $directory): void {
        $entries = @scandir($directory);

        if ($entries === false) {
            return;
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . '/' . $entry;

            if (is_dir($path) && !is_link($path)) {
                $this->removeEmptyDirectories($path);
            }
        }

        @rmdir($directory);
    }

    private function existingOpenCartRepository(string $root): bool {
        if (!is_dir($root . '/.git') && !is_file($root . '/.git')) {
            return false;
        }

        [$code, $output] = $this->git(['rev-parse', '--show-toplevel'], $root);

        return $code === 0 && rtrim((string)$output, "\r\n") === $root &&
            is_file($root . '/index.php') && is_file($root . '/admin/index.php') &&
            is_file($root . '/system/startup.php');
    }

    private function makeBackup(string $from): string {
        $directory = $this->backupDirectory(true);

        if ($directory === null) {
            throw new \RuntimeException('Cannot create private backup directory.');
        }

        $path = $directory . '/code-' . gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(6)) . '.bundle';
        [$code] = $this->git(['bundle', 'create', $path, '--all']);

        if ($code !== 0 || !is_file($path) || !chmod($path, 0600)) {
            if (file_exists($path)) {
                unlink($path);
            }

            throw new \RuntimeException('Could not create a private Git bundle backup.');
        }

        $backup_id = basename($path, '.bundle');
        $backup = $this->backupInfo($backup_id);
        $branch = trim($this->readGit(['symbolic-ref', '--quiet', '--short', 'HEAD'], 'Current branch is detached.'));

        if ($backup === null || ($backup['heads']['refs/heads/' . $branch] ?? null) !== $from) {
            unlink($path);

            throw new \RuntimeException('Git bundle could not be fully verified as a standalone recovery copy.');
        }

        return $path;
    }

    private function backupDirectory(bool $create = false): ?string {
        $directory = $this->state_dir . '/backups';

        if (!file_exists($directory) && !is_link($directory)) {
            if (!$create) {
                return null;
            }

            if (!@mkdir($directory, 0700)) {
                throw new \RuntimeException('Cannot create private backup directory.');
            }
        }

        if (
            is_link($directory) || !is_dir($directory) || realpath($directory) !== $directory ||
            (fileperms($directory) & 0077) !== 0
        ) {
            throw new \RuntimeException('Backup directory must be a private directory with mode 0700 or stricter.');
        }

        return $directory;
    }

    private function verifyBundleContents(string $path, array $heads): bool {
        $verification = $this->state_dir . '/.bundle-verify-' . bin2hex(random_bytes(10));

        if (!@mkdir($verification, 0700)) {
            return false;
        }

        try {
            [$clone_code] = $this->git(
                ['clone', '--mirror', '--no-local', '--', $path, $verification],
                null,
                true
            );

            if ($clone_code !== 0 || realpath($verification) !== $verification || is_link($verification)) {
                return false;
            }

            if (!@chmod($verification, 0700)) {
                return false;
            }

            [$fsck_code] = $this->git(['fsck', '--full', '--no-reflogs'], $verification);

            if ($fsck_code !== 0) {
                return false;
            }

            $branch_found = false;

            foreach ($heads as $ref => $commit) {
                if (strpos($ref, 'refs/heads/') !== 0) {
                    continue;
                }

                $branch_found = true;
                [$commit_code, $resolved] = $this->git(
                    ['rev-parse', '--verify', $ref . '^{commit}'],
                    $verification
                );

                if ($commit_code !== 0 || trim($resolved) !== $commit) {
                    return false;
                }
            }

            return $branch_found;
        } finally {
            if (is_dir($verification) && !is_link($verification)) {
                $iterator = new \RecursiveIteratorIterator(
                    new \RecursiveDirectoryIterator($verification, \FilesystemIterator::SKIP_DOTS),
                    \RecursiveIteratorIterator::CHILD_FIRST
                );

                foreach ($iterator as $entry) {
                    if ($entry->isDir() && !$entry->isLink()) {
                        @rmdir($entry->getPathname());
                    } else {
                        @unlink($entry->getPathname());
                    }
                }

                @rmdir($verification);
            }
        }
    }

    private function backupInfo(string $id): ?array {
        if (!preg_match('/^code-[0-9]{8}T[0-9]{6}Z-[a-f0-9]{12}$/D', $id)) {
            return null;
        }

        $directory = $this->backupDirectory();

        if ($directory === null) {
            return null;
        }

        $path = $directory . '/' . $id . '.bundle';
        $stat = lstat($path);

        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000 || ($stat['mode'] & 0077) !== 0) {
            return null;
        }

        [$verify_code] = $this->git(['bundle', 'verify', $path]);

        if ($verify_code !== 0) {
            return null;
        }

        [$heads_code, $heads_output] = $this->git(['bundle', 'list-heads', $path]);

        if ($heads_code !== 0) {
            return null;
        }

        $heads = [];

        foreach (explode("\n", trim($heads_output)) as $line) {
            if ($line === '') {
                continue;
            }

            if (!preg_match('/^([0-9a-f]{40,64}) (HEAD|refs\\/[A-Za-z0-9._\\/-]+)$/D', $line, $match)) {
                return null;
            }

            $heads[$match[2]] = $match[1];
        }

        if ($heads === []) {
            return null;
        }

        if (!$this->verifyBundleContents($path, $heads)) {
            return null;
        }

        return [
            'id' => $id,
            'created_at' => substr($id, 5, 16),
            'heads' => $heads,
            'path' => $path,
            'sha256' => hash_file('sha256', $path),
        ];
    }

    public function backups(): array {
        $lock = $this->lock();

        try {
            $this->ensureStateDirectory();
            $directory = $this->backupDirectory();

            if ($directory === null) {
                return [];
            }

            $paths = glob($directory . '/code-*.bundle');
            $backups = [];

            foreach ($paths === false ? [] : $paths as $path) {
                $id = basename($path, '.bundle');
                $backup = $this->backupInfo($id);

                if ($backup !== null) {
                    unset($backup['path'], $backup['sha256']);
                    $backups[] = $backup;
                }
            }

            usort($backups, static function (array $left, array $right): int {
                return strcmp($right['id'], $left['id']);
            });

            return $backups;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function rollback(string $backup_id): array {
        $lock = $this->lock();
        $started = false;
        $safety_backup = null;

        try {
            $record = $this->readOperation();

            if ($record !== null && $record['status'] === 'started') {
                throw new \RuntimeException('An earlier operation is unfinished. Inspect its record and recover it manually before rollback.');
            }

            $this->ensureRepository();
            [$branch, $remote, $upstream_branch] = $this->branchConfiguration();
            $this->trackedChanges();
            $from = trim($this->readGit(['rev-parse', '--verify', 'HEAD^{commit}'], 'Cannot read current commit.'));
            $backup = $this->backupInfo($backup_id);

            if ($backup === null) {
                throw new \RuntimeException('Selected backup is missing, unsafe or failed Git bundle verification.');
            }

            $branch_ref = 'refs/heads/' . $branch;
            $target = $backup['heads'][$branch_ref] ?? null;

            if ($target === null) {
                throw new \RuntimeException('Selected backup does not contain the current branch.');
            }

            if ($target === $from) {
                return ['message' => 'PASS Current branch already matches backup ' . $backup_id . '.', 'backup' => null];
            }

            $bundle_hash = $backup['sha256'];

            if ($bundle_hash === false || hash_file('sha256', $backup['path']) !== $bundle_hash) {
                throw new \RuntimeException('Selected backup changed during validation. No rollback was applied.');
            }

            [$fetch_code] = $this->git(
                ['fetch', '--no-tags', '--no-recurse-submodules', $backup['path'], $branch_ref],
                null,
                true
            );

            if ($fetch_code !== 0) {
                throw new \RuntimeException('Could not load the selected verified backup commit.');
            }

            if (trim($this->readGit(['rev-parse', '--verify', 'FETCH_HEAD^{commit}'], 'Cannot read selected backup commit.')) !== $target) {
                throw new \RuntimeException('Could not load the selected verified backup commit.');
            }

            $this->targetPaths($from, $target);
            $safety_backup = $this->makeBackup($from);
            $this->ensureRepository();
            [$current_branch, $current_remote, $current_upstream] = $this->branchConfiguration();
            $this->trackedChanges();

            if (
                $current_branch !== $branch || $current_remote !== $remote || $current_upstream !== $upstream_branch ||
                trim($this->readGit(['rev-parse', '--verify', 'HEAD^{commit}'], 'Cannot recheck current commit.')) !== $from
            ) {
                throw new \RuntimeException('Branch or repository state changed while preparing rollback. No rollback was applied.');
            }

            $this->targetPaths($from, $target);
            $operation = [
                'version' => 1, 'status' => 'started', 'branch' => $branch, 'remote' => $remote,
                'from' => $from, 'target' => $target, 'backup' => $safety_backup,
                'started_at' => gmdate('c'), 'completed_at' => null,
            ];
            $this->writeOperation($operation);
            $started = true;
            $this->ensureRepository();
            $this->trackedChanges();
            [$publish_branch, $publish_remote, $publish_upstream] = $this->branchConfiguration();

            if (
                $publish_branch !== $branch || $publish_remote !== $remote || $publish_upstream !== $upstream_branch ||
                trim($this->readGit(['rev-parse', '--verify', 'HEAD^{commit}'], 'Cannot recheck current commit.')) !== $from
            ) {
                throw new \RuntimeException('Branch or repository state changed before rollback publication.');
            }

            $this->targetPaths($from, $target);
            [$checkout_code] = $this->git([
                'checkout', '--no-overwrite-ignore', '-B', $branch, $target,
            ]);

            if (
                $checkout_code !== 0 ||
                trim($this->readGit(['rev-parse', '--verify', 'HEAD^{commit}'], 'Cannot verify rollback result.')) !== $target
            ) {
                throw new \RuntimeException('Git could not safely restore the selected backup commit.');
            }

            [$final_branch, $final_remote, $final_upstream] = $this->branchConfiguration();
            $this->trackedChanges();

            if ($final_branch !== $branch || $final_remote !== $remote || $final_upstream !== $upstream_branch) {
                throw new \RuntimeException('Rollback changed branch or upstream configuration.');
            }

            $operation['status'] = 'completed';
            $operation['completed_at'] = gmdate('c');
            $this->writeOperation($operation);

            return [
                'message' => 'PASS Rolled back ' . $branch . ' from ' . $from . ' to ' . $target . '.',
                'backup' => $safety_backup,
            ];
        } catch (\RuntimeException $error) {
            if ($started && $safety_backup !== null) {
                throw new \RuntimeException($error->getMessage() . ' The operation remains blocked; verified safety bundle: ' . $safety_backup);
            }

            throw $error;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function install(string $destination, string $deployer_file, bool $in_place = false): array {
        $lock = $this->lock();
        $stage = null;

        try {
            $record = $this->readOperation();

            if ($record !== null && $record['status'] === 'started') {
                throw new \RuntimeException('An earlier operation is unfinished. Inspect the operation record before installing: ' . $record['backup']);
            }

            $this->ensureStateDirectory();

            if (PHP_VERSION_ID < 70400 || !function_exists('proc_open')) {
                throw new \RuntimeException('PHP 7.4+ and proc_open are required.');
            }

            if (!$this->approvedRemote($this->install_repository)) {
                throw new \RuntimeException('Installation source must be the approved ocmod-space/opencart repository.');
            }

            if ($destination === '' || strpos($destination, "\0") !== false) {
                throw new \RuntimeException('Supply a valid installation destination.');
            }

            if ($destination[0] !== '/') {
                $destination = getcwd() . '/' . $destination;
            }

            $destination = rtrim($destination, '/');
            $name = basename($destination);
            $parent = realpath(dirname($destination));

            if ($name === '' || $name === '.' || $name === '..' || $parent === false || !is_dir($parent)) {
                throw new \RuntimeException('Installation parent must be an existing directory.');
            }

            $destination = $parent . '/' . $name;

            if (!$in_place && (file_exists($destination) || is_link($destination))) {
                throw new \RuntimeException('Installation destination already exists. It was not changed.');
            }

            $state = realpath($this->state_dir);

            if (
                $state === false || $destination === $state || strpos($destination, $state . '/') === 0 ||
                strpos($state, $destination . '/') === 0
            ) {
                throw new \RuntimeException('Installation state directory must be separate from the destination.');
            }

            $root = realpath($this->root);

            if ($in_place && ($root === false || $destination !== $root)) {
                throw new \RuntimeException('Install here must use the existing deployer directory.');
            }

            if ($in_place && $this->existingOpenCartRepository($root)) {
                return [
                    'message' => 'PASS An OpenCart Git repository already exists here. Use Update to update it.',
                    'backup' => null,
                ];
            }

            if (!$in_place && (
                $root !== false &&
                ($destination === $root || strpos($destination, $root . '/') === 0 || strpos($root, $destination . '/') === 0)
            )) {
                throw new \RuntimeException('Installation destination must be separate from the deployer directory.');
            }

            if ($in_place) {
                if (realpath($deployer_file) !== $root . '/' . $this->deployer_name) {
                    throw new \RuntimeException('The active deployer must be located in the install directory.');
                }
            }

            $deployer_stat = lstat($deployer_file);

            if ($deployer_stat === false || ($deployer_stat['mode'] & 0170000) !== 0100000 || !is_readable($deployer_file)) {
                throw new \RuntimeException('Cannot read the running deployer artifact.');
            }

            $stage = $parent . '/.opencart-install-' . bin2hex(random_bytes(12));

            if (!mkdir($stage, 0700)) {
                throw new \RuntimeException('Cannot create a private installation staging directory.');
            }

            [$clone_code] = $this->git([
                'clone', '--branch', self::INSTALL_BRANCH, '--single-branch', '--no-tags', '--no-recurse-submodules',
                '--origin', 'origin', '--', $this->install_repository, $stage,
            ], '/');

            if ($clone_code !== 0) {
                throw new \RuntimeException('Git could not clone the OpenCart 3.x branch.');
            }

            if (realpath($stage) !== $stage || !is_dir($stage . '/.git') || is_link($stage . '/.git')) {
                throw new \RuntimeException('Git clone did not produce a private worktree.');
            }

            $worktree = rtrim($this->readGit(['rev-parse', '--show-toplevel'], 'Cannot verify cloned worktree.', $stage), "\r\n");
            $branch = trim($this->readGit(['symbolic-ref', '--quiet', '--short', 'HEAD'], 'Cloned branch is detached.', $stage));
            $remote = trim($this->readGit(['config', '--get', 'branch.' . $branch . '.remote'], 'Cloned branch has no upstream.', $stage));
            $merge = trim($this->readGit(['config', '--get', 'branch.' . $branch . '.merge'], 'Cloned branch has no upstream branch.', $stage));
            $url = trim($this->readGit(['remote', 'get-url', '--', 'origin'], 'Cloned repository has no origin.', $stage));

            if (
                $worktree !== $stage || $branch !== self::INSTALL_BRANCH || $remote !== 'origin' ||
                $merge !== 'refs/heads/' . self::INSTALL_BRANCH || !$this->approvedRemote($url)
            ) {
                throw new \RuntimeException('Cloned repository does not have the expected OpenCart 3.x upstream.');
            }

            foreach (['index.php', 'admin/index.php', 'system/startup.php'] as $required) {
                if (!is_file($stage . '/' . $required) || is_link($stage . '/' . $required)) {
                    throw new \RuntimeException('Cloned branch is missing an expected OpenCart file: ' . $required);
                }
            }

            $paths = $this->installTreePaths($stage);

            $installed_deployer = $stage . '/' . $this->deployer_name;

            if (file_exists($installed_deployer) || is_link($installed_deployer)) {
                throw new \RuntimeException('OpenCart source already contains the protected deployer path: ' . $this->deployer_name);
            }

            if (!$in_place && (!copy($deployer_file, $installed_deployer) || !chmod($installed_deployer, 0644))) {
                throw new \RuntimeException('Cannot add the deployer to the staged installation.');
            }

            $source_hash = hash_file('sha256', $deployer_file);
            $copy_hash = $in_place ? $source_hash : hash_file('sha256', $installed_deployer);

            if ($source_hash === false || $copy_hash !== $source_hash || !chmod($stage . '/.git', 0700)) {
                throw new \RuntimeException('Cannot verify the staged deployer or protect Git metadata.');
            }

            $commit = trim($this->readGit(['rev-parse', '--verify', 'HEAD^{commit}'], 'Cannot read installed commit.', $stage));

            if (!$in_place && (file_exists($destination) || is_link($destination))) {
                if (!$in_place) {
                    throw new \RuntimeException('Installation destination appeared during preparation. It was not changed.');
                }
            }

            if (!chmod($stage, 0755)) {
                throw new \RuntimeException('Cannot set installation directory permissions. Staged checkout remains at ' . $stage);
            }

            if ($in_place) {
                if (hash_file('sha256', $deployer_file) !== $source_hash) {
                    throw new \RuntimeException('The active deployer changed while preparing install. No files were replaced.');
                }

                $this->checkInstallConflicts($root, $stage, $paths);

                foreach ($paths as $path) {
                    $this->ensureInstallParents($root, $stage, $path);

                    $target_path = $root . '/' . $path;

                    if (file_exists($target_path) || is_link($target_path)) {
                        throw new \RuntimeException('Install path conflicts with an existing file or directory: ' . $path);
                    }

                    if (!rename($stage . '/' . $path, $target_path)) {
                        throw new \RuntimeException('Cannot publish OpenCart file: ' . $path . '. Staging remains at ' . $stage);
                    }
                }

                if (file_exists($root . '/.git') || is_link($root . '/.git')) {
                    throw new \RuntimeException('Install path conflicts with an existing Git metadata path: .git');
                }

                if (!rename($stage . '/.git', $root . '/.git')) {
                    throw new \RuntimeException('Cannot publish OpenCart Git metadata. Staging remains at ' . $stage);
                }

                $this->removeEmptyDirectories($stage);
                $stage = null;
            } elseif (!rename($stage, $destination)) {
                chmod($stage, 0700);

                throw new \RuntimeException('Cannot publish the installation. Staged checkout remains at ' . $stage);
            } else {
                $stage = null;
            }

            return [
                'message' => 'PASS Installed OpenCart ' . self::INSTALL_BRANCH . ' at ' . $commit . ' in ' . $destination
                    . ' Private state: ' . $this->state_dir . '.',
                'backup' => null,
            ];
        } catch (\RuntimeException $error) {
            if ($stage !== null && is_dir($stage)) {
                throw new \RuntimeException($error->getMessage() . ' Private staging remains at ' . $stage);
            }

            throw $error;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function update(): array {
        $lock = $this->lock();
        $started = false;
        $backup = null;

        try {
            $record = $this->readOperation();

            if ($record !== null && $record['status'] === 'started') {
                throw new \RuntimeException('An earlier operation is unfinished. Inspect the operation record and restore its verified bundle before clearing it: ' . $record['backup']);
            }

            $this->ensureRepository();
            [$branch, $remote, $upstream_branch] = $this->branchConfiguration();
            $this->trackedChanges();
            $from = trim($this->readGit(['rev-parse', '--verify', 'HEAD^{commit}'], 'Cannot read current commit.'));
            $ref = 'refs/heads/' . $upstream_branch;
            [$fetch_code] = $this->git(['fetch', '--no-tags', '--no-recurse-submodules', '--', $remote, $ref]);

            if ($fetch_code !== 0) {
                throw new \RuntimeException('Could not fetch the configured upstream. Check network access and remote availability.');
            }

            $target = trim($this->readGit(['rev-parse', '--verify', 'FETCH_HEAD^{commit}'], 'Fetched target is not a commit.'));

            if ($target === $from) {
                return ['message' => 'PASS No updates available. Current commit: ' . $from, 'backup' => null];
            }

            [$ancestor] = $this->git(['merge-base', '--is-ancestor', $from, $target]);

            if ($ancestor !== 0) {
                throw new \RuntimeException('Upstream is not a fast-forward from the current commit. No files were changed.');
            }

            $paths = $this->targetPaths($from, $target);

            $backup = $this->makeBackup($from);
            $this->ensureRepository();
            $this->trackedChanges();

            if (trim($this->readGit(['rev-parse', '--verify', 'HEAD^{commit}'], 'Cannot recheck current commit.')) !== $from) {
                throw new \RuntimeException('Repository changed while preparing the backup. No update was applied.');
            }

            $paths = $this->targetPaths($from, $target);
            $record = [
                'version' => 1, 'status' => 'started', 'branch' => $branch, 'remote' => $remote,
                'from' => $from, 'target' => $target, 'backup' => $backup,
                'started_at' => gmdate('c'), 'completed_at' => null,
            ];
            $this->writeOperation($record);
            $started = true;
            [$merge_code] = $this->git(['merge', '--ff-only', '--no-edit', '--no-overwrite-ignore', $target]);

            if ($merge_code !== 0 || trim($this->readGit(['rev-parse', '--verify', 'HEAD^{commit}'], 'Cannot verify update result.')) !== $target) {
                throw new \RuntimeException('Git did not publish the exact target commit.');
            }

            $this->trackedChanges();

            $record['status'] = 'completed';
            $record['completed_at'] = gmdate('c');
            $this->writeOperation($record);

            return [
                'message' => 'PASS Updated ' . $branch . ' from ' . $from . ' to ' . $target . ' (' . count($paths) . ' changed paths).',
                'backup' => $backup,
            ];
        } catch (\RuntimeException $error) {
            if ($started && $backup !== null) {
                throw new \RuntimeException($error->getMessage() . ' The operation remains blocked; verified recovery bundle: ' . $backup);
            }

            throw $error;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
