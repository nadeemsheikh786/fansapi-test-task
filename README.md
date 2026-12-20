# Profile refresh

A small Laravel 13 service that keeps profile data fresh. It holds accounts and
profiles, puts due profiles on a Redis queue, calls an upstream API for each
one, and stores the answer. Horizon runs the workers. Scout gives the profile
list a search box.

The service also carries the incident it was built for: an upstream format
change that erased like counts, failed requests that were stored as successful
refreshes, and one busy account that delayed every other account. The broken
handler is still in the code, so the failure can be reproduced on demand.

---

## 1. Setup

```bash
cp .env.example .env
docker compose up -d
composer install
php artisan key:generate
php artisan migrate --seed
php artisan test
```

`docker compose` starts MySQL 8 and Redis 7. The init script also creates a
`testing` database.

On Windows, PHP has no `pcntl` or `posix` extension. Horizon asks for both, so
install with:

```bash
composer install --ignore-platform-req=ext-pcntl --ignore-platform-req=ext-posix
```

The test suite and every evidence command still run. Horizon itself needs Linux
or macOS.

The test suite needs no service. It runs on an in-memory SQLite database, the
array cache and the sync queue, so `php artisan test` passes on a fresh clone
even before Docker is up. To run the same suite against the Docker database:

```bash
DB_CONNECTION=mysql DB_DATABASE=testing DB_USERNAME=refresh DB_PASSWORD=refresh php artisan test
```

These steps were run on a copy extracted from the delivered archive, in an empty
folder, with no vendor directory and no `.env`.
[`docs/evidence/05-unzip-verify.txt`](docs/evidence/05-unzip-verify.txt) holds
the output: 92 tests passed.

### Run it

```bash
php artisan horizon
```

```bash
php artisan schedule:work
```

The scheduler runs `profiles:dispatch-due` every minute. To dispatch once by
hand:

```bash
php artisan profiles:dispatch-due
```

The profile list is at `/profiles`, and `/profiles?q=madison` searches it.

### The local upstream

`UPSTREAM_SOURCE=fake` is the default. The fake upstream then answers inside the
worker, with no network at all. It is driven by a scenario per account: the
response format, a rate limit window, a share of HTTP 500 answers and a delay.

The same fake is also served over HTTP, for anyone who wants a real request:

```bash
PHP_CLI_SERVER_WORKERS=8 php artisan serve --port=8081
```

```bash
UPSTREAM_SOURCE=http php artisan queue:work --queue=refresh
```

The built-in PHP server is for local runs only. It is not a real upstream.

### The evidence commands

```bash
php artisan workload:run --handler=legacy --seed=42
```

```bash
php artisan workload:report --handler=legacy
```

```bash
php artisan workload:run --handler=fixed --seed=42
```

```bash
php artisan workload:report --handler=fixed
```

```bash
php artisan workload:crash-replay
```

```bash
php artisan refresh:handler-table --handler=legacy
```

```bash
php artisan refresh:handler-table --handler=fixed
```

`refresh:handler-table` runs the handler you name in the option, not the one
`REFRESH_HANDLER` selects. Without the option it shows the fixed handler.

---

## 2. What went wrong

Three separate faults met at the same time. No deployment of this service was
needed for any of them.

**The upstream changed its response shape.** It used to answer
`{"likes": 120000, "revision": 10}`. It now answers
`{"profile": {"likes": 121000}, "revision": 11}`. The old handler read
`$json['likes'] ?? 0`, so every profile it touched was written as 0 likes.

**Failed requests were stored as successful refreshes.** The old handler never
looked at the HTTP status. A 429 without `Retry-After` and a 500 with an empty
body both decoded to nothing, became 0 likes, and set `last_success_at`. The
monitoring showed a healthy refresh rate while the data was being erased.

**One account held the queue.** The old job retried inside the worker, the way
`Http::retry()` does. While the upstream rate limited one account, that
account's jobs slept in the worker processes. There was one queue, no
per-account limit and no cooldown, so every other account waited behind it and
the oldest waiting job kept getting older.

### The reproduction

The broken handler is at
[`app/Refresh/Legacy/LegacyRefreshHandler.php`](app/Refresh/Legacy/LegacyRefreshHandler.php).
The in-worker retry is at
[`app/Refresh/Legacy/SleepingUpstreamCaller.php`](app/Refresh/Legacy/SleepingUpstreamCaller.php).
`REFRESH_HANDLER=legacy` turns the whole old pipeline back on.

The git history shows the reproduction before the fix. The commit
`Reproduce data bug with legacy handler and failing tests` adds four tests that
describe the correct behaviour and fail against the old handler. The suite grew
after that commit. Point the whole correctness suite at the old handler today
and 8 of its 10 tests fail:

```bash
REFRESH_HANDLER=legacy php artisan test --filter=RefreshCorrectness
```

- [`docs/evidence/01-before-tests.txt`](docs/evidence/01-before-tests.txt) is
  that first failing run.
- [`docs/evidence/06-repeat-runs.txt`](docs/evidence/06-repeat-runs.txt) holds
  the 8 of 10 run above.
- [`docs/evidence/01-before-table.md`](docs/evidence/01-before-table.md) is what
  the old handler stores for each case.
- [`docs/evidence/02-after-table.md`](docs/evidence/02-after-table.md) is the
  same table for the handler that replaced it.

Every profile in the table starts at likes 120000, revision 10.

| Case | Old: stored likes | Old: counted as success | New: stored likes | New: outcome |
|---|---|---|---|---|
| legacy 200, likes 120000, revision 10 | 120000 | yes | 120000 | success |
| nested 200, likes 121000, revision 11 | 0 | yes | 121000 | success |
| 500 with an empty body | 0 | yes | 120000 | transient_error |
| 429 without Retry-After | 0 | yes | 120000 | rate_limited |
| revision 10 arrives after revision 11 | 120000 | yes | 121000 | stale_ignored |
| 200, nested body with no likes | 0 | yes | 120000 | malformed |

Run `php artisan test --group=legacy` to see the broken values asserted on
purpose. That group keeps the reproduction alive.

---

## 3. The fix

### 3.1 Read the body strictly

[`ProfilePayloadParser`](app/Refresh/ProfilePayloadParser.php) is the only place
that reads an upstream body.

1. An empty body, a body that is not JSON, or a top level that is not an object
   is `malformed_not_json`.
2. `profile.likes` wins. If only the top level has `likes`, that value is used
   and the format is recorded as `legacy`. If both exist and differ, the whole
   response is `malformed_conflicting_likes`: two different answers mean neither
   can be trusted.
3. A missing `likes` is `malformed_missing_likes`. **It never becomes 0.**
4. `likes` must be a PHP integer and not negative. A string `"121000"`, a float
   `121000.5`, a boolean or null is `malformed_invalid_likes`.
5. `revision` must be an integer above 0. It is read from the top level first,
   then from inside `profile`.
6. Optional fields (name, about, avatar, the other counts) never fail a refresh.
   A wrong type is dropped and logged.

Rule 4 is strict on purpose. A numeric string is easy to accept, but accepting
it hides the next upstream change instead of reporting it. The rule that cost
the data was a silent fallback, so this parser has none. The one place it is
lenient is the optional fields, because losing a display name is not worth
losing a refresh.

### 3.2 Decide what a response means

[`UpstreamErrorClassifier`](app/Refresh/UpstreamErrorClassifier.php) maps one
response to one outcome.

| Upstream result | Outcome | What happens |
|---|---|---|
| 200 and a valid body | `success` | write |
| 200 and an unusable body | `malformed` | no retry, job fails, data kept, error log |
| 200 and a body over 512 KB | `malformed` (`body_too_large`) | no retry |
| 429 with `Retry-After` | `rate_limited` | cooldown = min(Retry-After, 300 s) |
| 429 without `Retry-After` | `rate_limited` | cooldown = jittered wait, see 3.4 |
| 500, 502, 503, 504 | `transient_error` | retry with jittered backoff |
| Connection failure or timeout | `transient_error` | retry with jittered backoff |
| 401, 403 | `permanent_error` (`auth`) | no retry, error log, the account needs attention |
| 404, 410 | `permanent_error` (`not_found`) | no retry, next refresh pushed to 72 h |
| Any other 4xx | `permanent_error` | no retry |

A malformed body is never retried. A format change is not temporary, and
retrying only adds load to an upstream that already has trouble.

### 3.3 Guard every write

[`ProfileWriter`](app/Refresh/ProfileWriter.php) is the only class that changes
profile data. A success is one conditional update inside a transaction:

```sql
UPDATE profiles
   SET likes_count = ?, upstream_revision = ?, ...,
       last_attempt_at = NOW(), last_attempt_outcome = 'success',
       last_success_at = NOW(), consecutive_failures = 0,
       next_refresh_at = ?, refresh_pending_since = NULL
 WHERE id = ?
   AND (upstream_revision IS NULL OR upstream_revision <= ?)
```

- One row changed: the response became the stored state.
- Zero rows changed: a newer revision is already stored. The attempt is recorded
  as `stale_ignored`. No data column and no `last_success_at` is touched.
- The guard uses `<=`, not `<`. The same revision twice writes the same values
  again, which is a harmless repeat and not a false "stale".

`last_failure_code` is left alone on success, so the last failure stays readable
as history.

A failed attempt goes through a separate method that writes only
`last_attempt_*`, `last_failure_*` and `consecutive_failures`. It can never
reach `likes_count`, `upstream_revision` or `last_success_at`. That is why a
429, a 500 or a broken body cannot reduce a stored count.

The three groups are separate columns, so "when did we last try", "when did we
last succeed" and "what failed last" stay distinguishable: `last_attempt_at`
with `last_attempt_outcome`, `last_success_at`, and `last_failure_at` with
`last_failure_code` and `last_failure_message`.

`consecutive_failures` counts refresh cycles, not calls. It grows by one when a
job gives up, not once per upstream call, so one bad cycle does not push the
next refresh days away.

**Refresh interval.** Above 100000 likes a profile is refreshed every 24 hours,
otherwise every 72 hours. Exactly 100000 gives 72 hours. A profile that was
never fetched also gives 72 hours, because unknown must not be treated as
popular.

### 3.4 Wait properly

[`Backoff`](app/Refresh/Backoff.php) uses full jitter:
`delay = random(1, min(cap, base * 2^attempt))`, with base 2 s and cap 120 s.
For a 429 without `Retry-After` the ceiling starts at 15 s and doubles per
attempt, up to 300 s.

The random source is injected, so tests reproduce exact delays. Jitter matters
because without it every job of a rate limited account wakes in the same second
and the upstream is hit by the same burst again.

### 3.5 Keep the queue moving

[`AccountGate`](app/Jobs/Middleware/AccountGate.php) runs before the job body.

1. If the account is in cooldown, the job is released with the remaining seconds
   plus 0 to 3 seconds of spread. **It makes no upstream call.**
2. Otherwise it takes one of the account's concurrency slots. With no free slot
   the job is released after 1 to 5 seconds.
3. A 429 inside the job starts the account cooldown, and the job is released
   with the same delay.

The cooldown lives in Redis with a lifetime, so a rate limit costs no database
write and clears itself. The attempt row still records it, for the evidence.

This protects the other accounts in three ways. Released jobs leave the ready
queue and wait in the delayed set, so they hold no worker process. The
concurrency slots cap how many workers one account can use at once. And
`profiles:dispatch-due` skips accounts in cooldown and dispatches at most 50
jobs per account per tick, so one busy account cannot fill the queue ahead of
the others.

The dispatcher claims each profile with a conditional update before it
dispatches, so two overlapping ticks cannot queue the same profile twice. A
profile whose job was lost is taken back after 45 minutes.

---

## 4. Timeouts

The timeouts only protect the system in one order.

| Setting | Value | Why |
|---|---|---|
| HTTP connect timeout | 3 s | |
| HTTP total timeout | 10 s | below the job timeout, with room for the database write |
| Job `$timeout` | 30 s | the worker kills the job process after this |
| Horizon supervisor `timeout` | 60 s | at least the job timeout |
| Redis `retry_after` | 90 s | **above** the longest job timeout. Below it, Redis hands a running job to a second worker |
| `WithoutOverlapping` `expireAfter` | 120 s | above `retry_after`, so the lock lives as long as the job can |
| Job `retryUntil` | 30 min | the whole retry window |
| Stale pending recovery | 45 min | above `retryUntil` |

[`tests/Unit/TimeoutChainTest.php`](tests/Unit/TimeoutChainTest.php) asserts this
order from the config. A later change to one number cannot break the chain in
silence.

### Two workers on the same attempt

Three layers, in order:

1. `retry_after` is above the job timeout, so the worker kills the job before
   the queue offers it to anyone else.
2. `WithoutOverlapping("profile:{id}")` holds a lock per profile. A second copy
   releases itself instead of calling the upstream.
3. The revision guard in `ProfileWriter`. If both copies still run, the older
   revision cannot overwrite the newer one, and the same revision writes the
   same values.

Layer 3 is the one that holds when the first two fail, which is why the guard
lives in the SQL and not in PHP.

---

## 5. Before and after

Both runs use the same seed, the same two accounts and the same profiles: a
noisy account with 60 profiles that the upstream rate limits for the first 20
seconds and then answers with 10 % HTTP 500, and a healthy account with 21
profiles that gets both response formats. One profile starts at likes 120000,
revision 10.

The numbers come from
[`docs/evidence/workload-legacy.json`](docs/evidence/workload-legacy.json) and
[`docs/evidence/workload-fixed.json`](docs/evidence/workload-fixed.json).

| Measure | Legacy | Fixed |
|---|---|---|
| Profiles left with likes = 0 | 72 of 81 | 0 of 81 |
| Noisy account: profiles left with usable likes | 0 of 60 | 60 of 60 |
| Healthy account: profiles left with usable likes | 9 of 21 | 21 of 21 |
| The example profile | 120000 → **0** | 120000 → **121000**, revision 11 |
| Claimed successes, both accounts | 81 | 81 |
| Upstream calls before the healthy account's first stored refresh | 59 | 1 |
| Oldest waiting job, healthy account, highest | 21 s | 6 s |
| Upstream calls per claimed success, noisy account | 1.00 | 1.18 |
| Outcomes recorded, noisy account | success 60 | success 60, transient_error 9, rate_limited 2 |

Those are the values of one run of each handler. I ran each handler 3 more
times and recorded which numbers hold, in
[`docs/evidence/06-repeat-runs.txt`](docs/evidence/06-repeat-runs.txt). The
first 4 rows came out the same every time. The last 3 rows moved a little. The
wall-clock row moved a lot: 25 s, 25 s and 60 s for the legacy run on the same
machine. Read the wall-clock row as an illustration, not as a measurement.

Two numbers carry the whole story.

**81 claimed successes in both runs.** The old pipeline reported a perfect
refresh rate while it wrote 0 into 72 profiles. A dashboard could not have shown
this. Only a check of the stored values could.

**About 59 against 1.** That is how many upstream calls of other accounts
finished before the healthy account got its first stored refresh. In the old run
the healthy account waited behind the entire noisy account. With the account gate
it waited behind one call. Over 6 runs the legacy value fell between 56 and 60,
and the fixed value was 1 every time. The exact legacy number moves, because the
worker still picks up whichever job is ready first. The size of the gap does not
move, and counting in calls instead of seconds keeps the comparison far steadier
than the wall clock, which ranged from 21 s to 60 s over the same runs.

The 1.18 calls per success in the fixed run is the price: retries and cooldowns
mean more upstream calls for the same number of refreshes. That is the right
trade, and it is a number worth watching per account in production.

### The crash replay

[`docs/evidence/03-crash-replay.txt`](docs/evidence/03-crash-replay.txt).

A worker is killed right after the write, so the job is never acknowledged. The
queue hands it back after `retry_after`. The second worker finds the overlap
lock of the dead worker and puts the job back without calling the upstream. Once
the lock expires a third worker runs it, reads the same revision, and the
conditional update writes the same values again. The result is two attempt rows,
one profile state and no failed job.

What that run does **not** prove: the worker calls `exit(1)`, so it is not a
`SIGKILL` and not an out-of-memory kill; the process stops after the commit and
never inside it; there is no Redis failover and no lost acknowledgement, because
the run uses the database queue driver; there is no network break between the
worker and the database; everything runs on one host against a local fake
upstream.

---

## 6. Observability

The channel `refresh` writes one JSON line per event to
`storage/logs/refresh-*.log`. Job middleware fills the shared context once per
attempt, so every line of one attempt carries `account_id`, `profile_id`,
`username`, `job_uuid`, `attempt_no` and `worker_pid`.

Events: `refresh.dispatched`, `refresh.attempt.started`,
`refresh.attempt.success`, `refresh.attempt.stale_ignored`,
`refresh.attempt.rate_limited`, `refresh.attempt.transient_error`,
`refresh.attempt.malformed`, `refresh.attempt.permanent_error`,
`refresh.released`, `refresh.failed`, `refresh.payload.fields_dropped`,
`account.cooldown.started`, `account.cooldown.cleared` and
`refresh.dispatch.skipped_account`.

Each carries `http_status`, `error_code`, `revision`, `likes`, `duration_ms` and
`delay_s` where they apply.

A Monolog processor masks `authorization`, `cookie`, `token`, `api_token`,
`x-bc`, `sign`, `password` and `secret` at any depth, and keeps only the path of
a URL, because a query string can carry a signature.
[`docs/evidence/04-secret-scan.txt`](docs/evidence/04-secret-scan.txt) is a scan
of the logs after a full workload run. No token appears.

`refresh_attempts` holds one row per upstream call. It is the audit trail:
outcome, status, error code, response format, revision, likes, retry delay,
duration, worker pid and the timestamps. At scale this table needs partitions or
a time-series store; see section 7.

---

## 7. Scaling

50 million jobs a day is about 579 jobs a second on average. The peak is
unknown, and the average is the wrong number to build on. The first thing to
measure is arrivals per minute over a full week, then plan on the 99th
percentile minute, not the mean.

**Workers.** By Little's law, busy workers = arrival rate × job duration. At 579
jobs a second and 0.8 s per job that is about 460 busy workers before retries.
Retries multiply this. In this workload the noisy account needed 1.18 upstream
calls per refresh; under a real 429 storm that ratio reaches 3 to 5, so the
worker pool has to be sized from the measured ratio per account, not from the
happy path.

**Where the jobs come from.** Jobs a day = hot profiles + cold profiles ÷ 3. So
50 million a day means tens of millions of profiles, and the real hot and cold
split has to be measured before any of this is planned.

**Database.** About 579 profile updates a second plus at least 579 attempt
inserts a second, which is more than 50 million attempt rows a day.

**Redis.** Ready list length, delayed set size, which grows with every cooldown,
memory, and the Horizon metric writes.

**Upstream.** The per-account rate limits, and what share of all jobs the
largest accounts take.

The first bottleneck in this design is MySQL. The `refresh_attempts` inserts and
the scheduler scan on `next_refresh_at` both grow with every job. The evidence
to collect is insert latency at the 99th percentile, rows a day, index size,
scheduler tick duration and lock waits.

The first change would be to stop writing one attempt row per call into the main
database. Keep the last attempt on `profiles`, and send the attempt stream to
logs or to a partitioned table with short retention. After that, shard the
scheduler by account id, so one tick does not scan every due profile.

The local workload does not prove that this system handles 50 million jobs a
day. It runs 81 profiles on one host. It shows that the data rules and the
account isolation behave as described, and nothing about throughput.

---

## 8. If this happened in production

**First 15 minutes.**

1. Read Horizon: wait time per queue and failed jobs. Read the logs grouped by
   `error_code` and `account_id`, to see which accounts the upstream refuses.
2. Measure the damage: count profiles where `likes_count = 0` and
   `last_success_at` is inside the incident window. That query is the whole
   decision.
3. Stop the bleeding before anything else: set `REFRESH_WRITES_ENABLED=false`.
   The scheduler then dispatches nothing and no further profile is overwritten.
   Do not flush the queues. The payloads and the attempt rows are the evidence.

**Rollout of the fix.**

1. Deploy with `REFRESH_HANDLER=fixed` for one account, then 10 %, then all.
2. Watch: the share of `malformed` outcomes, the success ratio, upstream calls
   per success, the age of the oldest waiting job, and the count of
   `likes_count = 0` rows.

**Roll back when** the malformed rate passes its threshold, the success ratio
falls below the baseline, or the oldest job age keeps rising for 10 minutes.

The rollback target is **writes off**, not the old handler. Going back to the
old handler brings the data loss back, which is worse than not refreshing at
all.

**Recovery is complete when** the oldest waiting job age is back under the
refresh interval, the `likes_count = 0` count stops growing, the damaged
profiles have been re-queued and refreshed, and a sample of profiles matches the
upstream. Where the upstream cannot return an old value, it has to come from a
backup.

---

## 9. What is not done, and what is not verified

This is the honest list.

**The evidence runs did not use MySQL, Redis or Horizon.** I could not start a
background service on the machine I built this on, so every run in
`docs/evidence/` used SQLite and the database queue driver. `docker-compose.yml`
ships MySQL 8 and Redis 7, `.env.example` points at them, and the Horizon
supervisor is configured, but **I have not run Horizon or the Redis queue
myself.** The revision guard, the conditional update, the release and retry
behaviour and the `retry_after` reclaim were all exercised, but on SQLite and the
database queue. The SQL is ordinary portable SQL and the queue contract is the
same, so I expect the same behaviour on MySQL and Redis. I did not watch it.

**The workload runs in one process.** `workload:run` uses the real queue, the
real job and Laravel's own `Worker` class, but it takes several jobs per loop in
a single process instead of running several worker hosts. Wall-clock numbers from
it vary between runs by a factor of more than 2, which is why the headline
fairness number is counted in upstream calls and not in seconds. That call count
is steadier, but it is not fixed either: over 6 runs it fell between 56 and 60
for the legacy pipeline. Only the data-correctness numbers repeated exactly.
[`docs/evidence/06-repeat-runs.txt`](docs/evidence/06-repeat-runs.txt) holds all
6 runs.

**There was no live fetch.** I had no provider key, so `HttpProfileSource` is
covered by `Http::fake` tests only and never ran against a real API. The base
URL, the path template and the token are config, so pointing it at a provider is
a config change plus a small mapper from that provider's shape to
`ParsedProfile`. I did not scrape onlyfans.com, and there is no cookie or token
in this repository.

**Also not done:** no authentication on `/profiles`, which is a read-only JSON
endpoint for local use; no metrics exporter, because the numbers come from the
log stream and the attempt rows; no partitioning of `refresh_attempts`, which
section 7 names as the first thing that has to change; the account cooldown is
per account and not per upstream endpoint, which is a guess that real rate limit
headers would correct.

**One known gap.** The dispatcher claims a profile and then dispatches it. If
the `ShouldBeUnique` lock rejects that dispatch, the profile stays marked as
pending with no job behind it, until the 45-minute stale rule takes it back. The
window is small and the recovery is automatic, but it is a gap, not a design.

---

## 10. Time spent

About 3 hours. The PHP toolchain was unpacked at 20:19 and the work finished the
same evening, after 23:25. `git log --format="%ad"` shows the commit times.

The first working version was done at 21:37, in about 1 hour 20 minutes. The
rest went on a verification pass: re-running every evidence command from a clean
state, repeating the workload 6 times to find out which numbers actually hold,
and fixing what that found. [`AI.md`](AI.md) records what I checked by hand and
the mistakes that pass caught.
