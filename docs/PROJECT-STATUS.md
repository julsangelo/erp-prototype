# ERP Project Status

**Status checked:** 15 December 2026, 12:17 SGT
**Source:** live GitHub state for [`julsangelo/erp-prototype`](https://github.com/julsangelo/erp-prototype). This page separates work already on `main`, work implemented in open pull requests, and follow-on work described by those pull requests.

## Current state

The foundation, Inventory phases 0–4, Purchasing phases 1–4, manufacturing hooks, and container setup are merged through PR #14. Handoff work has also merged PRs #15–24: HR foundation and organization, Recost phase 1, Accounting A1-1, job positions, employment setup, employee records, private records, and employment history. PR #25 is now being checked against the updated `main`; follow-on PRs remain stacked behind it.

### Priorities and completion

Completion below measures integration into `main`, not how much code exists on an open branch.

| Priority | Work                                                                                                                    |                      Completion | Current status                                                                                           |
| -------- | ----------------------------------------------------------------------------------------------------------------------- | ------------------------------: | -------------------------------------------------------------------------------------------------------- |
| P0       | HR foundation, organization, job positions, employment setup, employee directory; Recost RC-1; Accounting A1-1 (#15–22) |           100% (8/8 PRs merged) | Complete; `ci` and `mysql` passed on each refreshed branch.                                              |
| P1       | Work schedules, leave, attendance, timekeeping, payroll and statutory rules (#25–28, #30–32)                            |             0% (0/7 PRs merged) | #25 has been updated to `main`; its fresh `ci`/`mysql` checks are running. Continue in dependency order. |
| P2       | PO expense-account picker; Recost RC-2 then RC-3; Accounting A1-2 then A1-3                                             | 0% (0/5 follow-on items merged) | Follow-on implementation; start after the current HR stack is stable.                                    |
| P3       | January 2027 payroll sample source verification                                                                         |                     0% verified | Confirm official PhilHealth coverage before calling the sample ready.                                    |

No open PRs in this stack had an assignee when checked. The existing feature branches were authored by the repository contributor; this handoff is updating and integrating them in the priority order above.

### Open pull requests

| Area                      | PRs                                                                                                                                                                               | Current work                                                                                                                  |
| ------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------- |
| HR schedules and leave    | [#25](https://github.com/julsangelo/erp-prototype/pull/25)–[#27](https://github.com/julsangelo/erp-prototype/pull/27)                                                             | Work schedules, holiday calendars, leave balances, requests, and approvals.                                                   |
| HR attendance and payroll | [#28](https://github.com/julsangelo/erp-prototype/pull/28), [#30](https://github.com/julsangelo/erp-prototype/pull/30)–[#32](https://github.com/julsangelo/erp-prototype/pull/32) | Attendance import, timekeeping review and cutoff snapshots, payroll components and draft runs, and versioned statutory rules. |
| Maintenance               | [#29](https://github.com/julsangelo/erp-prototype/pull/29)                                                                                                                        | Dependabot update for `actions/setup-node`.                                                                                   |
| Project status            | [#33](https://github.com/julsangelo/erp-prototype/pull/33)                                                                                                                        | This status snapshot.                                                                                                         |

All listed PRs were open when this status was checked. PRs #25–28, #30–32, and #33 are drafts; #29 is not marked draft. PR #25 now targets `main` and has fresh checks running after the latest merges. Remaining HR/payroll PRs target preceding feature branches and should be retargeted one at a time as dependencies merge.

## Follow-on work explicitly called out in the PRs

### Inventory recost

- **RC-2:** checker approval, posting, and valuation/balance updates.
- **RC-3:** automatic queueing for back-dated posts, a worker, and nightly preview.
- Later possibilities listed in #18: FIFO layers, exact late-landed-cost mode, and cascading cost changes to finished goods.

### Accounting

- **A1-2:** built-in ledger lines, General Ledger, Trial Balance, books-closed lock, and GL opening balances.
- **A1-3:** manual journals, year-end close, financial statements, and eventual removal of legacy account columns.
- Replace the PO expense-account free-text field with a chart-of-accounts picker; #19 calls this out as a TODO.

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

## Suggested next sequence

1. Finish #25, then #26, #27, and #28; proceed to #30, #31, and #32 in order.
2. Implement the PO expense-account picker on the now-merged chart of accounts.
3. Implement Recost RC-2 (checker, posting, valuation/balance updates), then RC-3 (automatic queueing and worker).
4. Deliver Accounting A1-2 before A1-3. Verify official January 2027 PhilHealth coverage before treating the sample payroll as ready.

## Scope and caveats

This is a repository status snapshot, not a new product specification. “Open PR” means implementation is present on a branch but is not yet part of `main`; it does not by itself mean the work is incomplete. The feature lists under “Follow-on work” come from the PR descriptions and should be rechecked against newer decisions before implementation.
