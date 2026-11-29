# Authentication audit progress reconciliation

**Overall progress remains 54.5%.** This is the last recorded figure. The authoritative project-wide master register and its denominator or weighting were unavailable, so the percentage cannot be recalculated. The supplied register screenshot identifies AUTH-001 through AUTH-011 by title without showing their statuses, evidence links, weights, or whether the visible rows are the full denominator.

## Finding status and evidence

| Finding | Verified status | Evidence |
| --- | --- | --- |
| AUTH-001 — Concurrent failed attempts | Authoritative status unverified | [Corroborating regression](../../auth-008-entrypoint-regression.junit.xml) contains concurrent school and platform failures and threshold tests. The original finding link is unavailable. |
| AUTH-002 — Administrator unlock safety | Authoritative status unverified | [Corroborating regression](../../auth-011-focused.junit.xml) contains PostgreSQL rejection and suppression rollback cases for unlock. The original finding link is unavailable. |
| AUTH-003 — Shared lockout policy | Authoritative status unverified | [Corroborating regression](../../auth-008-entrypoint-regression.junit.xml) contains the configured-policy test and school and platform threshold cases. The original finding link is unavailable. |
| AUTH-004 — Security test coverage | Authoritative status unverified | [Consolidated authentication regression](../../auth-008-entrypoint-regression.junit.xml) is available. The original coverage matrix, acceptance criteria, and closure evidence link are unavailable. |
| AUTH-005 — Expired lock handling | Authoritative status unverified | [Corroborating regression](../../auth-008-entrypoint-regression.junit.xml) contains expiry-reset coverage for the shared service and school and platform login. The original finding link is unavailable. |
| AUTH-006 — Dashboard lock accuracy | Authoritative status unverified | [Corroborating regression](../../auth-008-entrypoint-regression.junit.xml) contains active and expired lock dashboard cases. The original finding link is unavailable. |
| AUTH-007 — Authentication lifecycle races | Locally recorded complete at **15/15 (100%)** | [Local register](AUTH-007-Audit-Register.md) and [final regression](../../auth-007-checkpoint-15-baseline-reconciliation.junit.xml), 416 tests and 8,580 assertions. The initial report retains the three failures that the subsequent fixture correction resolved. |
| AUTH-008 — Transaction lock ordering | Locally **CLOSED on user approval** | [Closure note](AUTH-008-Evidence-Reconciliation.md), [focused JUnit](../../auth-008-entrypoint-races.junit.xml), [regression JUnit](../../auth-008-entrypoint-regression.junit.xml), and [PostgreSQL blocking trace](../../auth-008-entrypoint-blocking.log). The original master-register closure criteria were unavailable. |
| AUTH-009 — Security statistics accuracy | Locally **CLOSED for the application scope** | [Evidence note](AUTH-009-Evidence.md), [focused JUnit](../../auth-009-focused.junit.xml), and [regression JUnit](../../auth-009-regression.junit.xml). The note records the historical user-agent data exception. |
| AUTH-010 — Authentication audit reliability | Locally **CLOSED for the application scope** | [Evidence note](AUTH-010-Evidence.md), [focused JUnit](../../auth-010-focused.junit.xml), and [cross-process JUnit](../../auth-010-cross-process.junit.xml). Replay requires access to every surviving private spool that holds events. |
| AUTH-011 — Administrator audit atomicity | Locally **CLOSED for the application scope** | [Evidence note](AUTH-011-Evidence.md) and [focused JUnit](../../auth-011-focused.junit.xml), 22 tests and 311 assertions. Post-commit external effects are outside the atomicity claim. |

The linked evidence files were present when reviewed. The final accepted JUnit reports show zero errors, failures, or skips. Corroborating tests are evidence of the scenarios they exercise. They do not establish the authoritative status of AUTH-001 through AUTH-006.

The missing source is the master authentication audit register with its status and evidence fields for AUTH-001 through AUTH-011 and its confirmed progress formula, including the complete denominator or all applicable weights. No code, tests, migrations, or production operations were involved in this reconciliation.
