# ERP Project Status

**Status checked:** 15 December 2026, 15:53 SGT
**Source:** live GitHub state for [`julsangelo/erp-prototype`](https://github.com/julsangelo/erp-prototype). This page separates work already on `main`, work implemented in open pull requests, and follow-on work described by those pull requests.

## Current state

The foundation, Inventory phases 0–4, Purchasing phases 1–4, manufacturing hooks, and container setup are merged through PR #14. Handoff work has merged PRs #15–29, #30–38: HR foundations through statutory payroll rules, Recost RC-1 through RC-3, Accounting A1-1 and A1-2, the PO expense-account picker, and the Dependabot action update. P0 and P1 are integrated; Accounting A1-3 is now in progress on `codex/accounting-a1-3-close-statements`.

### Priorities and completion

Completion below measures integration into `main`, not how much code exists on an open branch.

| Priority | Work                                                                                                                    |             Completion | Current status                                                                                        |
| -------- | ----------------------------------------------------------------------------------------------------------------------- | ---------------------: | ----------------------------------------------------------------------------------------------------- |
| P0       | HR foundation, organization, job positions, employment setup, employee directory; Recost RC-1; Accounting A1-1 (#15–22) |  100% (8/8 PRs merged) | Complete; `ci` and `mysql` passed on each refreshed branch.                                           |
| P1       | Work schedules, leave, attendance, timekeeping, payroll and statutory rules (#25–28, #30–32)                            |  100% (7/7 PRs merged) | Complete; `ci` and `mysql` passed on each refreshed branch.                                           |
| P2       | PO expense-account picker; Recost RC-2 then RC-3; Accounting A1-2 then A1-3                                             | 80% (4/5 items merged) | PO picker #34, Recost RC-2/#36 and RC-3/#37, and Accounting A1-2/#38 are merged. A1-3 is in progress. |
| P3       | January 2027 payroll sample source verification                                                                         |            0% verified | Confirm official PhilHealth coverage before calling the sample ready.                                 |

Accounting A1-3 is the active implementation in this handoff. PRs #25–28 and #30–32 were authored by the repository contributor; this handoff updated and integrated them in dependency order. PR #34 implemented the PO picker in this handoff.

### Active implementation and ownership

| Sequence | Task                                                                            | Implementation status                                   | Owner / next gate                                                                       |
| -------- | ------------------------------------------------------------------------------- | ------------------------------------------------------- | --------------------------------------------------------------------------------------- |
| 1        | Manual journals with balanced immutable GL lines and journal numbers            | Implemented on `codex/accounting-a1-3-close-statements` | Current handoff; GitHub CI and MySQL gates pending.                                     |
| 2        | Year-end close and books-closed cutoff                                          | Implemented on the same branch                          | Current handoff; follows A1-2, with posting and pending-source checks.                  |
| 3        | Income statement and balance sheet                                              | Implemented on the same branch                          | Current handoff; reports use posted GL lines.                                           |
| 4        | Archive old account values and remove their columns from the application schema | Implemented on the same branch                          | Current handoff; migration has a rollback path and test compatibility fixtures.         |
| 5        | Verify January 2027 PhilHealth source coverage                                  | Queued; 0% verified                                     | No active owner recorded; official-source verification is the next priority after A1-3. |

### Open pull requests

| Area                      | PRs                                                                                                                                                                               | Current work                                                                                          |
| ------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------- |
| HR schedules and leave    | [#25](https://github.com/julsangelo/erp-prototype/pull/25)–[#27](https://github.com/julsangelo/erp-prototype/pull/27)                                                             | Merged: work schedules, holiday calendars, leave balances, requests, and approvals.                   |
| HR attendance and payroll | [#28](https://github.com/julsangelo/erp-prototype/pull/28), [#30](https://github.com/julsangelo/erp-prototype/pull/30)–[#32](https://github.com/julsangelo/erp-prototype/pull/32) | Merged: attendance import, timekeeping cutoff snapshots, payroll runs, and versioned statutory rules. |
| Maintenance               | [#29](https://github.com/julsangelo/erp-prototype/pull/29)                                                                                                                        | Merged Dependabot update for `actions/setup-node`.                                                    |
| Purchasing                | [#34](https://github.com/julsangelo/erp-prototype/pull/34)                                                                                                                        | Merged chart-of-accounts picker for PO expense lines.                                                 |
| Project status            | [#35](https://github.com/julsangelo/erp-prototype/pull/35)                                                                                                                        | This refreshed status snapshot.                                                                       |
| Inventory recost          | [#36](https://github.com/julsangelo/erp-prototype/pull/36), [#37](https://github.com/julsangelo/erp-prototype/pull/37)                                                            | RC-2 and RC-3 automatic queueing/nightly worker merged.                                               |
| Accounting                | [#38](https://github.com/julsangelo/erp-prototype/pull/38)                                                                                                                        | Merged A1-2: built-in GL lines, reports, opening balances and books-closed posting lock.              |
| Accounting                | `codex/accounting-a1-3-close-statements`                                                                                                                                          | In progress: manual journals, year-end close, statements, and archived legacy-account values.         |

PRs #25–38 listed above are merged. Accounting A1-3 is the active priority implementation in this handoff branch.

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

- The #32 description says January 2027 demo payroll still needs official PhilHealth source coverage; that sample remains a draft until coverage is verified.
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

## Suggested next sequence

1. Finish Accounting A1-3 (manual journals, year-end close, financial statements, and legacy-account data transition).
2. Verify official January 2027 PhilHealth coverage before treating the sample payroll as ready.

## Scope and caveats

This is a repository status snapshot, not a new product specification. “Open PR” means implementation is present on a branch but is not yet part of `main`; it does not by itself mean the work is incomplete. The feature lists under “Follow-on work” come from the PR descriptions and should be rechecked against newer decisions before implementation.
