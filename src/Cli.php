<?php
declare(strict_types=1);

final class LimiterCli
{
    private const HELP = <<<'HELP'
Usage: php main.php [options]
  --rate N           Tokens per second (5)
  --capacity N       Maximum burst (10)
  --algorithm NAME   token, leaky or sliding
  --requests N       Total demo requests (15)
  --tokens N         Request cost (1)
  --client ID        Repeat to alternate among separate budgets
  --wait             Wait for capacity
  --timeout SEC      Requires --wait. Zero makes one immediate attempt
  --delay SEC        Pause between requests
  --state FILE       Persistent JSON state or client filename prefix
  --reset            Restore capacity and clear counters before the run
  --history N        Keep the latest N results per client (0 to 10000)
  --format NAME      text, json, csv or prometheus
  --json             Shorthand for --format json
  --help             Show usage
  --version          Print version
  --test             Run the test suite
HELP;

    private static function parse(array $argv): array
    {
        $options = [
            'rate' => 5.0, 'capacity' => 10.0, 'requests' => 15, 'tokens' => 1.0,
            'timeout' => null, 'delay' => 0.0, 'history' => 0, 'state' => null,
            'format' => 'text', 'algorithm' => 'token', 'clients' => [],
            'wait' => false, 'reset' => false,
        ];
        for ($i = 1; $i < count($argv); $i++) {
            $flag = $argv[$i];
            if (!str_starts_with($flag, '--')) {
                throw new InvalidArgumentException("Unexpected argument $flag");
            }
            $key = substr($flag, 2);
            if (in_array($key, ['help', 'version', 'test', 'wait', 'reset'], true)) {
                $options[$key] = true;
                continue;
            }
            if ($key === 'json') {
                $options['format'] = 'json';
                continue;
            }
            $value = $argv[++$i] ?? '';
            if ($value === '' || str_starts_with($value, '--')) {
                throw new InvalidArgumentException("Missing value for $flag");
            }
            if ($key === 'client') {
                $options['clients'][] = $value;
            } elseif (in_array($key, ['algorithm', 'state', 'format'], true)) {
                $options[$key] = $value;
            } elseif (in_array($key, ['requests', 'history'], true)) {
                $n = filter_var($value, FILTER_VALIDATE_INT);
                if ($n === false || $n < 0) {
                    throw new InvalidArgumentException("Expected a nonnegative integer for $flag");
                }
                $options[$key] = $n;
            } elseif (in_array($key, ['rate', 'capacity', 'tokens', 'timeout', 'delay'], true)) {
                if (!is_numeric($value) || !is_finite((float) $value) || (float) $value < 0) {
                    throw new InvalidArgumentException("Invalid number for $flag");
                }
                $options[$key] = (float) $value;
            } else {
                throw new InvalidArgumentException("Unknown option $flag");
            }
        }
        if ($options['timeout'] !== null && !$options['wait']) {
            throw new InvalidArgumentException('--timeout requires --wait');
        }
        if (!in_array($options['format'], ['text', 'json', 'csv', 'prometheus'], true)) {
            throw new InvalidArgumentException('Unknown output format');
        }
        LimiterPolicy::positive($options['tokens'], 'Tokens');
        $options['clients'] = $options['clients'] ?: ['default'];
        return $options;
    }

    public static function run(array $argv): int
    {
        $opt = self::parse($argv);
        if (!empty($opt['help'])) {
            echo self::HELP, PHP_EOL;
            return 0;
        }
        if (!empty($opt['version'])) {
            echo 'RateLimiter ', RateLimiter::VERSION, PHP_EOL;
            return 0;
        }
        if (!empty($opt['test'])) {
            require dirname(__DIR__) . '/tests/run.php';
            return 0;
        }
        $ids = $opt['clients'];
        $pool = new ClientPool($ids, $opt['rate'], $opt['capacity'], $opt['state'],
            $opt['algorithm'], $opt['history']);
        if ($opt['reset']) {
            foreach ($ids as $id) {
                $pool->forClient($id)->reset();
            }
        }
        $format = $opt['format'];
        $clock = new SystemLimiterClock();
        $busy = [];
        if ($format === 'json') {
            echo '{"requests":[';
        } elseif ($format === 'csv') {
            echo "request,client,status,allowed,elapsed_seconds,available_tokens,retry_after_seconds,recorded\n";
        }

        for ($i = 0; $i < $opt['requests']; $i++) {
            $id = $ids[$i % count($ids)];
            $started = $clock->now();
            $result = $pool->forClient($id)->request($opt['tokens'], $opt['wait'], $opt['timeout']);
            $result['elapsed_seconds'] = $clock->now() - $started;
            $result['request'] = $i + 1;
            $result['client'] = $id;
            if (!$result['recorded']) {
                $busy[$id] = true;
            }
            self::row($format, $result);
            if ($opt['delay'] > 0 && $i + 1 < $opt['requests']) {
                $clock->sleep($opt['delay']);
            }
        }

        $stats = $history = [];
        foreach ($ids as $id) {
            // Do not block on a statistics read after a lock timeout.
            $limit = $pool->forClient($id);
            $stats[$id] = isset($busy[$id]) ? null : $limit->getStatistics();
            if ($opt['history'] && $format === 'json') {
                $history[$id] = isset($busy[$id]) ? null : $limit->getHistory();
            }
        }
        if ($format === 'json') {
            $summary = count($ids) === 1 ? $stats[$ids[0]] : (object) $stats;
            echo '],"statistics":', json_encode($summary, JSON_THROW_ON_ERROR);
            if ($history) {
                echo ',"history":', json_encode((object) $history, JSON_THROW_ON_ERROR);
            }
            echo "}\n";
        } elseif ($format === 'prometheus') {
            self::metrics($stats);
        } elseif ($format === 'text') {
            foreach ($stats as $id => $values) {
                echo "\nStatistics [$id]\n";
                foreach ($values ?? [] as $name => $value) {
                    printf("  %-25s %s\n", $name, json_encode($value, JSON_THROW_ON_ERROR));
                }
            }
        }
        if ($busy) {
            fwrite(STDERR, "Lock busy. Some outcomes could not be recorded.\n");
            return 2;
        }
        return 0;
    }

    private static function row(string $format, array $row): void
    {
        if ($format === 'json') {
            echo $row['request'] === 1 ? '' : ',', json_encode($row, JSON_THROW_ON_ERROR);
        } elseif ($format === 'csv') {
            fputcsv(STDOUT, [
                $row['request'], $row['client'], $row['status'], (int) $row['allowed'],
                $row['elapsed_seconds'], $row['available_tokens'], $row['retry_after_seconds'],
                (int) $row['recorded'],
            ], ',', '"', '');
        } elseif ($format === 'text') {
            printf("Request %d [%s] %-10s %.6fs  tokens %s\n",
                $row['request'], $row['client'], strtoupper($row['status']),
                $row['elapsed_seconds'], $row['available_tokens'] === null
                    ? 'unknown' : sprintf('%.3f', $row['available_tokens']));
        }
    }

    private static function metrics(array $stats): void
    {
        $fields = ['total_checks', 'total_grants', 'total_denied', 'total_timeouts',
            'total_cancellations', 'total_tokens_consumed', 'total_wait_seconds',
            'tokens', 'grants_per_second', 'mean_wait_seconds', 'max_wait_seconds'];
        foreach ($fields as $field) {
            $type = str_starts_with($field, 'total_') ? 'counter' : 'gauge';
            echo "# TYPE rate_limiter_$field $type\n";
            foreach ($stats as $id => $row) {
                if ($row !== null) {
                    printf('rate_limiter_%s{client="%s",algorithm="%s"} %.12g' . PHP_EOL,
                        $field, $id, $row['algorithm'], $row[$field]);
                }
            }
        }
    }
}
