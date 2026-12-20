# What the legacy handler stores

Generated with: php artisan refresh:handler-table --handler=legacy
Every profile starts at likes 120000, revision 10.

| Case | Stored likes | Stored revision | last_attempt_outcome | Counted as success |
|---|---|---|---|---|
| legacy 200, likes 120000, revision 10 | 120000 | 10 | success | yes |
| nested 200, likes 121000, revision 11 | 0 | 11 | success | yes |
| 500 with an empty body | 0 | 10 | success | yes |
| 429 without Retry-After | 0 | 10 | success | yes |
| revision 10 arrives after revision 11 | 120000 | 10 | success | yes |
| 200 with a nested body that has no likes | 0 | 12 | success | yes |

