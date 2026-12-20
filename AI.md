# How this was built

## Tools

- Claude (chat) to think through the plan before any code: the data model, the
  order of the phases and what evidence each phase had to produce.
- Claude Code to write the code, run the commands and collect the evidence.
- Everything in `docs/evidence/` is command output. No number in `README.md` was
  typed by hand.

## What I checked by hand

- **Every test run.** I read the failures, not only the counts. The reproduction
  in `docs/evidence/01-before-tests.txt` was run before any fix existed, and the
  four failures match the four faults described in the README.
- **The conditional update.** I read the generated SQL and the affected-row
  handling in `ProfileWriter`, because the whole data guarantee rests on
  "affected rows = 1" against `upstream_revision <= ?`.
- **The timeout chain.** I worked out the order on paper first, then wrote
  `tests/Unit/TimeoutChainTest.php` to hold it. The test exists because the
  chain is easy to break by changing one number later.
- **The before and after numbers.** I read `workload-legacy.json` and
  `workload-fixed.json` and checked them against the database state, rather than
  trusting the Markdown summary the command prints.
- **The log output.** I opened `storage/logs/refresh-*.log` and read real lines,
  and scanned for the seeded account tokens.
- **The crash replay output, line by line.** That caught two real mistakes; see
  below.

## Mistakes caught during the work

**A readonly property that cannot exist.** `MalformedPayload` was written with
`public readonly string $code`. `Exception` already has a non-readonly `$code`,
so PHP refused to load the class. Renamed to `$errorCode`. Caught by running the
unit tests.

**The container cannot build `Illuminate\Queue\Worker`.** Its constructor takes
a plain callable, so `app(Worker::class)` fails. The correct handle is the
`queue.worker` binding. Caught on the first workload run.

**A faked HTTP response is one stream, not a new one each time.** The duplicate
execution test read an empty body on the second call and reported `malformed`,
which looked like a bug in the parser. It was the test: `Http::fake` with a
prebuilt response hands out the same stream, and `HttpProfileSource` reads the
stream to the end. Fixed by building a fresh response per request. Worth
recording, because the first reading of the failure blamed the wrong code.

**A "replay" that was not a replay.** The first crash replay showed revision 12
on the second run, because the fake upstream increases the revision on every
call. The point of the demonstration is that the *same* response written twice
changes nothing, so the fake now has a `static_revision` scenario. The output
looked plausible before this was noticed, which is the reason to read the
numbers and not the headline.

**A lock that expired during process start-up.** For the crash replay I
shortened the `WithoutOverlapping` lock to 8 seconds. The second worker then ran
the job anyway, because the wait plus two PHP boots was longer than the lock.
The ordering `retry_after < overlap expiry` has to survive process start-up, not
only arithmetic. Lengthened to 20 seconds for that run.

**A metric that moved with the machine.** The first "oldest waiting job" numbers
differed by a factor of three between two identical legacy runs, because the
workload harness is single-process and wall-clock bound. Those numbers were not
safe to put in a README. I added `upstream_calls_before_first_success`, counted
in upstream calls instead of seconds.

**Then I over-trusted the replacement.** Two runs of the new metric agreed, and
I wrote in the README that it does not depend on the machine. It does, a little.
Six runs, recorded in
[`docs/evidence/06-repeat-runs.txt`](docs/evidence/06-repeat-runs.txt), put the
legacy value between 56 and 60, while the fixed value was 1 every time. The
worker still picks up whichever job is ready first, so the exact count moves.
Only the data-correctness numbers repeated exactly: 72 profiles left at 0 under
the legacy handler, 0 under the fixed one, in every run. Two agreeing runs are
not evidence of stability, and the README now states the spread rather than a
single number.

**A command that defaulted to the broken handler.** `refresh:handler-table` took
`--handler=legacy` as its default, and it resolved the fixed handler through the
container, so `REFRESH_HANDLER=legacy` in the environment could override an
explicit `--handler=fixed`. Both evidence tables were correct, because they were
generated with the option set. A reviewer running the bare command would have
seen the broken table and read it as the current behaviour. The command now
defaults to `fixed`, builds the handler from the option alone, and rejects any
other value.

## Where I did not follow the plan

- **The plan used `Redis::funnel` for the per-account concurrency cap.** I used
  Laravel's atomic cache locks instead, so the same code runs on Redis in
  production and on the array store in tests. On Redis these are the same Lua
  based locks the funnel is built on.
- **The plan said a 429 without `Retry-After` waits "the jittered backoff".**
  Read literally that gives a cooldown of 1 to 4 seconds on the first attempt,
  which is far too short to answer a rate limit. The ceiling now starts at the
  configured 15 seconds and doubles per attempt, capped at 300.
- **The plan put the `REFRESH_WRITES_ENABLED` switch inside `ProfileWriter`.**
  There it would have recorded an attempt outcome for a write that never
  happened. The switch belongs in the dispatcher: with writes off, nothing is
  queued, so nothing can be overwritten.
- **`consecutive_failures` counts refresh cycles, not upstream calls.** Counting
  calls would push the next refresh 16 hours out after one bad cycle of five
  attempts.
- **The fixed handler is `ValidatingRefreshHandler`, not `RefreshHandler`.**
  `RefreshHandler` is the interface that both the old and the new handler
  implement, which is what lets `REFRESH_HANDLER` switch between them.

## Suggestions I did not take

These are the traps I watched for while writing, because each one would have
quietly undone part of the fix.

- `Http::retry()` inside the worker. It sleeps in the worker process and is
  exactly what let one account block every other account. It survives in the
  code only as `SleepingUpstreamCaller`, on the legacy path, to reproduce the
  incident.
- `retry_after` below the job timeout. That hands a still-running job to a
  second worker. A test now asserts the order.
- `$json['likes'] ?? 0`. The fallback that erased the data. The parser raises
  `malformed_missing_likes` instead, and a test asserts that a missing count
  stays null.
- `upstream_revision < ?` in the write guard. That turns an ordinary repeat into
  a false "stale" and loses a real update. The guard uses `<=`, and a test
  covers running the same response twice.

## What is not verified

The README has the full list in section 9. The short version:

- No run used MySQL, Redis or Horizon. I could not start a background service on
  the machine I built this on, so all evidence was produced on SQLite with the
  database queue driver.
- The workload simulates several workers inside one process.
- `HttpProfileSource` never called a real API. It is covered by `Http::fake`
  only.
- The crash replay stops a worker with `exit(1)` after the commit. It is not a
  `SIGKILL`, not an out-of-memory kill, and not a lost acknowledgement.
