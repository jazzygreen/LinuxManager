<?php
declare(strict_types=1);

/*
 * sysmgr bootstrap — loaded by public/index.php and public/report.php.
 * Private root (this dir's parent) holds config.php, data/ and src/.
 */

define('SYSMGR_ROOT', dirname(__DIR__));
define('SYSMGR_DATA', SYSMGR_ROOT . '/data');

if (!is_file(SYSMGR_ROOT . '/config.php')) {
    http_response_code(500);
    exit('sysmgr: config.php missing — copy config.example.php to ' . SYSMGR_ROOT . '/config.php (install.sh does this).');
}
$config = require SYSMGR_ROOT . '/config.php';

foreach (['Shell', 'Store', 'Helper', 'Html', 'System', 'Zfs', 'Disks', 'Mounts', 'Samba', 'Users', 'Cron', 'Net', 'Power', 'Setup', 'Updates', 'Docker', 'Procs'] as $cls) {
    require __DIR__ . "/$cls.php";
}

ini_set('display_errors', $config['debug'] ? '1' : '0');
error_reporting(E_ALL);
// Follow the system timezone (so no php.ini edits when it changes).
$tz = trim((string)@file_get_contents('/etc/timezone'));
if ($tz === '' && ($lnk = @readlink('/etc/localtime'))) $tz = preg_replace('#.*/zoneinfo/#', '', $lnk);
if ($tz !== '' && in_array($tz, timezone_identifiers_list(), true)) date_default_timezone_set($tz);

// ---- session ---------------------------------------------------------------
session_name('sysmgr');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
session_start();

// ---- small request helpers --------------------------------------------------
function is_post(): bool { return $_SERVER['REQUEST_METHOD'] === 'POST'; }
function post(string $k, ?string $default = ''): ?string { return isset($_POST[$k]) ? trim((string)$_POST[$k]) : $default; }
function post_bool(string $k): bool { return isset($_POST[$k]) && $_POST[$k] !== '' && $_POST[$k] !== '0'; }

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}
function csrf_check(): void {
    if (!hash_equals(csrf_token(), (string)($_POST['_csrf'] ?? ''))) {
        http_response_code(400);
        exit('Bad CSRF token — reload the page and try again.');
    }
}

function flash(string $type, string $msg): void { $_SESSION['flash'][] = [$type, $msg]; }
function take_flash(): array { $f = $_SESSION['flash'] ?? []; unset($_SESSION['flash']); return $f; }

function redirect(string $page, array $qs = []): never {
    $url = 'index.php?' . http_build_query(['p' => $page] + $qs);
    header("Location: $url", true, 303);
    exit;
}

/** Report a Shell result as a flash and return success. */
function report_result(ShellResult $r, string $okMsg): bool {
    if ($r->ok) { flash('ok', $okMsg); return true; }
    flash('err', $okMsg . ' failed: ' . ($r->err ?: $r->out ?: "exit {$r->code}"));
    return false;
}

// ---- auth -----------------------------------------------------------------
function auth_required(array $config): void {
    if (empty($config['auth']['enabled'])) return;
    if (!empty($_SESSION['user'])) return;

    $error = null;
    if (is_post() && isset($_POST['login'])) {
        csrf_check();
        $u = post('user'); $p = (string)($_POST['pass'] ?? '');
        if (hash_equals($config['auth']['user'], $u) && password_verify($p, $config['auth']['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user'] = $u;
            header('Location: ' . $_SERVER['REQUEST_URI'], true, 303);
            exit;
        }
        usleep(500000);
        $error = 'Incorrect username or password.';
    }
    Html::loginPage($error);
    exit;
}
