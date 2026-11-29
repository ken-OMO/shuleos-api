# AUTH-008 evidence reconciliation

**Status: CLOSED on user approval.**

The continuation handover defines the technical scope as authentication transaction boundaries, lock ordering, and post-lock revalidation. The accepted runs used the isolated `shuleos_assessment_fk_test` database. The branch is `hardening/authentication-security` at HEAD `9c2b63748c3a2eb81546b89addcd3e68756d3c3c`.

| Evidence | Reconciled result |
| --- | --- |
| [Focused JUnit](../../auth-008-entrypoint-races.junit.xml) | 16 tests, 217 assertions, zero errors, failures, or skips |
| [Consolidated JUnit](../../auth-008-entrypoint-regression.junit.xml) | 442 tests, 8,850 assertions, zero errors, failures, or skips |
| [PostgreSQL blocking trace](../../auth-008-entrypoint-blocking.log) | Distinct parent, writer, and delivery backend PIDs for password recovery, platform-initiated school invitation reissue, and school-staff invitation reissue. Each writer was the recorded blocker and each delivery worker rejected the stale challenge after commit. |
| Scoped PHPStan | Zero errors in the recorded run on challenge locking, school and platform authentication, password recovery, and both reissue services. |

The focused suite also verifies school and platform challenge handling when ownership, nonce, credential binding, or expiry changes during lock contention. Rejected OTP and activation requests left credentials and challenge state unchanged and created no session.

The user approved closure on 2026-11-29 based on the confirmed transaction and lock-ordering safety scope and the accepted evidence above. The original master-register criteria could not be recovered, so this local record documents the approved basis for closure. The master register was unavailable for update.

The accepted suites were not rerun. AUTH-007 remains **15/15** and overall progress remains **54.5%** pending confirmation of the project-wide audit denominator or weighting.

## AUTH-009 handover

The continuation handover identifies AUTH-009 as “statistics review.” The repository contains separate sources for authentication event logging (`AuthenticationAuditService.php`), failed-attempt accounting (`AccountLockoutService.php`), administrator counts (`AdministratorPortalService.php`), and database statistics guidance (`Database-Standards.md` and `Maintenance-Procedures.md`). None of the inspected sources ties those areas to AUTH-009.

The missing source is the AUTH-009 requirements or acceptance-criteria section of the project-wide authentication audit register, or the detailed continuation handover file that it references. AUTH-009 remains pending scope confirmation. No implementation changes or tests were made for it.
