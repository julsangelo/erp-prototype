<?php

return [

    /*
    |--------------------------------------------------------------------------
    | General ledger driver
    |--------------------------------------------------------------------------
    |
    | null = no GL module: journal entries can only be exported as CSV for outside accounting software.
    | "database" = the built-in GL bridge: "Post to GL" groups pending entries per source document into one
    | balanced gl_journals row.
    |
    */

    'gl_driver' => env('INVENTORY_GL_DRIVER'),

    /*
    |--------------------------------------------------------------------------
    | Variance and revaluation accounts
    |--------------------------------------------------------------------------
    |
    | Standard costing accounts. inventory_settings.default_accounts may override any key.
    |
    */

    'variance_accounts' => [
        'ppv' => '5180',
        'material_usage' => '5181',
        'yield_scrap' => '5182',
        'labour_efficiency' => '5183',
        'overhead' => '5184',
        'production_variance' => '5185',
        'standard_revaluation' => '5189',
    ],

    /*
    |--------------------------------------------------------------------------
    | Account names
    |--------------------------------------------------------------------------
    |
    | Display names of the account codes inventory postings use, until a chart of accounts exists.
    |
    */

    'accounts' => [
        '1140' => 'Inventory – Finished goods',
        '1149' => 'Allowance for inventory write-down',
        '1150' => 'Inventory – Raw materials',
        '1160' => 'Work in process',
        '2110' => 'Goods received not invoiced',
        '2115' => 'Drop-ship clearing',
        '2120' => 'Accrued freight',
        '3900' => 'Opening balance equity',
        '5100' => 'Cost of goods sold',
        '5180' => 'Purchase price variance',
        '5181' => 'Material usage variance',
        '5182' => 'Yield / scrap variance',
        '5183' => 'Labour efficiency variance',
        '5184' => 'Overhead variance',
        '5185' => 'Production variance',
        '5189' => 'Standard cost revaluation',
        '5190' => 'Inventory adjustment',
        '5191' => 'Inventory loss',
        '5195' => 'Inventory write-down',
        '5300' => 'Applied labour',
        '5310' => 'Applied overhead',
    ],

];
