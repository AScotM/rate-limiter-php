<?php
declare(strict_types=1);

require_once __DIR__ . '/Clock.php';
require_once __DIR__ . '/Policy.php';
require_once __DIR__ . '/StateStore.php';

final class RateLimiter
{
    public const VERSION = '2.0.0';
    private StateStore $store;
    private LimiterClock $clock;
    private string $boot;

    public function __construct(
        float $ratePerSecond,
        float $capacity,
        ?string $stateFile = null,
        private float $pollInterval = 0.02,
        private string $algorithm = 'token',
        private int $historyLimit = 0,
        ?LimiterClock $clock = null
    ) {
        LimiterPolicy::limits($ratePerSecond, $capacity);
        LimiterPolicy::positive($pollInterval, 'Poll interval');
        if (!in_array($algorithm, LimiterPolicy::NAMES, true)) {
            throw new InvalidArgumentException('Choose token, leaky or sliding');
        }
        if ($historyLimit < 0 || $historyLimit > 10000) {
            throw new InvalidArgumentException('History must be between 0 and 10000');
        }
        $this->clock = $clock ?? new SystemLimiterClock();
        $this->boot = $stateFile === null ? 'local' :
            trim((string) @file_get_contents('/proc/sys/kernel/random/boot_id'));
        $wall = microtime(true);
        $this->store = new StateStore($stateFile, [
            'version' => 2, 'algorithm' => $algorithm,
            'rate' => $ratePerSecond, 'capacity' => $capacity, 'tokens' => $capacity,
            'created_at' => $wall, 'since' => $wall, 'last_refill' => $wall,
            'tick' => $this->clock->now(), 'boot' => $this->boot,
            'events' => [], 'history' => [], 'stats' => self::emptyStats(),
        ]);
    }

    private static function emptyStats(): array
    {
        return [
            'total_checks' => 0, 'total_grants' => 0, 'total_denied' => 0,
            'total_wait_loops' => 0, 'total_timeouts' => 0, 'total_cancellations' => 0,
            'total_wait_successes' => 0, 'total_tokens_consumed' => 0.0,
            'total_wait_seconds' => 0.0, 'max_wait_seconds' => 0.0,
        ];
    }

    private function refresh(array &$state): void
    {
        if (!isset($state['version'])) {
            // The original token bucket stored Unix seconds only.
            $state += [
                'version' => 2, 'algorithm' => 'token', 'boot' => '', 'tick' => 0.0,
                'since' => $state['created_at'] ?? null, 'events' => [], 'history' => [],
            ];
        }
        LimiterPolicy::validate($state, $this->algorithm);
        $state['stats'] += self::emptyStats();
        $wall = microtime(true);
        $tick = $this->clock->now();
        $sameBoot = $this->boot !== '' && $state['boot'] === $this->boot;
        $elapsed = $sameBoot ? $tick - $state['tick'] : $wall - $state['last_refill'];
        LimiterPolicy::advance($state, max(0.0, $elapsed));
        $state['last_refill'] = $wall;
        $state['tick'] = $tick;
        $state['boot'] = $this->boot;
    }

    private function snapshot(): array
    {
        return $this->store->update(function (array &$state): array {
            $this->refresh($state);
            return $state;
        }, readOnly: true);
    }

    private function finish(
        array &$state, string $status, float $count, float $seconds, int $loops, float $retry
    ): array {
        $allowed = $status === 'granted';
        $stats = &$state['stats'];
        $stats['total_checks']++;
        $stats['total_wait_loops'] += $loops;
        $stats['total_wait_seconds'] += $seconds;
        $stats['max_wait_seconds'] = max($stats['max_wait_seconds'], $seconds);
        if ($allowed) {
            $stats['total_grants']++;
            $stats['total_tokens_consumed'] += $count;
            if ($loops > 0) {
                $stats['total_wait_successes']++;
            }
            LimiterPolicy::grant($state, $count);
        } else {
            $stats['total_denied']++;
            if ($status === 'timeout') {
                $stats['total_timeouts']++;
            } elseif ($status === 'cancelled') {
                $stats['total_cancellations']++;
            }
        }
        $result = [
            'allowed' => $allowed, 'status' => $status, 'tokens' => $count,
            'available_tokens' => $state['tokens'], 'wait_seconds' => $seconds,
            'retry_after_seconds' => $retry, 'recorded' => true,
        ];
        if ($this->historyLimit) {
            $state['history'][] = $result;
            $state['history'] = array_slice($state['history'], -$this->historyLimit);
        } else {
            $state['history'] = [];
        }
        return $result;
    }

    public function request(
        float $count = 1.0,
        bool $wait = false,
        ?float $maxWaitSeconds = null,
        ?callable $cancelled = null
    ): array {
        LimiterPolicy::positive($count, 'Count');
        if ($maxWaitSeconds !== null && (!is_finite($maxWaitSeconds) || $maxWaitSeconds < 0)) {
            throw new InvalidArgumentException('Timeout must be finite and nonnegative');
        }
        $start = $this->clock->now();
        $deadline = $maxWaitSeconds === null ? null : $start + $maxWaitSeconds;
        $loops = 0;
        while (true) {
            // Never run application callbacks or sleep while holding the file lock.
            $cancel = $cancelled !== null && $cancelled();
            $attempt = function (array &$state) use (
                $count, $wait, $start, $deadline, $maxWaitSeconds, $loops, $cancel
            ): array {
                $this->refresh($state);
                $retry = LimiterPolicy::delay($state, $count);
                $now = $this->clock->now();
                if ($cancel) {
                    $status = 'cancelled';
                } elseif ($maxWaitSeconds > 0 && $now >= $deadline) {
                    $status = 'timeout';
                } elseif ($retry <= 0) {
                    $status = 'granted';
                } elseif (!$wait) {
                    $status = 'denied';
                } elseif ($maxWaitSeconds === 0.0) {
                    $status = 'timeout';
                } else {
                    return ['status' => 'retry', 'delay' => $retry];
                }
                return $this->finish($state, $status, $count, $now - $start, $loops, $retry);
            };

            $result = $this->store->update($attempt, tryLock: $wait || $cancel || $deadline !== null);
            if ($result !== null && $result['status'] !== 'retry') {
                return $result;
            }
            $now = $this->clock->now();
            if ($result === null && ($cancel || ($deadline !== null && $now >= $deadline))) {
                // A contended file cannot safely receive a counter update here.
                return [
                    'status' => $cancel ? 'cancelled' : 'timeout', 'allowed' => false,
                    'tokens' => $count, 'available_tokens' => null, 'recorded' => false,
                    'wait_seconds' => $now - $start, 'retry_after_seconds' => null,
                ];
            }
            $delay = min($this->pollInterval, max(0.000001, $result['delay'] ?? $this->pollInterval));
            if ($deadline !== null) {
                $delay = min($delay, max(0.0, $deadline - $now));
            }
            if ($delay > 0) {
                $this->clock->sleep($delay);
                $loops++;
            }
        }
    }

    public function consume(float $count = 1.0): bool
    {
        return $this->request($count)['allowed'];
    }

    public function allowRequest(): bool { return $this->consume(); }
    public function allowRequests(float $count): bool { return $this->consume($count); }

    public function waitForTokens(
        float $count = 1.0, ?float $maxWaitSeconds = null, ?callable $cancelled = null
    ): bool {
        return $this->request($count, true, $maxWaitSeconds, $cancelled)['allowed'];
    }

    public function waitAndConsume(float $count = 1.0): void
    {
        $this->waitForTokens($count);
    }

    public function getWaitTime(float $count = 1.0): float
    {
        return LimiterPolicy::delay($this->snapshot(), $count);
    }

    public function getAvailableTokens(): float { return $this->snapshot()['tokens']; }
    public function getAvailableTokensInt(): int { return (int) $this->getAvailableTokens(); }
    public function getCapacity(): float { return $this->snapshot()['capacity']; }
    public function getRate(): float { return $this->snapshot()['rate']; }
    public function getHistory(): array { return $this->snapshot()['history']; }

    public function getAvailablePercentage(): float
    {
        $state = $this->snapshot();
        return $state['tokens'] / $state['capacity'];
    }

    public function isFull(): bool { return $this->getAvailablePercentage() >= 1.0; }

    public function configure(float $ratePerSecond, float $capacity): void
    {
        LimiterPolicy::limits($ratePerSecond, $capacity);
        $this->store->update(function (array &$state) use ($ratePerSecond, $capacity): void {
            $this->refresh($state);
            if ($state['events']) {
                throw new LogicException('Reset or drain the sliding window before reconfiguration');
            }
            $debt = $state['capacity'] - $state['tokens'];
            $state['tokens'] = $this->algorithm === 'leaky'
                ? max(0.0, $capacity - $debt) : min($capacity, $state['tokens']);
            $state['rate'] = $ratePerSecond;
            $state['capacity'] = $capacity;
        });
    }

    public function reset(): void
    {
        $this->store->update(function (array &$state): void {
            $this->refresh($state);
            $state['tokens'] = $state['capacity'];
            $state['events'] = $state['history'] = [];
            $state['stats'] = self::emptyStats();
            $state['since'] = $state['last_refill'];
        });
    }

    public function getStatistics(): array
    {
        $state = $this->snapshot();
        $stats = $state['stats'];
        $duration = $state['last_refill'] - $state['since'];
        return $stats + [
            'algorithm' => $this->algorithm, 'rate' => $state['rate'],
            'capacity' => $state['capacity'], 'tokens' => $state['tokens'],
            'available_tokens_int' => (int) $state['tokens'], 'created_at' => $state['created_at'],
            'uptime' => max(0.0, $state['last_refill'] - $state['created_at']),
            'shared' => $this->store->shared(),
            'grants_per_second' => $duration > 0 ? $stats['total_grants'] / $duration : 0,
            'mean_wait_seconds' => $stats['total_wait_seconds'] / max(1, $stats['total_checks']),
        ];
    }

    public function __toString(): string
    {
        $state = $this->snapshot();
        return sprintf('RateLimiter(rate=%.3f, capacity=%.3f, tokens=%.3f)',
            $state['rate'], $state['capacity'], $state['tokens']);
    }
}
