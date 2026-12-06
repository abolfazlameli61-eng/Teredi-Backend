<?php

declare(strict_types=1);

use App\Services\MigrationBaseline;

require dirname(__DIR__) . '/vendor/autoload.php';

$host = getenv('DB_HOST') ?: '127.0.0.1';
$port = getenv('DB_PORT') ?: '3306';
$username = getenv('DB_USERNAME') ?: 'root';
$password = getenv('DB_PASSWORD') ?: 'root';
$server = new PDO(
    sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $host, $port),
    $username,
    $password,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$database = 'teredi_legacy_' . bin2hex(random_bytes(5));
$server->exec('CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');

try {
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $database),
        $username,
        $password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );

    $migrationDirectory = dirname(__DIR__) . '/database/migrations';

    // Fresh database: the runner creates its ledger, recognizes that there are
    // no application tables, and leaves all schema creation to migration 001.
    $pdo->exec(
        'CREATE TABLE schema_migrations (
            migration VARCHAR(190) NOT NULL,
            checksum CHAR(64) NOT NULL,
            applied_at DATETIME(6) NOT NULL,
            PRIMARY KEY (migration)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
    );
    $freshAdopted = (new MigrationBaseline())->adoptLegacyBaseline($pdo, $migrationDirectory);
    if ($freshAdopted !== [] || (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() !== 0) {
        throw new RuntimeException('An empty database must be recognized as fresh without recording a fake baseline.');
    }

    // Unknown non-empty databases must stop rather than collide with Teredi DDL.
    $pdo->exec('CREATE TABLE unrelated_existing_table (id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB');
    try {
        (new MigrationBaseline())->adoptLegacyBaseline($pdo, $migrationDirectory);
        throw new RuntimeException('An unrelated non-empty database was incorrectly accepted as fresh.');
    } catch (RuntimeException $exception) {
        if ($exception->getMessage() === 'An unrelated non-empty database was incorrectly accepted as fresh.') {
            throw $exception;
        }
    }
    $pdo->exec('DROP TABLE unrelated_existing_table');

    $initialSql = file_get_contents($migrationDirectory . '/001_initial_schema.sql');
    if ($initialSql === false) {
        throw new RuntimeException('Could not read the initial schema migration.');
    }
    $pdo->exec($initialSql);

    $existingUserId = 'legacy-user-preservation-test';
    $insert = $pdo->prepare(
        'INSERT INTO users
         (id, username, display_name, password_hash, bio, created_at, updated_at)
         VALUES (:id, :username, :display_name, :password_hash, :bio, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    );
    $insert->execute([
        'id' => $existingUserId,
        'username' => 'legacy_preserve',
        'display_name' => 'Legacy User',
        'password_hash' => 'existing-password-hash',
        'bio' => 'must remain intact',
    ]);

    $adopted = (new MigrationBaseline())->adoptLegacyBaseline($pdo, $migrationDirectory);
    if ($adopted !== ['001_initial_schema.sql']) {
        throw new RuntimeException('The original schema should adopt only migration 001 when OTP schema is absent.');
    }

    $storedUser = $pdo->prepare(
        'SELECT username, display_name, password_hash, bio FROM users WHERE id = :id'
    );
    $storedUser->execute(['id' => $existingUserId]);
    $row = $storedUser->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)
        || $row['username'] !== 'legacy_preserve'
        || $row['display_name'] !== 'Legacy User'
        || $row['password_hash'] !== 'existing-password-hash'
        || $row['bio'] !== 'must remain intact') {
        throw new RuntimeException('Legacy user data changed during baseline recognition.');
    }

    $migrationCount = (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
    if ($migrationCount !== 1) {
        throw new RuntimeException('Baseline recognition should record exactly one verified migration.');
    }

    // Exercise the same one-step runner used by the browser installer.
    $runner = new App\Services\MigrationRunner($pdo, $migrationDirectory);
    try {
        $runner->applyNext('stale-confirmation.sql');
        throw new RuntimeException('The migration runner accepted a stale browser confirmation.');
    } catch (RuntimeException $exception) {
        if (!str_contains($exception->getMessage(), 'migration plan changed')) {
            throw $exception;
        }
    }
    if ((int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() !== 1) {
        throw new RuntimeException('A stale browser confirmation changed the migration ledger.');
    }
    $steps = 0;
    while (true) {
        $step = $runner->applyNext();
        if (!$step['applied']) {
            break;
        }
        $steps++;
        if ($steps > 20) {
            throw new RuntimeException('Migration runner did not converge.');
        }
    }
    $finalState = $runner->status();
    if ($steps !== 14 || $finalState['applied'] !== 15 || $finalState['pending'] !== [] || $finalState['blocked']) {
        throw new RuntimeException('Browser migration runner did not apply the complete ordered migration set.');
    }

    // A second pass must be idempotent and must not re-run any migration.
    $secondPass = $runner->applyNext();
    if ($secondPass['applied'] || $secondPass['remaining'] !== 0) {
        throw new RuntimeException('A completed migration sequence must be idempotent.');
    }

    $storedUser->execute(['id' => $existingUserId]);
    $preservedAfterUpgrade = $storedUser->fetch(PDO::FETCH_ASSOC);
    if (!is_array($preservedAfterUpgrade)
        || $preservedAfterUpgrade['username'] !== 'legacy_preserve'
        || $preservedAfterUpgrade['bio'] !== 'must remain intact') {
        throw new RuntimeException('Existing user data changed during the complete schema upgrade.');
    }

    // A failed/interrupted marker must block subsequent browser migration attempts.
    $pdo->exec(
        "INSERT INTO schema_migration_runs (migration, checksum, status, started_at, finished_at)
         VALUES ('016_interrupted_test.sql', REPEAT('0', 64), 'failed', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))"
    );
    if (!$runner->status()['blocked']) {
        throw new RuntimeException('A failed migration marker must block further migration attempts.');
    }
    try {
        $runner->applyNext();
        throw new RuntimeException('The migration runner continued despite a failed migration marker.');
    } catch (RuntimeException $exception) {
        if (!str_contains($exception->getMessage(), 'manual schema review is required')) {
            throw $exception;
        }
    }
    if ((int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() !== 15) {
        throw new RuntimeException('A blocked migration attempt changed the migration ledger.');
    }

    echo "Legacy baseline, browser migrations, idempotency and data-preservation tests passed.\n";
} finally {
    $server->exec('DROP DATABASE IF EXISTS `' . $database . '`');
}
