# ERP Project Status

**Status checked:** 15 December 2026  
**Source:** live GitHub state for [`julsangelo/erp-prototype`](https://github.com/julsangelo/erp-prototype). This page separates work already on `main`, work implemented in open pull requests, and follow-on work described by those pull requests.

## Current state

The foundation, Inventory phases 0–4, Purchasing phases 1–4, manufacturing hooks, and container setup are merged through PR #14. The remaining work is concentrated in open PRs #15–32, plus follow-on Accounting and Inventory releases.

### Open pull requests

| Area                           | PRs                                                                                                                                                                                                                                            | Current work                                                                                                                        |
| ------------------------------ | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------- |
| HR foundation and organization | [#15](https://github.com/julsangelo/erp-prototype/pull/15), [#16](https://github.com/julsangelo/erp-prototype/pull/16), [#17](https://github.com/julsangelo/erp-prototype/pull/17), [#20](https://github.com/julsangelo/erp-prototype/pull/20) | HR setup, worksites, shared departments, job positions, and organization directories. These are stacked; merge in dependency order. |
| Inventory                      | [#18](https://github.com/julsangelo/erp-prototype/pull/18)                                                                                                                                                                                     | Recost phase 1: job log and preview only. It does not post adjustments.                                                             |
| Accounting                     | [#19](https://github.com/julsangelo/erp-prototype/pull/19)                                                                                                                                                                                     | Accounting A1-1: chart of accounts, account mapping, and resolver migration.                                                        |
| HR employee lifecycle          | [#21](https://github.com/julsangelo/erp-prototype/pull/21)–[#24](https://github.com/julsangelo/erp-prototype/pull/24)                                                                                                                          | Employment classifications, employee records, private records, reporting lines, and employment history.                             |
| HR schedules and leave         | [#25](https://github.com/julsangelo/erp-prototype/pull/25)–[#27](https://github.com/julsangelo/erp-prototype/pull/27)                                                                                                                          | Work schedules, holiday calendars, leave balances, requests, and approvals.                                                         |
| HR attendance and payroll      | [#28](https://github.com/julsangelo/erp-prototype/pull/28), [#30](https://github.com/julsangelo/erp-prototype/pull/30)–[#32](https://github.com/julsangelo/erp-prototype/pull/32)                                                              | Attendance import, timekeeping review and cutoff snapshots, payroll components and draft runs, and versioned statutory rules.       |
| Maintenance                    | [#29](https://github.com/julsangelo/erp-prototype/pull/29)                                                                                                                                                                                     | Dependabot update for `actions/setup-node`.                                                                                         |

All of these PRs were open when this status was checked. PRs #15–17, #20–28, and #30–32 are drafts; #18, #19, and #29 are not marked draft. Check live PR checks and reviews before merging. Several HR/payroll PRs target the preceding feature branch rather than `main`, so merge their stack in order.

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

## Suggested next sequence

1. Review and merge the open HR/organization stack in base-branch order; then continue through employee, leave, attendance, and payroll PR chains.
2. Review #18 and #19 as independent main-based PRs, resolve any cross-PR conflicts, and confirm their CI/check status before merge.
3. Prioritize the PO expense-account picker and decide whether Accounting A1-2/A1-3 or Recost RC-2 is the next delivery milestone.
4. Obtain and verify the official January 2027 PhilHealth table before treating the corresponding sample payroll as ready.

## Scope and caveats

This is a repository status snapshot, not a new product specification. “Open PR” means implementation is present on a branch but is not yet part of `main`; it does not by itself mean the work is incomplete. The feature lists under “Follow-on work” come from the PR descriptions and should be rechecked against newer decisions before implementation.
