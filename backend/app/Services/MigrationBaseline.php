<?php

declare(strict_types=1);

namespace App\Services;

use PDO;
use RuntimeException;

/**
 * Recognizes the original Teredi schema when it predates schema_migrations.
 * It records a baseline only after required tables, columns, engines and keys are verified;
 * it never creates, alters, truncates, or drops application tables.
 */
final class MigrationBaseline
{
    private const INITIAL_TABLE_COLUMNS = [
        'users' => ['id', 'username', 'display_name', 'email', 'phone', 'password_hash', 'bio', 'avatar_media_id', 'created_at', 'updated_at'],
        'user_devices' => ['id', 'user_id', 'platform', 'device_name', 'fcm_token', 'created_at', 'last_seen_at'],
        'user_sessions' => ['id', 'user_id', 'device_id', 'access_token_hash', 'refresh_token_hash', 'access_expires_at', 'refresh_expires_at', 'revoked_at', 'created_at', 'last_used_at'],
        'chats' => ['id', 'type', 'title', 'photo_media_id', 'created_by', 'created_at', 'updated_at'],
        'chat_members' => ['chat_id', 'user_id', 'role', 'joined_at', 'last_read_message_id', 'muted_until'],
        'media_files' => ['id', 'owner_id', 'storage_key', 'file_name', 'mime_type', 'media_type', 'size_bytes', 'width', 'height', 'duration_ms', 'created_at'],
        'messages' => ['id', 'chat_id', 'sender_id', 'client_message_id', 'message_type', 'body', 'media_id', 'reply_to_message_id', 'created_at', 'edited_at', 'deleted_at'],
        'message_receipts' => ['message_id', 'user_id', 'delivered_at', 'read_at'],
        'sync_events' => ['sequence_id', 'event_id', 'user_id', 'event_type', 'entity_id', 'payload_json', 'created_at'],
        'idempotency_keys' => ['id', 'user_id', 'idempotency_key', 'request_hash', 'response_json', 'created_at', 'expires_at'],
    ];

    private const INITIAL_PRIMARY_KEYS = [
        'users' => ['id'],
        'user_devices' => ['id'],
        'user_sessions' => ['id'],
        'chats' => ['id'],
        'chat_members' => ['chat_id', 'user_id'],
        'media_files' => ['id'],
        'messages' => ['id'],
        'message_receipts' => ['message_id', 'user_id'],
        'sync_events' => ['sequence_id'],
        'idempotency_keys' => ['id'],
    ];

    private const LATER_MIGRATION_MARKERS = [
        ['users', 'is_verified'],
        ['admin_roles', null],
        ['admin_audit_logs', null],
        ['reports', null],
        ['user_blocks', null],
        ['chats', 'is_verified'],
        ['api_rate_limits', null],
        ['message_reactions', null],
        ['chat_pins', null],
        ['messages', 'forwarded_from_message_id'],
        ['chat_members', 'archived_at'],
        ['group_invite_links', null],
        ['chats', 'members_can_send_messages'],
        ['user_privacy_settings', null],
        ['user_presence', null],
        ['chat_typing', null],
        ['channels', null],
        ['user_contacts', null],
        ['messages', 'media_group_id'],
        ['users', 'deleted_at'],
    ];

    /**
     * @return list<string> Names adopted into the migration ledger.
     */
    public function adoptLegacyBaseline(PDO $pdo, string $migrationDirectory): array
    {
        $ledgerCount = (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
        $ledgerHasInitial = $this->hasRecordedMigration($pdo, '001_initial_schema.sql');

        $baseTableCount = $this->countTables($pdo, array_keys(self::INITIAL_TABLE_COLUMNS));
        if ($ledgerCount > 0) {
            if (!$ledgerHasInitial || $baseTableCount !== count(self::INITIAL_TABLE_COLUMNS)) {
                throw new RuntimeException(
                    'Migration history and the original Teredi schema do not agree; manual schema review is required.'
                );
            }

            $this->assertInitialSchema($pdo);
            if ($this->hasRecordedMigration($pdo, '002_phone_otp_auth.sql')) {
                if (!$this->hasColumn($pdo, 'users', 'phone_verified_at')
                    || !$this->hasTable($pdo, 'otp_challenges')
                    || !$this->hasTable($pdo, 'auth_rate_limits')
                    || !$this->columnIsNullable($pdo, 'users', 'password_hash')) {
                    throw new RuntimeException('Recorded OTP migration does not match the current schema.');
                }
                $this->assertOtpSchema($pdo);
            }
            return [];
        }

        if ($baseTableCount === 0) {
            if ($this->countNonLedgerTables($pdo) > 0) {
                throw new RuntimeException(
                    'Database contains tables but no recognized Teredi schema. Automatic initialization was stopped to protect existing data.'
                );
            }

            // A schema_migrations table with no application tables is a fresh database.
            return [];
        }

        if ($baseTableCount !== count(self::INITIAL_TABLE_COLUMNS)) {
            throw new RuntimeException(
                'Existing database has only part of the original Teredi schema. No application migration was run.'
            );
        }

        $this->assertInitialSchema($pdo);
        $this->assertNoUntrackedLaterSchema($pdo);

        $otpColumn = $this->hasColumn($pdo, 'users', 'phone_verified_at');
        $otpChallenges = $this->hasTable($pdo, 'otp_challenges');
        $authRateLimits = $this->hasTable($pdo, 'auth_rate_limits');
        $passwordNullable = $this->columnIsNullable($pdo, 'users', 'password_hash');

        $otpParts = (int) $otpColumn + (int) $otpChallenges + (int) $authRateLimits + (int) $passwordNullable;
        $adoptOtpMigration = $otpParts === 4;
        if ($adoptOtpMigration) {
            $this->assertOtpSchema($pdo);
        } elseif ($otpParts !== 0) {
            throw new RuntimeException(
                'The phone/OTP schema is only partially present. No migration history was adopted; inspect the schema before retrying.'
            );
        }

        // Record the verified baseline as one ledger transaction. A failed
        // validation must not leave a misleading 001-only history behind.
        $pdo->beginTransaction();
        try {
            $this->recordMigration($pdo, $migrationDirectory, '001_initial_schema.sql');
            if ($adoptOtpMigration) {
                $this->recordMigration($pdo, $migrationDirectory, '002_phone_otp_auth.sql');
            }
            $pdo->commit();
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        $adopted = ['001_initial_schema.sql'];
        if ($adoptOtpMigration) {
            $adopted[] = '002_phone_otp_auth.sql';
        }
        return $adopted;
    }

    private function assertInitialSchema(PDO $pdo): void
    {
        foreach (self::INITIAL_TABLE_COLUMNS as $table => $requiredColumns) {
            $tableQuery = $pdo->prepare(
                'SELECT engine FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = :table LIMIT 1'
            );
            $tableQuery->execute(['table' => $table]);
            if (strtoupper((string) $tableQuery->fetchColumn()) !== 'INNODB') {
                throw new RuntimeException('Existing table ' . $table . ' must use InnoDB before migration baseline adoption.');
            }

            $query = $pdo->prepare(
                'SELECT column_name FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = :table'
            );
            $query->execute(['table' => $table]);
            $actual = array_fill_keys($query->fetchAll(PDO::FETCH_COLUMN), true);
            foreach ($requiredColumns as $column) {
                if (!isset($actual[$column])) {
                    throw new RuntimeException(
                        'Existing table ' . $table . ' is not compatible with the original Teredi schema; missing column ' . $column . '.'
                    );
                }
            }

            $primaryQuery = $pdo->prepare(
                'SELECT column_name FROM information_schema.statistics
                 WHERE table_schema = DATABASE() AND table_name = :table AND index_name = \'PRIMARY\'
                 ORDER BY seq_in_index'
            );
            $primaryQuery->execute(['table' => $table]);
            $primaryColumns = $primaryQuery->fetchAll(PDO::FETCH_COLUMN);
            if ($primaryColumns !== self::INITIAL_PRIMARY_KEYS[$table]) {
                throw new RuntimeException('Existing table ' . $table . ' has an incompatible primary key.');
            }
        }
    }

    private function assertOtpSchema(PDO $pdo): void
    {
        $required = [
            'otp_challenges' => [
                'id', 'phone', 'phone_hash', 'provider_reference', 'ip_hash',
                'attempts', 'expires_at', 'consumed_at', 'created_at',
            ],
            'auth_rate_limits' => [
                'bucket_hash', 'hit_count', 'window_started_at', 'updated_at',
            ],
        ];

        foreach ($required as $table => $columns) {
            $engineQuery = $pdo->prepare(
                'SELECT engine FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = :table LIMIT 1'
            );
            $engineQuery->execute(['table' => $table]);
            if (strtoupper((string) $engineQuery->fetchColumn()) !== 'INNODB') {
                throw new RuntimeException('Existing OTP table ' . $table . ' must use InnoDB.');
            }

            $columnQuery = $pdo->prepare(
                'SELECT column_name FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = :table'
            );
            $columnQuery->execute(['table' => $table]);
            $actual = array_fill_keys($columnQuery->fetchAll(PDO::FETCH_COLUMN), true);
            foreach ($columns as $column) {
                if (!isset($actual[$column])) {
                    throw new RuntimeException('Existing OTP table ' . $table . ' is missing column ' . $column . '.');
                }
            }
        }

        $phoneVerifiedQuery = $pdo->prepare(
            'SELECT data_type FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = \'users\'
               AND column_name = \'phone_verified_at\' LIMIT 1'
        );
        $phoneVerifiedQuery->execute();
        if (strtolower((string) $phoneVerifiedQuery->fetchColumn()) !== 'datetime') {
            throw new RuntimeException('Existing phone_verified_at column has an incompatible type.');
        }
    }

    private function assertNoUntrackedLaterSchema(PDO $pdo): void
    {
        foreach (self::LATER_MIGRATION_MARKERS as [$table, $column]) {
            $present = $column === null
                ? $this->hasTable($pdo, $table)
                : $this->hasColumn($pdo, $table, $column);
            if ($present) {
                throw new RuntimeException(
                    'Untracked schema changes from later migrations were detected. Automatic baseline adoption was stopped.'
                );
            }
        }
    }

    private function recordMigration(PDO $pdo, string $directory, string $name): void
    {
        $path = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $name;
        $sql = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        if ($sql === false || trim($sql) === '') {
            throw new RuntimeException('Cannot verify legacy migration file: ' . $name);
        }

        $insert = $pdo->prepare(
            'INSERT INTO schema_migrations (migration, checksum, applied_at)
             VALUES (:migration, :checksum, UTC_TIMESTAMP(6))'
        );
        $insert->execute([
            'migration' => $name,
            'checksum' => hash('sha256', $sql),
        ]);
    }

    private function hasRecordedMigration(PDO $pdo, string $name): bool
    {
        $query = $pdo->prepare('SELECT 1 FROM schema_migrations WHERE migration = :migration LIMIT 1');
        $query->execute(['migration' => $name]);
        return $query->fetchColumn() !== false;
    }

    private function countTables(PDO $pdo, array $tables): int
    {
        $placeholders = implode(',', array_fill(0, count($tables), '?'));
        $query = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name IN (' . $placeholders . ')'
        );
        $query->execute($tables);
        return (int) $query->fetchColumn();
    }

    private function countNonLedgerTables(PDO $pdo): int
    {
        $query = $pdo->query(
            'SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name <> \'schema_migrations\''
        );
        return (int) $query->fetchColumn();
    }

    private function hasTable(PDO $pdo, string $table): bool
    {
        $query = $pdo->prepare(
            'SELECT 1 FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = :table LIMIT 1'
        );
        $query->execute(['table' => $table]);
        return $query->fetchColumn() !== false;
    }

    private function hasColumn(PDO $pdo, string $table, string $column): bool
    {
        $query = $pdo->prepare(
            'SELECT 1 FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = :table AND column_name = :column LIMIT 1'
        );
        $query->execute(['table' => $table, 'column' => $column]);
        return $query->fetchColumn() !== false;
    }

    private function columnIsNullable(PDO $pdo, string $table, string $column): bool
    {
        $query = $pdo->prepare(
            'SELECT is_nullable FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = :table AND column_name = :column LIMIT 1'
        );
        $query->execute(['table' => $table, 'column' => $column]);
        $nullable = $query->fetchColumn();
        if ($nullable === false) {
            return false;
        }
        return strtoupper((string) $nullable) === 'YES';
    }
}
