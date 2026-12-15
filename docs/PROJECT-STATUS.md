# ERP Project Status

**Status checked:** 15 December 2026, 10:48 SGT  
**Source:** live GitHub state for [`julsangelo/erp-prototype`](https://github.com/julsangelo/erp-prototype). This page separates work already on `main`, work implemented in open pull requests, and follow-on work described by those pull requests.

## Current state

The foundation, Inventory phases 0–4, Purchasing phases 1–4, manufacturing hooks, and container setup are merged through PR #14. HR foundation (#15), Recost phase 1 (#18), and Accounting A1-1 (#19) have since merged. The remaining work is concentrated in open PRs #16–17 and #20–33, plus follow-on Accounting and Inventory releases.

### Open pull requests

| Area                           | PRs                                                                                                                                                                                | Current work                                                                                                                                  |
| ------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------- |
| HR foundation and organization | [#16](https://github.com/julsangelo/erp-prototype/pull/16), [#17](https://github.com/julsangelo/erp-prototype/pull/17), [#20](https://github.com/julsangelo/erp-prototype/pull/20) | Worksites, shared departments, department routing, job positions, and organization directories. These are stacked; merge in dependency order. |
| HR employee lifecycle          | [#21](https://github.com/julsangelo/erp-prototype/pull/21)–[#24](https://github.com/julsangelo/erp-prototype/pull/24)                                                              | Employment classifications, employee records, private records, reporting lines, and employment history.                                       |
| HR schedules and leave         | [#25](https://github.com/julsangelo/erp-prototype/pull/25)–[#27](https://github.com/julsangelo/erp-prototype/pull/27)                                                              | Work schedules, holiday calendars, leave balances, requests, and approvals.                                                                   |
| HR attendance and payroll      | [#28](https://github.com/julsangelo/erp-prototype/pull/28), [#30](https://github.com/julsangelo/erp-prototype/pull/30)–[#32](https://github.com/julsangelo/erp-prototype/pull/32)  | Attendance import, timekeeping review and cutoff snapshots, payroll components and draft runs, and versioned statutory rules.                 |
| Maintenance                    | [#29](https://github.com/julsangelo/erp-prototype/pull/29)                                                                                                                         | Dependabot update for `actions/setup-node`.                                                                                                   |
| Project status                 | [#33](https://github.com/julsangelo/erp-prototype/pull/33)                                                                                                                         | This status snapshot.                                                                                                                         |

All listed PRs were open when this status was checked. PRs #16–17, #20–28, #30–32, and #33 are drafts; #29 is not marked draft. PR #16 now targets `main` and has fresh checks running after the latest merges. Several remaining HR/payroll PRs target the preceding feature branch, so merge their stack in order and refresh checks when retargeting.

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

- [#18](https://github.com/julsangelo/erp-prototype/pull/18): Recost phase 1 preview; both `ci` and `mysql` passed.
- [#19](https://github.com/julsangelo/erp-prototype/pull/19): Accounting A1-1; updated to include #18, resolved shared-file conflicts, and both `ci` and `mysql` passed.
- [#15](https://github.com/julsangelo/erp-prototype/pull/15): HR foundation; updated to include #18/#19, resolved shared-file conflicts, and both `ci` and `mysql` passed.

## Suggested next sequence

1. Continue the HR stack from #16, then merge its department and position branches (#17 and #20) before employee, leave, attendance, and payroll work (#21–28, #30–32).
2. Implement the PO expense-account picker on the now-merged chart of accounts.
3. Implement Recost RC-2 (checker, posting, valuation/balance updates), then RC-3 (automatic queueing and worker).
4. Deliver Accounting A1-2 before A1-3. Verify official January 2027 PhilHealth coverage before treating the sample payroll as ready.

## Scope and caveats

This is a repository status snapshot, not a new product specification. “Open PR” means implementation is present on a branch but is not yet part of `main`; it does not by itself mean the work is incomplete. The feature lists under “Follow-on work” come from the PR descriptions and should be rechecked against newer decisions before implementation.
