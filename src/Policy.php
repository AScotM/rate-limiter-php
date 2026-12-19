<?php
declare(strict_types=1);

final class LimiterPolicy
{
    public const NAMES = ['token', 'leaky', 'sliding'];
    private const MAX_EVENTS = 100000;

    public static function positive(float $value, string $name): void
    {
        if (!is_finite($value) || $value <= 0) {
            throw new InvalidArgumentException("$name must be finite and positive");
        }
    }

    public static function limits(float $rate, float $capacity): void
    {
        self::positive($rate, 'Rate');
        self::positive($capacity, 'Capacity');
        self::positive($capacity / $rate, 'Refill period');
    }

    public static function validate(array $state, string $algorithm): void
    {
        if (($state['version'] ?? 1) !== 2 || ($state['algorithm'] ?? '') !== $algorithm) {
            throw new RuntimeException('State version or algorithm mismatch');
        }
        foreach (['tokens', 'rate', 'capacity', 'last_refill', 'created_at', 'since', 'tick'] as $key) {
            $value = $state[$key] ?? null;
            if ((!is_int($value) && !is_float($value)) || !is_finite($value) || $value < 0) {
                throw new RuntimeException("Invalid stored $key");
            }
        }
        self::limits($state['rate'], $state['capacity']);
        if ($state['tokens'] > $state['capacity'] || !is_array($state['stats'] ?? null)
            || !is_array($state['events'] ?? null) || !is_array($state['history'] ?? null)
            || !is_string($state['boot'] ?? null)) {
            throw new RuntimeException('Malformed limiter state');
        }
        foreach ($state['stats'] as $value) {
            if ((!is_float($value) && !is_int($value)) || !is_finite($value) || $value < 0) {
                throw new RuntimeException('Invalid stored counter');
            }
        }
        $previous = 0;
        foreach ($state['events'] as $event) {
            if (!is_array($event) || !isset($event[0], $event[1])
                || !is_numeric($event[0]) || !is_numeric($event[1])
                || !is_finite((float) $event[0]) || !is_finite((float) $event[1])
                || $event[0] < $previous || $event[1] <= 0) {
                throw new RuntimeException('Invalid sliding window event');
            }
            $previous = $event[0];
        }
    }

    // Sliding events store remaining lifetimes, so they survive a host reboot.
    public static function advance(array &$state, float $elapsed): void
    {
        $capacity = $state['capacity'];
        $amount = $state['rate'] * $elapsed;
        if ($state['algorithm'] === 'sliding') {
            $live = [];
            $used = 0.0;
            foreach ($state['events'] as [$left, $cost]) {
                if ($left > $elapsed) {
                    $live[] = [$left - $elapsed, $cost];
                    $used += $cost;
                }
            }
            $state['events'] = $live;
            $state['tokens'] = max(0.0, $capacity - $used);
        } elseif ($state['algorithm'] === 'leaky') {
            $debt = $capacity - $state['tokens'];
            $state['tokens'] = $capacity - max(0.0, $debt - $amount);
        } else {
            $state['tokens'] = min($capacity, $state['tokens'] + $amount);
        }
    }

    public static function delay(array $state, float $cost): float
    {
        self::positive($cost, 'Count');
        if ($cost > $state['capacity']) {
            throw new InvalidArgumentException('Requested count exceeds bucket capacity');
        }
        $missing = $cost - $state['tokens'];
        if ($missing <= 0) {
            return 0.0;
        }
        if ($state['algorithm'] !== 'sliding') {
            return $missing / $state['rate'];
        }
        foreach ($state['events'] as [$left, $amount]) {
            $missing -= $amount;
            if ($missing <= 0) {
                return $left;
            }
        }
        return $left ?? throw new RuntimeException('Missing sliding window events');
    }

    public static function grant(array &$state, float $cost): void
    {
        if ($state['algorithm'] === 'sliding') {
            if (count($state['events']) >= self::MAX_EVENTS) {
                throw new OverflowException('Sliding window event limit reached');
            }
            $state['events'][] = [$state['capacity'] / $state['rate'], $cost];
        }
        $state['tokens'] -= $cost;
    }
}
