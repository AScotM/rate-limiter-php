<?php
declare(strict_types=1);

interface LimiterClock
{
    public function now(): float;
    public function sleep(float $seconds): void;
}

final class SystemLimiterClock implements LimiterClock
{
    public function now(): float
    {
        return hrtime(true) / 1e9;
    }

    public function sleep(float $seconds): void
    {
        $end = $this->now() + $seconds;
        while (($left = $end - $this->now()) > 0) {
            usleep((int) ceil(min(0.5, $left) * 1e6));
        }
    }
}
