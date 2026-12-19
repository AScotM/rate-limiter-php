<?php
declare(strict_types=1);

require_once __DIR__ . '/src/ClientPool.php';

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require_once __DIR__ . '/src/Cli.php';
    try {
        exit(LimiterCli::run($argv));
    } catch (Throwable $error) {
        fwrite(STDERR, 'Error: ' . $error->getMessage() . PHP_EOL);
        exit(1);
    }
}
