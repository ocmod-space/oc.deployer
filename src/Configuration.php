<?php
namespace OcDeployer;

const PASSWORD = '';

final class Configuration {
    public static function load(string $document_root): array {
        $root = realpath($document_root);

        if ($root === false || !is_dir($root)) {
            throw new \RuntimeException('Invalid installation directory.');
        }

        $state = getenv('OC_DEPLOYER_STATE_DIR');

        if ($state === false || $state === '') {
            $http_root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
            $base = $http_root !== false ? dirname($http_root) : dirname($root);
            $state = $base . '/.opencart-deployer-' . substr(hash('sha256', $root), 0, 16);

            if (!file_exists($state) && !is_link($state) && !@mkdir($state, 0700)) {
                $state = rtrim(sys_get_temp_dir(), '/') . '/.opencart-deployer-' . substr(hash('sha256', $root), 0, 16);
            }
        }

        if (!is_string($state) || $state === '' || $state[0] !== '/' || strpos($state, "\0") !== false) {
            throw new \RuntimeException('Deployer state path must be an absolute local path.');
        }

        if (!file_exists($state) && !is_link($state) && !@mkdir($state, 0700)) {
            throw new \RuntimeException('Cannot create private deployer state outside the shop. Set OC_DEPLOYER_STATE_DIR to a writable private path.');
        }

        $resolved = realpath($state);
        $permissions = $resolved === false ? false : fileperms($resolved);
        $http_root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');

        if (
            $resolved === false || !is_dir($resolved) || is_link($state) ||
            rtrim($state, '/') !== $resolved || $permissions === false || ($permissions & 0077) !== 0 ||
            ($permissions & 0700) !== 0700 || !is_readable($resolved) || !is_writable($resolved) ||
            self::overlaps($resolved, $root) || ($http_root !== false && self::overlaps($resolved, $http_root))
        ) {
            throw new \RuntimeException('Deployer state must be a writable private directory outside the shop and HTTP document root.');
        }

        return ['state_dir' => $resolved];
    }

    private static function overlaps(string $left, string $right): bool {
        return $left === $right || strpos($left, rtrim($right, '/') . '/') === 0 ||
            strpos($right, rtrim($left, '/') . '/') === 0;
    }
}
