<?php
declare(strict_types=1);

foreach (LimiterPolicy::NAMES as $mode) {
    $clock = new VirtualClock();
    $r = new RateLimiter(2, 4, pollInterval: 0.25, algorithm: $mode, historyLimit: 2, clock: $clock);
    check($r->allowRequests(4), "$mode burst");
    check(!$r->allowRequest(), "$mode exhausted");
    $delay = $mode === 'sliding' ? 2.0 : 0.5;
    check($r->getWaitTime() === $delay, "$mode predicted delay");
    $result = $r->request(1, true, 3);
    check($result['allowed'] && $result['wait_seconds'] === $delay, "$mode wait");
    $stats = $r->getStatistics();
    check($stats['total_checks'] === 3 && $stats['total_denied'] === 1, "$mode retry accounting");
    check($stats['total_wait_successes'] === 1, "$mode waited grant");
    check($stats['total_tokens_consumed'] === 5.0, "$mode token accounting");
    check(count($r->getHistory()) === 2, "$mode bounded history");
    $r->reset();
    check($r->isFull() && !$r->getHistory(), "$mode reset");
    check($r->consume(0.5) && $r->getAvailablePercentage() === 0.875, "$mode fractional");
    check($r->getAvailableTokensInt() === 3, "$mode integer balance");
    rejects(fn() => $r->consume(5), "$mode excessive request");
    $r->reset();
    $r->configure(10, 5);
    check($r->getCapacity() === 5.0 && $r->getRate() === 10.0, "$mode configure");
}
$clock = new VirtualClock();
$r = new RateLimiter(10, 1, pollInterval: 1, clock: $clock);
$r->consume();
$clock->oversleep = 0.03;
check(!$r->waitForTokens(1, 0.08), 'late wake-up rejected');
check($r->isFull(), 'timeout preserves credit');
check($r->waitForTokens(1, 0), 'zero timeout permits immediate success');
check(!$r->waitForTokens(1, 0), 'zero timeout rejects empty bucket');
check(!$r->waitForTokens(1, 0.005, function () use ($clock) {
    $clock->time += 0.2;
    return false;
}), 'slow callback cannot grant late');
check(!$r->waitForTokens(1, 1, fn() => true), 'cancellation');
check($r->getStatistics()['total_cancellations'] === 1, 'cancellation counted');
rejects(fn() => new RateLimiter(INF, 2), 'infinite rate');
rejects(fn() => new RateLimiter(2, NAN), 'invalid capacity');
rejects(fn() => $r->waitForTokens(1, -1), 'negative timeout');
rejects(fn() => $r->consume(0), 'zero cost');
$clock = new VirtualClock();
$r = new RateLimiter(1, 2, algorithm: 'sliding', clock: $clock);
$r->consume();
$clock->time = 1;
$r->consume();
check($r->getWaitTime(2) === 2.0, 'multiple expirations');
$clock->time = 2;
check($r->getAvailableTokens() === 1.0, 'oldest grant expires independently');
rejects(fn() => $r->configure(2, 4), 'active sliding window protected');
