# AUTH-011 administrator audit atomicity

**Status: CLOSED for the application scope.** The reviewed administrator account, access, and integration credential mutations commit with their mandatory audit records in the same database transaction.

## Verified behavior

| Operation group | Source and evidence |
| --- | --- |
| Account and access state | Account profile update, activation, forced password reset, session revocation, per-user and per-device revocation, and role creation and rename were exercised. Each successful operation changed the target state and added exactly one audit record for the actor. |
| Integration credentials | API key creation, rotation, and revocation; webhook creation, update, signing-secret rotation, and disable; and provider configuration save, rotation, and disable were exercised. Provider configuration history participates in the same transaction as the configuration change and mandatory audit. |
| Rollback | For each of the 18 matrix cases, PostgreSQL rejected the audit write and the mutation write in separate attempts. State was unchanged and no audit event remained after either failure. The bulk device case included parent and teacher rows, with the teacher write rejected after the earlier parent write. A separate suppressed-insert test verified that a zero-row audit result rolls back session revocation. |
| Existing transaction boundaries | Unlock still uses its connection-bound transaction and verified audit write. Direct permission assignment and secondary-role changes keep their transaction wrappers. School staff invitation issue/reissue, platform invitation recovery and onboarding, and school lifecycle transitions write mandatory audit rows inside their existing transactions. Invitation delivery remains after commit. Existing unlock and delegation rollback cases are included in the focused report. |
| Optional telemetry | The optional AUTH-009/010 authentication audit writer, its fail-open recovery spool and replay path, and the AUTH-009 reporting queries remain separate from the mandatory administrator audit path. |

The [accepted focused PostgreSQL JUnit report](../../auth-011-focused.junit.xml) records **22 tests, 311 assertions, zero errors, failures, or skips** on `shuleos_assessment_fk_test`. The recorded scoped PHPStan run was clean, and syntax and Git whitespace checks passed. The accepted suite was not rerun for closure review.

## Limits

The focused matrix verifies the listed application paths on isolated PostgreSQL. Existing invitation and lifecycle boundaries were confirmed from source, not from new fault-injection tests. The review does not establish atomicity for post-commit mail, cache or other external effects, or administrator workflows outside the account and security scope. No migrations or production operations were performed.

Overall audit progress remains **54.5%** pending confirmation of the project-wide denominator or weighting.
