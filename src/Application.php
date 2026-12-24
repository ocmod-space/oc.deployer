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
            echo "oc.deployer\nInstall, update, clean and restore OpenCart files with local Git snapshots.\nUsage: php " .
                $deployer_name . " --help | status | install | clean --confirm | attach <tag> | update | backup <tag> | backups | restore <tag>\n";

            return 0;
        }

        if ($args === ['status']) {
            try {
                return (new GitDiagnostics(__DIR__, basename(self::activeDeployerPath())))->report();
            } catch (\RuntimeException $error) {
                fwrite(STDERR, 'FAIL ' . $error->getMessage() . "\n");

                return 1;
            }
        }

        if ($args === ['install'] || $args === ['update'] || $args === ['clean', '--confirm'] ||
            (count($args) === 2 && in_array($args[0], ['attach', 'backup', 'restore'], true))) {
            try {
                $deployer = self::deployer();

                if ($args[0] === 'install') {
                    $result = $deployer->install(__DIR__, self::activeDeployerPath(), true);
                } elseif ($args[0] === 'update') {
                    $result = $deployer->update();
                } elseif ($args[0] === 'clean') {
                    $result = $deployer->clean();
                } elseif ($args[0] === 'attach') {
                    $result = $deployer->attach($args[1]);
                } elseif ($args[0] === 'backup') {
                    $result = $deployer->backup($args[1]);
                } else {
                    $result = $deployer->restore($args[1]);
                }

                echo $result['message'], "\n";

                if (isset($result['backup']) && $result['backup'] !== null) {
                    echo 'Recovery tag: ', $result['backup'], "\n";
                }

                return 0;
            } catch (\RuntimeException $error) {
                fwrite(STDERR, 'FAIL ' . $error->getMessage() . "\n");

                return 1;
            }
        }

        if ($args === ['backups']) {
            try {
                $backups = self::deployer()->backups();

                if ($backups === []) {
                    echo "No local backup tags are available.\n";

                    return 0;
                }

                foreach ($backups as $backup) {
                    echo $backup['tag'], '  ', $backup['created_at'], '  ', $backup['commit'], "\n";
                }

                return 0;
            } catch (\RuntimeException $error) {
                fwrite(STDERR, 'FAIL ' . $error->getMessage() . "\n");

                return 1;
            }
        }

        fwrite(STDERR, "Unknown or missing command. Use --help.\n");

        return 2;
    }

    private static function deployer(): GitDeployer {
        $configuration = Configuration::load(__DIR__);

        return new GitDeployer(__DIR__, $configuration['state_dir'], false, null, basename(self::activeDeployerPath()));
    }

    private static function activeDeployerPath(): string {
        $resolved = realpath(__FILE__);

        return $resolved === false ? __FILE__ : $resolved;
    }
}
