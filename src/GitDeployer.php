<?php
namespace OcDeployer;

final class GitDeployer {
    private const REPOSITORY = 'https://github.com/ocmod-space/opencart.git';
    private const SOURCE_REPOSITORY = 'ocmod-space/opencart';
    private const INSTALL_BRANCH = '3.x';
    private const SOURCE_NOTES_REF = 'refs/notes/oc.deployer/source';
    private const VERSION_FILE = 'version.json';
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

    private function requireGit(array $arguments, string $message, ?string $directory = null): void {
        [$code] = $this->git($arguments, $directory);

        if ($code !== 0) {
            throw new \RuntimeException($message);
        }
    }

    private function ensureStateDirectory(): void {
        $permissions = is_dir($this->state_dir) ? fileperms($this->state_dir) : false;

        if (
            !is_dir($this->state_dir) || realpath($this->state_dir) !== $this->state_dir || is_link($this->state_dir) ||
            $permissions === false || ($permissions & 0077) !== 0 || ($permissions & 0700) !== 0700
        ) {
            throw new \RuntimeException('Deployer state directory must be private with no group or other permissions.');
        }
    }

    private function lock() {
        $this->ensureStateDirectory();
        $path = $this->state_dir . '/operation.lock';

        if (is_link($path)) {
            throw new \RuntimeException('Deployer lock path must not be a symbolic link.');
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

    private function ensureRoot(): void {
        $root = realpath($this->root);

        if ($root === false || $root !== $this->root || !is_dir($root)) {
            throw new \RuntimeException('Run oc.deployer from the real OpenCart document root.');
        }

        if (PHP_VERSION_ID < 70400 || !function_exists('proc_open')) {
            throw new \RuntimeException('PHP 7.4+ and proc_open are required.');
        }
    }

    private function ensureRepository(): void {
        $this->ensureRoot();
        $git_path = $this->root . '/.git';

        if (!file_exists($git_path) && !is_link($git_path)) {
            throw new \RuntimeException('This shop has no local Git history. Use Attach or Install first.');
        }

        $worktree = rtrim($this->readGit(['rev-parse', '--show-toplevel'], 'Cannot identify the local Git repository root.'), "\r\n");

        if ($worktree !== $this->root) {
            throw new \RuntimeException('Local Git worktree root does not match the deployer directory.');
        }

        $this->ensureStateDirectory();
    }

    public function openCartVersion(): ?string {
        foreach (['index.php', 'system/startup.php', 'catalog/controller/common/home.php'] as $relative) {
            $stat = @lstat($this->root . '/' . $relative);

            if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
                return null;
            }
        }

        return $this->versionFromIndex($this->root . '/index.php');
    }

    private function versionFromIndex(string $path): ?string {
        $index = @file_get_contents($path);

        if ($index === false || !preg_match('~\bdefine\s*\(\s*["\']VERSION["\']\s*,\s*["\']([^"\']+)["\']\s*\)~', $index, $match)) {
            return null;
        }

        return $match[1];
    }

    private function initializeRepository(): void {
        $this->ensureRoot();

        if (file_exists($this->root . '/.git') || is_link($this->root . '/.git')) {
            throw new \RuntimeException('Git metadata already exists. Use Update or Backup.');
        }

        $this->requireGit(['init', '--quiet'], 'Cannot initialize local Git history.');
        $this->requireGit(['symbolic-ref', 'HEAD', 'refs/heads/main'], 'Cannot select the local main branch.');
    }

    private function validateTag(string $tag): string {
        $tag = trim($tag);

        if ($tag === '' || strpos($tag, "\0") !== false || preg_match('/[\r\n]/', $tag)) {
            throw new \RuntimeException('Supply a local backup tag.');
        }

        [$code] = $this->git(['check-ref-format', 'refs/tags/' . $tag]);

        if ($code !== 0) {
            throw new \RuntimeException('The supplied backup tag is not a valid Git tag name.');
        }

        return $tag;
    }

    private function tagExists(string $tag): bool {
        [$code] = $this->git(['show-ref', '--verify', '--quiet', 'refs/tags/' . $tag]);

        return $code === 0;
    }

    private function head(): string {
        return trim($this->readGit(['rev-parse', '--verify', 'HEAD^{commit}'], 'The local Git history has no snapshot yet.'));
    }

    private function readVersionJson(): ?string {
        $path = $this->root . '/' . self::VERSION_FILE;
        $stat = @lstat($path);

        if ($stat === false) {
            return null;
        }

        if (($stat['mode'] & 0170000) !== 0100000) {
            throw new \RuntimeException('version.json must be a regular file.');
        }

        $contents = @file_get_contents($path);

        if ($contents === false) {
            throw new \RuntimeException('Cannot read version.json.');
        }

        return $contents;
    }

    private function sourceShaFromVersionJson(?string $contents): ?string {
        if ($contents === null) {
            return null;
        }

        $metadata = json_decode($contents, true);

        if (
            !is_array($metadata) || ($metadata['repository'] ?? null) !== self::SOURCE_REPOSITORY ||
            ($metadata['branch'] ?? null) !== self::INSTALL_BRANCH || !isset($metadata['version']) ||
            !is_string($metadata['version']) || !isset($metadata['commit']) ||
            !is_string($metadata['commit']) || !preg_match('/^[a-f0-9]{40}$/D', $metadata['commit'])
        ) {
            return null;
        }

        return $metadata['commit'];
    }

    private function versionMetadataForSource(string $source, string $source_sha): array {
        $version = $this->versionFromIndex($source . '/index.php');

        if ($version === null) {
            throw new \RuntimeException('Downloaded OpenCart source does not define VERSION in index.php.');
        }

        if (!preg_match('/^[a-f0-9]{40}$/D', $source_sha)) {
            throw new \RuntimeException('Downloaded OpenCart source returned an invalid SHA-1.');
        }

        $json = json_encode([
            'version' => $version,
            'repository' => self::SOURCE_REPOSITORY,
            'branch' => self::INSTALL_BRANCH,
            'commit' => $source_sha,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        if (!is_string($json)) {
            throw new \RuntimeException('Cannot encode OpenCart source metadata.');
        }

        return ['source_sha' => $source_sha, 'version_json' => $json . "\n"];
    }

    private function writeVersionJson(?string $contents): void {
        $path = $this->root . '/' . self::VERSION_FILE;

        if ($contents === null) {
            $this->removeVersionJson();

            return;
        }

        $stat = @lstat($path);

        if ($stat !== false && ($stat['mode'] & 0170000) !== 0100000) {
            throw new \RuntimeException('version.json must be a regular file.');
        }

        $temporary = @tempnam($this->root, '.oc-deployer-version-');

        if ($temporary === false || realpath(dirname($temporary)) !== $this->root) {
            if (is_string($temporary) && file_exists($temporary)) {
                @unlink($temporary);
            }

            throw new \RuntimeException('Cannot prepare an atomic version.json update.');
        }

        try {
            if (
                file_put_contents($temporary, $contents) !== strlen($contents) || !@chmod($temporary, 0644) ||
                hash_file('sha256', $temporary) !== hash('sha256', $contents)
            ) {
                throw new \RuntimeException('Cannot write the complete version.json metadata.');
            }

            $current = @lstat($path);

            if ($current !== false && ($current['mode'] & 0170000) !== 0100000) {
                throw new \RuntimeException('version.json changed to an unsupported file type.');
            }

            if (!@rename($temporary, $path)) {
                throw new \RuntimeException('Cannot atomically publish version.json.');
            }
        } finally {
            if (file_exists($temporary)) {
                @unlink($temporary);
            }
        }
    }

    private function removeVersionJson(): void {
        $path = $this->root . '/' . self::VERSION_FILE;
        $stat = @lstat($path);

        if ($stat === false) {
            return;
        }

        if (($stat['mode'] & 0170000) !== 0100000 || !@unlink($path)) {
            throw new \RuntimeException('Cannot safely remove version.json.');
        }
    }

    private function snapshotMetadataForCommit(string $commit): array {
        [$note_code, $note] = $this->git(['notes', '--ref=' . self::SOURCE_NOTES_REF, 'show', $commit]);

        if ($note_code === 0 && is_string($note)) {
            $decoded = json_decode($note, true);

            if (is_array($decoded) && ($decoded['schema'] ?? null) === 1 && array_key_exists('version_json_base64', $decoded)) {
                $version_json = $decoded['version_json_base64'] === null
                    ? null
                    : base64_decode((string)$decoded['version_json_base64'], true);

                if ($decoded['version_json_base64'] !== null && $version_json === false) {
                    return ['source_sha' => null, 'version_json' => null];
                }

                $source_sha = isset($decoded['source_sha']) && is_string($decoded['source_sha']) &&
                    preg_match('/^[a-f0-9]{40}$/D', $decoded['source_sha']) ? $decoded['source_sha'] : null;

                return ['source_sha' => $source_sha, 'version_json' => $version_json];
            }

            $legacy_sha = trim($note);

            if (preg_match('/^[a-f0-9]{40}$/D', $legacy_sha)) {
                return ['source_sha' => $legacy_sha, 'version_json' => $this->versionBlobForCommit($commit)];
            }
        }

        $version_json = $this->versionBlobForCommit($commit);

        return [
            'source_sha' => $this->sourceShaFromVersionJson($version_json),
            'version_json' => $version_json,
        ];
    }

    private function versionBlobForCommit(string $commit): ?string {
        [$code, $contents] = $this->git(['show', $commit . ':' . self::VERSION_FILE]);

        return $code === 0 && is_string($contents) ? $contents : null;
    }

    private function snapshotMetadataForHead(): array {
        [$code, $commit] = $this->git(['rev-parse', '--verify', 'HEAD^{commit}']);

        return $code === 0 && is_string($commit)
            ? $this->snapshotMetadataForCommit(trim($commit))
            : ['source_sha' => null, 'version_json' => null];
    }

    private function storeSnapshotMetadata(string $commit, ?string $source_sha, ?string $version_json): void {
        $note = json_encode([
            'schema' => 1,
            'source_sha' => $source_sha,
            'version_json_base64' => $version_json === null ? null : base64_encode($version_json),
        ], JSON_UNESCAPED_SLASHES);

        if (!is_string($note)) {
            throw new \RuntimeException('Cannot encode snapshot metadata.');
        }

        $this->requireGit([
            '-c', 'user.name=oc.deployer', '-c', 'user.email=oc.deployer@localhost',
            'notes', '--ref=' . self::SOURCE_NOTES_REF, 'add', '--force', '-m', $note, $commit,
        ], 'Cannot save source and version metadata with the local shop snapshot.');
    }

    private function recordSnapshot(
        string $message,
        ?string $tag = null,
        ?string $source_sha = null,
        ?array $metadata = null
    ): array {
        $this->ensureRepository();
        $current_version_json = $metadata !== null && array_key_exists('version_json', $metadata)
            ? $metadata['version_json']
            : $this->readVersionJson();

        if ($source_sha !== null && !preg_match('/^[a-f0-9]{40}$/D', $source_sha)) {
            throw new \RuntimeException('OpenCart source returned an invalid commit SHA.');
        }

        $inherited_metadata = $this->snapshotMetadataForHead();
        $inherited_source_sha = $inherited_metadata['source_sha'];
        $source_sha = $source_sha ?? $this->sourceShaFromVersionJson($current_version_json) ?? $inherited_source_sha;

        if ($source_sha !== null && !preg_match('/^[a-f0-9]{40}$/D', $source_sha)) {
            throw new \RuntimeException('OpenCart source returned an invalid SHA-1.');
        }

        if ($tag !== null) {
            $tag = $this->validateTag($tag);

            if ($this->tagExists($tag)) {
                throw new \RuntimeException('Backup tag already exists: ' . $tag);
            }
        }

        $this->requireGit([
            'rm', '--cached', '--force', '--ignore-unmatch', '--', self::VERSION_FILE, $this->deployer_name,
        ], 'Cannot exclude local metadata and the active deployer from the shop snapshot.');
        $this->requireGit([
            'add', '--force', '--all', '--', '.', ':(exclude,literal)' . self::VERSION_FILE,
            ':(exclude,literal)' . $this->deployer_name,
        ], 'Cannot stage the complete shop snapshot.');
        [$diff_code] = $this->git(['diff', '--cached', '--quiet']);
        $metadata_changed = $source_sha !== $inherited_source_sha ||
            $current_version_json !== $inherited_metadata['version_json'];

        if ($diff_code === 1 || ($diff_code === 0 && $metadata_changed)) {
            $commit_arguments = [
                '-c', 'user.name=oc.deployer', '-c', 'user.email=oc.deployer@localhost',
                'commit', '--quiet', '-m', $message,
            ];

            if ($diff_code === 0) {
                $commit_arguments[] = '--allow-empty';
            }

            $this->requireGit($commit_arguments, 'Cannot record the local shop snapshot.');
        } elseif ($diff_code !== 0) {
            throw new \RuntimeException('Cannot inspect staged shop changes.');
        }

        $commit = $this->head();
        $this->storeSnapshotMetadata($commit, $source_sha, $current_version_json);

        if ($tag !== null) {
            $this->requireGit(['tag', '--', $tag, $commit], 'Cannot create local backup tag: ' . $tag);
        }

        return ['tag' => $tag, 'commit' => $commit];
    }

    private function remoteSourceSha(): ?string {
        $environment = [
            'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
            'LC_ALL' => 'C',
            'HOME' => '/dev/null',
            'GIT_CONFIG_NOSYSTEM' => '1',
            'GIT_CONFIG_GLOBAL' => '/dev/null',
            'GIT_OPTIONAL_LOCKS' => '0',
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_ALLOW_PROTOCOL' => $this->allow_file_remote ? 'https:file' : 'https',
        ];
        $command = [
            'git', '--no-pager', '-c', 'core.fsmonitor=false', '-c', 'core.untrackedCache=false',
            '-c', 'http.followRedirects=false', '-c', 'http.connectTimeout=4', '-c', 'http.lowSpeedLimit=1',
            '-c', 'http.lowSpeedTime=4', 'ls-remote', '--exit-code', '--', $this->install_repository,
            'refs/heads/' . self::INSTALL_BRANCH,
        ];
        $process = @proc_open($command, [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', '/dev/null', 'w'],
        ], $pipes, '/', $environment);

        if (!is_resource($process)) {
            return null;
        }

        stream_set_blocking($pipes[1], false);
        $output = '';
        $deadline = microtime(true) + 5.0;
        $exit_code = null;
        $timed_out = false;

        do {
            $chunk = stream_get_contents($pipes[1]);

            if (is_string($chunk)) {
                $output .= $chunk;
            }

            $status = proc_get_status($process);

            if (!$status['running']) {
                $exit_code = $status['exitcode'];

                break;
            }

            if (microtime(true) >= $deadline) {
                $timed_out = true;
                proc_terminate($process, 9);

                break;
            }

            usleep(10000);
        } while (true);

        $chunk = stream_get_contents($pipes[1]);

        if (is_string($chunk)) {
            $output .= $chunk;
        }

        fclose($pipes[1]);
        $close_code = proc_close($process);

        if ($timed_out || ($exit_code !== 0 && !($exit_code === -1 && $close_code === 0))) {
            return null;
        }

        if (!preg_match('/^([a-f0-9]{40})\s+refs\/heads\/3\.x\s*$/m', $output, $match)) {
            return null;
        }

        return $match[1];
    }

    public function sourceUpdateStatus(): string {
        try {
            $version_json = $this->readVersionJson();
        } catch (\RuntimeException $exception) {
            return 'Source revision unknown';
        }

        $applied_sha = $this->sourceShaFromVersionJson($version_json);

        if ($applied_sha === null) {
            return 'Source revision unknown';
        }

        $latest_sha = $this->remoteSourceSha();

        if ($latest_sha === null) {
            return 'Unable to check for updates';
        }

        return hash_equals($applied_sha, $latest_sha) ? 'PASS Up to date' : 'WARN Update available';
    }

    private function automaticTag(string $kind): string {
        return 'oc.deployer/auto-' . $kind . '-' . gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(4));
    }

    private function sourceCheckout(): string {
        $path = $this->state_dir . '/source-' . bin2hex(random_bytes(12));
        [$code] = $this->git([
            'clone', '--quiet', '--depth', '1', '--single-branch', '--branch', self::INSTALL_BRANCH,
            '--no-tags', '--no-recurse-submodules', '--', $this->install_repository, $path,
        ], '/');

        if ($code !== 0 || !is_dir($path . '/.git')) {
            $this->removeTree($path);

            throw new \RuntimeException('Cannot download the current OpenCart 3.x source from GitHub.');
        }

        return $path;
    }

    private function sourceFiles(string $source): array {
        $tree = $this->readGit(['ls-tree', '-r', '-z', '--full-tree', 'HEAD'], 'Cannot inspect the downloaded OpenCart source.', $source);
        $files = [];

        foreach (explode("\0", rtrim($tree, "\0")) as $entry) {
            if ($entry === '') {
                continue;
            }

            $separator = strpos($entry, "\t");

            if ($separator === false) {
                throw new \RuntimeException('Downloaded source contains an invalid Git tree entry.');
            }

            $metadata = substr($entry, 0, $separator);
            $path = substr($entry, $separator + 1);
            $mode = substr($metadata, 0, 6);

            if (
                strpos($metadata, '160000 ') === 0 || strpos($metadata, '120000 ') === 0 ||
                !in_array($mode, ['100644', '100755'], true) || $path === '' || $path[0] === '/' ||
                strpos($path, "\0") !== false || strpos('/' . $path . '/', '/../') !== false
            ) {
                throw new \RuntimeException('Downloaded OpenCart source contains an unsupported file or path: ' . $path);
            }

            $files[] = ['path' => $path, 'mode' => $mode];
        }

        foreach (['index.php', 'admin/index.php', 'system/startup.php'] as $required) {
            $found = false;

            foreach ($files as $file) {
                if ($file['path'] === $required) {
                    $found = true;

                    break;
                }
            }

            if (!$found) {
                throw new \RuntimeException('Downloaded source is not an OpenCart 3.x tree; missing ' . $required . '.');
            }
        }

        return $files;
    }

    private function protectedPath(string $path): bool {
        return in_array($path, [
            $this->deployer_name,
            self::VERSION_FILE,
            'update.php',
            'update.config.php',
            'config.php',
            'admin/config.php',
        ], true);
    }

    private function hostingPath(string $path): bool {
        $root_name = strpos($path, '/') === false ? $path : substr($path, 0, strpos($path, '/'));
        $host_path = $this->root . '/' . $root_name;
        $exists = file_exists($host_path) || is_link($host_path);

        return $exists && (
            ($root_name !== '' && $root_name[0] === '.') ||
            (strpos($path, '/') === false && in_array(strtolower($path), ['robots.txt', 'php.ini', 'user.ini', 'web.config'], true))
        );
    }

    private function clearForReinstall(): void {
        $directory = new \DirectoryIterator($this->root);

        foreach ($directory as $entry) {
            if ($entry->isDot()) {
                continue;
            }

            $name = $entry->getFilename();

            if ($name === $this->deployer_name || $name === self::VERSION_FILE || $this->hostingPath($name)) {
                continue;
            }

            $path = $entry->getPathname();

            if ($entry->isDir() && !$entry->isLink()) {
                $this->removeTree($path);
            } elseif (!@unlink($path)) {
                throw new \RuntimeException('Cannot remove a shop path during Reinstall: ' . $name);
            }

            if (file_exists($path) || is_link($path)) {
                throw new \RuntimeException('Shop path remains after Reinstall cleanup: ' . $name);
            }
        }
    }

    private function installerExcluded(string $path): bool {
        return !file_exists($this->root . '/install') && !is_link($this->root . '/install') &&
            ($path === 'install' || strpos($path, 'install/') === 0);
    }

    private function pathType(string $path): string {
        $stat = @lstat($path);

        if ($stat === false) {
            return 'absent';
        }

        $type = $stat['mode'] & 0170000;

        if ($type === 0040000) {
            return 'directory';
        }

        if ($type === 0100000) {
            return 'file';
        }

        return 'unsupported';
    }

    private function parentDirectories(string $path): array {
        $parts = explode('/', dirname($path));
        $parents = [];
        $relative = '';

        foreach ($parts as $part) {
            if ($part === '.' || $part === '') {
                continue;
            }

            $relative = $relative === '' ? $part : $relative . '/' . $part;
            $parents[] = $relative;
        }

        return $parents;
    }

    private function publicationPlan(string $source, bool $install, bool $preserve_hosting = false): array {
        $plan = [];

        foreach ($this->sourceFiles($source) as $file) {
            $path = $file['path'];

            if (
                $this->protectedPath($path) || ($preserve_hosting && $this->hostingPath($path)) ||
                (!$install && $this->installerExcluded($path))
            ) {
                continue;
            }

            foreach ($this->parentDirectories($path) as $parent) {
                $type = $this->pathType($this->root . '/' . $parent);

                if ($type !== 'directory' && $type !== 'absent') {
                    throw new \RuntimeException('OpenCart source conflicts with a non-directory shop path: ' . $parent);
                }
            }

            $target = $this->root . '/' . $path;
            $type = $this->pathType($target);

            if ($type === 'unsupported' || $type === 'directory') {
                throw new \RuntimeException('OpenCart source conflicts with a non-file shop path: ' . $path);
            }

            if ($install && $type !== 'absent') {
                throw new \RuntimeException('Install path conflicts with an existing shop file: ' . $path);
            }

            $plan[] = [
                'path' => $path,
                'mode' => $file['mode'],
                'type' => $type,
                'hash' => $type === 'file' ? hash_file('sha256', $target) : null,
                'permissions' => $type === 'file' ? (fileperms($target) & 0777) : null,
            ];
        }

        return $plan;
    }

    private function recheckTarget(array $entry): void {
        $target = $this->root . '/' . $entry['path'];
        $type = $this->pathType($target);

        if ($type !== $entry['type']) {
            throw new \RuntimeException('Shop path changed during publication: ' . $entry['path']);
        }

        if ($type === 'file' && (hash_file('sha256', $target) !== $entry['hash'] || (fileperms($target) & 0777) !== $entry['permissions'])) {
            throw new \RuntimeException('Shop file changed during publication: ' . $entry['path']);
        }
    }

    private function ensureParentDirectories(string $path): void {
        foreach ($this->parentDirectories($path) as $parent) {
            $full_path = $this->root . '/' . $parent;
            $type = $this->pathType($full_path);

            if ($type === 'absent') {
                if (!@mkdir($full_path, 0755)) {
                    throw new \RuntimeException('Cannot create an OpenCart directory: ' . $parent);
                }
            } elseif ($type !== 'directory') {
                throw new \RuntimeException('OpenCart source conflicts with a non-directory shop path: ' . $parent);
            }
        }
    }

    private function publishFiles(string $source, array $plan): void {
        foreach ($plan as $entry) {
            $this->ensureParentDirectories($entry['path']);
            $this->recheckTarget($entry);
            $target = $this->root . '/' . $entry['path'];
            $temporary = tempnam(dirname($target), '.oc-deployer-');

            if ($temporary === false) {
                throw new \RuntimeException('Cannot prepare a temporary file for ' . $entry['path']);
            }

            try {
                $source_path = $source . '/' . $entry['path'];
                $expected_mode = $entry['mode'] === '100755' ? 0755 : 0644;
                $expected_hash = hash_file('sha256', $source_path);

                if (
                    $expected_hash === false || !copy($source_path, $temporary) || !chmod($temporary, $expected_mode) ||
                    hash_file('sha256', $temporary) !== $expected_hash || (fileperms($temporary) & 0777) !== $expected_mode
                ) {
                    throw new \RuntimeException('Cannot verify the downloaded OpenCart file: ' . $entry['path']);
                }

                $this->recheckTarget($entry);

                if (!rename($temporary, $target)) {
                    throw new \RuntimeException('Cannot publish OpenCart file: ' . $entry['path']);
                }
            } finally {
                if (file_exists($temporary)) {
                    unlink($temporary);
                }
            }
        }
    }

    private function removeTree(string $directory): void {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }

        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }

        @rmdir($directory);
    }

    public function status(): array {
        if (!is_dir($this->root) || realpath($this->root) !== $this->root) {
            throw new \RuntimeException('Run oc.deployer from the real OpenCart document root.');
        }

        $git_path = $this->root . '/.git';

        if (!file_exists($git_path) && !is_link($git_path)) {
            return ['attached' => false, 'branch' => null, 'commit' => null, 'changes' => []];
        }

        $this->ensureRepository();
        $branch = trim($this->readGit(['symbolic-ref', '--quiet', '--short', 'HEAD'], 'Local Git HEAD is detached.'));
        $commit = $this->head();
        $status = $this->readGit(['status', '--porcelain=v1', '-z', '--untracked-files=all', '--ignored=traditional'], 'Cannot read local shop status.');

        $records = explode("\0", $status);
        $changes = [];

        for ($index = 0, $record_count = count($records); $index < $record_count; $index++) {
            $record = $records[$index];

            if ($record === '') {
                continue;
            }

            $path = substr($record, 3);
            $original_path = null;

            if (strpos(substr($record, 0, 2), 'R') !== false || strpos(substr($record, 0, 2), 'C') !== false) {
                $index++;
                $original_path = $records[$index] ?? '';
            }

            if ($path === self::VERSION_FILE || $path === $this->deployer_name || $original_path === $this->deployer_name) {
                continue;
            }

            $changes[] = $record;

            if ($original_path !== null) {
                $changes[] = $original_path;
            }
        }

        return [
            'attached' => true,
            'branch' => $branch,
            'commit' => $commit,
            'changes' => $changes,
        ];
    }

    public function attach(string $tag): array {
        $lock = $this->lock();

        try {
            $this->ensureRoot();
            $tag = $this->validateTag($tag);

            if (file_exists($this->root . '/.git') || is_link($this->root . '/.git')) {
                throw new \RuntimeException('This shop already has local Git history. Attach can only run once.');
            }

            $this->initializeRepository();
            $snapshot = $this->recordSnapshot('Attach current OpenCart shop');
            $this->requireGit(['tag', $tag, $snapshot['commit']], 'Cannot create local Attach tag: ' . $tag);

            return [
                'message' => 'PASS Attached current shop state at ' . $snapshot['commit'] . ' with local tag ' . $tag . '.',
                'tag' => $tag,
                'commit' => $snapshot['commit'],
            ];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function install(string $destination, string $deployer_file, bool $in_place = false): array {
        $lock = $this->lock();
        $source = null;

        try {
            $this->ensureRoot();

            if (!$in_place || realpath($destination) !== $this->root) {
                throw new \RuntimeException('Install runs in the current deployer directory.');
            }

            if (file_exists($this->root . '/.git') || is_link($this->root . '/.git')) {
                throw new \RuntimeException('This directory already has local Git history. Use Update.');
            }

            $deployer_stat = lstat($deployer_file);

            if ($deployer_stat === false || ($deployer_stat['mode'] & 0170000) !== 0100000 || !is_readable($deployer_file)) {
                throw new \RuntimeException('Cannot read the running deployer artifact.');
            }

            $this->ensureStateDirectory();
            $source = $this->sourceCheckout();
            $source_commit = trim($this->readGit(['rev-parse', '--verify', 'HEAD^{commit}'], 'Downloaded OpenCart source has no commit.', $source));
            $version_metadata = $this->versionMetadataForSource($source, $source_commit);
            $plan = $this->publicationPlan($source, true);
            $this->publishFiles($source, $plan);
            $this->initializeRepository();
            $snapshot = $this->recordSnapshot('Install OpenCart from GitHub', null, $source_commit, $version_metadata);
            $this->writeVersionJson($version_metadata['version_json']);

            return [
                'message' => 'PASS Installed OpenCart ' . self::INSTALL_BRANCH . ' and created local snapshot ' . $snapshot['commit'] . '.',
                'backup' => null,
            ];
        } finally {
            if ($source !== null) {
                $this->removeTree($source);
            }

            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function reinstall(): array {
        $lock = $this->lock();
        $source = null;

        try {
            $this->ensureRoot();

            if ($this->openCartVersion() === null) {
                throw new \RuntimeException('Reinstall requires an existing OpenCart installation.');
            }

            $git_path = $this->root . '/.git';
            $has_repository = file_exists($git_path) || is_link($git_path);

            if ($has_repository) {
                $this->ensureRepository();
            }

            $this->ensureStateDirectory();
            $source = $this->sourceCheckout();
            $source_commit = trim($this->readGit(['rev-parse', '--verify', 'HEAD^{commit}'], 'Downloaded OpenCart source has no commit.', $source));
            $version_metadata = $this->versionMetadataForSource($source, $source_commit);
            $this->sourceFiles($source);
            $backup_tag = $this->automaticTag('reinstall');

            if (!$has_repository) {
                $this->initializeRepository();
            }

            $this->recordSnapshot('Automatic snapshot before OpenCart Reinstall', $backup_tag);
            $this->clearForReinstall();
            $plan = $this->publicationPlan($source, true, true);
            $this->publishFiles($source, $plan);
            $this->recordSnapshot(
                'Reinstall OpenCart from GitHub ' . self::INSTALL_BRANCH,
                null,
                $source_commit,
                $version_metadata
            );
            $this->writeVersionJson($version_metadata['version_json']);

            return [
                'message' => 'PASS Reinstalled OpenCart from GitHub ' . self::INSTALL_BRANCH . ' and saved recovery tag ' . $backup_tag . '.',
                'backup' => $backup_tag,
            ];
        } finally {
            if ($source !== null) {
                $this->removeTree($source);
            }

            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function update(): array {
        $lock = $this->lock();
        $source = null;

        try {
            $this->ensureRepository();
            $backup_tag = $this->automaticTag('update');
            $backup = $this->recordSnapshot('Automatic snapshot before OpenCart update', $backup_tag);
            $source = $this->sourceCheckout();
            $source_commit = trim($this->readGit(['rev-parse', '--verify', 'HEAD^{commit}'], 'Downloaded OpenCart source has no commit.', $source));
            $version_metadata = $this->versionMetadataForSource($source, $source_commit);
            $plan = $this->publicationPlan($source, false);
            $this->publishFiles($source, $plan);
            $updated = $this->recordSnapshot(
                'Update OpenCart from GitHub ' . $source_commit,
                null,
                $source_commit,
                $version_metadata
            );
            $this->writeVersionJson($version_metadata['version_json']);

            return [
                'message' => 'PASS Updated shop files from GitHub ' . $source_commit . ' and saved recovery tag ' . $backup_tag . '.',
                'backup' => $backup_tag,
                'commit' => $updated['commit'],
            ];
        } finally {
            if ($source !== null) {
                $this->removeTree($source);
            }

            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function backup(string $tag): array {
        $lock = $this->lock();

        try {
            $this->ensureRepository();
            $snapshot = $this->recordSnapshot('User backup ' . $tag, $tag);

            return [
                'message' => 'PASS Saved complete local shop snapshot ' . $snapshot['commit'] . ' with tag ' . $tag . '.',
                'tag' => $tag,
                'commit' => $snapshot['commit'],
            ];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function backups(): array {
        $lock = $this->lock();

        try {
            $this->ensureRepository();
            $tags = $this->readGit(['for-each-ref', '--format=%(refname:short)', 'refs/tags'], 'Cannot list local snapshot tags.');
            $result = [];

            foreach (array_filter(explode("\n", trim($tags)), static function (string $tag): bool {
                return $tag !== '';
            }) as $tag) {
                $commit = trim($this->readGit(['rev-parse', '--verify', 'refs/tags/' . $tag . '^{commit}'], 'Cannot read local snapshot tag.'));
                $created_at = trim($this->readGit(['log', '-1', '--format=%cI', $commit], 'Cannot read local snapshot date.'));
                $result[] = ['tag' => $tag, 'commit' => $commit, 'created_at' => $created_at];
            }

            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function matchesCurrentSnapshot(string $snapshot_commit, string $current_commit, bool $shop_is_clean): bool {
        if (!$shop_is_clean || !preg_match('/^[a-f0-9]{40}$/D', $snapshot_commit) ||
            !preg_match('/^[a-f0-9]{40}$/D', $current_commit)) {
            return false;
        }

        [$diff_code] = $this->git(['diff-tree', '--quiet', $snapshot_commit, $current_commit]);

        if ($diff_code !== 0) {
            return false;
        }

        try {
            $current_version_json = $this->readVersionJson();
        } catch (\RuntimeException $exception) {
            return false;
        }

        return $this->snapshotMetadataForCommit($snapshot_commit)['version_json'] === $current_version_json;
    }

    public function restore(string $tag): array {
        $lock = $this->lock();
        $deployer_copy = null;
        $checkout_completed = false;
        $current_version_json = null;
        $target_metadata = null;

        try {
            $this->ensureRepository();
            $tag = $this->validateTag($tag);
            $target = trim($this->readGit(
                ['rev-parse', '--verify', 'refs/tags/' . $tag . '^{commit}'],
                'Selected local snapshot tag does not exist: ' . $tag
            ));
            $target_metadata = $this->snapshotMetadataForCommit($target);
            $safety_tag = $this->automaticTag('restore');
            $this->recordSnapshot('Automatic snapshot before restoring ' . $tag, $safety_tag);
            $current_version_json = $this->readVersionJson();
            $deployer_path = $this->root . '/' . $this->deployer_name;
            $deployer_stat = lstat($deployer_path);
            $deployer_permissions = $deployer_stat === false ? null : $deployer_stat['mode'] & 0777;

            if ($deployer_stat !== false && ($deployer_stat['mode'] & 0170000) === 0100000) {
                $deployer_copy = tempnam($this->state_dir, '.deployer-');

                if ($deployer_copy === false || !copy($deployer_path, $deployer_copy) || !chmod($deployer_copy, 0600)) {
                    throw new \RuntimeException('Cannot protect the active deployer before Restore. Safety tag: ' . $safety_tag);
                }
            }

            $branch = trim($this->readGit(['symbolic-ref', '--quiet', '--short', 'HEAD'], 'Local Git HEAD is detached.'));
            $this->removeVersionJson();
            $this->requireGit([
                'checkout', '--no-overwrite-ignore', '-B', $branch, $target,
            ], 'Git could not restore the selected local snapshot. Safety tag: ' . $safety_tag);
            $checkout_completed = true;

            if ($deployer_copy !== null && (!copy($deployer_copy, $deployer_path) || !chmod($deployer_path, $deployer_permissions))) {
                throw new \RuntimeException('Snapshot restored, but the active deployer file could not be preserved. Safety tag: ' . $safety_tag);
            }

            $this->recordSnapshot(
                'Restore local shop snapshot ' . $tag,
                null,
                $target_metadata['source_sha'],
                ['version_json' => $target_metadata['version_json']]
            );
            $this->writeVersionJson($target_metadata['version_json']);

            return [
                'message' => 'PASS Restored local shop snapshot ' . $tag . ' and saved the previous state as ' . $safety_tag . '.',
                'backup' => $safety_tag,
                'tag' => $tag,
                'commit' => $target,
            ];
        } catch (\RuntimeException $exception) {
            if ($current_version_json !== null || $checkout_completed) {
                try {
                    $this->writeVersionJson($checkout_completed && is_array($target_metadata)
                        ? $target_metadata['version_json']
                        : $current_version_json);
                } catch (\RuntimeException $metadata_error) {
                    throw new \RuntimeException(
                        $exception->getMessage() . ' version.json could not be restored; use the recovery tag. '
                        . $metadata_error->getMessage()
                    );
                }
            }

            throw $exception;
        } finally {
            if ($deployer_copy !== null && file_exists($deployer_copy)) {
                unlink($deployer_copy);
            }

            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
