# ERP Project Status

**Status checked:** 16 December 2026 (SGT)
**Source:** live GitHub state for [`julsangelo/erp-prototype`](https://github.com/julsangelo/erp-prototype). This page separates work already on `main`, work implemented in open pull requests, and follow-on work described by those pull requests.

## Current state

The foundation, Inventory phases 0–4, Purchasing phases 1–4, manufacturing hooks, and container setup are merged through PR #14. Handoff work has merged PRs #15–29, #30–41: HR foundations through statutory payroll rules, Recost RC-1 through RC-3, Accounting A1-1 through A1-3, the PO expense-account picker, the Dependabot action update, and the January 2027 PhilHealth demo draft. P0–P3 demo deliverables are integrated; official PhilHealth coverage for 2027 remains unverified and the demo rule is admin-updatable.

### Priorities and completion

Completion below measures integration into `main`, not how much code exists on an open branch.

| Priority | Work                                                                                                                    |              Completion | Current status                                                                                       |
| -------- | ----------------------------------------------------------------------------------------------------------------------- | ----------------------: | ---------------------------------------------------------------------------------------------------- |
| P0       | HR foundation, organization, job positions, employment setup, employee directory; Recost RC-1; Accounting A1-1 (#15–22) |   100% (8/8 PRs merged) | Complete; `ci` and `mysql` passed on each refreshed branch.                                          |
| P1       | Work schedules, leave, attendance, timekeeping, payroll and statutory rules (#25–28, #30–32)                            |   100% (7/7 PRs merged) | Complete; `ci` and `mysql` passed on each refreshed branch.                                          |
| P2       | PO expense-account picker; Recost RC-2 then RC-3; Accounting A1-2 then A1-3                                             | 100% (5/5 items merged) | PO picker #34, Recost RC-2/#36 and RC-3/#37, Accounting A1-2/#38, and A1-3/#39 are merged.           |
| P3       | January 2027 payroll demo using provisional 2026 figures; admin update path                                             | 100% (demo deliverable) | Editable 2027 draft is seeded; official 2027 source verification remains a follow-up when published. |

PRs #25–28 and #30–32 were authored by the repository contributor; this handoff updated and integrated them in dependency order. PR #34 implemented the PO picker, PR #39 completed Accounting A1-3, and PR #41 added the admin-updatable provisional payroll demo data.

### Active implementation and ownership

| Sequence | Task                                                                            | Implementation status      | Owner / next gate                                                                                        |
| -------- | ------------------------------------------------------------------------------- | -------------------------- | -------------------------------------------------------------------------------------------------------- |
| 1        | Manual journals with balanced immutable GL lines and journal numbers            | Complete; merged in PR #39 | `ci` passed (2m35s); MySQL passed (10m40s).                                                              |
| 2        | Year-end close and books-closed cutoff                                          | Complete; merged in PR #39 | Books-closed posting cutoff and close checks are integrated.                                             |
| 3        | Income statement and balance sheet                                              | Complete; merged in PR #39 | Reports use posted GL lines.                                                                             |
| 4        | Archive old account values and remove their columns from the application schema | Complete; merged in PR #39 | Migration has a rollback path; MySQL-tested legacy fixture runs before transactions.                     |
| 5        | January 2027 PhilHealth demo using provisional 2026 figures                     | Complete; merged in PR #41 | Admin and payroll officers can update the draft; verify the new version when 2027 coverage is published. |

### Related pull requests

| Area                      | PRs                                                                                                                                                                               | Current work                                                                                          |
| ------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------- |
| HR schedules and leave    | [#25](https://github.com/julsangelo/erp-prototype/pull/25)–[#27](https://github.com/julsangelo/erp-prototype/pull/27)                                                             | Merged: work schedules, holiday calendars, leave balances, requests, and approvals.                   |
| HR attendance and payroll | [#28](https://github.com/julsangelo/erp-prototype/pull/28), [#30](https://github.com/julsangelo/erp-prototype/pull/30)–[#32](https://github.com/julsangelo/erp-prototype/pull/32) | Merged: attendance import, timekeeping cutoff snapshots, payroll runs, and versioned statutory rules. |
| Maintenance               | [#29](https://github.com/julsangelo/erp-prototype/pull/29)                                                                                                                        | Merged Dependabot update for `actions/setup-node`.                                                    |
| Purchasing                | [#34](https://github.com/julsangelo/erp-prototype/pull/34)                                                                                                                        | Merged chart-of-accounts picker for PO expense lines.                                                 |
| Project status            | [#35](https://github.com/julsangelo/erp-prototype/pull/35)                                                                                                                        | This refreshed status snapshot.                                                                       |
| Inventory recost          | [#36](https://github.com/julsangelo/erp-prototype/pull/36), [#37](https://github.com/julsangelo/erp-prototype/pull/37)                                                            | RC-2 and RC-3 automatic queueing/nightly worker merged.                                               |
| Accounting                | [#38](https://github.com/julsangelo/erp-prototype/pull/38)                                                                                                                        | Merged A1-2: built-in GL lines, reports, opening balances and books-closed posting lock.              |
| Accounting                | [#39](https://github.com/julsangelo/erp-prototype/pull/39)                                                                                                                        | Merged A1-3: manual journals, year-end close, statements, and archived legacy-account values.         |

PRs #25–41 listed above are merged. Accounting A1-3 and the P3 demo deliverable are complete; official 2027 source verification remains a future update.

## Follow-on work explicitly called out in the PRs

### Inventory recost

- **RC-2:** checker approval, posting, and valuation/balance updates.
- **RC-3:** automatic queueing for back-dated posts, a worker, and nightly preview (#37, merged).
- Later possibilities listed in #18: FIFO layers, exact late-landed-cost mode, and cascading cost changes to finished goods.

### Accounting

- **A1-2:** built-in ledger lines, General Ledger, Trial Balance, books-closed lock, and GL opening balances.
- **A1-3:** manual journals, year-end close, financial statements, and eventual removal of legacy account columns.
- The PO expense-account free-text field was replaced with the chart-of-accounts picker in #34.

### Payroll readiness

- **P3 demo completed, 16 December 2026:** the [Philippine Information Agency reported](https://pia.gov.ph/news/philhealth-sets-5-premium-contribution-rate-for-2026/) that PhilHealth's 6 May 2026 advisory sets a 5% rate, ₱10,000 income floor, ₱100,000 ceiling, and equal employer/employee shares for 2026. The seed creates a separate editable 2026 version and a January 2027 demo draft carrying forward those figures. Users with the admin or payroll officer role can update draft statutory rules. The demo draft records source coverage only through 31 December 2026, so the official 2027 rate remains unverified and payroll readiness remains blocked until an applicable issuance is entered and verified.
- Follow-up when PhilHealth publishes 2027 coverage: update the draft with the official source and effective period, then verify it. Draft statutory versions are editable; verified versions remain immutable and corrections use a new version.
- Database-backed feature tests for the draft HR/payroll stack are expected to run in GitHub Actions (`ci` and `mysql`); several descriptions say those were not run locally.

## Merged during this handoff

- [#15](https://github.com/julsangelo/erp-prototype/pull/15): HR foundation; updated to include #18/#19 and both `ci` and `mysql` passed.
- [#16](https://github.com/julsangelo/erp-prototype/pull/16): Worksites and shared departments; refreshed against `main` and both checks passed.
- [#17](https://github.com/julsangelo/erp-prototype/pull/17): Department routing; resolved conflicts, fixed Pint findings, and both checks passed.
- [#18](https://github.com/julsangelo/erp-prototype/pull/18): Recost phase 1 preview; both `ci` and `mysql` passed.
- [#19](https://github.com/julsangelo/erp-prototype/pull/19): Accounting A1-1; updated to include #18, resolved shared-file conflicts, and both `ci` and `mysql` passed.
- [#20](https://github.com/julsangelo/erp-prototype/pull/20): Job positions and split organization directories; restored department-routing permissions after CI findings, and both checks passed.
- [#21](https://github.com/julsangelo/erp-prototype/pull/21): Employment classifications and payroll groups; retargeted to `main` and both checks passed.
- [#22](https://github.com/julsangelo/erp-prototype/pull/22): Employee directory and core records; resolved route-matrix conflicts, and both checks passed.
- [#23](https://github.com/julsangelo/erp-prototype/pull/23): Private employee records and documents; updated to `main` and both checks passed.
- [#24](https://github.com/julsangelo/erp-prototype/pull/24): Reporting lines and effective-dated employment history; refreshed against `main` and both checks passed.
- [#25](https://github.com/julsangelo/erp-prototype/pull/25): Work schedules and holidays; both checks passed.
- [#26](https://github.com/julsangelo/erp-prototype/pull/26): Leave-balance ledger; both checks passed.
- [#27](https://github.com/julsangelo/erp-prototype/pull/27): Leave requests and approvals; fixed additive migration and rollback interactions, then both checks passed.
- [#28](https://github.com/julsangelo/erp-prototype/pull/28): Attendance CSV import and raw punches; both checks passed.
- [#29](https://github.com/julsangelo/erp-prototype/pull/29): Dependabot `actions/setup-node` update; both checks passed.
- [#30](https://github.com/julsangelo/erp-prototype/pull/30): Timekeeping exceptions and cutoff snapshots; both checks passed.
- [#31](https://github.com/julsangelo/erp-prototype/pull/31): Payroll components, policies and draft runs; updated to `main`, then CI (3m11s) and MySQL (10m23s) passed.
- [#32](https://github.com/julsangelo/erp-prototype/pull/32): Versioned Philippine statutory payroll rules; updated to `main`, then CI (3m24s) and MySQL (9m54s) passed.
- [#34](https://github.com/julsangelo/erp-prototype/pull/34): PO expense-account picker; CI (3m49s) and MySQL (8m28s) passed.
- [#35](https://github.com/julsangelo/erp-prototype/pull/35): refreshed project status snapshot; CI (3m22s) and MySQL (6m34s) passed.
- [#36](https://github.com/julsangelo/erp-prototype/pull/36): Recost RC-2 checker approval and posting; CI (3m04s) and MySQL (9m22s) passed.
- [#37](https://github.com/julsangelo/erp-prototype/pull/37): Recost RC-3 automatic queueing and nightly worker; CI (3m39s) and MySQL (9m52s) passed.
- [#38](https://github.com/julsangelo/erp-prototype/pull/38): Accounting A1-2: immutable GL lines, General Ledger, Trial Balance, opening balances, and books-closed posting lock; CI (3m14s) and MySQL (8m35s) passed.
- [#39](https://github.com/julsangelo/erp-prototype/pull/39): Accounting A1-3: manual journals, year-end close, income statement and balance sheet, and legacy-account archival; CI (2m35s) and MySQL (10m40s) passed.
- [#41](https://github.com/julsangelo/erp-prototype/pull/41): Seeded 2026 PhilHealth figures and an editable January 2027 demo draft; CI (3m04s) and MySQL (10m17s) passed.

## Suggested next sequence

1. When PhilHealth publishes the 2027 contribution coverage, update the admin-editable draft with the official rate, floor, ceiling, salary basis, source, and effective date.
2. Verify the new version before using it to pass payroll readiness for 2027.

## Scope and caveats

This is a repository status snapshot, not a new product specification. “Open PR” means implementation is present on a branch but is not yet part of `main`; it does not by itself mean the work is incomplete. The feature lists under “Follow-on work” come from the PR descriptions and should be rechecked against newer decisions before implementation.
