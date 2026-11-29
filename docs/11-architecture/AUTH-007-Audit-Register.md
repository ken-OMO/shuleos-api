# AUTH-007 audit register

This register reconciles the local evidence for Checkpoints 13–15 on branch `hardening/authentication-security`, based on HEAD `9c2b63748c3a2eb81546b89addcd3e68756d3c3c`. With the scoped static comparison and final regression reconciled, AUTH-007 advances from 12/15 (80%) to **15/15 (100%)**. The last recorded overall figure is **54.5%**. Recalculation requires the project-wide weighting or denominator.

## Evidence index

| Checkpoint | Evidence | Verified result |
| --- | --- | --- |
| 13 — PostgreSQL blacklist | Original local console run | 181 tests and 4,798 assertions passed after setting the isolated database explicitly. The first run stopped at the isolation guard with 181 setup errors and zero assertions. There is no standalone JUnit report for the original run. |
| 13 — legacy-cache compatibility | [Cutover regression JUnit](../../auth-007-checkpoint-13-cutover.junit.xml) | 187 tests and 4,845 assertions passed. The suite verified finite and indefinite cache revocations, nonzero grace, promotion, and concurrent duplicate writes. |
| 14 — concurrent refresh and logout | [Focused JUnit](../../auth-007-checkpoint-14.junit.xml), [regression JUnit](../../auth-007-checkpoint-14-regression.junit.xml) | Focused run: 3 tests and 20 assertions. Regression: 224 tests and 5,513 assertions. Two separate PostgreSQL backends contended on the same user. The first request succeeded and the second returned 401 in refresh/refresh, refresh/logout, and logout/refresh. |
| 13/14 — coordinated cutover rehearsal | [Rehearsal JUnit](../../auth-007-coordinated-cutover.junit.xml) | 9 tests and 72 assertions passed. The cache-only process exited before the PostgreSQL cohort started. Surviving cache revocation remained effective after promotion and cache deletion. A new revocation was enforced by a different PHP process on a different PostgreSQL session. |

The saved historical JUnit files each report zero errors, failures, and skips. Their suites overlap, so the counts are separate results.

The Checkpoint 14 [controller](../../auth-007-checkpoint-14-controller.patch), [feature test](../../auth-007-checkpoint-14-tests.patch), and [worker](../../auth-007-checkpoint-14-worker.patch) patches are historical snapshots. They include work that predated Checkpoint 14. Later worker changes are covered by the subsequent reports and current source.

## Checkpoint 15 consolidated checks

- The [initial regression JUnit](../../auth-007-checkpoint-15.junit.xml) records 416 tests, 8,510 assertions, three failures, zero errors, and zero skips. Three `PublicSchoolRegistrationTest` owner-route tests expected 200 and received 401. Their fixtures minted platform JWTs without active sessions. The fixtures now use the existing platform login and OTP helper, with the platform authentication requirements unchanged.
- The registration-only rerun passed 10 tests with 133 assertions. The [final consolidated JUnit](../../auth-007-checkpoint-15-rerun.junit.xml) records **416 passing tests, 8,580 assertions, zero errors, zero failures, and zero skips**.
- `php -l` passed on all 34 modified or untracked PHP sources, and passed again on the amended registration test. `git diff HEAD --check` and `git fsck --no-dangling` passed. Git reported no staged changes. The working tree contains the authentication changes, migration sources, and audit evidence.
- The earlier repository-wide PHPStan run returned 219 diagnostics. This is a historical count and remains a separate repository-wide static-analysis issue.

The consolidated PHPUnit filter covers authentication contracts, concurrency, credential binding, platform authentication and session integrity, PostgreSQL revocations, administrator portal, platform dashboard and school directory access, public registration, and school-admin activation. The run used `--do-not-cache-result` and set `DB_CONNECTION=pgsql`, `DB_DATABASE=shuleos_assessment_fk_test`, `DB_HOST=127.0.0.1`, and an empty `DB_URL`.

### Clean HEAD static comparison

The clean comparison used a temporary `git archive HEAD` snapshot, the installed dependencies, and the snapshot's application sources and PHPStan configuration. The clean and current scoped runs used the same synthetic JWT signing secret for facade resolution. Findings were matched by method and message because line numbers moved.

| Finding | Reconciliation |
| --- | --- |
| `me()` passes a `JWTSubject` to `safeUser()`, which expects `User` | Pre-existing at clean HEAD line 343. It remains at working-tree line 380 and is the only diagnostic in the final scoped run. |
| Refresh passes a `JWTSubject` to the identity validator and then accesses `school_id` and `getKey()` | Three findings on the changed refresh path. Refresh now requires an authenticated `User` before passing it to these checks. |
| Platform and school branches appear unreachable because `users.school_id` is inferred to be non-nullable | Four findings on the changed authentication paths. The analyzer-only schema now marks the column nullable, consistent with the existing platform identity migration. |
| Clean HEAD logout and refresh pass a token to the vendor's boolean argument, and old refresh passes a `JWTSubject` to `tokenResponse()` | Three additional clean-HEAD diagnostics on superseded code. They are absent from the final scoped run. |

The final scoped run on `AuthController.php`, `PostgresJwtBlacklist.php`, and `AppServiceProvider.php` found zero introduced diagnostics. It exited with status 1 for the one retained baseline finding. No PHPStan suppressions were added. PHP syntax, diff whitespace, and Git object integrity checks passed after the fixes.

The [post-reconciliation JUnit report](../../auth-007-checkpoint-15-baseline-reconciliation.junit.xml) records **416 tests, 8,580 assertions, zero errors, zero failures, and zero skips**.

## Scope and rollout conditions

- Integration runs targeted the preflighted local `shuleos_assessment_fk_test` database. The PostgreSQL revocations table was read and written by the tests. The prior successful execution of `2026_11_29_120000_create_jwt_revocations_table.php` against that database came from the checkpoint handoff. No migration was run during Checkpoints 13–15.
- The cutover rehearsal inventoried its own worker cohort. A deployed fleet remains outside that evidence. A live cutover requires draining cache-only workers before PostgreSQL workers take traffic and retaining access to the original cache store, prefix, and tags. Entries already expired or evicted are unavailable for import.
- The ordered HTTP races cover school accounts with zero grace. Platform race coverage, logout/logout contention, and behavior under a nonzero grace period were outside those race tests. Finite legacy grace and duplicate PostgreSQL writes have dedicated coverage.
