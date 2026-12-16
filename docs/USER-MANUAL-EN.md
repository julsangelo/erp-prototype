# ERP User Manual: Step-by-Step Guide

This guide is for someone using the ERP for the first time. Follow the steps in order. Button and menu names are shown in **bold** so you can find them on screen.

**Local app:** <http://127.0.0.1:8000>

**Local demo administrator:** `system.admin@example.com`

**Demo password:** `strongpassword`

> **Use demo data only.** This local database is for training. Do not enter real employee, payroll, banking, supplier, or accounting information. Do not use the sample payroll figures to pay employees.

## 1. Sign in and understand the screen

1. Open the local app link.
2. Enter the demo email and password. Click **Sign in**.
3. Choose a module from the menu on the left.
4. The breadcrumb near the top shows where you are.
5. If you cannot see a menu or button, your account may not have permission, or an administrator may need to turn on that feature.

![Inventory overview: your starting screen](manual/images/01-inventory-overview.jpg)

### Words you will see often

- **Draft** means the record is saved but not finished.
- **Submit** sends it to someone for review.
- **Approve** means a reviewer allows it to continue.
- **Post** records the transaction in stock or accounting. Check the item, amount, date, and account before posting.
- **Save** keeps your changes.
- **Inactive / Archive** stops a record from being used. It usually does not permanently delete it.

If you are unsure, leave the record as a Draft and ask your administrator.

## 2. Recommended setup order

An administrator should set things up in this order before staff begin daily work:

1. Create user accounts and assign roles.
2. Set up inventory warehouses, units, categories, reason codes, and items.
3. Set up suppliers, purchasing rules, approval routing, and optional purchasing features.
4. Set up manufacturing work centers and bills of materials if the company makes products.
5. Set up HR worksites, departments, positions, work schedules, holidays, and employees.
6. Set up payroll groups, pay periods, payroll components, and verified statutory rules.
7. Set up the chart of accounts, account mappings, and opening balances if using the built-in ledger.
8. Enter opening stock and confirm that reports show the expected results.

## 3. Inventory: items and stock

Use Inventory to find products, see how much stock is available, and record stock coming in or going out.

### Before you start

- Your role needs permission to view or manage inventory.
- Create at least one **warehouse** and, if your company uses them, storage locations or bins.
- Create the **units of measure** used by your products (for example, pcs, kg, or box).
- Create an **item category** and a **reason code** for stock adjustments or scrap.
- Create the item before recording stock for it.
- If you are bringing in existing stock, enter and post an **opening balance** first.
- For lots, expiry dates, serial numbers, quality holds, multiple warehouses, or manufacturing, an administrator must enable the related feature in **Settings → Inventory settings**.

### Check stock

1. Click **Inventory → Overview**.
2. Review **Inventory value**, **Below reorder point**, **Lots expiring soon**, and **Recent movements**.
3. Click **Items** to search for a product.
4. Click the product name to open its details.
5. Click **Stock on hand** to see quantities by warehouse.

![Inventory item list with item type, tracking, costing, and stock columns](manual/images/10-inventory-items.png)

### Add or edit a category

1. Click **Settings → Inventory settings → Item categories**.
2. Click **New** to add a category, or select one in the list to edit it.
3. Enter or change the category name and code.
4. Leave the GL account fields as **Inherit** unless your accounting administrator gave you different account codes.
5. Click **Create category** or **Save**.
6. To stop using a category, change its status to **Inactive** and click **Save**. First move active items to another category and make its active subcategories inactive.

![Item category settings, including inherited GL accounts](manual/images/05-inventory-category-editor.jpg)

### Record stock coming in or going out

1. Click **Inventory → Stock documents** and choose **New**.
2. Choose the correct document type. For example, choose **Goods receipt** when a supplier delivery arrives.
3. Choose the item, warehouse/location, quantity, date, and reference.
4. Click **Save**. Check every line on the saved Draft.
5. Click **Submit** if the document needs approval.
6. After it is approved, click **Post**.
7. Check **Stock on hand** or **Movements** to confirm the quantity changed.

Do not use an adjustment to hide a wrong supplier receipt. Correct the original receipt or use the correct return or correction process.

![Stock documents list with document type, route, value, and posting status](manual/images/11-inventory-stock-documents.png)

### Other inventory tools

- **Stock counts:** start a count, enter the quantities you physically counted, review differences, submit, and approve.
- **Lots & serials:** available when lot or serial tracking is enabled and the item is configured for tracking.
- **Quality hold:** the item must use lot tracking and the quality hold feature must be enabled. Record the checks before releasing the lot.
- **Replenishment:** items need reorder settings. Review the suggested quantity before creating a purchase request or production order.
- **Inventory reports:** need inventory transactions and a valid reporting date range to show useful totals.

![Stock count list and count statuses](manual/images/22-inventory-stock-counts.png)

## 4. Purchasing: requests, orders, and invoices

Use Purchasing to ask for something, get approval, order it, record what arrived, and match the supplier's invoice.

![Purchase order list: order status, supplier, delivery date, and amount](manual/images/02-purchasing-orders.jpg)

### Before you start

- Your role needs permission for the action you want to take.
- Add the **supplier** first. Check the supplier's active status and payment details.
- Create inventory items for stock purchases. For services, use the correct service or non-stock line type.
- Set purchasing defaults, VAT and withholding tax settings, and invoice matching tolerances in **Settings → Purchasing settings**.
- If purchases need approval, set the approval rules and department heads in **Settings → Purchasing settings** and **Settings → Department heads & routing**.
- The **Approval matrix** and optional features (such as RFQ, blanket agreements, returns, landed costs, dropship, and subcontracting) must be enabled by an administrator.
- For receipts to add stock, inventory warehouses and items must already exist.

### Normal buying process

1. Click **Purchasing → Purchase requests → New**.
2. Choose what you need, how many, when you need it, and why.
3. Click **Submit**.
4. The approver opens **Purchasing → Approvals** and approves or rejects the request.
5. Create or open the related **Purchase order**. Check the supplier, item/service, quantity, price, tax, and delivery date.
6. Submit the PO for approval if required. When approved, send it to the supplier.
7. When goods arrive, open the PO and record the actual quantity received. For services, record service acceptance.
8. Open **Supplier invoices** and match the invoice to the PO and receipt.
9. Fix any matching exception before posting the invoice.

![Purchase requests from Draft through approval and conversion to purchase order](manual/images/13-purchasing-requests.png)

### Other purchasing tools

- **Suppliers:** set up suppliers before requests or orders.
- **RFQs:** enable the RFQ feature and add suppliers and requested items before comparing quotations.
- **Blanket agreements:** enable the feature and create the agreement before making a call-off order.
- **Returns to vendor / debit memos:** use these for an approved return or price adjustment linked to the original order or invoice.
- **Import shipments / landed costs:** enable the feature and enter the shipment and additional costs before allocating them to received items.
- **Dropship:** enable the feature and mark the relevant order lines for direct delivery to the customer.
- **Subcontracting:** enable the feature and define the subcontractor and components before sending materials out.

![Supplier invoice list showing matched, exception, and posted examples](manual/images/23-purchasing-invoices.png)

## 5. Manufacturing: make products

Use Manufacturing to plan and record the materials used to make a finished product.

### Before you start

- The **Manufacturing** feature must be enabled in **Settings → Inventory settings**.
- Create the finished item and all component items. Each item needs the correct unit of measure and category.
- Set up at least one **work center** (the machine or work area used for production).
- Create a **BOM** (bill of materials). It lists the components and quantities needed for one finished item.
- Make sure the required components have stock in the correct warehouse.
- Your role needs permission to manage BOMs and production orders.

### Create and complete a production order

1. Click **Manufacturing → Work centers** and check the work center.
2. Click **Manufacturing → BOMs** and open the BOM for the finished item.
3. Check every component, quantity, and unit.
4. Click **Manufacturing → Orders → New**. Choose the finished item and planned quantity.
5. Review material availability. Fix the BOM or stock shortage before releasing the order.
6. Record the components used, finished quantity, and any scrap or variance.
7. Check **Inventory → Stock on hand** and **Movements** after posting.

![Bill of materials list with product, output quantity, component count, and status](manual/images/24-manufacturing-boms.png)

![Production order board showing the order workflow by status](manual/images/12-manufacturing-orders.png)

**Material planning** uses demand and stock levels to suggest purchase requests or production orders. Review every suggestion before creating it.

## 6. Human Resources: people, schedules, attendance, and leave

![HR overview: setup links for worksites, departments, positions, and schedules](manual/images/03-hr-overview.jpg)

### Before you start

- Your role needs the correct HR permissions. Private employee records and payroll details require additional restricted permissions.
- Create **Worksites**, **Departments**, **Job positions**, and **Employment classifications**.
- Set up **Work schedules** and **Holiday calendars**.
- Create the employee and add an active employment assignment with the correct department, worksite, position, and start date.
- Add a reporting line if a manager must approve the employee's requests.
- Create leave types and opening balances before reviewing leave requests.

![Work schedules and employee schedule assignments](manual/images/25-hr-work-schedules.png)

### Attendance and timekeeping

1. Check that the employee has an active assignment and work schedule.
2. Click **Human Resources → Attendance** to upload or review attendance.
3. Correct missing or invalid punches.
4. Click **Timekeeping** to review the workday and exceptions.
5. Decide each exception before using the time for payroll.

![Attendance page before attendance punches have been imported](manual/images/15-hr-attendance.png)

### Leave

1. Check that the employee has an active assignment and leave balance.
2. Click **Leave requests** and open the request.
3. Check the dates and remaining balance.
4. Approve or reject it according to your company's policy.
5. Review **Leave balances** after an approved change.

![Leave request queue and new-request prerequisites](manual/images/16-hr-leave-requests.png)

The employee directory opens at **Human Resources → Employees**. From there, an authorized HR user can search and filter employees or click **Add employee**.

![Working HR Employees directory after the local Vite manifest fix](manual/images/27-hr-employees-directory.png)

## 7. Payroll: rules, groups, and payroll runs

Payroll screens manage payroll setup and draft runs. They do not mean that employees have been paid.

![Statutory payroll rules with rule versions and draft form](manual/images/04-hr-payroll-rules.jpg)

### Before you start

- Employee records need active employment assignments and approved compensation details.
- Create payroll **components** for the types of earnings and deductions your company uses.
- Create a **payroll group** and its pay periods, including cutoff dates and pay dates.
- Review attendance and timekeeping before payroll cutoff.
- Add the statutory rule version that applies to the period. Record the official source URL, publication details, effective dates, brackets, and rounding rules.
- An authorized reviewer must verify a rule against the official source before it is used. Only users with payroll permissions can manage these records.

### Update a statutory rule

1. Click **Human Resources → Statutory payroll rules**.
2. Click **New draft**.
3. Choose the agency and effective dates.
4. Enter figures from the official publication. Include the source URL and publication reference.
5. Click **Save draft**.
6. Ask the authorized payroll reviewer to check the source and figures.
7. Click **Verify** only after the review is complete. Keep older versions for historical payroll periods.

The seeded PhilHealth 2025 and 2026 examples and provisional January 2027 example are **Draft**. The 2027 example is not an official 2027 rate. Do not verify or use demo values for real payroll.

### Review a payroll run

1. Click **Human Resources → Payroll runs**.
2. Open a run and check its payroll group, cutoff, and pay date.
3. Review its inputs and status.
4. In this demo, the run is a Draft shell. Do not assume it has calculated take-home pay, paid anyone, or posted accounting entries.

![Payroll runs list showing the demo run in Draft status](manual/images/17-payroll-runs.png)

## 8. Accounting: accounts, journals, and financial reports

![Chart of accounts and account mapping](manual/images/06-accounting-chart.jpg)

### Before you start

- Your accounting lead must decide whether the company uses the built-in ledger or external accounting software.
- The demo starts in **External accounting software (CSV)** mode. To use built-in ledger reports, an authorized user must choose the built-in ledger in **Settings → Accounting settings** and save.
- Set the fiscal year start month and chart of accounts.
- Map the required posting roles (inventory, cost of goods sold, supplier payable, taxes, and other roles) to valid accounts.
- Enter and balance opening balances before posting normal transactions.
- Your role needs ledger-view or journal-post permissions.

### Work with accounts and journals

1. Open **Chart of accounts** and confirm the accounts exist.
2. Open **Account mapping** and check where each business transaction will post.
3. Use **GL opening balances** for approved starting balances. Debits and credits must balance.
4. Use **Manual journals** only for approved adjustments. Add a clear date, account, debit or credit amount, and reference.
5. Check the totals and support, then post the journal.

![Manual journals page and the built-in ledger prerequisite](manual/images/26-accounting-manual-journals.png)

### Review accounting reports

1. Open **General ledger** to see the posted lines.
2. Open **Trial balance** to compare debit and credit balances.
3. Open **Financial statements** and choose the correct date range.
4. Use year-end close only after the accounting lead has reconciled and approved the period.

![General ledger filters for account and date range](manual/images/18-accounting-general-ledger.png)

![Financial statements: reports can be empty until ledger activity is posted](manual/images/07-accounting-statements.jpg)

If a report shows zero, the demo may not have posted accounting activity for that date range. This does not automatically mean the report is broken.

![Accounting settings: external CSV ledger mode selected](manual/images/08-accounting-settings.jpg)

**Recost jobs:** this feature is for authorized accounting/inventory users. The current recost job workflow is preview-only; it does not post stock or accounting changes.

## 9. Reports: view or export information

### Before you start

- There must be data in the module you are reporting on.
- Choose the correct date range, company, warehouse, or other filter.
- Some reports only include **posted** transactions. Drafts may not appear.

1. Open **Reports**, or open the report from its module.
2. Set the date range and filters.
3. Read the on-screen totals and rows.
4. Click **Export** if you need a file.
5. Store exported files securely. They may contain company, supplier, or employee information.

Inventory reports include stock valuation, cost variance, inventory book, and BIR inventory list. Accounting reports include the journal export, ledger, trial balance, and financial statements.

![Stock valuation report filtered by date, warehouse, and category](manual/images/19-report-stock-valuation.png)

## 10. Users, roles, and settings

### Before you start

- Only an authorized administrator can manage users, roles, permissions, and company settings.
- Decide what each person needs to do before assigning access.
- Approval rules need named approvers and, where used, departments and routing.

### Add a user

1. Click **Settings → Users → New**.
2. Enter the user's details.
3. Assign the minimum role needed for their job.
4. Click **Save**.
5. Ask the user to sign in and confirm they can see the pages they need.

![Users directory showing assigned roles and account status](manual/images/21-settings-users.png)

### Review access and changes

- Open **Roles & permissions** to check what each role can see and change.
- Open **Activity log** to review important changes and approvals.
- Do not share the demo administrator login with other people.
- If a module is missing from the menu, ask the administrator to check your role and whether the feature is enabled.

![Roles and permissions overview](manual/images/20-settings-roles.png)

## If something goes wrong

- **A red error page appears:** stop. Copy the page address and take a screenshot. Do not include a password or real personal data.
- **A button is missing:** your account may not have permission, or an administrator may need to enable the feature.
- **A field has red text:** read the message and correct that field.
- **A stock or accounting number looks wrong:** do not post. Leave the record as a Draft and ask the administrator or accounting lead.
- **The screen is empty:** check the date range, filters, and whether any records have been posted.

For local start/reset steps, see [Windows local setup](LOCAL-SETUP-WINDOWS.md). For known issues and test limits, see [Local test findings](LOCAL-TEST-FINDINGS.md).
