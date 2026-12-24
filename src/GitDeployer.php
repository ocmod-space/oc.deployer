<?php
namespace OcDeployer;

final class GitDeployer {
    private const REPOSITORY = 'https://github.com/ocmod-space/opencart.git';
    private const SOURCE_REPOSITORY = 'ocmod-space/opencart';
    private const INSTALL_BRANCH = '3.x';
    private const SOURCE_NOTES_REF = 'refs/notes/oc.deployer/source';
    private const VERSION_FILE = 'version.json';
    private const EXTERNAL_FILES_KEY = 'external_files_base64';
    private const EXTERNAL_ROOT_KEY = 'external_storage_root';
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

    private function configurationValues(string $path, array $inherited = []): array {
        $contents = @file_get_contents($path);

        if ($contents === false || strpos($contents, "<?php") === false) {
            throw new \RuntimeException('Cannot read OpenCart storage configuration: ' . basename($path));
        }

        $values = $inherited;

        foreach (['DIR_STORAGE', 'DIR_APPLICATION', 'DIR_SYSTEM'] as $name) {
            if (preg_match_all('~define\\s*\\(\\s*[\"\\\']' . $name . '[\"\\\']\\s*,\\s*([^;]+)\\)\\s*;~', $contents, $matches)) {
                if (count($matches[1]) !== 1) {
                    throw new \RuntimeException('OpenCart configuration has an ambiguous ' . $name . ' value.');
                }

                $expression = trim($matches[1][0]);
                $parts = preg_split('~\\s*\\.\\s*~', $expression);
                $value = '';

                foreach ($parts as $part) {
                    if (preg_match('~^[\"\\\']([^\"\\\']*)[\"\\\']$~', $part, $literal)) {
                        $value .= stripcslashes($literal[1]);
                    } elseif (preg_match('~^DIR_(STORAGE|APPLICATION|SYSTEM)$~', $part, $reference) &&
                        isset($values[$part])) {
                        $value .= $values[$part];
                    } else {
                        throw new \RuntimeException('OpenCart configuration uses an unsupported ' . $name . ' expression.');
                    }
                }

                $values[$name] = $value;
            }
        }

        return $values;
    }

    private function storageRoots(): array {
        $main_path = $this->root . '/config.php';

        if (!is_file($main_path)) {
            return [$this->root . '/system/storage'];
        }

        $admin = $this->configurationValues($main_path);

        if (!isset($admin['DIR_STORAGE'])) {
            return [$this->root . '/system/storage'];
        }

        if (!isset($admin['DIR_APPLICATION'])) {
            throw new \RuntimeException('Cannot determine the renamed OpenCart admin configuration path.');
        }

        $admin_config_path = rtrim($admin['DIR_APPLICATION'], '/\\') . '/config.php';
        $admin_config = $this->configurationValues($admin_config_path, $admin);
        $storage = $admin['DIR_STORAGE'];

        if (!isset($admin_config['DIR_STORAGE']) || $admin_config['DIR_STORAGE'] !== $storage ||
            $storage === '' || $storage[0] !== '/') {
            throw new \RuntimeException('OpenCart frontend and admin must use the same absolute DIR_STORAGE path.');
        }

        $resolved = realpath($storage);

        if ($resolved === false || !is_dir($resolved) || $resolved !== rtrim($storage, '/')) {
            throw new \RuntimeException('OpenCart DIR_STORAGE must be an existing real directory without symlink aliases.');
        }

        $internal = realpath($this->root . '/system/storage');

        return $internal !== false && $resolved === $internal
            ? [$resolved]
            : [$this->root . '/system/storage', $resolved];
    }

    private function hasExternalStorage(array $storage_roots): bool {
        return count($storage_roots) > 1;
    }

    private function storageTarget(string $path, array $storage_roots): string {
        if ($path === 'system/storage' || strpos($path, 'system/storage/') !== 0) {
            return $this->root . '/' . $path;
        }

        return rtrim($storage_roots[count($storage_roots) - 1], '/') . '/' . substr($path, strlen('system/storage/'));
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

                $external_files = [];

                if (isset($decoded[self::EXTERNAL_FILES_KEY]) && is_array($decoded[self::EXTERNAL_FILES_KEY])) {
                    foreach ($decoded[self::EXTERNAL_FILES_KEY] as $path => $contents) {
                        if (!is_string($path) || ($contents !== null && (!is_string($contents) ||
                            base64_decode($contents, true) === false))) {
                            return ['source_sha' => null, 'version_json' => null, 'external_files' => []];
                        }

                        $external_files[$path] = $contents === null ? null : base64_decode($contents, true);
                    }
                }

                return [
                    'source_sha' => $source_sha,
                    'version_json' => $version_json,
                    'external_files' => $external_files,
                    'external_files_known' => array_key_exists(self::EXTERNAL_FILES_KEY, $decoded),
                    'external_storage_root' => isset($decoded[self::EXTERNAL_ROOT_KEY]) && is_string($decoded[self::EXTERNAL_ROOT_KEY])
                        ? $decoded[self::EXTERNAL_ROOT_KEY] : null,
                ];
            }

            $legacy_sha = trim($note);

            if (preg_match('/^[a-f0-9]{40}$/D', $legacy_sha)) {
                return [
                    'source_sha' => $legacy_sha,
                    'version_json' => $this->versionBlobForCommit($commit),
                    'external_files' => [],
                    'external_files_known' => false,
                    'external_storage_root' => null,
                ];
            }
        }

        $version_json = $this->versionBlobForCommit($commit);

        return [
            'source_sha' => $this->sourceShaFromVersionJson($version_json),
            'version_json' => $version_json,
            'external_files' => [],
            'external_files_known' => false,
            'external_storage_root' => null,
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
            : ['source_sha' => null, 'version_json' => null, 'external_files' => [], 'external_files_known' => false,
                'external_storage_root' => null];
    }

    private function storeSnapshotMetadata(
        string $commit,
        ?string $source_sha,
        ?string $version_json,
        array $external_files = [],
        ?string $external_storage_root = null
    ): void {
        $encoded_files = [];

        foreach ($external_files as $path => $contents) {
            $encoded_files[$path] = $contents === null ? null : base64_encode($contents);
        }

        $note = json_encode([
            'schema' => 1,
            'source_sha' => $source_sha,
            'version_json_base64' => $version_json === null ? null : base64_encode($version_json),
            self::EXTERNAL_FILES_KEY => $encoded_files,
            self::EXTERNAL_ROOT_KEY => $external_files === [] ? null : $external_storage_root,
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
        ?array $metadata = null,
        ?array $external_files = null,
        ?string $external_storage_root = null
    ): array {
        $this->ensureRepository();
        $current_version_json = $metadata !== null && array_key_exists('version_json', $metadata)
            ? $metadata['version_json']
            : $this->readVersionJson();

        if ($source_sha !== null && !preg_match('/^[a-f0-9]{40}$/D', $source_sha)) {
            throw new \RuntimeException('OpenCart source returned an invalid commit SHA.');
        }

        $inherited_metadata = $this->snapshotMetadataForHead();
        $external_files = $external_files ?? $this->captureExternalFiles($inherited_metadata['external_files'] ?? []);

        if ($source_sha === null && $this->sourceShaFromVersionJson($current_version_json) === null) {
            $external_files = [];
        }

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
            $current_version_json !== $inherited_metadata['version_json'] ||
            $external_files !== $inherited_metadata['external_files'];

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
        $this->storeSnapshotMetadata($commit, $source_sha, $current_version_json, $external_files, $external_storage_root);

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

    private function sourceBlob(string $source, string $commit, string $path): ?string {
        [$code, $contents] = $this->git(['show', $commit . ':' . $path], $source);

        return $code === 0 && is_string($contents) ? $contents : null;
    }

    private function currentSourceSha(): ?string {
        return $this->sourceShaFromVersionJson($this->readVersionJson());
    }

    private function ensurePreviousSource(string $source): bool {
        $previous_commit = $this->currentSourceSha();

        if ($previous_commit === null) {
            return false;
        }

        [$code] = $this->git(['cat-file', '-e', $previous_commit . '^{commit}'], $source);

        if ($code === 0) {
            return true;
        }

        [$fetch_code] = $this->git(['fetch', '--quiet', '--no-tags', '--depth=1', 'origin', $previous_commit], $source);

        return $fetch_code === 0 && $this->git(['cat-file', '-e', $previous_commit . '^{commit}'], $source)[0] === 0;
    }

    private function obsoleteSourceFiles(string $source, string $new_commit): array {
        $previous_commit = $this->currentSourceSha();

        if ($previous_commit === null) {
            return ['files' => [], 'warnings' => []];
        }

        if (!$this->ensurePreviousSource($source)) {
            return ['files' => [], 'warnings' => ['Could not verify the previous OpenCart source commit; no obsolete files were removed.']];
        }

        $old_tree = $this->git(['ls-tree', '-r', '-z', '--full-tree', $previous_commit], $source);
        $new_tree = $this->git(['ls-tree', '-r', '-z', '--full-tree', $new_commit], $source);
        $old_paths = [];

        if ($old_tree[0] !== 0 || $new_tree[0] !== 0) {
            return ['files' => [], 'warnings' => ['Could not verify the previous OpenCart source commit; no obsolete files were removed.']];
        }

        foreach (explode("\0", rtrim($old_tree[1], "\0")) as $entry) {
            $separator = strpos($entry, "\t");

            if ($separator !== false) {
                $old_paths[substr($entry, $separator + 1)] = true;
            }
        }

        foreach (explode("\0", rtrim($new_tree[1], "\0")) as $entry) {
            $separator = strpos($entry, "\t");

            if ($separator !== false) {
                unset($old_paths[substr($entry, $separator + 1)]);
            }
        }

        $files = [];
        $warnings = [];

        foreach (array_keys($old_paths) as $path) {
            if ($this->protectedPath($path) || $path === 'version.json' || strpos($path, '.git/') === 0 ||
                strpos($path, 'system/storage/') === 0) {
                continue;
            }

            $target = $this->root . '/' . $path;
            $stat = @lstat($target);

            if ($stat === false) {
                continue;
            }

            $old_blob = $this->sourceBlob($source, $previous_commit, $path);
            $current = ($stat['mode'] & 0170000) === 0100000 ? @file_get_contents($target) : false;

            if ($old_blob !== null && is_string($current) && hash_equals(hash('sha256', $old_blob), hash('sha256', $current))) {
                $files[] = $path;
            } else {
                $warnings[] = 'Kept locally changed obsolete OpenCart file: ' . $path;
            }
        }

        return ['files' => $files, 'warnings' => $warnings];
    }

    private function captureExternalFiles(array $inherited): array {
        $result = [];

        foreach ($inherited as $relative => $contents) {
            $path = $this->externalPath($relative);
            $current = @file_get_contents($path);
            $result[$relative] = $current === false ? null : $current;
        }

        return $result;
    }

    private function currentSourceStoragePaths(string $source): array {
        $paths = [];
        $tree = $this->readGit(['ls-tree', '-r', '-z', '--full-tree', 'HEAD'], 'Cannot inspect OpenCart source storage.', $source);

        foreach (explode("\0", rtrim($tree, "\0")) as $entry) {
            $separator = strpos($entry, "\t");

            if ($separator !== false) {
                $path = substr($entry, $separator + 1);

                if (strpos($path, 'system/storage/') === 0) {
                    $paths[substr($path, strlen('system/storage/'))] = true;
                }
            }
        }

        return $paths;
    }

    private function externalPath(string $relative): string {
        if (strpos($relative, '/') === 0 || strpos($relative, "\0") !== false || strpos('/' . $relative . '/', '/../') !== false) {
            throw new \RuntimeException('Snapshot contains an invalid external storage path.');
        }

        $roots = $this->storageRoots();

        return rtrim($roots[count($roots) - 1], '/') . '/' . $relative;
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

    private function cleanHostingPath(string $path): bool {
        if ($path === '.well-known' || in_array(strtolower($path), ['.htaccess', 'php.ini', 'user.ini', 'web.config'], true)) {
            return true;
        }

        return false;
    }

    private function clearShopFiles(bool $preserve_git, array $protected_roots = [], bool $clean = false): void {
        $directory = new \DirectoryIterator($this->root);

        foreach ($directory as $entry) {
            if ($entry->isDot()) {
                continue;
            }

            $name = $entry->getFilename();
            $preserve_hosting = $clean ? $this->cleanHostingPath($name) : $this->hostingPath($name);

            if ($name === $this->deployer_name ||
                ($name === '.git' && $preserve_git) ||
                ($name !== '.git' && $preserve_hosting)) {
                continue;
            }

            $path = $entry->getPathname();

            $protect_path = false;

            foreach ($protected_roots as $protected_root) {
                if ($path === $protected_root || strpos($protected_root, rtrim($path, '/') . '/') === 0) {
                    $protect_path = true;

                    break;
                }
            }

            if ($protect_path) {
                continue;
            }

            if ($entry->isDir() && !$entry->isLink()) {
                $this->removeTree($path);
            } elseif (!@unlink($path)) {
                throw new \RuntimeException('Cannot remove a shop path during cleanup: ' . $name);
            }

            if (file_exists($path) || is_link($path)) {
                throw new \RuntimeException('Shop path remains after cleanup: ' . $name);
            }
        }
    }

    private function clearForReinstall(array $storage_roots): void {
        $protected_roots = $this->hasExternalStorage($storage_roots) &&
            strpos($storage_roots[count($storage_roots) - 1], $this->root . '/') === 0
            ? [$storage_roots[count($storage_roots) - 1]] : [];

        $this->clearShopFiles(true, $protected_roots);
    }

    public function clean(): array {
        $lock = $this->lock();

        try {
            $this->ensureRoot();
            $this->clearShopFiles(false, [], true);

            return ['message' => 'PASS Cleaned shop files and local Git snapshots. External storage and the database were not changed.'];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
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

    private function publicationPlan(
        string $source,
        bool $install,
        bool $preserve_hosting = false,
        ?array $storage_roots = null
    ): array {
        $plan = [];
        $storage_roots = $storage_roots ?? $this->storageRoots();

        foreach ($this->sourceFiles($source) as $file) {
            $path = $file['path'];

            if (
                $this->protectedPath($path) || ($preserve_hosting && $this->hostingPath($path)) ||
                (!$install && $this->installerExcluded($path))
            ) {
                continue;
            }

            foreach ($this->parentDirectories($path) as $parent) {
                if (strpos($path, 'system/storage/') === 0) {
                    continue;
                }

                $type = $this->pathType($this->root . '/' . $parent);

                if ($type !== 'directory' && $type !== 'absent') {
                    throw new \RuntimeException('OpenCart source conflicts with a non-directory shop path: ' . $parent);
                }
            }

            $target = $this->storageTarget($path, $storage_roots);
            $type = $this->pathType($target);

            if ($type === 'unsupported' || $type === 'directory') {
                throw new \RuntimeException('OpenCart source conflicts with a non-file shop path: ' . $path);
            }

            if ($install && $type !== 'absent' && strpos($path, 'system/storage/') !== 0) {
                throw new \RuntimeException('Install path conflicts with an existing shop file: ' . $path);
            }

            $plan[] = [
                'path' => $path,
                'target' => $target,
                'mode' => $file['mode'],
                'type' => $type,
                'hash' => $type === 'file' ? hash_file('sha256', $target) : null,
                'permissions' => $type === 'file' ? (fileperms($target) & 0777) : null,
            ];
        }

        return $plan;
    }

    private function recheckTarget(array $entry): void {
        $target = $entry['target'] ?? ($this->root . '/' . $entry['path']);
        $type = $this->pathType($target);

        if ($type !== $entry['type']) {
            throw new \RuntimeException('Shop path changed during publication: ' . $entry['path']);
        }

        if ($type === 'file' && (hash_file('sha256', $target) !== $entry['hash'] || (fileperms($target) & 0777) !== $entry['permissions'])) {
            throw new \RuntimeException('Shop file changed during publication: ' . $entry['path']);
        }
    }

    private function storagePlan(array $source_files, array $storage_roots, bool $install): array {
        $plan = [];

        foreach ($source_files as $file) {
            if (strpos($file['path'], 'system/storage/') !== 0) {
                continue;
            }

            $relative = substr($file['path'], strlen('system/storage/'));
            $target = $this->storageTarget($file['path'], $storage_roots);
            $type = $this->pathType($target);

            if ($type === 'unsupported' || $type === 'directory') {
                throw new \RuntimeException('OpenCart source conflicts with a non-file storage path: ' . $relative);
            }

            if ($install && $type !== 'absent') {
                continue;
            }

            $parent = dirname($target);

            $resolved_parent = realpath($parent);
            $storage_root = rtrim($storage_roots[count($storage_roots) - 1], '/');

            if ($resolved_parent === false) {
                if (!$install) {
                    if (count($storage_roots) === 1) {
                        continue;
                    }

                    throw new \RuntimeException('OpenCart storage destination directory does not exist: ' . $parent);
                }

                if (!is_dir($storage_root) && !@mkdir($storage_root, 0755, true)) {
                    throw new \RuntimeException('Cannot create OpenCart storage root: ' . $storage_root);
                }

                $resolved_root = realpath($storage_root);

                if ($resolved_root === false || $resolved_root !== $storage_root) {
                    throw new \RuntimeException('OpenCart storage root is not a real directory: ' . $storage_root);
                }

                $relative_parent = substr($parent, strlen($storage_root) + 1);
                $current = $storage_root;

                foreach (explode('/', $relative_parent) as $component) {
                    if ($component === '') {
                        continue;
                    }

                    $current .= '/' . $component;
                    $component_type = $this->pathType($current);

                    if ($component_type === 'absent') {
                        if (!@mkdir($current, 0755)) {
                            throw new \RuntimeException('Cannot create OpenCart storage directory: ' . $current);
                        }
                    } elseif ($component_type !== 'directory') {
                        throw new \RuntimeException('OpenCart storage path conflicts with a non-directory: ' . $current);
                    }
                }

                $resolved_parent = realpath($parent);
            }

            if (!is_dir($parent) ||
                ($resolved_parent !== $storage_root && strpos($resolved_parent, $storage_root . '/') !== 0)) {
                throw new \RuntimeException('OpenCart storage destination is missing or unsafe: ' . $parent);
            }

            $plan[] = [
                'path' => $file['path'],
                'target' => $target,
                'relative' => $relative,
                'mode' => $file['mode'],
                'type' => $type,
                'hash' => $type === 'file' ? hash_file('sha256', $target) : null,
                'permissions' => $type === 'file' ? (fileperms($target) & 0777) : null,
            ];
        }

        return $plan;
    }

    private function obsoleteStorageFiles(string $source, string $new_commit, array $storage_roots): array {
        $previous_commit = $this->currentSourceSha();

        if ($previous_commit === null) {
            return ['files' => [], 'warnings' => []];
        }

        if (!$this->ensurePreviousSource($source)) {
            return ['files' => [], 'warnings' => ['Could not verify the previous OpenCart source commit; no obsolete files were removed.']];
        }

        $old_tree = $this->readGit(['ls-tree', '-r', '-z', '--full-tree', $previous_commit], 'Cannot inspect previous OpenCart source.', $source);
        $new_tree = $this->readGit(['ls-tree', '-r', '-z', '--full-tree', $new_commit], 'Cannot inspect current OpenCart source.', $source);
        $old_paths = [];

        foreach (explode("\0", rtrim($old_tree, "\0")) as $entry) {
            $separator = strpos($entry, "\t");

            if ($separator !== false) {
                $path = substr($entry, $separator + 1);

                if (strpos($path, 'system/storage/') === 0) {
                    $old_paths[substr($path, strlen('system/storage/'))] = $path;
                }
            }
        }

        foreach (explode("\0", rtrim($new_tree, "\0")) as $entry) {
            $separator = strpos($entry, "\t");

            if ($separator !== false) {
                $path = substr($entry, $separator + 1);

                if (strpos($path, 'system/storage/') === 0) {
                    unset($old_paths[substr($path, strlen('system/storage/'))]);
                }
            }
        }

        $files = [];
        $warnings = [];
        $storage_root = $storage_roots[count($storage_roots) - 1];

        foreach ($old_paths as $relative => $source_path) {
            if ($relative === '' || strpos('/' . $relative . '/', '/../') !== false) {
                continue;
            }

            $target = rtrim($storage_root, '/') . '/' . $relative;
            $stat = @lstat($target);

            if ($stat === false) {
                continue;
            }

            $old_blob = $this->sourceBlob($source, $previous_commit, $source_path);
            $current = ($stat['mode'] & 0170000) === 0100000 ? @file_get_contents($target) : false;

            if ($old_blob !== null && is_string($current) && hash_equals(hash('sha256', $old_blob), hash('sha256', $current))) {
                $files[] = ['target' => $target, 'relative' => $relative];
            } else {
                $warnings[] = 'Kept locally changed obsolete OpenCart storage file: ' . $relative;
            }
        }

        return ['files' => $files, 'warnings' => $warnings];
    }

    private function publishStorageFiles(string $source, array $plan): array {
        $external = [];

        foreach ($plan as $entry) {
            $this->recheckTarget($entry);
            $temporary = tempnam(dirname($entry['target']), '.oc-deployer-');

            if ($temporary === false) {
                throw new \RuntimeException('Cannot prepare an external storage file: ' . $entry['relative']);
            }

            try {
                $source_path = $source . '/' . $entry['path'];
                $expected_hash = hash_file('sha256', $source_path);
                $expected_mode = $entry['mode'] === '100755' ? 0755 : 0644;

                if ($expected_hash === false || !copy($source_path, $temporary) || !chmod($temporary, $expected_mode) ||
                    hash_file('sha256', $temporary) !== $expected_hash) {
                    throw new \RuntimeException('Cannot verify OpenCart storage file: ' . $entry['relative']);
                }

                $this->recheckTarget($entry);

                if (!rename($temporary, $entry['target'])) {
                    throw new \RuntimeException('Cannot publish OpenCart storage file: ' . $entry['relative']);
                }

                $contents = @file_get_contents($entry['target']);

                if ($contents === false) {
                    throw new \RuntimeException('Cannot verify published OpenCart storage file: ' . $entry['relative']);
                }

                $external[$entry['relative']] = $contents;
            } finally {
                if (file_exists($temporary)) {
                    unlink($temporary);
                }
            }
        }

        return $external;
    }

    private function applyExternalSnapshot(array $files, array $managed_paths): void {
        if ($files === [] && $managed_paths === []) {
            return;
        }

        foreach (array_unique(array_merge(array_keys($managed_paths), array_keys($files))) as $relative) {
            $path = $this->externalPath($relative);

            if (!array_key_exists($relative, $files)) {
                if (is_file($path) && !@unlink($path)) {
                    throw new \RuntimeException('Cannot remove external storage file created after the selected snapshot: ' . $relative);
                }

                continue;
            }

            $parent = dirname($path);

            if (!is_dir($parent)) {
                throw new \RuntimeException('External storage directory is missing during Restore: ' . $parent);
            }

            $temporary = @tempnam($parent, '.oc-deployer-restore-');

            if ($temporary === false) {
                throw new \RuntimeException('Cannot prepare external storage Restore: ' . $relative);
            }

            try {
                if (file_put_contents($temporary, $files[$relative]) !== strlen($files[$relative]) ||
                    !@chmod($temporary, 0644) || !@rename($temporary, $path)) {
                    throw new \RuntimeException('Cannot restore external storage file: ' . $relative);
                }
            } finally {
                if (file_exists($temporary)) {
                    @unlink($temporary);
                }
            }
        }
    }

    private function externalManagedPaths(array $source_files): array {
        $paths = [];

        foreach ($source_files as $file) {
            if (strpos($file['path'], 'system/storage/') === 0) {
                $relative = substr($file['path'], strlen('system/storage/'));

                if ($relative !== '' && strpos('/' . $relative . '/', '/../') === false) {
                    $paths[$relative] = true;
                }
            }
        }

        return $paths;
    }

    private function captureStorageState(array $paths, array $storage_roots): array {
        $result = [];
        $storage_root = rtrim($storage_roots[count($storage_roots) - 1], '/');

        foreach (array_keys($paths) as $relative) {
            if ($relative === '' || strpos('/' . $relative . '/', '/../') !== false) {
                continue;
            }

            $contents = @file_get_contents($storage_root . '/' . $relative);
            $result[$relative] = $contents === false ? null : $contents;
        }

        return $result;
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
            $target = $entry['target'] ?? ($this->root . '/' . $entry['path']);

            if (strpos($entry['path'], 'system/storage/') === 0) {
                if (!is_dir(dirname($target))) {
                    throw new \RuntimeException('OpenCart storage destination directory does not exist: ' . dirname($target));
                }
            } else {
                $this->ensureParentDirectories($entry['path']);
            }

            $this->recheckTarget($entry);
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
            $storage_roots = $this->storageRoots();
            $source_files = $this->sourceFiles($source);
            $storage_plan = $this->storagePlan($source_files, $storage_roots, true);
            $plan = $this->publicationPlan($source, true, false, $storage_roots);
            $plan = array_values(array_filter($plan, static function (array $entry): bool {
                return strpos($entry['path'], 'system/storage/') !== 0;
            }));
            $this->publishFiles($source, $plan);
            $external_files = $this->publishStorageFiles($source, $storage_plan);
            $this->initializeRepository();
            $snapshot = $this->recordSnapshot(
                'Install OpenCart from GitHub', null, $source_commit,
                $version_metadata,
                $this->hasExternalStorage($storage_roots) ? $external_files : [],
                $this->hasExternalStorage($storage_roots) ? $storage_roots[count($storage_roots) - 1] : null
            );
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

            $storage_roots = $this->storageRoots();
            $this->recordSnapshot('Automatic snapshot before OpenCart Reinstall', $backup_tag);
            $this->clearForReinstall($storage_roots);
            $storage_plan = $this->storagePlan($this->sourceFiles($source), $storage_roots, false);
            $plan = $this->publicationPlan($source, true, true, $storage_roots);
            $plan = array_values(array_filter($plan, static function (array $entry): bool {
                return strpos($entry['path'], 'system/storage/') !== 0;
            }));
            $this->publishFiles($source, $plan);
            $external_files = $this->publishStorageFiles($source, $storage_plan);
            $this->recordSnapshot(
                'Reinstall OpenCart from GitHub ' . self::INSTALL_BRANCH,
                null,
                $source_commit,
                $version_metadata,
                $this->hasExternalStorage($storage_roots) ? $external_files : [],
                $this->hasExternalStorage($storage_roots) ? $storage_roots[count($storage_roots) - 1] : null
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
            $source = $this->sourceCheckout();
            $source_commit = trim($this->readGit(['rev-parse', '--verify', 'HEAD^{commit}'], 'Downloaded OpenCart source has no commit.', $source));
            $version_metadata = $this->versionMetadataForSource($source, $source_commit);
            $storage_roots = $this->storageRoots();
            $source_files = $this->sourceFiles($source);
            $managed_paths = $this->externalManagedPaths($source_files);
            $previous_source = $this->currentSourceSha();

            if ($previous_source !== null) {
                if ($this->ensurePreviousSource($source)) {
                    $previous_tree = $this->readGit(['ls-tree', '-r', '-z', '--full-tree', $previous_source],
                        'Cannot inspect previous OpenCart source.', $source);

                    foreach (explode("\0", rtrim($previous_tree, "\0")) as $entry) {
                        $separator = strpos($entry, "\t");

                        if ($separator !== false) {
                            $path = substr($entry, $separator + 1);

                            if (strpos($path, 'system/storage/') === 0) {
                                $managed_paths[substr($path, strlen('system/storage/'))] = true;
                            }
                        }
                    }
                }
            }

            $obsolete = $this->obsoleteSourceFiles($source, $source_commit);
            $obsolete_storage = $this->obsoleteStorageFiles($source, $source_commit, $storage_roots);
            $backup_tag = $this->automaticTag('update');
            $backup = $this->recordSnapshot('Automatic snapshot before OpenCart update', $backup_tag);
            $plan = $this->publicationPlan($source, false, false, $storage_roots);
            $storage_plan = $this->storagePlan($source_files, $storage_roots, false);
            $plan = array_values(array_filter($plan, static function (array $entry): bool {
                return strpos($entry['path'], 'system/storage/') !== 0;
            }));
            $this->publishFiles($source, $plan);
            $external_files = $this->publishStorageFiles($source, $storage_plan);

            foreach ($obsolete['files'] as $path) {
                if (!@unlink($this->root . '/' . $path)) {
                    throw new \RuntimeException('Cannot remove obsolete OpenCart file: ' . $path);
                }
            }

            foreach ($obsolete_storage['files'] as $entry) {
                if (!@unlink($entry['target'])) {
                    throw new \RuntimeException('Cannot remove obsolete OpenCart storage file: ' . $entry['relative']);
                }
            }

            $external_files = $this->captureStorageState($managed_paths, $storage_roots);
            $updated = $this->recordSnapshot(
                'Update OpenCart from GitHub ' . $source_commit,
                null,
                $source_commit,
                $version_metadata,
                $this->hasExternalStorage($storage_roots) ? $external_files : [],
                $this->hasExternalStorage($storage_roots) ? $storage_roots[count($storage_roots) - 1] : null
            );
            $this->writeVersionJson($version_metadata['version_json']);

            return [
                'message' => 'PASS Updated shop files from GitHub ' . $source_commit . ' and saved recovery tag ' . $backup_tag . '.' .
                    (($obsolete['warnings'] + $obsolete_storage['warnings']) === [] ? '' : ' ' .
                        implode(' ', $obsolete['warnings'] + $obsolete_storage['warnings'])),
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
            $metadata = $this->snapshotMetadataForHead();

            if ($metadata['external_files_known'] && $metadata['external_files'] !== []) {
                $storage_roots = $this->storageRoots();

                if ($metadata['external_storage_root'] !== $storage_roots[count($storage_roots) - 1]) {
                    throw new \RuntimeException('External storage path differs from the current snapshot; Backup was not started.');
                }
            }

            $external_files = $this->captureExternalFiles($metadata['external_files'] ?? []);
            $snapshot = $this->recordSnapshot(
                'User backup ' . $tag,
                $tag,
                null,
                null,
                $external_files,
                $metadata['external_storage_root']
            );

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
        $safety_metadata = null;

        try {
            $this->ensureRepository();
            $tag = $this->validateTag($tag);
            $target = trim($this->readGit(
                ['rev-parse', '--verify', 'refs/tags/' . $tag . '^{commit}'],
                'Selected local snapshot tag does not exist: ' . $tag
            ));
            $target_metadata = $this->snapshotMetadataForCommit($target);

            if ($target_metadata['external_files_known'] && $target_metadata['external_files'] !== []) {
                $storage_roots = $this->storageRoots();

                if ($target_metadata['external_storage_root'] !== $storage_roots[count($storage_roots) - 1]) {
                    throw new \RuntimeException('External storage path differs from the selected snapshot; Restore was not started.');
                }
            }

            $safety_tag = $this->automaticTag('restore');
            $safety_snapshot = $this->recordSnapshot('Automatic snapshot before restoring ' . $tag, $safety_tag);
            $safety_metadata = $this->snapshotMetadataForCommit($safety_snapshot['commit']);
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

            $current_managed = $safety_metadata['external_files'];

            if ($deployer_copy !== null && (!copy($deployer_copy, $deployer_path) || !chmod($deployer_path, $deployer_permissions))) {
                throw new \RuntimeException('Snapshot restored, but the active deployer file could not be preserved. Safety tag: ' . $safety_tag);
            }

            $this->recordSnapshot(
                'Restore local shop snapshot ' . $tag,
                null,
                $target_metadata['source_sha'],
                ['version_json' => $target_metadata['version_json']],
                $target_metadata['external_files']
            );

            if ($target_metadata['external_files_known']) {
                $this->applyExternalSnapshot($target_metadata['external_files'], $current_managed);
            }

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

            if ($checkout_completed && is_array($safety_metadata)) {
                try {
                    $this->applyExternalSnapshot($safety_metadata['external_files'], $target_metadata['external_files'] ?? []);
                } catch (\RuntimeException $storage_error) {
                    throw new \RuntimeException(
                        $exception->getMessage() . ' External storage could not be restored; use the recovery tag. ' .
                        $storage_error->getMessage()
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
