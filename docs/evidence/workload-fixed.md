# Workload report: fixed handler

Generated at 2026-12-20T15:48:20+00:00.

| Account | Profiles | Upstream calls | Claimed successes | Profiles left with usable likes | Calls per claimed success | Oldest waiting job, max | Oldest waiting job, final |
|---|---|---|---|---|---|---|---|
| Noisy | 60 | 71 | 60 | 60 | 1.18 | 26 s | 0 s |
| Healthy | 21 | 21 | 21 | 21 | 1 | 6 s | 0 s |

## How long each account waited for its first stored refresh

Counted in upstream calls of all accounts, so the number does not
depend on how fast the machine is.

| Account | Upstream calls before its first stored refresh |
|---|---|
| Noisy | 23 |
| Healthy | 1 |

## Outcomes per account

- Noisy: rate_limited: 2, success: 60, transient_error: 9
- Healthy: success: 21

## Data check

| Measure | Value |
|---|---|
| profiles | 81 |
| likes_count_zero | 0 |
| likes_count_null | 0 |
| never_succeeded | 0 |
| still_pending | 0 |
| failed_jobs | 0 |

## The example profile

It started at likes 120000, revision 10.

| Field | Value |
|---|---|
| likes_count | 121000 |
| upstream_revision | 11 |
| last_attempt_outcome | success |
| last_failure_code | null |
