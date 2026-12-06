<?php

declare(strict_types=1);

use App\Core\Database;
use App\Core\Env;
use App\Services\MigrationRunner;

require dirname(__DIR__) . '/vendor/autoload.php';
Env::load(dirname(__DIR__) . '/.env');

$databaseName = (string) Env::get('DB_DATABASE', '');
if (getenv('TEREDI_CI_DATABASE') !== '1' || !str_ends_with(strtolower($databaseName), '_test')) {
    throw new RuntimeException('Migration install integration test is restricted to an explicitly enabled *_test database.');
}

$runner = new MigrationRunner(
    Database::connection(),
    dirname(__DIR__) . '/database/migrations'
);

$steps = 0;
while (true) {
    $result = $runner->applyNext();
    if (!$result['applied']) {
        break;
    }
    $steps++;
    if ($steps > 20) {
        throw new RuntimeException('Migration install integration test did not converge.');
    }
}

$state = $runner->status();
if ($state['blocked'] || $state['pending'] !== [] || $state['applied'] !== 15) {
    throw new RuntimeException('The browser migration runner did not install the complete schema in the disposable CI database.');
}

$repeat = $runner->applyNext();
if ($repeat['applied'] || $repeat['remaining'] !== 0) {
    throw new RuntimeException('The completed schema installation is not idempotent.');
}

echo "Fresh database browser migration install and idempotency tests passed.\n";
