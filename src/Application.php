<?php
namespace OcDeployer;

final class Application {
    public static function run(): int {
        if (PHP_SAPI !== 'cli') {
            return WebApplication::run(__DIR__, self::activeDeployerPath());
        }

        $args = array_slice($_SERVER['argv'], 1);

        if ($args === ['--help']) {
            $deployer_name = basename($_SERVER['argv'][0] ?? 'oc.deployer.php');
            echo "oc.deployer\nInstall, update and rollback OpenCart with Git.\nUsage: php " . $deployer_name .
                " --help | status | check [--target <ref>] | install | update | backups | rollback <backup-id>\n";

            return 0;
        }

        $target = null;

        if (count($args) === 3 && $args[0] === 'check' && $args[1] === '--target') {
            $target = $args[2];

            if (
                !preg_match('~^[A-Za-z0-9_][A-Za-z0-9._/-]*$~D', $target) ||
                strpos($target, '..') !== false || strpos($target, '//') !== false
            ) {
                fwrite(STDERR, "Invalid target. Supply a branch, tag or commit.\n");

                return 2;
            }
        }

        if ($args === ['status'] || $args === ['check'] || $target !== null) {
            try {
                return (new GitDiagnostics(__DIR__))->report($args[0] === 'check', $target);
            } catch (\RuntimeException $error) {
                fwrite(STDERR, 'FAIL ' . $error->getMessage() . "\n");

                return 1;
            }
        }

        if ($args === ['update']) {
            try {
                $configuration = Configuration::load(__DIR__);
                $result = (new GitDeployer(__DIR__, $configuration['state_dir'], false, null, basename(self::activeDeployerPath())))->update();
                echo $result['message'], "\n";

                if ($result['backup'] !== null) {
                    echo 'Verified code backup: ', $result['backup'], "\n";
                }

                return 0;
            } catch (\RuntimeException $error) {
                fwrite(STDERR, 'FAIL ' . $error->getMessage() . "\n");

                return 1;
            }
        }

        if ($args === ['backups']) {
            try {
                $configuration = Configuration::load(__DIR__);
                $backups = (new GitDeployer(__DIR__, $configuration['state_dir'], false, null, basename(self::activeDeployerPath())))->backups();

                if ($backups === []) {
                    echo "No verified code backups are available.\n";

                    return 0;
                }

                foreach ($backups as $backup) {
                    $heads = [];

                    foreach ($backup['heads'] as $ref => $commit) {
                        if (strpos($ref, 'refs/heads/') === 0) {
                            $heads[] = $ref . '=' . $commit;
                        }
                    }

                    echo $backup['id'], '  ', $backup['created_at'], '  ', implode(' ', $heads), "\n";
                }

                return 0;
            } catch (\RuntimeException $error) {
                fwrite(STDERR, 'FAIL ' . $error->getMessage() . "\n");

                return 1;
            }
        }

        if (count($args) === 2 && $args[0] === 'rollback') {
            try {
                $configuration = Configuration::load(__DIR__);
                $result = (new GitDeployer(__DIR__, $configuration['state_dir'], false, null, basename(self::activeDeployerPath())))->rollback($args[1]);
                echo $result['message'], "\n";

                if ($result['backup'] !== null) {
                    echo 'Verified safety backup: ', $result['backup'], "\n";
                }

                return 0;
            } catch (\RuntimeException $error) {
                fwrite(STDERR, 'FAIL ' . $error->getMessage() . "\n");

                return 1;
            }
        }

        if ($args === ['install']) {
            try {
                $configuration = Configuration::load(__DIR__);
                $result = (new GitDeployer(__DIR__, $configuration['state_dir'], false, null, basename(self::activeDeployerPath())))
                    ->install(__DIR__, self::activeDeployerPath(), true);
                echo $result['message'], "\n";

                return 0;
            } catch (\RuntimeException $error) {
                fwrite(STDERR, 'FAIL ' . $error->getMessage() . "\n");

                return 1;
            }
        }

        fwrite(STDERR, "Unknown or missing command. Use --help.\n");

        return 2;
    }

    private static function activeDeployerPath(): string {
        $resolved = realpath(__FILE__);

        return $resolved === false ? __FILE__ : $resolved;
    }
}
