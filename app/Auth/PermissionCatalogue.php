<?php

namespace App\Auth;

class PermissionCatalogue
{
    public const string RETIRED_GROUP = 'retired';

    public const array LEGACY_HR_GRANTS = [
        'hr.organization.view' => ['hr.worksites.view', 'hr.departments.view'],
        'hr.organization.manage' => ['hr.worksites.manage', 'hr.departments.manage'],
        'payroll.audit.view' => ['hr.payroll.audit.view'],
    ];

    /**
     * Permission group key => display label, in display order.
     *
     * @var array<string, string>
     */
    private const array GROUPS = [
        'administration' => 'Administration',
        'inventory' => 'Inventory',
        'manufacturing' => 'Manufacturing',
        'purchasing_accounting' => 'Purchasing and accounting',
        'purchasing' => 'Purchasing',
        'hr' => 'Human Resources',
        'accounting' => 'Accounting',
    ];

    /**
     * Permission key => [label, group, description, is new in the design, role keys granted by default].
     *
     * @var array<string, array{string, string, string, bool, list<string>}>
     */
    private const array PERMISSIONS = [
        'users.manage' => ['Manage users and roles', 'administration', 'Invite users, assign roles and edit role permissions', false, ['admin']],
        'inventory.items.view' => ['View items and stock', 'inventory', 'See items and stock', false, ['admin', 'inventory_manager', 'warehouse_clerk', 'production_planner', 'accountant', 'viewer', 'buyer', 'department_head', 'ops_head', 'finance']],
        'inventory.items.manage' => ['Manage items', 'inventory', 'Create and edit items', false, ['admin', 'inventory_manager']],
        'inventory.documents.create' => ['Create stock documents', 'inventory', 'Draft stock documents', false, ['admin', 'inventory_manager', 'warehouse_clerk', 'production_planner']],
        'inventory.documents.post' => ['Post stock documents', 'inventory', 'Post documents to the ledger', false, ['admin', 'inventory_manager', 'warehouse_clerk']],
        'inventory.adjustments.approve' => ['Approve adjustments', 'inventory', 'Approve adjustments and scrap', false, ['admin', 'inventory_manager']],
        'inventory.counts.approve' => ['Approve stock counts', 'inventory', 'Approve count variances', false, ['admin', 'inventory_manager']],
        'inventory.costs.view' => ['View costs', 'inventory', 'See costs and values', false, ['admin', 'inventory_manager', 'production_planner', 'accountant']],
        'inventory.backdate' => ['Back-date postings', 'inventory', 'Post before the frozen date', false, ['admin', 'accountant']],
        'inventory.reports.view' => ['View inventory reports', 'inventory', 'Open inventory reports', false, ['admin', 'inventory_manager', 'production_planner', 'accountant', 'viewer']],
        'inventory.settings.manage' => ['Manage inventory settings', 'inventory', 'Change features and setup', false, ['admin']],
        'inventory.qc.release' => ['Release quality holds', 'inventory', 'Release or reject quality holds', true, ['admin', 'inventory_manager']],
        'inventory.audit.view' => ['View the activity log', 'inventory', 'Read the activity log', true, ['admin', 'inventory_manager', 'accountant']],
        'inventory.recost.run' => ['Run recost jobs', 'inventory', 'Build and refresh recost previews, discard a job', true, ['admin', 'accountant', 'inventory_manager']],
        'inventory.recost.post' => ['Post recost jobs', 'inventory', 'Independently review and post recost valuation changes', true, ['admin', 'accountant']],
        'manufacturing.view' => ['View manufacturing', 'manufacturing', 'See bills of materials and production orders', false, ['admin', 'inventory_manager', 'production_planner', 'accountant', 'viewer']],
        'manufacturing.bom.manage' => ['Manage BOMs', 'manufacturing', 'Create and activate BOMs', false, ['admin', 'production_planner']],
        'manufacturing.orders.manage' => ['Manage production orders', 'manufacturing', 'Create and release orders', false, ['admin', 'production_planner']],
        'manufacturing.orders.complete' => ['Complete production orders', 'manufacturing', 'Post output, close orders', false, ['admin', 'inventory_manager', 'production_planner']],
        'manufacturing.planning.run' => ['Run material planning', 'manufacturing', 'Run material planning', true, ['admin', 'inventory_manager', 'production_planner']],
        'purchasing.requests.manage' => ['Manage purchase requests', 'purchasing_accounting', 'Raise purchase requests', true, ['admin', 'inventory_manager', 'warehouse_clerk', 'production_planner']],
        'accounting.journals.post' => ['Post journal entries', 'purchasing_accounting', 'Post journal entries to the GL', true, ['admin', 'accountant']],
        'accounting.ledger.view' => ['View chart of accounts, general ledger and trial balance', 'accounting', 'See the chart of accounts and the account mapping', true, ['admin', 'accountant', 'finance']],
        'accounting.accounts.manage' => ['Manage chart of accounts and account mapping', 'accounting', 'Add, rename, review and archive accounts; map system roles to accounts', true, ['admin', 'accountant']],
        'accounting.settings.manage' => ['Accounting settings: ledger, fiscal year, books closed, bank accounts, numbering', 'accounting', 'Choose the ledger, fiscal year and accounts per warehouse; load the default chart', true, ['admin']],
        'purchasing.requests.create' => ['Create purchase requests', 'purchasing', 'Draft and submit purchase requests', true, ['admin', 'inventory_manager', 'warehouse_clerk', 'production_planner', 'buyer']],
        'purchasing.requests.approve' => ['Approve purchase requests', 'purchasing', 'Approve or reject purchase requests', true, ['admin', 'department_head', 'ops_head']],
        'purchasing.orders.view' => ['View purchase orders', 'purchasing', 'See purchase orders, suppliers and approvals', true, ['admin', 'buyer', 'department_head', 'ops_head', 'finance', 'inventory_manager', 'accountant', 'viewer']],
        'purchasing.orders.create' => ['Create purchase orders', 'purchasing', 'Draft, submit and amend purchase orders', true, ['admin', 'buyer']],
        'purchasing.orders.approve' => ['Approve purchase orders', 'purchasing', 'Approve or reject purchase orders and amendments', true, ['admin', 'department_head', 'ops_head', 'finance']],
        'purchasing.orders.send' => ['Send purchase orders', 'purchasing', 'Send approved purchase orders to suppliers', true, ['admin', 'buyer']],
        'purchasing.rfq.manage' => ['Manage quotations', 'purchasing', 'Request and award quotations', true, ['admin', 'buyer']],
        'purchasing.agreements.manage' => ['Manage blanket agreements', 'purchasing', 'Create agreements and call-offs', true, ['admin', 'buyer']],
        'purchasing.suppliers.manage' => ['Manage suppliers', 'purchasing', 'Create, edit and archive suppliers', true, ['admin', 'buyer']],
        'purchasing.prices.view' => ['View purchase prices', 'purchasing', 'See supplier prices and PO amounts', true, ['admin', 'buyer', 'department_head', 'ops_head', 'finance', 'accountant']],
        'purchasing.match.override' => ['Override matching', 'purchasing', 'Accept invoice differences over tolerance', true, ['admin', 'finance']],
        'purchasing.returns.manage' => ['Manage returns to vendor', 'purchasing', 'Create and approve returns to vendor', true, ['admin', 'buyer', 'inventory_manager']],
        'purchasing.settings.manage' => ['Manage purchasing settings', 'purchasing', 'Change purchasing features and approval rules', true, ['admin']],
        'purchasing.requests.view' => ['View purchase requests', 'purchasing', 'See purchase requests', true, ['admin', 'inventory_manager', 'warehouse_clerk', 'production_planner', 'buyer', 'department_head', 'ops_head', 'finance', 'accountant', 'viewer']],
        'settings.departments.manage' => ['Manage department heads & routing', 'administration', 'Set department heads, deputies, cost centres and members', true, ['admin']],
        'hr.settings.manage' => ['Manage HR settings', 'hr', 'Configure HR organization and employment policies', true, ['admin', 'hr_officer']],
        'hr.overview.view' => ['View HR overview', 'hr', 'See authorized HR setup and workforce summaries', true, ['admin', 'hr_officer']],
        'hr.audit.view' => ['View HR activity', 'hr', 'Read masked HR activity events', true, ['admin', 'hr_officer']],
        'hr.employees.view' => ['View employee records', 'hr', 'See employment details and work contacts', true, ['admin', 'hr_officer', 'payroll_officer']],
        'hr.employees.manage' => ['Manage employee records', 'hr', 'Create and maintain core employee records', true, ['admin', 'hr_officer']],
        'hr.employees.team.view' => ['View own team', 'hr', 'See work details of employees in the assigned reporting team', true, ['admin', 'department_head']],
        'hr.payroll.compensation.view' => ['View employee compensation', 'hr', 'Read salary and compensation history', true, ['admin', 'payroll_officer']],
        'hr.payroll.compensation.manage' => ['Manage employee compensation', 'hr', 'Maintain effective-dated compensation records', true, ['admin', 'payroll_officer']],
        'hr.employees.private.view' => ['View private employee records', 'hr', 'Read restricted personal records and employee documents', true, ['admin', 'hr_officer']],
        'hr.employees.private.manage' => ['Manage private employee records', 'hr', 'Maintain restricted personal records and documents', true, ['admin', 'hr_officer']],
        'hr.payroll.employee_details.view' => ['View payroll employee details', 'hr', 'Read payroll-required identity and payment fields', true, ['admin', 'payroll_officer']],
        'hr.payroll.employee_details.manage' => ['Manage payroll employee details', 'hr', 'Maintain payroll-required identity and payment fields', true, ['admin', 'payroll_officer']],
        'hr.positions.view' => ['View job positions', 'hr', 'See job titles and assigned departments', true, ['admin', 'hr_officer']],
        'hr.positions.manage' => ['Manage job positions', 'hr', 'Create and maintain departmental positions', true, ['admin', 'hr_officer']],
        'hr.worksites.view' => ['View worksites', 'hr', 'See employee workplace records', true, ['admin', 'hr_officer']],
        'hr.worksites.manage' => ['Manage worksites', 'hr', 'Maintain employee workplace records', true, ['admin', 'hr_officer']],
        'hr.departments.view' => ['View departments', 'hr', 'See shared company departments', true, ['admin', 'hr_officer']],
        'hr.departments.manage' => ['Manage departments', 'hr', 'Maintain shared company departments', true, ['admin', 'hr_officer']],
        'hr.timekeeping.view' => ['View timekeeping', 'hr', 'See attendance records and exceptions', true, ['admin', 'hr_officer', 'payroll_officer']],
        'hr.timekeeping.import' => ['Import attendance', 'hr', 'Validate and import employee attendance files', true, ['admin', 'hr_officer']],
        'hr.timekeeping.approve' => ['Approve assigned timekeeping', 'hr', 'Approve assigned time summaries and overtime', true, ['admin', 'hr_officer', 'department_head']],
        'hr.timekeeping.manage' => ['Manage timekeeping', 'hr', 'Record audited time corrections and resolve exceptions', true, ['admin', 'hr_officer']],
        'hr.leave.view' => ['View leave records', 'hr', 'See company leave balances and requests', true, ['admin', 'hr_officer']],
        'hr.leave.request' => ['Submit employee leave', 'hr', 'Submit permitted employee leave requests', true, ['admin', 'hr_officer']],
        'hr.leave.approve' => ['Approve assigned leave', 'hr', 'Approve or reject assigned team or HR leave steps', true, ['admin', 'hr_officer', 'department_head']],
        'hr.leave.manage' => ['Manage leave records', 'hr', 'Maintain policies and audited balance adjustments', true, ['admin', 'hr_officer']],
        'hr.schedules.view' => ['View work schedules', 'hr', 'See shifts schedules and holiday calendars', true, ['admin', 'hr_officer', 'payroll_officer']],
        'hr.schedules.manage' => ['Manage work schedules', 'hr', 'Configure shifts holidays and effective assignments', true, ['admin', 'hr_officer']],
        'hr.payroll.settings.manage' => ['Manage payroll settings', 'hr', 'Configure payroll groups calendars and policies', true, ['admin', 'payroll_officer']],
        'hr.payroll.runs.view' => ['View payroll runs', 'hr', 'See authorized payroll runs and calculation summaries', true, ['admin', 'payroll_officer', 'finance']],
        'hr.payroll.runs.manage' => ['Manage payroll runs', 'hr', 'Create draft runs and prepare calculation inputs', true, ['admin', 'payroll_officer']],
        'hr.payroll.components.manage' => ['Manage payroll components', 'hr', 'Configure earnings deductions and treatment policies', true, ['admin', 'payroll_officer']],
        'hr.payroll.rules.view' => ['View payroll rule versions', 'hr', 'Read contribution and withholding rule versions', true, ['admin', 'payroll_officer', 'finance']],
        'hr.payroll.rules.manage' => ['Manage payroll rule versions', 'hr', 'Maintain verified effective-dated statutory rule data', true, ['admin', 'payroll_officer']],
        'hr.payroll.audit.view' => ['View payroll activity', 'hr', 'Read masked payroll activity events', true, ['admin', 'payroll_officer', 'finance']],
    ];

    /**
     * Role key => [name, description].
     *
     * @var array<string, array{string, string}>
     */
    private const array ROLES = [
        'admin' => ['Administrator', 'Full access, including users, roles and settings.'],
        'inventory_manager' => ['Inventory Manager', 'Runs stock operations, approves adjustments and counts.'],
        'warehouse_clerk' => ['Warehouse Clerk', 'Receives, issues and moves stock.'],
        'production_planner' => ['Production Planner', 'Plans bills of materials and production orders.'],
        'accountant' => ['Accountant', 'Reviews costs, valuation and the audit trail.'],
        'viewer' => ['Viewer', 'Read-only access to stock and reports.'],
        'buyer' => ['Buyer', 'Raises and sends POs, keeps suppliers and price lists.'],
        'department_head' => ['Department head', 'Approves purchase requests and POs for a department.'],
        'ops_head' => ['Operations head', 'Approves larger purchase requests and POs.'],
        'finance' => ['Finance approver', 'Approves high-value POs and matching overrides.'],
        'hr_officer' => ['HR Officer', 'Manages HR setup and reviews HR activity.'],
        'payroll_officer' => ['Payroll Officer', 'Reviews payroll activity.'],
        'employee' => ['Employee', 'Employee account.'],
    ];

    /** @return array<string, array{label: string, group: string}> */
    public static function permissions(): array
    {
        $permissions = [];

        foreach (self::PERMISSIONS as $key => [$label, $group]) {
            $permissions[$key] = ['label' => $label, 'group' => $group];
        }

        return $permissions;
    }

    /**
     * Display details for the Roles screen.
     *
     * @return array<string, array{description: string, is_new: bool}>
     */
    public static function details(): array
    {
        $details = [];

        foreach (self::PERMISSIONS as $key => [, , $description, $isNew]) {
            $details[$key] = ['description' => $description, 'is_new' => $isNew];
        }

        return $details;
    }

    /**
     * Permission group key => label, in display order.
     *
     * @return array<string, string>
     */
    public static function groups(): array
    {
        return self::GROUPS;
    }

    /** @return array<string, array{name: string, description: string, permissions: list<string>}> */
    public static function roles(): array
    {
        $roles = [];

        foreach (self::ROLES as $roleKey => [$name, $description]) {
            $permissions = [];

            foreach (self::PERMISSIONS as $permissionKey => [, , , , $roleKeys]) {
                if (in_array($roleKey, $roleKeys, true)) {
                    $permissions[] = $permissionKey;
                }
            }

            $roles[$roleKey] = ['name' => $name, 'description' => $description, 'permissions' => $permissions];
        }

        return $roles;
    }

    /**
     * Map a value of the retired users.role column to a catalogue role key.
     */
    public static function roleKeyForLegacyRole(?string $legacyRole): string
    {
        return match ($legacyRole) {
            'admin' => 'admin',
            default => 'viewer',
        };
    }
}
