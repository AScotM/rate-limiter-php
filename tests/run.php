<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/main.php';

final class VirtualClock implements LimiterClock
{
    public float $time = 0;
    public float $oversleep = 0;
    public function now(): float { return $this->time; }
    public function sleep(float $seconds): void { $this->time += $seconds + $this->oversleep; }
}

function check(bool $ok, string $label): void
{
    static $number = 0;
    if (!$ok) {
        throw new RuntimeException("Failed: $label");
    }
    echo 'ok ', ++$number, " - $label\n";
}

function rejects(callable $action, string $label): void
{
    try {
        $action();
    } catch (Exception $expected) {
        check(true, $label);
        return;
    }
    check(false, $label);
}

function launch(array $args): array
{
    $cmd = [PHP_BINARY, dirname(__DIR__) . '/main.php', ...$args];
    $child = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($child)) {
        throw new RuntimeException('Cannot start PHP CLI subprocess');
    }
    return [$child, $pipes];
}

function collect(array $job, int $expected = 0): string
{
    [$child, $pipes] = $job;
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($child) !== $expected) {
        throw new RuntimeException("Unexpected CLI exit: $errors");
    }
    return $output;
}

function outputJson(array $args): array
{
    return json_decode(collect(launch([...$args, '--json'])), true, 64, JSON_THROW_ON_ERROR);
}

$folder = sys_get_temp_dir() . '/limiter-' . bin2hex(random_bytes(8));
mkdir($folder, 0700);
try {
    require __DIR__ . '/policies.php';
    require __DIR__ . '/storage.php';
    require __DIR__ . '/cli.php';
    echo "All tests passed\n";
} finally {
    foreach (glob($folder . '/*') as $path) {
        unlink($path);
    }
    rmdir($folder);
}
