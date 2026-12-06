<?php

declare(strict_types=1);

// Separate request path for browser migration installer POST submissions.
if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
    header('Location: /installer.php', true, 303);
    exit;
}

require __DIR__ . '/installer.php';
