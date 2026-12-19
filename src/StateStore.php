<?php
declare(strict_types=1);

/**
 * A transaction edits a private copy. Publish only successful changes.
 * Always lock a stable sidecar because rename replaces the data inode.
 */
final class StateStore
{
    private array $memory;

    public function __construct(private ?string $path, array $initial)
    {
        $this->memory = $initial;
        if ($path !== null && (trim($path) === '' || !is_dir(dirname($path)))) {
            throw new InvalidArgumentException('Choose a state file in an existing directory');
        }
    }

    public function shared(): bool
    {
        return $this->path !== null;
    }

    // A nonblocking lock miss returns null. The caller owns retry timing.
    public function update(callable $action, bool $tryLock = false, bool $readOnly = false): mixed
    {
        if (!$this->shared()) {
            $copy = $this->memory;
            $result = $action($copy);
            if (!$readOnly) {
                $this->memory = $copy;
            }
            return $result;
        }

        $fresh = !file_exists($this->path . ".lock");
        $lock = @fopen($this->path . '.lock', 'c+');
        if (!$lock) {
            throw new RuntimeException('Cannot open state lock');
        }
        try {
            if (!flock($lock, $tryLock ? LOCK_EX | LOCK_NB : LOCK_EX, $busy)) {
                if ($tryLock && $busy) {
                    return null;
                }
                throw new RuntimeException('Cannot acquire state lock');
            }
            clearstatcache(true, $this->path);
            $exists = file_exists($this->path) && !($fresh && filesize($this->path) === 0);
            $state = $exists ? $this->read() : $this->memory;
            $result = $action($state);
            if ((!$readOnly && ($result["status"] ?? "") !== "retry") || !$exists) {
                $this->replace($state);
            }
            return $result;
        } finally {
            fclose($lock);
        }
    }

    private function read(): array
    {
        $raw = @file_get_contents($this->path);
        if ($raw === false) {
            throw new RuntimeException('Cannot read shared state');
        }
        $state = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($state)) {
            throw new RuntimeException('Expected a JSON object in the state file');
        }
        return $state;
    }

    private function replace(array $state): void
    {
        $data = json_encode($state, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        $temp = $this->path . '.tmp.' . bin2hex(random_bytes(10));
        $stream = @fopen($temp, 'xb');
        if (!$stream) {
            throw new RuntimeException('Cannot create temporary state file');
        }
        try {
            if (!chmod($temp, 0600) || fwrite($stream, $data) !== strlen($data)
                || !fflush($stream) || !fsync($stream)) {
                throw new RuntimeException('Cannot persist complete state');
            }
            if (!fclose($stream) || !rename($temp, $this->path)) {
                throw new RuntimeException('Cannot publish updated state');
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (file_exists($temp)) {
                unlink($temp);
            }
        }
    }
}
