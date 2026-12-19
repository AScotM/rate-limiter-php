<?php
declare(strict_types=1);

$result = outputJson(['--capacity', '1', '--requests', '2', '--rate', '0.01',
    '--wait', '--timeout', '0', '--history', '1']);
check($result['requests'][1]['status'] === 'timeout', 'CLI zero timeout');
check(count($result['history']['default']) === 1, 'JSON bounded history');
check(outputJson(['--requests', '0'])['requests'] === [], 'empty run');
$csv = collect(launch(['--requests', '2', '--client', 'a', '--client', 'b', '--format', 'csv']));
check(str_contains($csv, '2,b,granted,1'), 'CSV rotation');
$metrics = collect(launch(['--requests', '1', '--format', 'prometheus']));
check(str_contains($metrics, 'rate_limiter_total_grants{client="default",algorithm="token"} 1'), 'metrics');
collect(launch(['--wait', '--timeout', '-1']), 1);
check(true, 'invalid CLI timeout rejected');
$start = hrtime(true);
outputJson(['--delay', '1.2', '--requests', '2']);
check(hrtime(true) - $start >= 1200000000, 'delay longer than one second');
