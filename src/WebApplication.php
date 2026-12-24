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
            $token = self::csrfToken();
            $message = null;
            $error = null;

            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
                $action = isset($_POST['action']) && is_string($_POST['action']) ? $_POST['action'] : '';

                if (!in_array($action, ['attach', 'install', 'update', 'backup', 'restore', 'reinstall', 'clean'], true)) {
                    throw new \RuntimeException('Unsupported operation.');
                }

                $confirmation = isset($_POST['confirm']) && is_string($_POST['confirm']) ? $_POST['confirm'] : '';

                if (($action === 'reinstall' && $confirmation !== 'REINSTALL') ||
                    ($action === 'clean' && $confirmation !== 'CLEAN') ||
                    (!in_array($action, ['reinstall', 'clean'], true) && $confirmation !== 'yes')) {
                    throw new \RuntimeException('Confirm the operation before continuing.');
                }

                $deployer = $service ?? new GitDeployer($root, $configuration['state_dir'], false, null, basename($deployer_path));
                $tag = isset($_POST['tag']) && is_string($_POST['tag']) ? $_POST['tag'] : '';

                if ($action === 'attach') {
                    $message = $deployer->attach($tag)['message'];
                } elseif ($action === 'install') {
                    $message = $deployer->install($root, $deployer_path, true)['message'];
                } elseif ($action === 'update') {
                    $message = $deployer->update()['message'];
                } elseif ($action === 'backup') {
                    $message = $deployer->backup($tag)['message'];
                } elseif ($action === 'reinstall') {
                    $message = $deployer->reinstall()['message'];
                } elseif ($action === 'clean') {
                    $message = $deployer->clean()['message'];
                } else {
                    $message = $deployer->restore($tag)['message'];
                }

                $token = bin2hex(random_bytes(32));
                self::setCsrfCookie($token);
            }

            echo self::dashboard($root, $configuration, $deployer_path, $token, $message, $error, $service);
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
        $password = self::password();

        if ($password === '') {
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

    private static function password(): string {
        $password = getenv('OC_UPDATER_PASSWORD');

        if ($password === false) {
            $password = getenv('OC_DEPLOYER_PASSWORD');
        }

        return $password === false ? PASSWORD : $password;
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
        string $token,
        ?string $message,
        ?string $error,
        ?GitDeployer $service
    ): string {
        $output = '';
        $deployer = $service ?? new GitDeployer($root, $configuration['state_dir'], false, null, basename($deployer_path));
        $open_cart_version = $deployer->openCartVersion();
        $source_status = 'Source revision unknown';
        $attached = false;

        try {
            $shop_status = $deployer->status();
            $attached = $shop_status['attached'];
            $diagnostics = new GitDiagnostics($root, basename($deployer_path));
            $changes = [];
            ob_start();
            $diagnostics->report($changes);
            $open_cart_status = $open_cart_version === null ? "No OpenCart detected.\n" : 'OpenCart ' . $open_cart_version . " detected.\n";
            $diagnostics_output = (string)ob_get_clean();
            $source_status = $deployer->sourceUpdateStatus();
            $output .= '<section><h2>Shop status</h2><pre>' . self::escape($open_cart_status) .
                self::statusText($source_status . "\n") .
                "\n" . self::statusText($diagnostics_output) . '</pre>';

            if ($changes !== []) {
                $output .= '<details class="local-changes"><summary>Show changes</summary><ul>';

                foreach ($changes as $change) {
                    $description = '<code>' . self::changeStatus($change['status']) . '</code> ' . self::escape($change['path']);

                    if (isset($change['original_path'])) {
                        $description .= ' (from ' . self::escape($change['original_path']) . ')';
                    }

                    $output .= '<li>' . $description . '</li>';
                }

                $output .= '</ul></details>';
            }

            $output .= '</section>';
        } catch (\RuntimeException $exception) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }

            $error = $exception->getMessage();
        }

        if ($error === null && $open_cart_version === null) {
            $output .= '<section><h2>Operations</h2>' . self::confirmForm($token, 'install', 'Install latest OpenCart here') . '</section>';
        } elseif ($error === null && $attached) {
            $output .= '<section><h2>Operations</h2>' . self::confirmForm(
                $token,
                'update',
                'Update shop files from GitHub',
                null,
                $source_status === 'PASS Up to date'
            ) .
                self::tagForm($token, 'backup', 'Save local backup', 'Backup tag') . '</section><section><h2>Backups &amp; Restore</h2>';
            $backups = $deployer->backups();
            $output .= $backups === [] ? '<p>No local backup tags are available.</p>' : '<ul class="backups">';

            foreach ($backups as $backup) {
                $is_current_snapshot = $deployer->matchesCurrentSnapshot(
                    $backup['commit'],
                    $shop_status['commit'],
                    $changes === []
                );
                $output .= '<li><strong>' . self::escape($backup['tag']) . '</strong>' .
                    ($is_current_snapshot ? ' <span class="pass">Current snapshot</span>' : '') .
                    '<br>' . self::escape($backup['created_at']) . '<br>' . self::escape($backup['commit']) .
                    self::confirmForm($token, 'restore', 'Restore this snapshot', $backup['tag'], $is_current_snapshot) . '</li>';
            }

            if ($backups !== []) {
                $output .= '</ul>';
            }

            $output .= '</section>';
            $output .= self::reinstallForm($token);
            $output .= self::cleanForm($token);
        } elseif ($error === null) {
            $output .= '<section><h2>Operations</h2>' .
                self::tagForm($token, 'attach', 'Attach current shop', 'User tag for this shop snapshot') . '</section>' .
                self::reinstallForm($token) . self::cleanForm($token);
        }

        return self::layout($output, $message, $error);
    }

    private static function confirmForm(
        string $token,
        string $action,
        string $label,
        ?string $tag = null,
        bool $disabled = false
    ): string {
        $html = '<form method="post"><input type="hidden" name="csrf" value="' . self::escape($token) . '">' .
            '<input type="hidden" name="action" value="' . self::escape($action) . '">';

        if ($tag !== null) {
            $html .= '<input type="hidden" name="tag" value="' . self::escape($tag) . '">';
        }

        return $html . '<label><input type="checkbox" name="confirm" value="yes" required' .
            ($disabled ? ' disabled' : '') . '> Confirm</label><button type="submit"' .
            ($disabled ? ' disabled' : '') . '>' . self::escape($label) . '</button></form>';
    }

    private static function tagForm(string $token, string $action, string $label, string $field_label): string {
        return '<form method="post"><input type="hidden" name="csrf" value="' . self::escape($token) . '">' .
            '<input type="hidden" name="action" value="' . self::escape($action) . '"><label>' . self::escape($field_label) .
            '<input class="base-reference-input" name="tag" required placeholder="e.g. shop-before-update"></label>' .
            '<label><input type="checkbox" name="confirm" value="yes" required> Confirm</label>' .
            '<button type="submit">' . self::escape($label) . '</button></form>';
    }

    private static function reinstallForm(string $token): string {
        return '<section class="reinstall"><h2>Reinstall OpenCart</h2>' .
            '<p class="danger">This removes the current shop files after creating an automatic Git backup. ' .
            'The .git history, this deployer, hidden hosting files and hosting service files are kept. The database is not changed.</p>' .
            '<form method="post"><input type="hidden" name="csrf" value="' . self::escape($token) . '">' .
            '<input type="hidden" name="action" value="reinstall"><label>Type REINSTALL to confirm ' .
            '<input name="confirm" required pattern="REINSTALL" autocomplete="off"></label>' .
            '<button type="submit">Reinstall OpenCart</button></form></section>';
    }

    private static function cleanForm(string $token): string {
        return '<section class="clean"><h2>Clean installation</h2>' .
            '<p class="danger">Permanently removes all shop files and local Git snapshots. This operation cannot be undone. ' .
            'The database and external storage remain untouched.</p>' .
            '<form method="post"><input type="hidden" name="csrf" value="' . self::escape($token) . '">' .
            '<input type="hidden" name="action" value="clean"><label>Type CLEAN to confirm ' .
            '<input name="confirm" required pattern="CLEAN" autocomplete="off"></label>' .
            '<button type="submit">Clean installation</button></form></section>';
    }

    private static function layout(string $body, ?string $message, ?string $error): string {
        $notice = $message === null ? '' : '<p class="notice">' . self::statusText($message) . '</p>';
        $failure = $error === null ? '' : '<p class="error">' . self::statusText($error) . '</p>';
        $access_warning = self::password() === ''
            ? '<p class="warning">WARN No HTTP password is configured. Anyone who knows this URL can use the deployer.</p>'
            : '';

        return self::page('oc.deployer', '<header><h1>oc.deployer</h1><p>Install, update and restore OpenCart files with local Git snapshots.</p></header>' .
            $access_warning . $notice . $failure . $body . '<p class="hint">Remove this deployer file after use.</p>' .
            '<footer>Copyright © 2026 ocmod.space · ' .
            '<a href="https://github.com/ocmod-space/oc.deployer/blob/main/LICENSE">License</a> · ' .
            '<a href="https://github.com/ocmod-space/oc.deployer">GitHub</a></footer>');
    }

    private static function statusText(string $text): string {
        $lines = explode("\n", rtrim($text, "\n"));

        foreach ($lines as &$line) {
            if (preg_match('/^(PASS|WARN|FAIL|ERROR)\b/', $line, $match)) {
                $line = '<span class="' . strtolower($match[1]) . '">' . self::escape($line) . '</span>';
            } else {
                $line = self::escape($line);
            }
        }

        unset($line);

        return implode("\n", $lines);
    }

    private static function changeStatus(string $status): string {
        $html = '';

        foreach (str_split($status) as $character) {
            if ($character === ' ') {
                continue;
            }

            $class = ['A' => 'change-added', 'M' => 'change-modified', 'D' => 'change-deleted'][$character] ?? '';
            $html .= '<span' . ($class === '' ? '' : ' class="' . $class . '"') . '>' . self::escape($character) . '</span>';
        }

        return $html;
    }

    private static function page(string $title, string $body): string {
        return '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' .
            self::escape($title) . '</title><style>body{font:16px/1.5 system-ui,sans-serif;max-width:900px;margin:2rem auto;padding:0 1rem;color:#17212b;background:#f4f6f8}header,section,form,li{background:#fff;border:1px solid #d5dce2;border-radius:.5rem;padding:1rem;margin:1rem 0}nav{display:flex;gap:1rem;flex-wrap:wrap}a,button{color:#064b75}label{display:block;margin:.7rem 0}.base-reference-input{display:block;margin-top:8px}input,button{font:inherit;padding:.45rem}pre{white-space:pre-wrap;overflow-wrap:anywhere;background:#fff;padding:1rem;border-radius:.5rem}.local-changes ul{list-style:none;padding-left:0}.local-changes li{background:none;border:0;padding:0;margin:.25rem 0}.change-added{color:#145c28}.change-modified{color:#795600}.change-deleted{color:#8e1b14}button:disabled,label:has(input:disabled){opacity:.5;cursor:not-allowed}input:disabled{cursor:not-allowed}.error,.fail,.danger{color:#8e1b14}.notice,.pass{color:#145c28}.warning,.warn{color:#795600;font-weight:600}.reinstall{border:2px solid #a5221c;background:#fff8f7}.reinstall button{color:#8e1b14;border-color:#8e1b14;font-weight:700}.clean{border:3px solid #a00000;background:#fff3f2}.clean h2,.clean .danger{color:#8e0000}.clean button{color:#8e0000;border:2px solid #8e0000;font-weight:700}.hint{color:#47545f;text-align:center;font-size:.85rem;margin:.5rem 0 0}footer{margin-top:.25rem;color:#47545f;font-size:.85rem;text-align:center}.backups{padding-left:0;list-style:none}@media(max-width:600px){body{margin:0;padding:.5rem}nav{flex-direction:column}}</style><main>' .
            $body . '</main></html>';
    }

    private static function escape(string $value): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
