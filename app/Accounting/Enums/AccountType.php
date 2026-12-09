<?php

namespace App\Accounting\Enums;

enum AccountType: string
{
    case Asset = 'asset';
    case Liability = 'liability';
    case Equity = 'equity';
    case Income = 'income';
    case CostOfSales = 'cost_of_sales';
    case Expense = 'expense';

    public function label(): string
    {
        return match ($this) {
            self::Asset => 'Asset',
            self::Liability => 'Liability',
            self::Equity => 'Equity',
            self::Income => 'Income',
            self::CostOfSales => 'Cost of sales',
            self::Expense => 'Expense',
        };
    }

    /** Plural label used on the chart's type tabs. */
    public function pluralLabel(): string
    {
        return match ($this) {
            self::Asset => 'Assets',
            self::Liability => 'Liabilities',
            self::Equity => 'Equity',
            self::Income => 'Income',
            self::CostOfSales => 'Cost of sales',
            self::Expense => 'Expenses',
        };
    }

    public function normalBalance(): NormalBalance
    {
        return in_array($this, [self::Asset, self::CostOfSales, self::Expense], true) ? NormalBalance::Debit : NormalBalance::Credit;
    }

    /** Type guessed from the first digit of a code: 1 asset, 2 liability, 3 equity, 4 income, 5 cost of sales, else expense. */
    public static function guessFromCode(string $code): self
    {
        return match ($code[0] ?? '') {
            '1' => self::Asset,
            '2' => self::Liability,
            '3' => self::Equity,
            '4' => self::Income,
            '5' => self::CostOfSales,
            default => self::Expense,
        };
    }
}
