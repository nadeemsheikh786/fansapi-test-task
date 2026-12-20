# Workload report: legacy handler

Generated at 2026-12-20T15:45:46+00:00.

| Account | Profiles | Upstream calls | Claimed successes | Profiles left with usable likes | Calls per claimed success | Oldest waiting job, max | Oldest waiting job, final |
|---|---|---|---|---|---|---|---|
| Noisy | 60 | 60 | 60 | 0 | 1 | 20 s | 0 s |
| Healthy | 21 | 21 | 21 | 9 | 1 | 21 s | 0 s |

## How long each account waited for its first stored refresh

Counted in upstream calls of all accounts, so the number does not
depend on how fast the machine is.

| Account | Upstream calls before its first stored refresh |
|---|---|
| Noisy | 0 |
| Healthy | 59 |

## Outcomes per account

- Noisy: success: 60
- Healthy: success: 21

## Data check

| Measure | Value |
|---|---|
| profiles | 81 |
| likes_count_zero | 72 |
| likes_count_null | 0 |
| never_succeeded | 0 |
| still_pending | 0 |
| failed_jobs | 0 |

## The example profile

It started at likes 120000, revision 10.

| Field | Value |
|---|---|
| likes_count | 0 |
| upstream_revision | 11 |
| last_attempt_outcome | success |
| last_failure_code | null |
