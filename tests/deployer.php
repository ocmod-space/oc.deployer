<?php
require dirname(__DIR__) . '/src/GitDeployer.php';

use OcDeployer\GitDeployer;

function require_test(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function git(string $directory, array $arguments, bool $allow_file = true): string {
    $command = array_merge(['git', '--no-pager', '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid'], $arguments);
    $environment = [
        'PATH' => getenv('PATH') ?: '/usr/bin:/bin',
        'LC_ALL' => 'C',
        'HOME' => '/dev/null',
        'GIT_CONFIG_NOSYSTEM' => '1',
        'GIT_CONFIG_GLOBAL' => '/dev/null',
        'GIT_ALLOW_PROTOCOL' => $allow_file ? 'https:file' : 'https',
    ];
    $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $directory, $environment);

    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start fixture Git.');
    }

    $output = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);

    if ($code !== 0) {
        throw new RuntimeException('Fixture Git failed: ' . implode(' ', $arguments) . ' ' . $error);
    }

    return trim((string)$output);
}

function snapshot(string $root): array {
    $result = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $entry) {
        $relative = substr($entry->getPathname(), strlen($root) + 1);

        if ($relative === '.git' || strpos($relative, '.git/') === 0) {
            continue;
        }

        $result[$relative] = $entry->isDir() ? ['dir'] : ['file', file_get_contents($entry->getPathname())];
    }

    ksort($result);

    return $result;
}

function version_note(string $root, string $commit): array {
    $note = json_decode(git($root, ['notes', '--ref=refs/notes/oc.deployer/source', 'show', $commit]), true);

    if (!is_array($note) || ($note['schema'] ?? null) !== 1 || !array_key_exists('version_json_base64', $note)) {
        throw new RuntimeException('Snapshot metadata note is missing or invalid.');
    }

    $note['version_json'] = $note['version_json_base64'] === null
        ? null
        : base64_decode($note['version_json_base64'], true);

    return $note;
}

$temporary = sys_get_temp_dir() . '/oc-deployer-local-' . bin2hex(random_bytes(8));
$remote = $temporary . '/source.git';
$seed = $temporary . '/source-seed';
$install_root = $temporary . '/installed-shop';
$install_state = $temporary . '/install-state';
$external_storage = $temporary . '/external-storage';
$attach_root = $temporary . '/attached-shop';
$attach_state = $temporary . '/attach-state';
$deployer_file = $argv[1] ?? dirname(__DIR__) . '/dist/oc.deployer.php';

try {
    mkdir($temporary, 0700);
    mkdir($seed, 0700);
    mkdir($install_root, 0700);
    mkdir($install_state, 0700);
    mkdir($external_storage . '/vendor/core', 0700, true);
    mkdir($external_storage . '/catalog/view', 0700, true);
    mkdir($attach_root, 0700);
    mkdir($attach_state, 0700);
    git($temporary, ['init', '--bare', '--initial-branch=3.x', $remote]);
    git($seed, ['init', '--initial-branch=3.x']);
    mkdir($seed . '/admin', 0700);
    mkdir($seed . '/catalog/controller/common', 0700, true);
    mkdir($seed . '/system', 0700);
    mkdir($seed . '/install', 0700);
    mkdir($seed . '/system/storage/vendor/core', 0700, true);
    mkdir($seed . '/system/storage/catalog/view', 0700, true);
    mkdir($seed . '/system/storage/session', 0700, true);
    file_put_contents($seed . '/system/storage/vendor/core/obsolete.php', "<?php // old core\n");
    file_put_contents($seed . '/system/storage/catalog/view/core.php', "<?php // core view v1\n");
    file_put_contents($seed . '/system/storage/session/.htaccess', "Deny from all\n");
    file_put_contents($seed . '/system/storage/session/index.html', "<html></html>\n");
    file_put_contents($seed . '/.gitignore', ".runtime/\n");
    file_put_contents($seed . '/index.php', "<?php define('VERSION', '3.0.3.8'); echo 'OpenCart v1';\n");
    file_put_contents($seed . '/admin/index.php', "<?php // admin\n");
    file_put_contents($seed . '/catalog/controller/common/home.php', "<?php // home\n");
    file_put_contents($seed . '/system/startup.php', "<?php // core v1\n");
    file_put_contents($seed . '/install/index.php', "<?php // installer v1\n");
    file_put_contents($seed . '/admin/config.php', "<?php define('DIR_STORAGE', DIR_SYSTEM . 'storage/'); define('DIR_APPLICATION', DIR_OPENCART . 'admin/');\n");
    git($seed, ['add', '.']);
    git($seed, ['commit', '-m', 'Upstream v1']);
    git($seed, ['remote', 'add', 'origin', 'file://' . $remote]);
    git($seed, ['push', '-u', 'origin', '3.x']);

    $internal_install_root = $temporary . '/internal-install-shop';
    $internal_install_state = $temporary . '/internal-install-state';
    mkdir($internal_install_root, 0700);
    mkdir($internal_install_state, 0700);
    copy($deployer_file, $internal_install_root . '/deployer.php');
    $internal_installer = new GitDeployer(
        $internal_install_root, $internal_install_state, true, 'file://' . $remote, 'deployer.php'
    );
    $internal_installer->install($internal_install_root, $internal_install_root . '/deployer.php', true);
    require_test(file_get_contents($internal_install_root . '/system/storage/session/.htaccess') === "Deny from all\n" &&
        file_get_contents($internal_install_root . '/system/storage/session/index.html') === "<html></html>\n",
        'Install without a shop configuration omitted files from system/storage/session/.');

    mkdir($install_root . '/.well-known', 0700);
    mkdir($install_root . '/odmin', 0700);
    file_put_contents($install_root . '/config.php', "<?php define('DIR_SYSTEM', '" . $install_root . "/system/'); define('DIR_STORAGE', '" . $external_storage . "/'); define('DIR_APPLICATION', '" . $install_root . "/odmin/');\n");
    file_put_contents($install_root . '/odmin/config.php', "<?php define('DIR_STORAGE', '" . $external_storage . "/');\n");
    file_put_contents($external_storage . '/user-data.json', '{"keep":true}');
    file_put_contents($install_root . '/.well-known/host.txt', 'keep hosting file');
    copy($deployer_file, $install_root . '/oc.deployer.php');
    $installer = new GitDeployer($install_root, $install_state, true, 'file://' . $remote, 'oc.deployer.php');
    $installed = $installer->install($install_root, $install_root . '/oc.deployer.php', true);
    require_test(strpos($installed['message'], 'PASS Installed OpenCart 3.x') === 0, 'Install did not publish OpenCart.');
    require_test(is_file($install_root . '/install/index.php'), 'Install omitted the upstream installer directory.');
    require_test(file_get_contents($external_storage . '/vendor/core/obsolete.php') === "<?php // old core\n" &&
        file_get_contents($external_storage . '/user-data.json') === '{"keep":true}',
        'Install did not publish external storage core files or preserve user data.');
    require_test(file_get_contents($install_root . '/.well-known/host.txt') === 'keep hosting file',
        'Install changed an unrelated hosting file.');
    require_test(git($install_root, ['remote']) === '', 'Install kept a remote in the shop Git history.');
    $installed_note = version_note($install_root, git($install_root, ['rev-parse', 'HEAD']));
    require_test($installed_note['source_sha'] === git($seed, ['rev-parse', 'HEAD']) &&
        is_string($installed_note['version_json']), 'Install did not store version metadata with the local snapshot.');
    require_test(json_decode(file_get_contents($install_root . '/version.json'), true) === [
        'version' => '3.0.3.8', 'repository' => 'ocmod-space/opencart', 'branch' => '3.x',
        'commit' => git($seed, ['rev-parse', 'HEAD']),
    ], 'Install wrote incorrect version.json metadata.');
    require_test(git($install_root, ['ls-files', 'version.json']) === '',
        'Install tracked version.json in the shop Git tree.');
    require_test($installer->status()['changes'] === [],
        'The intentionally untracked version.json appeared as an unsaved shop change.');
    $install_index = file_get_contents($install_root . '/.git/index');
    $install_head = git($install_root, ['rev-parse', 'HEAD']);
    require_test($installer->sourceUpdateStatus() === 'PASS Up to date', 'Installed source was not reported up to date.');
    require_test(file_get_contents($install_root . '/.git/index') === $install_index &&
        git($install_root, ['rev-parse', 'HEAD']) === $install_head,
        'Update availability check modified the local shop Git state.');

    $installed_update = $installer->update();
    require_test(strpos($installed_update['message'], 'PASS Updated shop files from GitHub') === 0,
        'Update did not use the GitHub source independently of local history.');
    require_test(git($install_root, ['remote']) === '', 'Update added a remote to local shop history.');
    file_put_contents($external_storage . '/vendor/core/obsolete.php', "<?php // local modification\n");

    mkdir($attach_root . '/admin', 0700);
    mkdir($attach_root . '/system', 0700);
    mkdir($attach_root . '/admin-hidden', 0700);
    mkdir($attach_root . '/install', 0700);
    mkdir($attach_root . '/catalog/controller/extension/payment', 0700, true);
    mkdir($attach_root . '/catalog/view/theme/custom/template/extension/module', 0700, true);
    mkdir($attach_root . '/.runtime', 0700);
    file_put_contents($attach_root . '/.gitignore', ".runtime/\n");
    file_put_contents($attach_root . '/index.php', "<?php echo 'custom shop';\n");
    file_put_contents($attach_root . '/admin/index.php', "<?php // local admin\n");
    file_put_contents($attach_root . '/system/startup.php', "<?php // custom core\n");
    file_put_contents($attach_root . '/install/index.php', "<?php // installer from installed shop\n");
    file_put_contents($attach_root . '/config.php', "<?php // live configuration\n");
    file_put_contents($attach_root . '/admin/config.php', "<?php // admin configuration\n");
    file_put_contents($attach_root . '/catalog/controller/extension/payment/vendor.php', "<?php // vendor module\n");
    file_put_contents($attach_root . '/catalog/view/theme/custom/template/extension/module/vendor.twig', '{{ custom theme }}');
    file_put_contents($attach_root . '/.runtime/ignored-data.bin', 'ignored shop data');
    copy($deployer_file, $attach_root . '/oc.deployer.php');
    $before_attach = snapshot($attach_root);
    $attacher = new GitDeployer($attach_root, $attach_state, true, 'file://' . $remote, 'oc.deployer.php');
    $attached = $attacher->attach('my-installed-3.0.3.8');
    require_test(strpos($attached['message'], 'PASS Attached current shop state') === 0,
        'Attach did not save the actual shop state.');
    require_test(snapshot($attach_root) === $before_attach, 'Attach changed shop files.');
    require_test(git($attach_root, ['remote']) === '', 'Attach configured a remote in local shop history.');
    require_test(git($attach_root, ['rev-parse', 'refs/tags/my-installed-3.0.3.8^{commit}']) === $attached['commit'],
        'Attach tag does not identify the actual shop snapshot.');
    require_test(git($attach_root, ['cat-file', '-p', 'my-installed-3.0.3.8:.runtime/ignored-data.bin']) === 'ignored shop data',
        'Attach omitted ignored user files from its complete snapshot.');
    require_test($attacher->sourceUpdateStatus() === 'Source revision unknown',
        'Attach assigned a source revision to a user-provided baseline.');
    require_test(git($attach_root, ['cat-file', '-p', 'my-installed-3.0.3.8:catalog/view/theme/custom/template/extension/module/vendor.twig']) ===
        '{{ custom theme }}', 'Attach omitted a third-party theme from its complete snapshot.');

    file_put_contents($attach_root . '/system/startup.php', "<?php // local changes before update\n");
    file_put_contents($attach_root . '/config.php', "<?php // current live configuration\n");
    file_put_contents($attach_root . '/.runtime/ignored-data.bin', 'runtime before update');
    file_put_contents($attach_root . '/retired-local-file.php', 'retain files missing from GitHub source');
    unlink($attach_root . '/install/index.php');
    rmdir($attach_root . '/install');

    file_put_contents($seed . '/system/startup.php', "<?php // GitHub core v2\n");
    file_put_contents($seed . '/system/storage/catalog/view/core.php', "<?php // core view v2\n");
    unlink($seed . '/system/storage/vendor/core/obsolete.php');
    file_put_contents($seed . '/install/index.php', "<?php // installer v2\n");
    git($seed, ['add', '-A', 'system/startup.php', 'install/index.php', 'system/storage']);
    git($seed, ['commit', '-m', 'Upstream v2']);
    git($seed, ['push', 'origin', '3.x']);
    require_test($installer->sourceUpdateStatus() === 'WARN Update available',
        'Shop status did not detect a newer source revision after Install.');

    $updated = $attacher->update();
    require_test(strpos($updated['message'], 'PASS Updated shop files from GitHub') === 0,
        'Update did not overlay the new GitHub files.');
    require_test(file_get_contents($attach_root . '/system/startup.php') === "<?php // GitHub core v2\n",
        'Update did not replace an existing corresponding core file.');
    require_test(file_get_contents($attach_root . '/config.php') === "<?php // current live configuration\n",
        'Update overwrote live configuration.');
    require_test(is_file($attach_root . '/catalog/controller/extension/payment/vendor.php'),
        'Update removed a third-party module.');
    require_test(is_file($attach_root . '/catalog/view/theme/custom/template/extension/module/vendor.twig'),
        'Update removed a third-party theme.');
    require_test(is_file($attach_root . '/retired-local-file.php'),
        'Update deleted a local file that is absent from the source tree.');
    require_test(file_get_contents($attach_root . '/.runtime/ignored-data.bin') === 'runtime before update',
        'Update changed ignored user data.');
    require_test(!file_exists($attach_root . '/install'), 'Update restored the removed install directory.');
    $automatic_core = git($attach_root, ['cat-file', '-p', $updated['backup'] . ':system/startup.php']);
    require_test($automatic_core === "<?php // local changes before update",
        'Automatic update tag does not save the pre-update file state: ' . $updated['backup'] . ' ' . $automatic_core);
    require_test(git($attach_root, ['cat-file', '-p', $updated['backup'] . ':.runtime/ignored-data.bin']) ===
        'runtime before update', 'Automatic update tag omitted ignored user data.');
    $updated_note = version_note($attach_root, $updated['commit']);
    require_test($updated_note['source_sha'] === git($seed, ['rev-parse', 'HEAD']) &&
        $updated_note['version_json'] === file_get_contents($attach_root . '/version.json'),
        'Update did not store version metadata with the local snapshot.');
    require_test(git($attach_root, ['ls-files', 'version.json']) === '', 'Update tracked version.json in the shop Git tree.');
    require_test($attacher->sourceUpdateStatus() === 'PASS Up to date', 'Updated source was not reported up to date.');
    $restored_without_version = $attacher->restore($updated['backup']);
    require_test(!file_exists($attach_root . '/version.json') && git($attach_root, ['ls-files', 'version.json']) === '',
        'Restore did not remove version.json for a snapshot created before it existed.');
    require_test($attacher->sourceUpdateStatus() === 'Source revision unknown',
        'Restore of a snapshot without version.json retained a source status.');
    $updated_again = $attacher->update();
    require_test(is_file($attach_root . '/version.json') && git($attach_root, ['ls-files', 'version.json']) === '',
        'Update after Restore did not recreate version.json as an untracked metadata file.');
    require_test($attacher->sourceUpdateStatus() === 'PASS Up to date',
        'Update after Restore did not restore the source status.');
    require_test(git($remote, ['rev-parse', 'refs/heads/3.x']) === git($seed, ['rev-parse', 'HEAD']),
        'Shop operations changed the GitHub source history.');

    $external_shop = $temporary . '/external-shop';
    $external_state = $temporary . '/external-shop-state';
    $external_shop_storage = $temporary . '/external-shop-storage';
    $external_remote = $temporary . '/external-source.git';
    $external_seed = $temporary . '/external-source-seed';
    git($temporary, ['init', '--bare', '--initial-branch=3.x', $external_remote]);
    git($temporary, ['clone', '--quiet', '--branch=3.x', $remote, $external_seed]);
    git($external_seed, ['remote', 'set-url', 'origin', 'file://' . $external_remote]);
    git($external_seed, ['push', '-u', 'origin', '3.x']);
    mkdir($external_shop, 0700);
    mkdir($external_state, 0700);
    mkdir($external_shop_storage . '/vendor/core', 0700, true);
    mkdir($external_shop_storage . '/catalog/view', 0700, true);
    file_put_contents($external_shop_storage . '/user-data.json', '{"keep":true}');
    mkdir($external_shop . '/odmin', 0700);
    file_put_contents($external_shop . '/config.php', "<?php define('DIR_SYSTEM', '" . $external_shop . "/system/'); define('DIR_STORAGE', '" . $external_shop_storage . "/'); define('DIR_APPLICATION', '" . $external_shop . "/odmin/');\n");
    file_put_contents($external_shop . '/odmin/config.php', "<?php define('DIR_STORAGE', '" . $external_shop_storage . "/');\n");
    copy($deployer_file, $external_shop . '/deployer.php');
    $external_deployer = new GitDeployer($external_shop, $external_state, true, 'file://' . $external_remote, 'deployer.php');
    $external_deployer->install($external_shop, $external_shop . '/deployer.php', true);
    require_test(file_get_contents($external_shop_storage . '/catalog/view/core.php') === "<?php // core view v2\n" &&
        file_get_contents($external_shop_storage . '/user-data.json') === '{"keep":true}',
        'Install did not publish external core storage or preserve user data.');
    file_put_contents($external_seed . '/system/storage/catalog/view/core.php', "<?php // core view v3\n");
    file_put_contents($external_seed . '/system/startup.php', "<?php // GitHub core v3\n");
    git($external_seed, ['add', '-A', 'system/startup.php', 'system/storage']);
    git($external_seed, ['commit', '-m', 'Upstream v3']);
    git($external_seed, ['push', 'origin', '3.x']);
    $external_update = $external_deployer->update();
    require_test(file_get_contents($external_shop_storage . '/catalog/view/core.php') === "<?php // core view v3\n" &&
        file_get_contents($external_shop_storage . '/user-data.json') === '{"keep":true}',
        'Update did not use the external storage path or preserve user data.');
    $external_deployer->backup('external-storage-before-restore');
    file_put_contents($external_shop_storage . '/catalog/view/core.php', 'changed after backup');
    $external_deployer->restore('external-storage-before-restore');
    require_test(file_get_contents($external_shop_storage . '/catalog/view/core.php') === "<?php // core view v3\n",
        'Backup and Restore did not restore the externally stored core file.');

    $reinstall_root = $temporary . '/reinstall-shop';
    $reinstall_state = $temporary . '/reinstall-state';
    mkdir($reinstall_root, 0700);
    mkdir($reinstall_state, 0700);
    mkdir($reinstall_root . '/system', 0700);
    mkdir($reinstall_root . '/catalog/controller/common', 0700, true);
    mkdir($reinstall_root . '/.well-known', 0700);
    mkdir($reinstall_root . '/extension/payment', 0700, true);
    file_put_contents($reinstall_root . '/index.php', "<?php define('VERSION', '3.0.3.7');\n");
    file_put_contents($reinstall_root . '/system/startup.php', "<?php // previous shop\n");
    file_put_contents($reinstall_root . '/catalog/controller/common/home.php', "<?php // previous home\n");
    file_put_contents($reinstall_root . '/config.php', "<?php // previous config\n");
    file_put_contents($reinstall_root . '/extension/payment/local.php', "<?php // local module\n");
    file_put_contents($reinstall_root . '/.well-known/host.txt', 'hosting metadata');
    file_put_contents($reinstall_root . '/.htaccess', 'hosting rules');
    file_put_contents($reinstall_root . '/robots.txt', 'hosting robots');
    copy($deployer_file, $reinstall_root . '/deployer_random_fixture.php');
    $reinstaller = new GitDeployer($reinstall_root, $reinstall_state, true, 'file://' . $remote, 'deployer_random_fixture.php');
    require_test($reinstaller->openCartVersion() === '3.0.3.7', 'OpenCart detection did not read the VERSION definition.');
    $reinstalled = $reinstaller->reinstall();
    require_test(strpos($reinstalled['message'], 'PASS Reinstalled OpenCart') === 0, 'Reinstall did not complete.');
    require_test(file_exists($reinstall_root . '/.git'), 'Reinstall without prior Git did not retain/create local Git history.');
    require_test(!file_exists($reinstall_root . '/extension/payment/local.php'), 'Reinstall retained an old shop module.');
    require_test(!file_exists($reinstall_root . '/config.php'), 'Reinstall retained the old shop configuration file.');
    require_test(file_get_contents($reinstall_root . '/index.php') === "<?php define('VERSION', '3.0.3.8'); echo 'OpenCart v1';\n",
        'Reinstall did not publish the current OpenCart source.');
    require_test(file_get_contents($reinstall_root . '/.well-known/host.txt') === 'hosting metadata',
        'Reinstall removed a hidden hosting service file.');
    require_test(file_get_contents($reinstall_root . '/.htaccess') === 'hosting rules', 'Reinstall changed .htaccess.');
    require_test(file_get_contents($reinstall_root . '/robots.txt') === 'hosting robots', 'Reinstall changed robots.txt.');
    require_test(file_get_contents($reinstall_root . '/deployer_random_fixture.php') === file_get_contents($deployer_file),
        'Reinstall changed the active deployer.');
    $reinstall_note = version_note($reinstall_root, git($reinstall_root, ['rev-parse', 'HEAD']));
    require_test($reinstall_note['source_sha'] === git($seed, ['rev-parse', 'HEAD']) &&
        $reinstall_note['version_json'] === file_get_contents($reinstall_root . '/version.json'),
        'Reinstall did not store version metadata with the local snapshot.');
    require_test(git($reinstall_root, ['ls-files', 'version.json']) === '', 'Reinstall tracked version.json in the shop Git tree.');
    $reinstaller->restore($reinstalled['backup']);
    require_test(file_get_contents($reinstall_root . '/extension/payment/local.php') === "<?php // local module\n",
        'Automatic Reinstall backup could not restore the previous shop files.');
    require_test(file_get_contents($reinstall_root . '/config.php') === "<?php // previous config\n",
        'Automatic Reinstall backup did not preserve the previous configuration.');

    $not_shop_root = $temporary . '/not-an-opencart-shop';
    $not_shop_state = $temporary . '/not-an-opencart-state';
    mkdir($not_shop_root, 0700);
    mkdir($not_shop_state, 0700);
    file_put_contents($not_shop_root . '/keep.txt', 'not an OpenCart installation');
    $not_shop = new GitDeployer($not_shop_root, $not_shop_state, true, 'file://' . $remote);

    try {
        $not_shop->reinstall();

        throw new RuntimeException('Reinstall accepted a directory without OpenCart markers.');
    } catch (RuntimeException $error) {
        require_test(strpos($error->getMessage(), 'existing OpenCart installation') !== false,
            'Reinstall returned an unexpected error for a non-OpenCart directory.');
    }

    require_test(file_get_contents($not_shop_root . '/keep.txt') === 'not an OpenCart installation' &&
        !file_exists($not_shop_root . '/.git'), 'Rejected Reinstall changed a non-OpenCart directory.');

    mkdir($attach_root . '/image/catalog', 0700, true);
    file_put_contents($attach_root . '/image/catalog/user.png', 'user image snapshot');
    $manual = $attacher->backup('before-restore');
    $backup_note = version_note($attach_root, $manual['commit']);
    require_test($backup_note['version_json'] === file_get_contents($attach_root . '/version.json'),
        'Backup did not preserve version.json metadata with its snapshot.');
    require_test(git($attach_root, ['cat-file', '-p', 'before-restore:image/catalog/user.png']) === 'user image snapshot',
        'Backup tag omitted an image file.');
    file_put_contents($attach_root . '/config.php', "<?php // changed after backup\n");
    file_put_contents($attach_root . '/catalog/controller/extension/payment/vendor.php', 'changed module');
    file_put_contents($attach_root . '/new-user-file.txt', 'remove on restore');
    $restored = $attacher->restore('before-restore');
    require_test(strpos($restored['message'], 'PASS Restored local shop snapshot before-restore') === 0,
        'Restore did not restore the selected local tag.');
    require_test(file_get_contents($attach_root . '/config.php') === "<?php // current live configuration\n",
        'Restore did not restore the saved configuration.');
    require_test(json_decode(file_get_contents($attach_root . '/version.json'), true)['commit'] ===
        git($seed, ['rev-parse', 'HEAD']), 'Restore did not restore version.json metadata from the selected snapshot.');
    require_test(file_get_contents($attach_root . '/catalog/controller/extension/payment/vendor.php') === "<?php // vendor module\n",
        'Restore did not restore the saved module.');
    require_test(!file_exists($attach_root . '/new-user-file.txt'), 'Restore did not restore the selected file set.');
    require_test(file_get_contents($attach_root . '/oc.deployer.php') === file_get_contents($deployer_file),
        'Restore changed the active deployer file.');
    require_test(!file_exists($attach_root . '/install'), 'Restore recreated the removed install directory.');
    require_test($attacher->sourceUpdateStatus() === 'PASS Up to date',
        'Restore did not restore the source SHA associated with the selected snapshot.');
    require_test(git($attach_root, ['cat-file', '-p', $restored['backup'] . ':new-user-file.txt']) === 'remove on restore',
        'Restore safety tag omitted files that were present immediately before restoration.');
    $safety_restored = $attacher->restore($restored['backup']);
    require_test(file_get_contents($attach_root . '/new-user-file.txt') === 'remove on restore',
        'The automatic pre-restore tag was not usable for reverse restoration.');
    $offline_attacher = new GitDeployer($attach_root, $attach_state, true, 'file://' . $temporary . '/missing-source.git');
    require_test($offline_attacher->sourceUpdateStatus() === 'Unable to check for updates',
        'An unavailable source did not produce the expected non-fatal update status.');
    $offline_backup = $offline_attacher->backup('offline-backup');
    $offline_attacher->restore($offline_backup['tag']);
    $previous_local_head = git($attach_root, ['rev-parse', 'HEAD']);
    git($seed, ['commit', '--allow-empty', '-m', 'Upstream source revision without file changes']);
    git($seed, ['push', 'origin', '3.x']);
    require_test($attacher->sourceUpdateStatus() === 'WARN Update available',
        'A newer source commit without file changes was not detected.');
    $empty_tree_update = $attacher->update();
    require_test($empty_tree_update['commit'] !== $previous_local_head,
        'Update did not create a local snapshot for a new source SHA with identical files.');
    require_test(version_note($attach_root, $empty_tree_update['commit'])['source_sha'] === git($seed, ['rev-parse', 'HEAD']),
        'The identical-tree source update did not persist its new SHA.');
    require_test($attacher->sourceUpdateStatus() === 'PASS Up to date',
        'Identical-tree source update was not reported up to date.');

    $backups = $attacher->backups();
    $backup_tags = array_map(static function (array $backup): string {
        return $backup['tag'];
    }, $backups);
    require_test(in_array('my-installed-3.0.3.8', $backup_tags, true) && in_array('before-restore', $backup_tags, true),
        'Local snapshot tag listing omitted user tags.');

    $conflict_root = $temporary . '/conflict-shop';
    $conflict_state = $temporary . '/conflict-state';
    mkdir($conflict_root, 0700);
    mkdir($conflict_state, 0700);
    mkdir($conflict_root . '/system/startup.php', 0700, true);
    file_put_contents($conflict_root . '/system/startup.php/local.txt', 'keep conflict');
    file_put_contents($conflict_root . '/index.php', 'existing local installation');
    file_put_contents($conflict_root . '/version.json', "{\"version\":\"old\",\"commit\":\"unchanged\"}\n");
    $version_before_failed_update = file_get_contents($conflict_root . '/version.json');
    $conflicted = new GitDeployer($conflict_root, $conflict_state, true, 'file://' . $remote);
    $conflicted->attach('conflict-base');
    $head_before_conflict = git($conflict_root, ['rev-parse', 'HEAD']);

    try {
        $conflicted->update();

        throw new RuntimeException('Update overwrote a directory at a source file path.');
    } catch (RuntimeException $error) {
        require_test(strpos($error->getMessage(), 'system/startup.php') !== false,
            'Update did not identify a real source path conflict.');
    }

    require_test(git($conflict_root, ['rev-parse', 'HEAD']) === $head_before_conflict,
        'Conflict preflight changed the local history.');
    require_test(file_get_contents($conflict_root . '/version.json') === $version_before_failed_update &&
        git($conflict_root, ['ls-files', 'version.json']) === '',
        'Failed Update changed or tracked version.json.');
    require_test(file_get_contents($conflict_root . '/system/startup.php/local.txt') === 'keep conflict',
        'Conflict preflight changed user data.');

    $lock_handle = fopen($attach_state . '/operation.lock', 'c');
    flock($lock_handle, LOCK_EX | LOCK_NB);

    try {
        $attacher->backup('locked-backup');

        throw new RuntimeException('Concurrent operation lock was not enforced.');
    } catch (RuntimeException $error) {
        require_test(strpos($error->getMessage(), 'Another deployer operation is running') !== false,
            'Unexpected concurrency lock error: ' . $error->getMessage());
    }

    flock($lock_handle, LOCK_UN);
    fclose($lock_handle);

    $clean_root = $temporary . '/clean-shop';
    $clean_state = $temporary . '/clean-state';
    $clean_storage = $temporary . '/clean-storage';
    $clean_target = $temporary . '/symlink-target';
    mkdir($clean_root, 0700);
    mkdir($clean_state, 0700);
    mkdir($clean_storage, 0700);
    mkdir($clean_target, 0700);
    file_put_contents($clean_target . '/keep.txt', 'outside symlink target');
    file_put_contents($clean_root . '/version.json', '{"version":"test"}');
    file_put_contents($clean_root . '/shop-file.txt', 'remove me');
    file_put_contents($clean_storage . '/user-data.txt', 'preserve external storage');
    file_put_contents($clean_root . '/.htaccess', 'hosting rules');
    $distribution_robots = [
        'User-agent: *', 'Disallow: /*?redirect=$', 'Disallow: /*?page=$', 'Disallow: /*&page=$',
        'Disallow: /*?sort=', 'Disallow: /*&sort=', 'Disallow: /*?order=', 'Disallow: /*&order=',
        'Disallow: /*?limit=', 'Disallow: /*&limit=', 'Disallow: /*?filter_name=', 'Disallow: /*&filter_name=',
        'Disallow: /*?filter_sub_category=', 'Disallow: /*&filter_sub_category=',
        'Disallow: /*?filter_description=', 'Disallow: /*&filter_description=',
        'Disallow: /*?filter_group=', 'Disallow: /*&filter_group=',
    ];
    file_put_contents($clean_root . '/robots.txt', implode("\n", $distribution_robots) . "\n");
    mkdir($clean_root . '/.well-known', 0700);
    file_put_contents($clean_root . '/.well-known/validation.txt', 'preserve hosting validation');
    mkdir($clean_root . '/.github/workflows', 0700, true);
    file_put_contents($clean_root . '/.github/workflows/ci.yml', 'remove distribution file');

    foreach (['.gitignore', '.htaccess.txt', '.php-cs-fixer.dist.php', '.user.ini.txt'] as $distribution_file) {
        file_put_contents($clean_root . '/' . $distribution_file, 'remove distribution file');
    }

    symlink($clean_target, $clean_root . '/linked-target');
    copy($deployer_file, $clean_root . '/deployer_any_name.php');
    git($clean_root, ['init', '--initial-branch=main']);
    file_put_contents($clean_root . '/tracked.txt', 'snapshot data');
    git($clean_root, ['add', '--all']);
    git($clean_root, ['-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid', 'commit', '-m', 'Clean fixture']);
    git($clean_root, ['tag', 'snapshot-to-remove']);
    $cleaner = new GitDeployer($clean_root, $clean_state, true, 'file://' . $remote, 'deployer_any_name.php');
    $cleaned = $cleaner->clean();
    require_test(strpos($cleaned['message'], 'PASS Cleaned shop files') === 0 &&
        !file_exists($clean_root . '/.git') && !file_exists($clean_root . '/version.json') &&
        !file_exists($clean_root . '/shop-file.txt') && file_exists($clean_root . '/deployer_any_name.php'),
        'Clean did not remove shop files and Git snapshots while preserving the active deployer: ' .
            json_encode(scandir($clean_root)) . ' ' . $cleaned['message']);
    require_test(file_get_contents($clean_root . '/.htaccess') === 'hosting rules' &&
        !file_exists($clean_root . '/robots.txt') &&
        is_file($clean_root . '/.well-known/validation.txt') &&
        !file_exists($clean_root . '/.github') && !file_exists($clean_root . '/.gitignore') &&
        !file_exists($clean_root . '/.htaccess.txt') && !file_exists($clean_root . '/.php-cs-fixer.dist.php') &&
        !file_exists($clean_root . '/.user.ini.txt') &&
        file_get_contents($clean_storage . '/user-data.txt') === 'preserve external storage' &&
        file_get_contents($clean_target . '/keep.txt') === 'outside symlink target' &&
        !file_exists($clean_root . '/linked-target'),
        'Clean changed hosting files, external storage or a symlink target.');

    foreach (['', '<?php define("DIR_STORAGE", ;'] as $index => $config_contents) {
        $invalid_config_root = $temporary . '/clean-config-' . $index;
        $invalid_config_state = $temporary . '/clean-config-state-' . $index;
        mkdir($invalid_config_root, 0700);
        mkdir($invalid_config_state, 0700);
        file_put_contents($invalid_config_root . '/config.php', $config_contents);
        file_put_contents($invalid_config_root . '/shop-file.txt', 'remove despite invalid config');
        copy($deployer_file, $invalid_config_root . '/renamed.php');
        $invalid_config_cleaner = new GitDeployer(
            $invalid_config_root, $invalid_config_state, true, 'file://' . $remote, 'renamed.php'
        );
        $invalid_config_cleaner->clean();
        require_test(!file_exists($invalid_config_root . '/config.php') &&
            !file_exists($invalid_config_root . '/shop-file.txt') && is_file($invalid_config_root . '/renamed.php'),
            'Clean was blocked by an empty or damaged config.php.');
    }

    echo "PASS Install, Attach, Update, Backup/Restore, Reinstall, Clean and data preservation.\n";
} finally {
    if (is_dir($temporary)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                @rmdir($entry->getPathname());
            } else {
                @unlink($entry->getPathname());
            }
        }

        @rmdir($temporary);
    }
}
