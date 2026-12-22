<?php
require dirname(__DIR__) . '/src/GitDeployer.php';

use OcDeployer\GitDeployer;

function run_git(string $directory, array $arguments, int $expected = 0): string {
    $command = array_merge(['git', '-c', 'user.name=Deployer test', '-c', 'user.email=deployer-test@example.invalid'], $arguments);
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory, [
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'HOME' => '/dev/null',
        'GIT_CONFIG_NOSYSTEM' => '1', 'GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_TERMINAL_PROMPT' => '0',
    ]);

    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start Git test command.');
    }

    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);

    if ($code !== $expected) {
        throw new RuntimeException('Git test command failed: ' . trim((string)$error));
    }

    return trim((string)$output);
}

function find_git_binary(): string {
    foreach (explode(PATH_SEPARATOR, getenv('PATH') ?: '/usr/bin:/bin') as $directory) {
        $candidate = rtrim($directory, '/') . '/git';

        if (is_file($candidate) && is_executable($candidate)) {
            return $candidate;
        }
    }

    throw new RuntimeException('Cannot find Git for the deployer test wrapper.');
}

function require_test(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function run_deployer_cli(string $root, string $state, array $arguments): array {
    $command = [PHP_BINARY, '-n'];

    if (!extension_loaded('json')) {
        $command = array_merge($command, ['-d', 'extension=' . (getenv('DEPLOYER_TEST_JSON_EXTENSION') ?: 'json')]);
    }

    $process = proc_open(
        array_merge($command, [$root . '/oc.deployer.php'], $arguments),
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        $root,
        ['PATH' => getenv('PATH') ?: '/usr/bin:/bin', 'OC_DEPLOYER_STATE_DIR' => $state]
    );

    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start the deployer CLI test process.');
    }

    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), (string)$stdout, (string)$stderr];
}

$temporary = sys_get_temp_dir() . '/deployer-cli-' . bin2hex(random_bytes(8));
$remote = $temporary . '/remote.git';
$seed = $temporary . '/seed';
$shop = $temporary . '/shop';
$state = $temporary . '/private-state';
$foreign = $temporary . '/foreign-worktree';
$deployer_file = $argv[1] ?? dirname(__DIR__) . '/dist/oc.deployer.php';

try {
    if (!mkdir($temporary, 0700) || !mkdir($state, 0700)) {
        throw new RuntimeException('Cannot create deployer test directories.');
    }

    run_git($temporary, ['init', '--bare', '--initial-branch=main', $remote]);
    run_git($temporary, ['init', '--initial-branch=main', $seed]);
    file_put_contents($seed . '/index.php', "<?php echo 'v1';\n");
    file_put_contents($seed . '/.gitignore', ".runtime/\n");
    mkdir($seed . '/admin', 0700);
    mkdir($seed . '/system', 0700);
    file_put_contents($seed . '/admin/index.php', "<?php echo 'admin';\n");
    file_put_contents($seed . '/system/startup.php', "<?php // startup\n");
    run_git($seed, ['add', '.gitignore', 'index.php', 'admin/index.php', 'system/startup.php']);
    run_git($seed, ['commit', '-m', 'Initial code']);
    $initial = run_git($seed, ['rev-parse', 'HEAD']);
    run_git($seed, ['remote', 'add', 'origin', 'file://' . $remote]);
    run_git($seed, ['push', '-u', 'origin', 'main']);
    run_git($seed, ['branch', '3.x']);
    run_git($seed, ['push', '-u', 'origin', '3.x']);
    run_git($temporary, ['clone', '--branch', 'main', 'file://' . $remote, $shop]);
    file_put_contents($seed . '/index.php', "<?php echo 'v2';\n");
    file_put_contents($seed . '/admin/revision.php', "<?php echo 'revision';\n");
    run_git($seed, ['add', 'index.php', 'admin/revision.php']);
    run_git($seed, ['commit', '-m', 'Update code']);
    $target = run_git($seed, ['rev-parse', 'HEAD']);
    run_git($seed, ['push', 'origin', 'main']);

    $deployer = new GitDeployer($shop, $state, true);
    mkdir($foreign, 0700);
    run_git($shop, ['config', 'core.worktree', $foreign]);

    try {
        $deployer->update();

        throw new RuntimeException('Alternate core.worktree was accepted.');
    } catch (RuntimeException $error) {
        require_test(strpos($error->getMessage(), 'worktree root does not match') !== false,
            'Unexpected core.worktree result: ' . $error->getMessage());
    }

    require_test(run_git($shop, ['rev-parse', 'HEAD']) === $initial, 'core.worktree check changed the checkout.');
    require_test(!file_exists($state . '/operation.json') && !is_dir($state . '/backups'),
        'core.worktree check began an operation or created a backup.');
    run_git($shop, ['config', '--local', '--unset', 'core.worktree']);

    $result = $deployer->update();
    require_test(strpos($result['message'], 'PASS Updated main') === 0, 'Update did not report success.');
    require_test(run_git($shop, ['rev-parse', 'HEAD']) === $target, 'Update did not publish the exact target.');
    require_test(file_get_contents($shop . '/index.php') === "<?php echo 'v2';\n", 'Updated file contents differ.');
    require_test(is_file($result['backup']), 'Verified backup bundle is missing.');
    run_git($temporary, ['clone', $result['backup'], $temporary . '/restored']);
    require_test(run_git($temporary . '/restored', ['rev-parse', 'HEAD']) === $initial, 'Bundle did not restore the previous commit.');

    $initial_backup_id = basename($result['backup'], '.bundle');
    $invalid_bundle = $state . '/backups/code-20000101T000000Z-000000000000.bundle';
    file_put_contents($invalid_bundle, 'not a Git bundle');
    chmod($invalid_bundle, 0600);
    $available_backups = $deployer->backups();
    require_test(count($available_backups) === 1 && $available_backups[0]['id'] === $initial_backup_id,
        'Backups command did not list the verified update backup.');
    require_test(isset($available_backups[0]['heads']['refs/heads/main']), 'Backup listing omitted its branch ref.');
    file_put_contents($shop . '/operator-note.txt', 'keep during rollback');
    copy($deployer_file, $shop . '/oc.deployer.php');
    chmod($shop . '/oc.deployer.php', 0600);

    [$cli_backups_code, $cli_backups_output, $cli_backups_error] = run_deployer_cli($shop, $state, ['backups']);
    require_test(
        $cli_backups_code === 0 && strpos($cli_backups_output, $initial_backup_id) !== false,
        'CLI backups did not display the verified backup: ' . trim($cli_backups_error)
    );

    $rollback_result = $deployer->rollback($initial_backup_id);
    require_test(strpos($rollback_result['message'], 'PASS Rolled back main') === 0, 'Rollback did not report success.');
    require_test(run_git($shop, ['rev-parse', 'HEAD']) === $initial, 'Rollback did not restore the selected commit.');
    require_test(run_git($shop, ['symbolic-ref', '--short', 'HEAD']) === 'main', 'Rollback changed the current branch.');
    require_test(run_git($shop, ['config', '--get', 'branch.main.remote']) === 'origin', 'Rollback changed the upstream remote.');
    require_test(run_git($shop, ['config', '--get', 'branch.main.merge']) === 'refs/heads/main', 'Rollback changed the upstream branch.');
    require_test(file_get_contents($shop . '/operator-note.txt') === 'keep during rollback',
        'Rollback changed an unrelated user file.');
    require_test(is_file($rollback_result['backup']), 'Rollback safety bundle is missing.');

    $safety_backup_id = basename($rollback_result['backup'], '.bundle');
    $available_backups = $deployer->backups();
    require_test(count($available_backups) === 2, 'Backups command did not include the rollback safety bundle.');

    file_put_contents($shop . '/admin/revision.php', 'preserve this conflicting user file');

    try {
        $deployer->rollback($safety_backup_id);

        throw new RuntimeException('Rollback overwrote a colliding user file.');
    } catch (RuntimeException $error) {
        require_test(strpos($error->getMessage(), 'conflicts with an untracked or ignored user path') !== false,
            'Unexpected rollback collision result: ' . $error->getMessage());
    }

    require_test(run_git($shop, ['rev-parse', 'HEAD']) === $initial, 'Rollback collision changed the active commit.');
    require_test(file_get_contents($shop . '/admin/revision.php') === 'preserve this conflicting user file',
        'Rollback collision changed the user file.');
    unlink($shop . '/admin/revision.php');

    $reverse_result = $deployer->rollback($safety_backup_id);
    require_test(strpos($reverse_result['message'], 'PASS Rolled back main') === 0, 'Safety bundle could not reverse rollback.');
    require_test(run_git($shop, ['rev-parse', 'HEAD']) === $target, 'Safety bundle did not restore the pre-rollback commit.');
    require_test(file_get_contents($shop . '/operator-note.txt') === 'keep during rollback',
        'Reverse rollback changed an unrelated user file.');

    $deployer->rollback($initial_backup_id);
    require_test(run_git($shop, ['rev-parse', 'HEAD']) === $initial, 'Selected backup could not be used twice.');

    $cycle_update = $deployer->update();
    require_test(strpos($cycle_update['message'], 'PASS Updated main') === 0, 'Update after rollback did not succeed.');
    require_test(run_git($shop, ['rev-parse', 'HEAD']) === $target, 'Update after rollback did not restore the upstream commit.');
    require_test(file_get_contents($shop . '/operator-note.txt') === 'keep during rollback',
        'Update after rollback changed an unrelated user file.');
    require_test(run_git($remote, ['rev-parse', 'refs/heads/main']) === $target, 'Rollback changed the remote repository history.');

    $external = $temporary . '/external-bundle';
    run_git($temporary, ['clone', '--branch', 'main', 'file://' . $remote, $external]);
    file_put_contents($external . '/bundle-only.txt', 'restored from a standalone bundle');
    run_git($external, ['add', 'bundle-only.txt']);
    run_git($external, ['commit', '-m', 'Commit available only in the bundle']);
    $external_target = run_git($external, ['rev-parse', 'HEAD']);
    $thin_bundle = $state . '/backups/code-20200101T010204Z-abcdefabcdef.bundle';
    run_git($external, ['bundle', 'create', $thin_bundle, $target . '..main']);
    chmod($thin_bundle, 0600);
    run_git($shop, ['bundle', 'verify', $thin_bundle]);
    require_test(run_git($shop, ['cat-file', '-e', $external_target . '^{commit}'], 128) === '',
        'Test precondition failed: bundle-only commit is already in the local repository.');
    $listed_backups = array_column($deployer->backups(), 'id');
    require_test(!in_array(basename($thin_bundle, '.bundle'), $listed_backups, true),
        'Backup listing accepted a bundle that depends on local objects.');

    $standalone_bundle = $state . '/backups/code-20200101T010205Z-bbbbbbbbbbbb.bundle';
    run_git($external, ['bundle', 'create', $standalone_bundle, '--all']);
    chmod($standalone_bundle, 0600);
    $bundle_contents = file_get_contents($standalone_bundle);
    $header_end = strpos($bundle_contents, "\n\n");
    $pack = substr($bundle_contents, $header_end + 2);
    $object_format = run_git($shop, ['rev-parse', '--show-object-format']);
    $pack_hash_length = strlen(hash($object_format, '', true));
    $pack_body = substr($pack, 0, -$pack_hash_length);
    $pack_body[12] = chr(ord($pack_body[12]) & 0x8f);
    $damaged_bundle = $state . '/backups/code-20200101T010207Z-dddddddddddd.bundle';
    file_put_contents($damaged_bundle, substr($bundle_contents, 0, $header_end + 2) . $pack_body .
        hash($object_format, $pack_body, true));
    chmod($damaged_bundle, 0600);
    $listed_backups = array_column($deployer->backups(), 'id');
    require_test(!in_array(basename($damaged_bundle, '.bundle'), $listed_backups, true),
        'Backup listing accepted a bundle with a corrupt pack object.');

    $standalone_result = $deployer->rollback(basename($standalone_bundle, '.bundle'));
    require_test(run_git($shop, ['rev-parse', 'HEAD']) === $external_target,
        'Rollback could not fetch a valid target commit absent from the local object database.');
    require_test(file_get_contents($shop . '/bundle-only.txt') === 'restored from a standalone bundle',
        'Rollback did not publish the bundle-only file.');
    require_test(is_file($standalone_result['backup']), 'Missing-object rollback omitted its safety bundle.');
    $deployer->rollback(basename($standalone_result['backup'], '.bundle'));
    require_test(run_git($shop, ['rev-parse', 'HEAD']) === $target,
        'Safety bundle did not reverse the missing-object rollback.');

    run_git($external, ['checkout', '-B', 'main', $target]);
    $thin_safety_bundle = $state . '/backups/code-20200101T010206Z-cccccccccccc.bundle';
    run_git($external, ['bundle', 'create', $thin_safety_bundle, $initial . '..main']);
    chmod($thin_safety_bundle, 0600);
    run_git($shop, ['bundle', 'verify', $thin_safety_bundle]);
    $completed_before_bad_safety = file_get_contents($state . '/operation.json');
    $bundles_before_bad_safety = glob($state . '/backups/code-*.bundle');
    $bin = $temporary . '/safety-test-bin';
    mkdir($bin, 0700);
    $git_binary = find_git_binary();
    $wrapper = "#!/bin/sh\n" .
        'case " $* " in *" bundle create "*) ' . escapeshellarg($git_binary) . ' "$@" || exit $?' . "\n" .
        'for argument do case "$argument" in ' . escapeshellarg($state . '/backups/') .
        '*.bundle) target="$argument";; esac; done' . "\n" .
        'cat ' . escapeshellarg($thin_safety_bundle) . ' > "$target"' . "\n" .
        "exit 0\n;; esac\n" .
        'exec ' . escapeshellarg($git_binary) . ' "$@"' . "\n";
    file_put_contents($bin . '/git', $wrapper);
    chmod($bin . '/git', 0700);
    $old_path = getenv('PATH') ?: '/usr/bin:/bin';
    putenv('PATH=' . $bin . PATH_SEPARATOR . $old_path);

    try {
        $deployer->rollback($initial_backup_id);

        throw new RuntimeException('Rollback accepted a safety bundle that depends on local objects.');
    } catch (RuntimeException $error) {
        require_test(strpos($error->getMessage(), 'standalone recovery copy') !== false,
            'Unexpected unsafe-safety-bundle result: ' . $error->getMessage());
    } finally {
        putenv('PATH=' . $old_path);
    }

    require_test(run_git($shop, ['rev-parse', 'HEAD']) === $target, 'Invalid safety bundle changed the active commit.');
    require_test(file_get_contents($state . '/operation.json') === $completed_before_bad_safety,
        'Invalid safety bundle changed the operation record.');
    require_test(glob($state . '/backups/code-*.bundle') === $bundles_before_bad_safety,
        'Failed safety bundle validation left an extra backup file.');

    $bundles_before_noop = glob($state . '/backups/*.bundle');
    $completed_before_noop = json_decode((string)file_get_contents($state . '/operation.json'), true);
    $no_update = $deployer->update();
    $bundles_after_noop = glob($state . '/backups/*.bundle');
    $completed_after_noop = json_decode((string)file_get_contents($state . '/operation.json'), true);
    require_test(strpos($no_update['message'], 'No updates available') !== false, 'No-update path was not reported.');
    require_test(count($bundles_before_noop) === count($bundles_after_noop), 'No-update path created a backup.');
    require_test($completed_after_noop === $completed_before_noop, 'No-update path changed the operation record.');

    $lock = fopen($state . '/operation.lock', 'c');

    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException('Cannot prepare deployer lock test.');
    }

    try {
        $deployer->update();

        throw new RuntimeException('Concurrent deployer operation was accepted.');
    } catch (RuntimeException $error) {
        require_test(strpos($error->getMessage(), 'Another deployer operation is running') !== false,
            'Unexpected deployer lock result: ' . $error->getMessage());
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    file_put_contents($shop . '/index.php', "<?php echo 'local change';\n");

    try {
        $deployer->update();

        throw new RuntimeException('Tracked local changes were accepted.');
    } catch (RuntimeException $error) {
        require_test(strpos($error->getMessage(), 'Tracked changes') !== false,
            'Unexpected tracked-change result: ' . $error->getMessage());
    }

    run_git($shop, ['checkout', '--', 'index.php']);

    $before = run_git($shop, ['rev-parse', 'HEAD']);
    file_put_contents($seed . '/user-data.txt', 'candidate collision');
    run_git($seed, ['add', 'user-data.txt']);
    run_git($seed, ['commit', '-m', 'Add colliding code path']);
    run_git($seed, ['push', 'origin', 'main']);
    file_put_contents($shop . '/user-data.txt', 'keep this user file');

    try {
        $deployer->update();

        throw new RuntimeException('Untracked user-file collision was accepted.');
    } catch (RuntimeException $error) {
        require_test(strpos($error->getMessage(), 'conflicts with an untracked or ignored user path') !== false,
            'Unexpected user-file collision result: ' . $error->getMessage());
    }

    require_test(file_get_contents($shop . '/user-data.txt') === 'keep this user file', 'User file was overwritten.');
    require_test(run_git($shop, ['rev-parse', 'HEAD']) === $before, 'User-file collision changed HEAD.');
    unlink($shop . '/user-data.txt');

    file_put_contents($seed . '/config.php', "<?php // protected\n");
    run_git($seed, ['add', 'config.php']);
    run_git($seed, ['commit', '-m', 'Change protected config']);
    run_git($seed, ['push', 'origin', 'main']);

    try {
        $deployer->update();
    } catch (RuntimeException $error) {
        require_test(strpos($error->getMessage(), 'protected deployer or configuration path') !== false,
            'Unexpected protected-path refusal: ' . $error->getMessage());
        require_test(run_git($shop, ['rev-parse', 'HEAD']) === $before, 'Protected-path refusal changed HEAD.');
    }

    $operation = json_decode((string)file_get_contents($state . '/operation.json'), true);
    require_test($operation['status'] === 'completed', 'Preflight refusal changed the completed operation record.');

    run_git($seed, ['rm', 'config.php']);
    run_git($seed, ['commit', '-m', 'Remove temporary config test path']);
    run_git($seed, ['push', 'origin', 'main']);
    mkdir($seed . '/.runtime', 0700);
    file_put_contents($seed . '/.runtime/generated.php', "<?php echo 'target';\n");
    run_git($seed, ['add', '-f', '.runtime/generated.php']);
    run_git($seed, ['commit', '-m', 'Add ignored target path']);
    run_git($seed, ['push', 'origin', 'main']);

    $runtime_update = $deployer->update();
    require_test(strpos($runtime_update['message'], 'PASS Updated main') === 0,
        'Could not prepare the rollback ignored-file race.');
    $runtime_rollback = $deployer->rollback(basename($runtime_update['backup'], '.bundle'));
    require_test(run_git($shop, ['rev-parse', 'HEAD']) === $before,
        'Could not prepare the rollback ignored-file race base.');
    $runtime_safety_id = basename($runtime_rollback['backup'], '.bundle');
    $rollback_bin = $temporary . '/rollback-race-bin';
    mkdir($rollback_bin, 0700);
    $rollback_ignored_directory = $shop . '/.runtime';
    $rollback_ignored_file = $rollback_ignored_directory . '/generated.php';
    $git_binary = find_git_binary();
    $rollback_wrapper = "#!/bin/sh\n" .
        'case " $* " in *" checkout "*) /bin/mkdir -p ' . escapeshellarg($rollback_ignored_directory) .
        '; printf %s ' . escapeshellarg("<?php echo 'late user';\n") . ' > ' . escapeshellarg($rollback_ignored_file) .
        ';; esac' . "\n" .
        'exec ' . escapeshellarg($git_binary) . ' "$@"' . "\n";
    file_put_contents($rollback_bin . '/git', $rollback_wrapper);
    chmod($rollback_bin . '/git', 0700);
    $old_path = getenv('PATH') ?: '/usr/bin:/bin';
    putenv('PATH=' . $rollback_bin . PATH_SEPARATOR . $old_path);

    try {
        $deployer->rollback($runtime_safety_id);

        throw new RuntimeException('Rollback overwrote an ignored file that appeared immediately before checkout.');
    } catch (RuntimeException $error) {
        require_test(strpos($error->getMessage(), 'verified safety bundle') !== false,
            'Unexpected ignored-file rollback result: ' . $error->getMessage());
    } finally {
        putenv('PATH=' . $old_path);
    }

    require_test(file_get_contents($rollback_ignored_file) === "<?php echo 'late user';\n",
        'Rollback overwrote an ignored file created at publication.');
    require_test(run_git($shop, ['rev-parse', 'HEAD']) === $before,
        'Ignored-file rollback race changed the current branch commit.');
    require_test(run_git($shop, ['symbolic-ref', '--short', 'HEAD']) === 'main',
        'Ignored-file rollback race changed the current branch.');
    require_test(run_git($shop, ['config', '--get', 'branch.main.remote']) === 'origin',
        'Ignored-file rollback race changed the upstream remote.');
    require_test(run_git($shop, ['config', '--get', 'branch.main.merge']) === 'refs/heads/main',
        'Ignored-file rollback race changed the upstream branch.');
    $rollback_operation = json_decode((string)file_get_contents($state . '/operation.json'), true);
    require_test($rollback_operation['status'] === 'started', 'Interrupted ignored-file rollback was marked completed.');
    require_test(is_file($rollback_operation['backup']), 'Ignored-file rollback lost its safety bundle.');
    unlink($state . '/operation.json');
    unlink($rollback_ignored_file);
    @rmdir($rollback_ignored_directory);

    $bin = $temporary . '/test-bin';
    mkdir($bin, 0700);
    $ignored_directory = $shop . '/.runtime';
    $ignored_file = $ignored_directory . '/generated.php';
    $git_binary = find_git_binary();
    $wrapper = "#!/bin/sh\n" .
        'case " $* " in *" merge "*) /bin/mkdir -p ' . escapeshellarg($ignored_directory) . '; printf %s ' .
        escapeshellarg("<?php echo 'user';\n") . ' > ' . escapeshellarg($ignored_file) . ';; esac' . "\n" .
        'exec ' . escapeshellarg($git_binary) . ' "$@"' . "\n";
    file_put_contents($bin . '/git', $wrapper);
    chmod($bin . '/git', 0700);
    $old_path = getenv('PATH') ?: '/usr/bin:/bin';
    putenv('PATH=' . $bin . PATH_SEPARATOR . $old_path);

    try {
        $deployer->update();

        throw new RuntimeException('Merge overwrote an ignored file that appeared after preflight.');
    } catch (RuntimeException $error) {
        require_test(strpos($error->getMessage(), 'verified recovery bundle') !== false,
            'Unexpected ignored-file merge result: ' . $error->getMessage());
    } finally {
        putenv('PATH=' . $old_path);
    }

    require_test(file_get_contents($ignored_file) === "<?php echo 'user';\n",
        'Ignored user file was overwritten by the update.');
    require_test(run_git($shop, ['rev-parse', 'HEAD']) === $before, 'Ignored-file refusal changed HEAD.');

    $operation = json_decode((string)file_get_contents($state . '/operation.json'), true);
    require_test($operation['status'] === 'started', 'Interrupted merge did not remain marked started.');
    require_test(is_file($operation['backup']), 'Interrupted merge lost its verified bundle.');
    $interrupted_head = run_git($shop, ['rev-parse', 'HEAD']);

    try {
        $deployer->rollback(basename($operation['backup'], '.bundle'));

        throw new RuntimeException('Rollback bypassed the unfinished-operation block.');
    } catch (RuntimeException $error) {
        require_test(strpos($error->getMessage(), 'earlier operation is unfinished') !== false,
            'Unexpected interrupted-operation rollback result: ' . $error->getMessage());
    }

    require_test(run_git($shop, ['rev-parse', 'HEAD']) === $interrupted_head,
        'Blocked rollback changed the interrupted checkout.');

    try {
        $deployer->update();

        throw new RuntimeException('Unfinished operation did not block a new update.');
    } catch (RuntimeException $error) {
        require_test(strpos($error->getMessage(), 'earlier operation is unfinished') !== false, 'Unexpected unfinished-operation result.');
    }

    $install_state = $temporary . '/install-state';
    $existing_destination = $temporary . '/existing-shop';
    $installed_destination = $temporary . '/installed-shop';

    if (!mkdir($install_state, 0700) || !mkdir($existing_destination, 0700)) {
        throw new RuntimeException('Cannot prepare install tests.');
    }

    file_put_contents($existing_destination . '/user-data.txt', 'keep during rejected install');
    $active_deployer_name = 'deployer_fixture_123.php';
    $installer = new GitDeployer($shop, $install_state, true, 'file://' . $remote, $active_deployer_name);

    try {
        $installer->install($existing_destination, $deployer_file);

        throw new RuntimeException('Install accepted an existing destination.');
    } catch (RuntimeException $error) {
        require_test(strpos($error->getMessage(), 'destination already exists') !== false,
            'Unexpected existing-destination result: ' . $error->getMessage());
    }

    require_test(file_get_contents($existing_destination . '/user-data.txt') === 'keep during rejected install',
        'Rejected install changed existing user data.');

    $state_conflict_destination = $install_state . '/nested-shop';

    try {
        $installer->install($state_conflict_destination, $deployer_file);

        throw new RuntimeException('Install accepted a destination inside its state directory.');
    } catch (RuntimeException $error) {
        require_test(strpos($error->getMessage(), 'state directory must be separate') !== false,
            'Unexpected state-directory overlap result: ' . $error->getMessage());
    }

    require_test(!file_exists($state_conflict_destination), 'State-directory overlap created a destination.');

    $install_result = $installer->install($installed_destination, $deployer_file);
    require_test(strpos($install_result['message'], 'PASS Installed OpenCart 3.x at ') === 0,
        'Install did not report success.');
    require_test(run_git($installed_destination, ['symbolic-ref', '--short', 'HEAD']) === '3.x',
        'Install did not attach the 3.x branch.');
    require_test(run_git($installed_destination, ['config', '--get', 'branch.3.x.remote']) === 'origin',
        'Install did not configure the upstream remote.');
    require_test(run_git($installed_destination, ['config', '--get', 'branch.3.x.merge']) === 'refs/heads/3.x',
        'Install did not configure the upstream branch.');
    require_test(hash_file('sha256', $installed_destination . '/' . $active_deployer_name) === hash_file('sha256', $deployer_file),
        'Install did not preserve the built deployer artifact.');
    require_test((fileperms($installed_destination . '/.git') & 0077) === 0,
        'Install did not keep Git metadata private.');
    require_test(is_file($install_state . '/operation.lock') && realpath($install_state) !== realpath($state),
        'Install did not use a distinct private state directory.');

    $installed_deployer = new GitDeployer($installed_destination, $install_state, true, 'file://' . $remote);
    require_test(strpos($installed_deployer->update()['message'], 'No updates available') !== false,
        'Installed checkout is not ready for update.');

    $in_place = $temporary . '/in-place-shop';
    $in_place_state = $temporary . '/in-place-state';
    $in_place_name = 'deployer_live_123.php';

    if (!mkdir($in_place, 0700) || !mkdir($in_place_state, 0700) || !copy($deployer_file, $in_place . '/' . $in_place_name)) {
        throw new RuntimeException('Cannot prepare in-place install test.');
    }

    mkdir($in_place . '/.well-known/acme-challenge', 0700, true);
    file_put_contents($in_place . '/.well-known/acme-challenge/host.txt', 'hosting validation');
    file_put_contents($in_place . '/robots.txt', 'host robots');

    $in_place_installer = new GitDeployer($in_place, $in_place_state, true, 'file://' . $remote, $in_place_name);
    $in_place_install = $in_place_installer->install($in_place, $in_place . '/' . $in_place_name, true);
    require_test(strpos($in_place_install['message'], 'PASS Installed OpenCart 3.x at ') === 0,
        'In-place install did not report success.');
    require_test(hash_file('sha256', $in_place . '/' . $in_place_name) === hash_file('sha256', $deployer_file),
        'In-place install did not preserve the arbitrary deployer filename.');
    require_test(!file_exists($in_place . '/oc.deployer.php'), 'In-place install renamed the deployer to a fixed filename.');
    require_test(run_git($in_place, ['symbolic-ref', '--short', 'HEAD']) === '3.x',
        'In-place install did not set the expected branch.');
    require_test(file_get_contents($in_place . '/.well-known/acme-challenge/host.txt') === 'hosting validation',
        'In-place install changed the hosting validation file.');
    require_test(file_get_contents($in_place . '/robots.txt') === 'host robots',
        'In-place install changed the hosting robots file.');

    $existing_repository = $in_place_installer->install($in_place, $in_place . '/' . $in_place_name, true);
    require_test(strpos($existing_repository['message'], 'Use Update') !== false,
        'Install did not direct an existing OpenCart repository to Update.');

    $conflict_root = $temporary . '/install-conflict';
    $conflict_state = $temporary . '/install-conflict-state';
    $conflict_deployer = $conflict_root . '/deployer_collision.php';
    mkdir($conflict_root, 0700);
    mkdir($conflict_state, 0700);
    copy($deployer_file, $conflict_deployer);
    file_put_contents($conflict_root . '/index.php', 'existing host index');
    mkdir($conflict_root . '/.well-known', 0700);
    file_put_contents($conflict_root . '/.well-known/keep.txt', 'unchanged');
    $conflict_installer = new GitDeployer($conflict_root, $conflict_state, true, 'file://' . $remote, 'deployer_collision.php');

    try {
        $conflict_installer->install($conflict_root, $conflict_deployer, true);

        throw new RuntimeException('Install accepted a file conflict with OpenCart.');
    } catch (RuntimeException $error) {
        require_test(strpos($error->getMessage(), 'index.php') !== false,
            'Install did not name the conflicting OpenCart path: ' . $error->getMessage());
    }

    require_test(file_get_contents($conflict_root . '/index.php') === 'existing host index',
        'Install changed an existing conflicting file.');
    require_test(file_get_contents($conflict_root . '/.well-known/keep.txt') === 'unchanged',
        'Rejected install changed an unrelated hosting file.');
    require_test(!file_exists($conflict_root . '/admin'),
        'Install published an earlier non-conflicting file before discovering the conflict.');
    require_test(!file_exists($conflict_root . '/.git'), 'Rejected install published Git metadata.');

    $user_files = [
        'config.php' => "<?php // local configuration\n",
        'admin/config.php' => "<?php // admin configuration\n",
        'system/storage/modification/vendor-module.php' => "<?php // third-party module\n",
        'catalog/controller/extension/payment/vendor.php' => "<?php // extension\n",
        'catalog/view/theme/custom/template/extension/module/vendor.twig' => '{{ custom theme }}',
        'image/catalog/operator-image.png' => 'user image bytes',
    ];

    foreach ($user_files as $path => $contents) {
        $full_path = $in_place . '/' . $path;
        $parent = dirname($full_path);

        if (!is_dir($parent) && !mkdir($parent, 0700, true) && !is_dir($parent)) {
            throw new RuntimeException('Cannot prepare a preserved user path: ' . $path);
        }

        file_put_contents($full_path, $contents);
        chmod($full_path, 0640);
    }

    file_put_contents($seed . '/index.php', "<?php echo 'v3';\n");
    run_git($seed, ['add', 'index.php']);
    run_git($seed, ['commit', '-m', 'Advance install branch']);
    run_git($seed, ['push', 'origin', 'HEAD:refs/heads/3.x']);
    $in_place_deployer = new GitDeployer($in_place, $in_place_state, true, 'file://' . $remote, $in_place_name);
    $in_place_update = $in_place_deployer->update();
    require_test(strpos($in_place_update['message'], 'PASS Updated 3.x') === 0,
        'In-place installed shop did not update.');
    $in_place_backups = $in_place_deployer->backups();
    require_test(count($in_place_backups) === 1, 'In-place update backup was not listed.');
    $in_place_rollback = $in_place_deployer->rollback($in_place_backups[0]['id']);
    require_test(strpos($in_place_rollback['message'], 'PASS Rolled back 3.x') === 0,
        'In-place update backup could not be rolled back.');
    require_test(strpos($in_place_deployer->update()['message'], 'PASS Updated 3.x') === 0,
        'In-place install → update → backups → rollback → update cycle failed.');

    foreach ($user_files as $path => $contents) {
        require_test(file_get_contents($in_place . '/' . $path) === $contents,
            'Git update or rollback changed a user file: ' . $path);
        require_test((fileperms($in_place . '/' . $path) & 0777) === 0640,
            'Git update or rollback changed user-file permissions: ' . $path);
    }

    echo "PASS CLI install, in-place install, update, backup listing, rollback, reverse update and user-data preservation.\n";
} finally {
    if (is_dir($temporary)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($temporary);
    }
}
