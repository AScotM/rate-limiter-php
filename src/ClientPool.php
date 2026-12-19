<?php
declare(strict_types=1);

require_once __DIR__ . '/RateLimiter.php';

/** Predeclare the clients so incoming requests cannot create unlimited files. */
final class ClientPool
{
    private array $limits = [];

    public function __construct(
        array $clients, float $rate, float $capacity, ?string $stateFile = null,
        string $algorithm = 'token', int $history = 0
    ) {
        if (!$clients || count($clients) > 1000) {
            throw new InvalidArgumentException('Choose between 1 and 1000 clients');
        }
        foreach ($clients as $id) {
            if (!is_string($id) || !preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}$/D', $id)
                || isset($this->limits[$id])) {
                throw new InvalidArgumentException('Invalid or duplicate client ID');
            }
            $path = $stateFile;
            if ($path !== null && $id !== 'default') {
                $path .= '.client-' . $id . '.json';
            }
            $this->limits[$id] = new RateLimiter($rate, $capacity, $path,
                algorithm: $algorithm, historyLimit: $history);
        }
    }

    public function forClient(string $id): RateLimiter
    {
        return $this->limits[$id] ?? throw new InvalidArgumentException('Unknown client');
    }
}
