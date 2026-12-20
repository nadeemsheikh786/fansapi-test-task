# What the fixed handler stores

Generated with: php artisan refresh:handler-table --handler=fixed
Every profile starts at likes 120000, revision 10.

| Case | Stored likes | Stored revision | last_attempt_outcome | Counted as success |
|---|---|---|---|---|
| legacy 200, likes 120000, revision 10 | 120000 | 10 | success | yes |
| nested 200, likes 121000, revision 11 | 121000 | 11 | success | yes |
| 500 with an empty body | 120000 | 10 | transient_error | no |
| 429 without Retry-After | 120000 | 10 | rate_limited | no |
| revision 10 arrives after revision 11 | 121000 | 11 | stale_ignored | yes |
| 200 with a nested body that has no likes | 120000 | 10 | malformed | no |
