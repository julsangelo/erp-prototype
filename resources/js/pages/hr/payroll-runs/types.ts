export type PayrollRun = {
    id: number;
    payroll_group_id: number;
    payroll_period_id: number;
    group: { code: string; name: string };
    cutoff_start: string;
    cutoff_end: string;
    pay_date: string;
    run_type: string;
    state: 'draft' | 'calculated';
    revision: number;
};

export type ReadinessIssue = {
    target:
        | 'calendar'
        | 'cutoff'
        | 'components'
        | 'compensation'
        | 'identity'
        | 'statutory_rules';
    message: string;
    employee_id?: number;
};
