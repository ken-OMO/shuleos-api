# AUTH-010 authentication audit reliability

**Status: CLOSED for the application scope.** Optional authentication audit failures are observable and recoverable from a surviving private spool. Authentication outcomes, transactional lockout enforcement, and the mandatory audit behavior of owner bootstrap, password recovery, and administrator unlock are preserved.

| Criterion | Accepted evidence |
| --- | --- |
| Optional audit failure and redaction | Missing-table and rejected-write cases preserve authentication outcomes and failed-attempt updates. The warning contains a fixed failure category and a retention flag. The spool contains only the original event ID, optional school and user IDs, an allowlisted action, and the original timestamp. Recovery and logger failures do not weaken lockout. |
| Private spool publication and failed-entry retention | The writer checks the complete write to a temporary file in the private destination directory before renaming it to the replayable UUID filename. The configured local disk defaults to `storage/app/private`. A replay error or invalid entry leaves the file available for restricted operator review. The command reports aggregate results without exposing the entry or exception. |
| Cross-process replay and idempotency | On `shuleos_assessment_fk_test`, an independent PHP writer encountered a real PostgreSQL rejection, exited, and left one complete event file. Two fresh PHP processes, each with a distinct PostgreSQL backend, replayed that same private spool in turn. Re-presenting the original file simulated retry after database commit. Exactly one row remained at the original event ID, and each successful replay acknowledged the file. |
| Mandatory audit failures | The accepted tests verified rollback for platform owner bootstrap, platform owner password recovery, and administrator unlock, including PostgreSQL rejection and suppression for unlock. The cross-process follow-up changed no production code. |

The [accepted focused JUnit report](../../auth-010-focused.junit.xml) records **10 tests and 105 assertions**. The [cross-process JUnit report](../../auth-010-cross-process.junit.xml) records **1 test and 13 assertions**. Both report zero errors, failures, or skips. Only the new isolated test was run during closure review.

## Operational limit

Run `php artisan auth:audit-replay --limit=100` with access to **every private spool that holds pending events**. That storage must survive until replay. The test verifies replay by fresh processes on one host using the same surviving directory. It does not establish cross-worker spool discovery, storage survival after a host or container restart, or recovery after volume loss. Operators should restrict spool access and review files that the command leaves pending. Where both the audit database and private spool are unavailable, retention is best effort and can fail.

Overall audit progress remains **54.5%**.
