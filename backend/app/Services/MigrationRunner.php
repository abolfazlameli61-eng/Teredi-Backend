<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Browser-driven, one-migration-at-a-time database upgrade runner.
 *
 * A durable run marker is written before executing DDL. If a request is
 * interrupted, the next request refuses to continue until the schema is
 * reviewed; MySQL/MariaDB DDL is not assumed to be transactional.
 */
final class MigrationRunner
{
    private const LOCK_NAME = 'teredi_schema_migrations';

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $migrationDirectory
    ) {
    }

    /** @return array{database:string,ledger_exists:bool,pending:list<string>,applied:int,blocked:bool,block_reason:?string} */
    public function status(): array
    {
        $database = (string) $this->pdo->query('SELECT DATABASE()')->fetchColumn();
        if ($database === '') {
            throw new RuntimeException('No database is selected.');
        }

        $ledgerExists = $this->tableExists('schema_migrations');
        $applied = [];
        $blocked = false;
        $blockReason = null;

        if ($ledgerExists) {
            $applied = $this->pdo->query(
                'SELECT migration, checksum FROM schema_migrations ORDER BY migration'
            )->fetchAll(PDO::FETCH_ASSOC);
            if ($this->tableExists('schema_migration_runs')) {
                $run = $this->pdo->query(
                    "SELECT migration, status FROM schema_migration_runs
                     WHERE status IN ('running', 'failed') ORDER BY id DESC LIMIT 1"
                )->fetch(PDO::FETCH_ASSOC);
                if (is_array($run)) {
                    $blocked = true;
                    $blockReason = 'Migration ' . (string) $run['migration']
                        . ' is marked ' . (string) $run['status']
                        . '; manual schema review is required before continuing.';
                }
            }
        }

        $appliedByName = [];
        foreach ($applied as $row) {
            $appliedByName[(string) $row['migration']] = (string) $row['checksum'];
        }

        $pending = [];
        $migrationNames = [];
        foreach ($this->migrationFiles() as $file) {
            $name = basename($file);
            $migrationNames[] = $name;
            $sql = file_get_contents($file);
            if ($sql === false || trim($sql) === '') {
                throw new RuntimeException('A migration file is empty or unreadable: ' . $name);
            }
            $checksum = hash('sha256', $sql);
            if (isset($appliedByName[$name])) {
                if (!hash_equals($appliedByName[$name], $checksum)) {
                    throw new RuntimeException('An applied migration checksum does not match: ' . $name);
                }
                continue;
            }
            $pending[] = $name;
        }

        foreach (array_keys($appliedByName) as $appliedName) {
            if (!in_array($appliedName, $migrationNames, true)) {
                throw new RuntimeException('The migration ledger contains an unknown migration: ' . $appliedName);
            }
        }

        $gapFound = false;
        foreach ($migrationNames as $name) {
            if (!isset($appliedByName[$name])) {
                $gapFound = true;
            } elseif ($gapFound) {
                throw new RuntimeException('The migration ledger is not a continuous ordered prefix; manual review is required.');
            }
        }

        return [
            'database' => $database,
            'ledger_exists' => $ledgerExists,
            'pending' => $pending,
            'applied' => count($applied),
            'blocked' => $blocked,
            'block_reason' => $blockReason,
        ];
    }

    /** Validate the current schema and prepare the migration ledger without applying feature DDL. */
    public function prepare(): array
    {
        $lock = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, 5)');
        $lock->execute(['lock_name' => self::LOCK_NAME]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('Another migration operation is active. Wait and refresh.');
        }

        try {
            $this->ensureControlTables();
            (new MigrationBaseline())->adoptLegacyBaseline($this->pdo, $this->migrationDirectory);
            $this->ensureRunTable();
            return $this->status();
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $release->execute(['lock_name' => self::LOCK_NAME]);
        }
    }

    /** @return array{applied:bool,migration:?string,remaining:int} */
    public function applyNext(?string $expectedMigration = null): array
    {
        $lock = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, 5)');
        $lock->execute(['lock_name' => self::LOCK_NAME]);
        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('Another migration operation is active. Wait and refresh.');
        }

        try {
            $this->ensureControlTables();
            (new MigrationBaseline())->adoptLegacyBaseline($this->pdo, $this->migrationDirectory);
            $this->ensureRunTable();

            $state = $this->status();
            if ($state['blocked']) {
                throw new RuntimeException((string) $state['block_reason']);
            }

            $pendingName = $state['pending'][0] ?? null;
            if ($pendingName === null) {
                return ['applied' => false, 'migration' => null, 'remaining' => 0];
            }
            if ($expectedMigration !== null && !hash_equals($pendingName, $expectedMigration)) {
                throw new RuntimeException('The migration plan changed since this page was loaded. Refresh and confirm the next migration again.');
            }

            $path = rtrim($this->migrationDirectory, DIRECTORY_SEPARATOR)
                . DIRECTORY_SEPARATOR . $pendingName;
            $sql = file_get_contents($path);
            if ($sql === false || trim($sql) === '') {
                throw new RuntimeException('Migration file is empty or unreadable: ' . $pendingName);
            }
            $checksum = hash('sha256', $sql);

            $start = $this->pdo->prepare(
                "INSERT INTO schema_migration_runs (migration, checksum, status, started_at)
                 VALUES (:migration, :checksum, 'running', UTC_TIMESTAMP(6))"
            );
            $start->execute(['migration' => $pendingName, 'checksum' => $checksum]);
            $runId = (int) $this->pdo->lastInsertId();

            try {
                $this->pdo->exec($sql);
                $record = $this->pdo->prepare(
                    'INSERT INTO schema_migrations (migration, checksum, applied_at)
                     VALUES (:migration, :checksum, UTC_TIMESTAMP(6))'
                );
                $record->execute(['migration' => $pendingName, 'checksum' => $checksum]);

                $finish = $this->pdo->prepare(
                    "UPDATE schema_migration_runs SET status = 'completed', finished_at = UTC_TIMESTAMP(6)
                     WHERE id = :id"
                );
                $finish->execute(['id' => $runId]);
            } catch (Throwable $exception) {
                $fail = $this->pdo->prepare(
                    "UPDATE schema_migration_runs SET status = 'failed', finished_at = UTC_TIMESTAMP(6)
                     WHERE id = :id"
                );
                $fail->execute(['id' => $runId]);
                throw new RuntimeException(
                    'Migration ' . $pendingName . ' did not complete. The installer has stopped to protect the schema; review or restore before retrying.',
                    0,
                    $exception
                );
            }

            $remaining = count($this->status()['pending']);
            return ['applied' => true, 'migration' => $pendingName, 'remaining' => $remaining];
        } finally {
            $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $release->execute(['lock_name' => self::LOCK_NAME]);
        }
    }

    private function ensureControlTables(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                migration VARCHAR(190) NOT NULL,
                checksum CHAR(64) NOT NULL,
                applied_at DATETIME(6) NOT NULL,
                PRIMARY KEY (migration)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }

    private function ensureRunTable(): void
    {
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS schema_migration_runs (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                migration VARCHAR(190) NOT NULL,
                checksum CHAR(64) NOT NULL,
                status ENUM('running', 'completed', 'failed') NOT NULL,
                started_at DATETIME(6) NOT NULL,
                finished_at DATETIME(6) NULL,
                PRIMARY KEY (id),
                KEY idx_schema_migration_runs_status (status, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        );
    }

    /** @return list<string> */
    private function migrationFiles(): array
    {
        $files = glob(rtrim($this->migrationDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.sql') ?: [];
        sort($files, SORT_STRING);
        return $files;
    }

    private function tableExists(string $table): bool
    {
        $query = $this->pdo->prepare(
            'SELECT 1 FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = :table LIMIT 1'
        );
        $query->execute(['table' => $table]);
        return $query->fetchColumn() !== false;
    }
}
