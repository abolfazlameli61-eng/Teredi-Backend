<?php

declare(strict_types=1);

use App\Core\Database;
use App\Core\Env;
use App\Services\MigrationRunner;

require dirname(__DIR__) . '/vendor/autoload.php';
Env::load(dirname(__DIR__) . '/.env');

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Strict-Transport-Security: max-age=86400');
header("Content-Security-Policy: default-src 'none'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'; style-src 'self'");

$storageDirectory = dirname(__DIR__) . '/storage';
$completedMarker = $storageDirectory . '/browser-migrations.completed';
$activeMarker = $storageDirectory . '/browser-migrations.active';

function installerStop(int $status = 404, string $message = 'Installer unavailable.'): never
{
    http_response_code($status);
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Teredi installer</title><body><h1>'
        . htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
        . '</h1></body></html>';
    exit;
}

function installerEscape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function installerRunner(): MigrationRunner
{
    $pdo = Database::connection();
    $selectedDatabase = (string) $pdo->query('SELECT DATABASE()')->fetchColumn();
    $allowedDatabase = (string) Env::get('MIGRATIONS_ALLOWED_DATABASE', '');
    if ($selectedDatabase === '' || !hash_equals($allowedDatabase, $selectedDatabase)) {
        throw new RuntimeException('The connected database does not match the explicitly allowlisted database.');
    }

    return new MigrationRunner($pdo, dirname(__DIR__) . '/database/migrations');
}

if (!Env::bool('MIGRATIONS_WEB_ENABLED', false)
    || is_file($completedMarker)
    || strlen((string) Env::get('MIGRATIONS_WEB_KEY', '')) < 48
    || (string) Env::get('MIGRATIONS_ALLOWED_DATABASE', '') === ''
    || !hash_equals(
        (string) Env::get('DB_DATABASE', ''),
        (string) Env::get('MIGRATIONS_ALLOWED_DATABASE', '')
    )) {
    installerStop();
}

$isHttps = isset($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off'
    && (string) $_SERVER['HTTPS'] !== '';
if (!$isHttps) {
    installerStop(403, 'HTTPS is required.');
}

$host = (string) ($_SERVER['HTTP_HOST'] ?? '');
$hostParts = $host !== '' ? parse_url('https://' . $host) : false;
if (!is_array($hostParts) || !isset($hostParts['host'])
    || preg_match('/[^a-zA-Z0-9.\-:\[\]]/', $host)) {
    installerStop(400, 'Invalid request host.');
}

$requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!in_array($requestMethod, ['GET', 'POST'], true)) {
    installerStop(405, 'Method not allowed.');
}
if ($requestMethod === 'POST') {
    $origin = trim((string) ($_SERVER['HTTP_ORIGIN'] ?? ''));
    $referer = trim((string) ($_SERVER['HTTP_REFERER'] ?? ''));
    $hostName = strtolower((string) $hostParts['host']);
    $hostPort = (int) ($hostParts['port'] ?? 443);

    // Some shared-hosting/proxy stacks send Origin: null for browser form POSTs.
    // In that case, require a same-origin HTTPS Referer from this installer page.
    if ($origin !== '' && strtolower($origin) !== 'null') {
        $sourceParts = parse_url($origin);
        $sourcePathMustMatch = false;
    } else {
        $sourceParts = $referer !== '' ? parse_url($referer) : false;
        $sourcePathMustMatch = true;
    }

    $sourcePort = is_array($sourceParts) ? (int) ($sourceParts['port'] ?? 443) : 0;
    $sourcePath = is_array($sourceParts) ? (string) ($sourceParts['path'] ?? '') : '';
    if (!is_array($sourceParts)
        || strtolower((string) ($sourceParts['scheme'] ?? '')) !== 'https'
        || strtolower((string) ($sourceParts['host'] ?? '')) !== $hostName
        || $sourcePort !== $hostPort
        || isset($sourceParts['user'])
        || isset($sourceParts['pass'])
        || ($sourcePathMustMatch && $sourcePath !== '/installer.php')) {
        installerStop(403, 'Request origin validation failed.');
    }
}

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
if (ini_get('session.use_strict_mode') !== '1' || ini_get('session.use_only_cookies') !== '1') {
    installerStop(500, 'Secure session settings are unavailable on this hosting account.');
}
session_name('teredi_migration_installer');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => true,
    'httponly' => true,
    'samesite' => 'Strict',
]);
if (!session_start()) {
    installerStop(500, 'Secure session could not be started.');
}

$now = time();
if (isset($_SESSION['last_activity']) && $now - (int) $_SESSION['last_activity'] > 1200) {
    $_SESSION = [];
    session_regenerate_id(true);
}
$_SESSION['last_activity'] = $now;
if (!isset($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
    $csrf = (string) ($_POST['csrf'] ?? '');
    if (!hash_equals((string) $_SESSION['csrf'], $csrf)) {
        installerStop(403, 'Security token expired. Refresh the page and try again.');
    }

    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'login') {
        $lockedUntil = (int) ($_SESSION['locked_until'] ?? 0);
        if ($lockedUntil > $now) {
            installerStop(429, 'Too many attempts. Wait before trying again.');
        }

        $providedKey = (string) ($_POST['installer_key'] ?? '');
        $expectedKey = (string) Env::get('MIGRATIONS_WEB_KEY', '');
        if ($providedKey !== '' && hash_equals($expectedKey, $providedKey)) {
            session_regenerate_id(true);
            $_SESSION['authenticated'] = true;
            $_SESSION['login_attempts'] = 0;
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
        } else {
            $attempts = (int) ($_SESSION['login_attempts'] ?? 0) + 1;
            $_SESSION['login_attempts'] = $attempts;
            if ($attempts >= 5) {
                $_SESSION['locked_until'] = $now + 900;
                $_SESSION['login_attempts'] = 0;
            }
        }
        header('Location: /installer.php', true, 303);
        exit;
    }

    if ($action === 'logout') {
        $_SESSION = [];
        session_regenerate_id(true);
        header('Location: /installer.php', true, 303);
        exit;
    }

    if ($action === 'apply') {
        if (($_SESSION['authenticated'] ?? false) !== true) {
            installerStop(403, 'Authentication required.');
        }
        $databaseName = (string) Env::get('DB_DATABASE', '');
        if (!isset($_POST['backup_confirmed'])
            || !hash_equals($databaseName, (string) ($_POST['confirm_database'] ?? ''))) {
            installerStop(400, 'Confirm the backup and enter the exact database name.');
        }

        try {
            $runner = installerRunner();
            $preflight = $runner->prepare();
            if ($preflight['blocked']) {
                throw new RuntimeException((string) $preflight['block_reason']);
            }
            if (count($preflight['pending']) > 0) {
                if (!is_dir($storageDirectory) && !mkdir($storageDirectory, 0700, true) && !is_dir($storageDirectory)) {
                    throw new RuntimeException('Could not secure the migration maintenance marker.');
                }
                if (!is_file($activeMarker)
                    && file_put_contents($activeMarker, gmdate('c'), LOCK_EX) === false) {
                    throw new RuntimeException('Could not enable maintenance mode before the migration.');
                }
                @chmod($activeMarker, 0600);
            }

            $expectedMigration = (string) ($_POST['expected_migration'] ?? '');
            if ($expectedMigration === '') {
                throw new RuntimeException('Refresh the installer and confirm the exact next migration.');
            }
            $result = $runner->applyNext($expectedMigration);
            if ((int) $result['remaining'] === 0) {
                if (is_file($activeMarker) && !unlink($activeMarker)) {
                    throw new RuntimeException('Migrations completed, but maintenance mode could not be disabled. Remove the active marker through cPanel File Manager after verifying the schema.');
                }
                if (!is_dir($storageDirectory) && !mkdir($storageDirectory, 0700, true) && !is_dir($storageDirectory)) {
                    throw new RuntimeException('Could not secure the installer completion marker.');
                }
                if (file_put_contents($completedMarker, gmdate('c'), LOCK_EX) === false) {
                    throw new RuntimeException('Could not disable the installer after completion.');
                }
                @chmod($completedMarker, 0600);
                $_SESSION = [];
                session_write_close();
                http_response_code(200);
                echo '<!doctype html><html lang="en"><meta charset="utf-8"><title>Teredi migrations complete</title><body><main><h1>Database migrations complete</h1><p>All pending migrations were applied, API maintenance mode has ended, and the browser installer has now disabled itself.</p><p>In cPanel File Manager, set MIGRATIONS_WEB_ENABLED=false and clear MIGRATIONS_WEB_KEY and MIGRATIONS_ALLOWED_DATABASE in the server-side .env file.</p></main></body></html>';
                exit;
            }
            $_SESSION['notice'] = $result['applied']
                ? 'Applied ' . (string) $result['migration'] . '.'
                : 'No pending migrations remain.';
        } catch (Throwable $exception) {
            $_SESSION['error'] = $exception->getMessage();
        }

        header('Location: /installer.php', true, 303);
        exit;
    }
}

$notice = (string) ($_SESSION['notice'] ?? '');
$error = (string) ($_SESSION['error'] ?? '');
unset($_SESSION['notice'], $_SESSION['error']);

echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Teredi database installer</title></head><body>';
echo '<main><h1>Teredi database installer</h1>';
echo '<p>This protected tool applies one reviewed migration per confirmation. It does not reset or replace application data.</p>';

if (($_SESSION['authenticated'] ?? false) !== true) {
    if ((int) ($_SESSION['locked_until'] ?? 0) > $now) {
        echo '<p>Too many attempts. Please wait before trying again.</p>';
    } else {
        echo '<form method="post" action="/installer-action.php" enctype="multipart/form-data"><input type="hidden" name="csrf" value="' . installerEscape((string) $_SESSION['csrf']) . '">';
        echo '<input type="hidden" name="action" value="login"><label>One-time installer key <input type="password" name="installer_key" required autocomplete="current-password"></label>';
        echo '<button type="submit">Unlock installer</button></form>';
    }
} else {
    try {
        $runner = installerRunner();
        $state = $runner->prepare();
        echo '<h2>Database preflight</h2><p>Connected database: <strong>' . installerEscape($state['database']) . '</strong></p>';
        echo '<p>Applied migrations: ' . (int) $state['applied'] . '</p>';
        echo '<p>Pending migrations: ' . count($state['pending']) . '</p>';
        if ($state['blocked']) {
            echo '<p role="alert">' . installerEscape((string) $state['block_reason']) . '</p>';
        }
        if ($notice !== '') {
            echo '<p>' . installerEscape($notice) . '</p>';
        }
        if ($error !== '') {
            echo '<p role="alert">' . installerEscape($error) . '</p>';
        }
        if (!$state['blocked'] && count($state['pending']) > 0) {
            echo '<h2>Pending migration sequence</h2><ol>';
            foreach ($state['pending'] as $migration) {
                echo '<li>' . installerEscape($migration) . '</li>';
            }
            echo '</ol>';
            echo '<form method="post" action="/installer-action.php" enctype="multipart/form-data"><input type="hidden" name="csrf" value="' . installerEscape((string) $_SESSION['csrf']) . '">';
            echo '<input type="hidden" name="action" value="apply">';
            echo '<input type="hidden" name="expected_migration" value="' . installerEscape((string) $state['pending'][0]) . '">';
            echo '<label><input type="checkbox" name="backup_confirmed" value="yes" required> I created a fresh database backup in cPanel/phpMyAdmin and understand that DDL may not roll back automatically.</label>';
            echo '<p><label>Type the exact database name to authorize one migration: <input name="confirm_database" required autocomplete="off"></label></p>';
            echo '<button type="submit">Apply next migration</button></form>';
        } elseif (!$state['blocked']) {
            echo '<p>All migrations are applied. The installer will be disabled after this check.</p>';
            if (is_file($activeMarker) && !unlink($activeMarker)) {
                throw new RuntimeException('The schema is complete, but maintenance mode could not be disabled. Remove the active marker through cPanel File Manager after verifying the schema.');
            }
            if (!is_dir($storageDirectory) && mkdir($storageDirectory, 0700, true)) {
                @chmod($storageDirectory, 0700);
            }
            if (is_dir($storageDirectory) && !is_file($completedMarker)) {
                file_put_contents($completedMarker, gmdate('c'), LOCK_EX);
                @chmod($completedMarker, 0600);
            }
        }
    } catch (Throwable $exception) {
        echo '<p role="alert">' . installerEscape($exception->getMessage()) . '</p>';
    }

    echo '<form method="post" action="/installer-action.php" enctype="multipart/form-data"><input type="hidden" name="csrf" value="' . installerEscape((string) $_SESSION['csrf']) . '">';
    echo '<input type="hidden" name="action" value="logout"><button type="submit">Lock installer</button></form>';
}
echo '</main></body></html>';
