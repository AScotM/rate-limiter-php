# rate-limiter-php 2.0.0

A PHP library and CLI demonstration for rate limiting inside one process or
across PHP workers on a single Linux host. The default policy is a token
bucket. The library uses PHP built-ins and requires no Composer packages.

## Quick start

Use PHP 8.1 or later with the CLI installed. Run from the extracted directory.
The tests need proc_open and a writable temporary directory.

```bash
php main.php --version
php main.php --test
php main.php --rate 5 --capacity 10 --requests 15
php main.php --rate 2 --capacity 1 --requests 3 --wait --timeout 0.75
php main.php --help
```

By default the demonstration starts full. With ten tokens and fifteen
immediate one-token requests, expect about ten grants and five denials.
Without --state each invocation starts a new budget.

## Upgrading from the single-file version

1. Keep main.php and src/ together. Include tests/ for --test.
2. Stop all older workers that use the same state file. Back up the JSON file.
   The old code locks the data file. This release locks a stable .lock sidecar.
   Running both versions together can lose updates.
3. Start the new version with the existing --state path and the token policy.
   On the first successful update it writes version 2 state. The original
   balance accrues elapsed credit. Existing counters carry over, including
   any retries previously counted as denials.
4. Use a separate state path for a different algorithm. For rollback, stop
   the new workers and restore the old backup before restarting old code.

State files open on the first operation. Stored limits take precedence over
constructor and CLI defaults. --reset clears counters, history and outstanding
charges and restores the stored capacity. Use configure() to change limits.

## Algorithms and costs

| --algorithm | Rule |
| --- | --- |
| token | Earn credit continuously at the configured rate, up to capacity |
| leaky | Drain outstanding work continuously at the configured rate |
| sliding | Each grant occupies capacity for capacity / rate seconds |

Token and leaky meters have equivalent admission behavior under fixed limits.
Leaky mode measures outstanding work. It does not schedule queued jobs.
With capacity 6 and rate 2 the sliding window permits six tokens in three
seconds. After spending all six together the full three seconds must pass
before any of those six become available again. A token bucket recovers one
token after 0.5 seconds.

Costs may be fractional and must be positive and no larger than capacity.
Sliding mode stores up to 100,000 live grants and scans them on each operation.
It throws on overflow. Drain or reset an active sliding window before changing
its limits. Token configuration preserves remaining credit up to the new cap.
Leaky configuration preserves outstanding work up to the new cap.

## Sharing budgets

```bash
mkdir -p -m 700 ./state
php main.php --state ./state/demo.json --rate 1 --capacity 3 --requests 3
php main.php --state ./state/demo.json --requests 1 --json
php main.php --state ./state/group --client alpha --client beta --requests 8 --format csv
```

The client named default uses the exact state path. Other clients use
BASE.client-ID.json. Each file has its own persistent .lock sidecar.
Repeat --client to alternate among fixed IDs. --requests counts the total
across clients. The pool supports up to 1,000 predeclared IDs. Use stable
application identifiers containing letters, digits, dots, underscores or
hyphens. Begin with a letter, digit or underscore. Maximum length is 64.

Use a dedicated local directory outside the web root, writable only by the
service account. All workers must use that account and the same paths,
algorithm and history limit. On SELinux systems choose a directory the
service is allowed to write. Never use an untrusted request value as a path.
Keep the lock file in place while workers run.

Every state change uses a separate lock, writes a private temporary file in
the same directory, flushes it, calls fsync and renames it over the data file.
This protects readers from partial replacements. Directory entries are not
fsynced. Power-loss durability is not guaranteed. Malformed JSON raises an
exception. A newly supplied empty file with no lock sidecar can initialize a
fresh bucket. No distributed coordination or network filesystem support is
assumed. Disk synchronization may limit throughput.

## PHP application example

```php
<?php
declare(strict_types=1);

require_once __DIR__ . '/src/ClientPool.php';

$pool = new ClientPool(
    clients: ['reports', 'exports'],
    rate: 5.0,
    capacity: 10.0,
    stateFile: '/var/lib/my-app/budget',
    history: 20
);

$limit = $pool->forClient('reports');
$result = $limit->request(count: 1.0, wait: true, maxWaitSeconds: 0.0);

if (!$result['recorded']) {
    http_response_code(503);
    exit;
}
if (!$result['allowed']) {
    http_response_code(429);
    header('Retry-After: ' . max(1, (int) ceil($result['retry_after_seconds'])));
    exit;
}
// Continue with the permitted work.
```

Create the state directory before running this example. Handle storage
exceptions according to your application's availability requirements.
The CLI is a demonstration. The application must call the library to enforce
a limit. In-memory objects last only as long as their PHP execution context.

## Waiting, outcomes and timing

- consume(), allowRequest() and allowRequests() return a boolean and do not
  wait for tokens. In shared mode they may block on the file lock.
- waitForTokens(cost, timeout, cancellationCallback) spends tokens on success
  and returns a boolean. waitAndConsume() waits without a deadline.
- request() returns a detailed outcome. A null timeout means no deadline.
  Zero allows one immediate attempt. Positive deadlines are exclusive.
  Admission is checked inside the lock. File I/O, callbacks and scheduling can
  extend the wall time before the method returns.
- Cancellation is checked outside the lock. The default polling interval is
  20 ms. Use short callbacks. Blocking waits occupy the calling worker.
- A timeout or cancellation while the lock remains busy returns recorded=false,
  with null balance and retry estimate. The shared counters cannot include
  these outcomes. The CLI omits the affected summary and exits with code 2.
- The monotonic clock drives deadlines and same-boot replenishment. For a
  previous boot, legacy state or an inaccessible Linux boot ID, shared state
  falls back to elapsed wall time. Wall-clock changes can affect this fallback.
- getAvailablePercentage() returns a fraction from zero to one. The original
  constructor arguments and public methods remain available.

## Exports and statistics

```bash
php main.php --algorithm sliding --history 3 --json > sample.json
php main.php --algorithm leaky --format csv > requests.csv
php main.php --state ./state/demo.json --requests 0 --format prometheus
```

JSON and CSV stream request rows as they finish. JSON includes a final
statistics object, keyed by ID for multiple clients. The optional JSON history
contains at most the last N records per client, up to 10,000. History is off
by default. A write with history disabled clears previous history.

total_checks counts final recorded outcomes. total_denied includes timeouts
and cancellations. Internal polling increments total_wait_loops only.
wait_seconds measures time to the decision including lock acquisition.
elapsed_seconds in CLI rows also includes state publication. retry_after_seconds
estimates time until enough credit is available, assuming no competing work.
mean_wait_seconds averages decision time across recorded attempts.
grants_per_second uses wall time since initialization or reset.

Prometheus output is a text snapshot. Use --requests 0 to inspect an existing
budget without spending tokens. No HTTP endpoint is started. Exit code 0
means the demo ran successfully, even when some requests were denied.
Exit code 1 indicates an error. Discard partial exports on failure.

## Editing guide

| File | Purpose |
| --- | --- |
| main.php | CLI entry point and compatibility include |
| src/RateLimiter.php | Public API, timing, outcome accounting and migration |
| src/Clock.php | Monotonic time and sleeping |
| src/Policy.php | Validation, refill, sliding expiry and cost calculations |
| src/StateStore.php | In-memory transactions, locking and atomic replacement |
| src/ClientPool.php | Fixed client registry and state paths |
| src/Cli.php | Argument parsing and output |
| tests/ | Simulated time, real process contention, migration and CLI tests |

## License

GNU General Public License version 3. See LICENSE.
