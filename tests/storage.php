<?php
declare(strict_types=1);

foreach (LimiterPolicy::NAMES as $mode) {
    $file = "$folder/$mode";
    $a = new RateLimiter(0.001, 2, $file, algorithm: $mode);
    $b = new RateLimiter(0.001, 2, $file, algorithm: $mode);
    check($a->consume(2) && !$b->consume(), "$mode shared limit");
    check($a->getStatistics()['total_checks'] === 2, "$mode persistent counters");
    $b->reset();
    $b->configure(1, 1);
    rejects(fn() => $a->consume(2), "$mode checks current shared capacity");
}
$file = "$folder/legacy";
file_put_contents($file, json_encode([
    'rate' => 0.001, 'capacity' => 10, 'tokens' => 2,
    'created_at' => microtime(true), 'last_refill' => microtime(true),
    'stats' => ['total_grants' => 4, 'total_checks' => 4],
]));
$r = new RateLimiter(5, 6, $file);
check($r->consume(2) && !$r->consume(), 'legacy balance retained');
check($r->getStatistics()['total_grants'] === 5, 'legacy counters retained');
check(json_decode(file_get_contents($file), true)['version'] === 2, 'migration persisted');
$original = file_get_contents($file);
rejects(fn() => (new RateLimiter(5, 6, $file, algorithm: 'sliding'))->consume(), 'mode mismatch');
check(file_get_contents($file) === $original, 'failed transaction did not replace state');
file_put_contents($file, '{bad');
rejects(fn() => $r->consume(), 'malformed JSON rejected');
check(file_get_contents($file) === '{bad', 'corrupt file unchanged');

$pool = new ClientPool(['alpha', 'beta'], 0.001, 1, "$folder/group");
check($pool->forClient('alpha')->consume(), 'first client');
check(!$pool->forClient('alpha')->consume(), 'first client exhausted');
check($pool->forClient('beta')->consume(), 'independent client');
rejects(fn() => $pool->forClient('unknown'), 'unregistered client');

$file = "$folder/busy";
$lock = fopen($file . '.lock', 'c+');
flock($lock, LOCK_EX);
try {
    $r = new RateLimiter(1, 1, $file);
    $outcome = $r->request(1, true, 0.01);
    check(!$outcome['recorded'] && $outcome['status'] === 'timeout', 'bounded lock acquisition');
} finally {
    fclose($lock);
}

$file = "$folder/workers";
$jobs = [];
for ($i = 0; $i < 12; $i++) {
    $jobs[] = launch(['--state', $file, '--capacity', '3', '--rate', '0.001',
        '--requests', '1', '--json']);
}
$grants = 0;
foreach ($jobs as $job) {
    $row = json_decode(collect($job), true, 64, JSON_THROW_ON_ERROR);
    $grants += (int) $row['requests'][0]['allowed'];
}
check($grants === 3, '12 PHP processes share exactly three grants');
$stats = (new RateLimiter(1, 3, $file))->getStatistics();
check($stats['total_checks'] === 12 && $stats['total_denied'] === 9, 'no lost counter updates');
