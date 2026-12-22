<?php
namespace OcDeployer;

final class WebApplication {
    public static function run(string $root, string $deployer_path, ?GitDeployer $service = null): int {
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header("Content-Security-Policy: default-src 'self'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");

        if (!self::isHttps()) {
            http_response_code(403);
            echo self::page('HTTPS required', '<p>Open the deployer over HTTPS. Forwarded protocol headers are not trusted.</p>');

            return 0;
        }

        if (!self::authorized()) {
            http_response_code(401);
            header('WWW-Authenticate: Basic realm="oc.deployer", charset="UTF-8"');
            echo self::page('Authorization required', '<p>Supply the configured deployer password in the browser prompt.</p>');

            return 0;
        }

        try {
            $configuration = Configuration::load($root);
            $view = isset($_GET['view']) && is_string($_GET['view']) ? $_GET['view'] : 'status';

            if (!in_array($view, ['status', 'check', 'backups'], true)) {
                $view = 'status';
            }

            $target = null;

            if ($view === 'check' && isset($_GET['target']) && is_string($_GET['target']) && $_GET['target'] !== '') {
                $target = $_GET['target'];

                if (!preg_match('~^[A-Za-z0-9_][A-Za-z0-9._/-]*$~D', $target) ||
                    strpos($target, '..') !== false || strpos($target, '//') !== false) {
                    throw new \RuntimeException('Invalid target. Supply a branch, tag or commit.');
                }
            }

            $token = self::csrfToken();
            $message = null;
            $error = null;

            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
                $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';

                if (!in_array($action, ['install', 'update', 'rollback'], true)) {
                    throw new \RuntimeException('Unsupported operation.');
                }

                if (!isset($_POST['confirm']) || $_POST['confirm'] !== 'yes') {
                    throw new \RuntimeException('Confirm the operation before continuing.');
                }

                $deployer = $service ?? new GitDeployer($root, $configuration['state_dir'], false, null, basename($deployer_path));

                if ($action === 'install') {
                    $message = $deployer->install($root, $deployer_path, true)['message'];
                } elseif ($action === 'update') {
                    $message = $deployer->update()['message'];
                } else {
                    $backup_id = isset($_POST['backup_id']) && is_string($_POST['backup_id']) ? $_POST['backup_id'] : '';
                    $message = $deployer->rollback($backup_id)['message'];
                }

                $token = bin2hex(random_bytes(32));
                self::setCsrfCookie($token);
            }

            echo self::dashboard($root, $configuration, $deployer_path, $view, $target, $token, $message, $error, $service);
        } catch (\RuntimeException $exception) {
            http_response_code(400);
            echo self::page('Deployer error', '<p class="error">' . self::escape($exception->getMessage()) . '</p>');
        }

        return 0;
    }

    private static function isHttps(): bool {
        return isset($_SERVER['HTTPS']) && in_array(strtolower((string)$_SERVER['HTTPS']), ['on', '1'], true);
    }

    private static function authorized(): bool {
        $password = getenv('OC_DEPLOYER_PASSWORD');

        if ($password === false || $password === '') {
            return true;
        }

        $provided = $_SERVER['PHP_AUTH_PW'] ?? null;

        if (!is_string($provided)) {
            $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';

            if (is_string($header) && preg_match('/^Basic\s+(.+)$/iD', $header, $match)) {
                $decoded = base64_decode($match[1], true);
                $separator = $decoded === false ? false : strpos($decoded, ':');
                $provided = $separator === false ? null : substr($decoded, $separator + 1);
            }
        }

        return is_string($provided) && hash_equals($password, $provided);
    }

    private static function csrfToken(): string {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            self::checkCsrf();

            return isset($_POST['csrf']) && is_string($_POST['csrf']) ? $_POST['csrf'] : '';
        }

        $token = bin2hex(random_bytes(32));
        self::setCsrfCookie($token);

        return $token;
    }

    private static function setCsrfCookie(string $token): void {
        $script_path = isset($_SERVER['SCRIPT_NAME']) ? dirname($_SERVER['SCRIPT_NAME']) : '/';
        $path = $script_path === '/' || $script_path === '.' ? '/' : rtrim($script_path, '/') . '/';
        setcookie('OCDEPLOYER-CSRF', $token, [
            'expires' => time() + 1800,
            'path' => $path,
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Strict',
        ]);
    }

    private static function checkCsrf(): void {
        $field = isset($_POST['csrf']) && is_string($_POST['csrf']) ? $_POST['csrf'] : '';
        $cookie = isset($_COOKIE['OCDEPLOYER-CSRF']) && is_string($_COOKIE['OCDEPLOYER-CSRF']) ? $_COOKIE['OCDEPLOYER-CSRF'] : '';

        if ($field === '' || $cookie === '' || !hash_equals($cookie, $field)) {
            throw new \RuntimeException('The request token is invalid. Reload the page and try again.');
        }
    }

    private static function dashboard(
        string $root,
        array $configuration,
        string $deployer_path,
        string $view,
        ?string $target,
        string $token,
        ?string $message,
        ?string $error,
        ?GitDeployer $service
    ): string {
        $output = '';

        try {
            if ($view === 'backups') {
                $deployer = $service ?? new GitDeployer($root, $configuration['state_dir'], false, null, basename($deployer_path));
                $backups = $deployer->backups();
                $output .= '<h2>Verified code backups</h2>';
                $output .= $backups === [] ? '<p>No verified code backups are available.</p>' : '<ul class="backups">';

                foreach ($backups as $backup) {
                    $heads = [];

                    foreach ($backup['heads'] as $ref => $commit) {
                        if (strpos($ref, 'refs/heads/') === 0) {
                            $heads[] = $ref . '=' . $commit;
                        }
                    }

                    $output .= '<li><strong>' . self::escape($backup['id']) . '</strong><br>' . self::escape($backup['created_at']) .
                        '<br>' . self::escape(implode(' ', $heads)) . self::confirmForm($token, 'rollback', 'Restore this backup', $backup['id']) . '</li>';
                }

                if ($backups !== []) {
                    $output .= '</ul>';
                }
            } else {
                ob_start();
                (new GitDiagnostics($root))->report($view === 'check', $target);
                $output .= '<h2>' . ($view === 'check' ? 'Preflight check' : 'Installation status') . '</h2><pre>' .
                    self::escape((string)ob_get_clean()) . '</pre>';
            }
        } catch (\RuntimeException $exception) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }

            $error = $exception->getMessage();
        }

        if ($view === 'check') {
            $output .= '<form method="get"><input type="hidden" name="view" value="check"><label>Optional target branch, tag or commit' .
                '<input name="target" value="' . self::escape($target ?? '') . '"></label><button type="submit">Check target</button></form>';
        }

        $output .= '<section><h2>Operations</h2>' . self::confirmForm($token, 'install', 'Install OpenCart here') .
            self::confirmForm($token, 'update', 'Update this installation') . '</section>';

        return self::layout($output, $message, $error);
    }

    private static function confirmForm(string $token, string $action, string $label, ?string $backup_id = null): string {
        $html = '<form method="post"><input type="hidden" name="csrf" value="' . self::escape($token) . '">' .
            '<input type="hidden" name="action" value="' . self::escape($action) . '">';

        if ($backup_id !== null) {
            $html .= '<input type="hidden" name="backup_id" value="' . self::escape($backup_id) . '">';
        }

        return $html . '<label><input type="checkbox" name="confirm" value="yes" required> Confirm</label>' .
            '<button type="submit">' . self::escape($label) . '</button></form>';
    }

    private static function layout(string $body, ?string $message, ?string $error): string {
        $notice = $message === null ? '' : '<p class="notice">' . self::escape($message) . '</p>';
        $failure = $error === null ? '' : '<p class="error">' . self::escape($error) . '</p>';
        $access_warning = getenv('OC_DEPLOYER_PASSWORD') === false || getenv('OC_DEPLOYER_PASSWORD') === ''
            ? '<p class="warning">No HTTP password is configured. Anyone who knows this URL can use the deployer.</p>'
            : '';

        return self::page('oc.deployer', '<header><h1>oc.deployer</h1><p>Install, update and rollback OpenCart with Git.</p>' .
            '<nav><a href="?view=status">Status</a>' .
            '<a href="?view=check">Check</a><a href="?view=backups">Backups</a></nav></header>' . $access_warning . $notice . $failure . $body .
            '<p class="hint">Remove this deployer file after use.</p>');
    }

    private static function page(string $title, string $body): string {
        return '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' .
            self::escape($title) . '</title><style>body{font:16px/1.5 system-ui,sans-serif;max-width:900px;margin:2rem auto;padding:0 1rem;color:#17212b;background:#f4f6f8}header,section,form,li{background:#fff;border:1px solid #d5dce2;border-radius:.5rem;padding:1rem;margin:1rem 0}nav{display:flex;gap:1rem;flex-wrap:wrap}a,button{color:#064b75}label{display:block;margin:.7rem 0}input,button{font:inherit;padding:.45rem}button{cursor:pointer}pre{white-space:pre-wrap;overflow-wrap:anywhere;background:#fff;padding:1rem;border-radius:.5rem}.error{color:#8e1b14}.notice{color:#145c28}.warning{color:#8e1b14;font-weight:600}.hint{color:#47545f}.backups{padding-left:0;list-style:none}@media(max-width:600px){body{margin:0;padding:.5rem}nav{flex-direction:column}}</style><main>' .
            $body . '</main></html>';
    }

    private static function escape(string $value): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
