<?php

namespace App\Accounting;

use App\Accounting\Enums\AccountType;
use App\Accounting\Enums\NormalBalance;
use App\Purchasing\Enums\PurchasingProfile;

/**
 * The Philippine default chart of accounts per business profile. Shared codes are seeded for every profile;
 * a profile changes which inventory and cost accounts appear and some names.
 *
 * @phpstan-type ChartRow array{code: string, name: string, type: AccountType, normal_balance: NormalBalance, parent: string|null, is_header: bool, is_control: bool}
 */
final class DefaultChart
{
    private const string MANUFACTURING = 'manufacturing';

    private const string RETAIL = 'retail';

    private const string DISTRIBUTION = 'distribution';

    private const string FOOD_PHARMA = 'food_pharma';

    private const string SERVICES = 'services';

    /**
     * code => [name, type, parent, flags, profiles (null: all)]. Flags: h header, c control, r credit normal
     * balance on a debit type (contra), d debit normal balance on a credit type (contra).
     *
     * Keys are digits only, so PHP stores them as integers.
     *
     * @var array<int, array{string, string, string|null, string, list<string>|null}>
     */
    private const array ACCOUNTS = [
        '1000' => ['Cash on hand', 'asset', null, '', null],
        '1010' => ['Cash in bank', 'asset', null, 'h', null],
        '1020' => ['Petty cash fund', 'asset', null, '', null],
        '1100' => ['Accounts receivable – trade', 'asset', null, 'c', null],
        '1105' => ['Allowance for doubtful accounts', 'asset', null, 'r', null],
        '1120' => ['Creditable withholding tax', 'asset', null, '', null],
        '1140' => ['Inventory – Finished goods', 'asset', null, 'c', [self::MANUFACTURING, self::FOOD_PHARMA]],
        '1149' => ['Allowance for inventory write-down', 'asset', null, 'r', [self::MANUFACTURING, self::FOOD_PHARMA, self::RETAIL, self::DISTRIBUTION]],
        '1150' => ['Inventory – Raw materials', 'asset', null, 'c', [self::MANUFACTURING, self::FOOD_PHARMA]],
        '1160' => ['Work in process', 'asset', null, 'c', [self::MANUFACTURING, self::FOOD_PHARMA]],
        '1170' => ['Merchandise inventory', 'asset', null, 'c', [self::RETAIL, self::DISTRIBUTION]],
        '1400' => ['Prepaid expenses', 'asset', null, '', null],
        '1410' => ['Input VAT', 'asset', null, '', null],
        '1430' => ['Advances to suppliers', 'asset', null, 'c', null],
        '1500' => ['Property, plant and equipment', 'asset', null, 'h', null],
        '1510' => ['Machinery and equipment', 'asset', '1500', 'c', null],
        '1520' => ['Office equipment', 'asset', '1500', 'c', null],
        '1530' => ['Transportation equipment', 'asset', '1500', 'c', null],
        '1540' => ['Furniture and fixtures', 'asset', '1500', 'c', null],
        '1550' => ['Leasehold improvements', 'asset', '1500', 'c', null],
        '1590' => ['Asset clearing', 'asset', '1500', '', null],
        '1600' => ['Accumulated depreciation', 'asset', null, 'hr', null],
        '1610' => ['Accum. depr. – Machinery and equipment', 'asset', '1600', 'cr', null],
        '1620' => ['Accum. depr. – Office equipment', 'asset', '1600', 'cr', null],
        '1630' => ['Accum. depr. – Transportation equipment', 'asset', '1600', 'cr', null],
        '1640' => ['Accum. depr. – Furniture and fixtures', 'asset', '1600', 'cr', null],
        '1650' => ['Accum. depr. – Leasehold improvements', 'asset', '1600', 'cr', null],
        '2100' => ['Accounts payable', 'liability', null, 'c', null],
        '2110' => ['Goods received not invoiced', 'liability', null, '', null],
        '2115' => ['Drop-ship clearing', 'liability', null, '', [self::RETAIL, self::DISTRIBUTION]],
        '2120' => ['Accrued freight / import costs', 'liability', null, '', null],
        '2130' => ['Customer deposits', 'liability', null, '', null],
        '2140' => ['Accrued expenses', 'liability', null, '', null],
        '2150' => ['Output VAT', 'liability', null, '', null],
        '2155' => ['Deferred output VAT', 'liability', null, '', null],
        '2160' => ['EWT payable', 'liability', null, '', null],
        '2165' => ['Withholding tax on compensation', 'liability', null, '', null],
        '2170' => ['Other payables', 'liability', null, '', null],
        '2180' => ['SSS / PhilHealth / Pag-IBIG payable', 'liability', null, '', null],
        '2200' => ['Income tax payable', 'liability', null, '', null],
        '2300' => ['Loans payable', 'liability', null, '', null],
        '3000' => ["Owner's capital / Share capital", 'equity', null, '', null],
        '3100' => ['Retained earnings', 'equity', null, '', null],
        '3900' => ['Opening balance equity', 'equity', null, '', null],
        '4000' => ['Sales', 'income', null, '', null],
        '4010' => ['Sales returns and allowances', 'income', null, 'd', null],
        '4020' => ['Sales discounts', 'income', null, 'd', null],
        '4100' => ['Other income', 'income', null, '', null],
        '4110' => ['Gain on disposal of assets', 'income', null, '', null],
        '4120' => ['Foreign exchange gain', 'income', null, '', null],
        '5100' => ['Cost of goods sold', 'cost_of_sales', null, '', null],
        '5180' => ['Purchase price variance', 'cost_of_sales', null, '', null],
        '5181' => ['Material usage variance', 'cost_of_sales', null, '', [self::MANUFACTURING, self::FOOD_PHARMA]],
        '5182' => ['Yield / scrap variance', 'cost_of_sales', null, '', [self::MANUFACTURING, self::FOOD_PHARMA]],
        '5183' => ['Labour efficiency variance', 'cost_of_sales', null, '', [self::MANUFACTURING, self::FOOD_PHARMA]],
        '5184' => ['Overhead variance', 'cost_of_sales', null, '', [self::MANUFACTURING, self::FOOD_PHARMA]],
        '5185' => ['Production variance', 'cost_of_sales', null, '', [self::MANUFACTURING, self::FOOD_PHARMA]],
        '5189' => ['Standard cost revaluation', 'cost_of_sales', null, '', [self::MANUFACTURING, self::FOOD_PHARMA]],
        '5190' => ['Inventory adjustment', 'cost_of_sales', null, '', null],
        '5191' => ['Inventory loss', 'cost_of_sales', null, '', null],
        '5192' => ['Expired and recalled stock', 'cost_of_sales', null, '', [self::FOOD_PHARMA]],
        '5195' => ['Inventory write-down', 'cost_of_sales', null, '', null],
        '5300' => ['Applied labour', 'cost_of_sales', null, 'r', [self::MANUFACTURING, self::FOOD_PHARMA]],
        '5310' => ['Applied overhead', 'cost_of_sales', null, 'r', [self::MANUFACTURING, self::FOOD_PHARMA]],
        '6000' => ['Operating expenses', 'expense', null, 'h', null],
        '6010' => ['Salaries and wages', 'expense', '6000', '', null],
        '6020' => ['Employer contributions', 'expense', '6000', '', null],
        '6030' => ['Rent expense', 'expense', '6000', '', null],
        '6040' => ['Utilities', 'expense', '6000', '', null],
        '6050' => ['Repairs and maintenance', 'expense', '6000', '', null],
        '6060' => ['Supplies expense', 'expense', '6000', '', null],
        '6070' => ['Professional fees', 'expense', '6000', '', null],
        '6080' => ['Taxes and licenses', 'expense', '6000', '', null],
        '6090' => ['Transportation and travel', 'expense', '6000', '', null],
        '6100' => ['Depreciation expense', 'expense', '6000', '', null],
        '6110' => ['Loss on disposal of assets', 'expense', '6000', '', null],
        '6120' => ['Foreign exchange loss', 'expense', '6000', '', null],
        '6200' => ['Bad debts expense', 'expense', '6000', '', null],
        '6300' => ['Bank charges', 'expense', '6000', '', null],
        '6400' => ['Freight-out', 'expense', '6000', '', [self::MANUFACTURING, self::RETAIL, self::DISTRIBUTION, self::FOOD_PHARMA]],
    ];

    /** Names that differ for a profile. @var array<string, array<string, string>> */
    private const array PROFILE_NAMES = [
        self::SERVICES => ['4000' => 'Service revenue', '5100' => 'Cost of services'],
    ];

    /** @return list<ChartRow> parents before children */
    public static function for(PurchasingProfile $profile): array
    {
        $rows = [];

        foreach (self::ACCOUNTS as $code => [$name, $type, $parent, $flags, $profiles]) {
            $code = (string) $code;

            if ($profiles !== null && ! in_array($profile->value, $profiles, true)) {
                continue;
            }

            $type = AccountType::from($type);
            $normal = $type->normalBalance();

            if (str_contains($flags, 'r')) {
                $normal = NormalBalance::Credit;
            } elseif (str_contains($flags, 'd')) {
                $normal = NormalBalance::Debit;
            }

            $rows[] = [
                'code' => $code,
                'name' => self::PROFILE_NAMES[$profile->value][$code] ?? $name,
                'type' => $type,
                'normal_balance' => $normal,
                'parent' => $parent,
                'is_header' => str_contains($flags, 'h'),
                'is_control' => str_contains($flags, 'c'),
            ];
        }

        return $rows;
    }

    /**
     * Name, type and normal balance of a code in any profile's chart; null when no profile has it.
     *
     * @return array{name: string, type: AccountType, normal_balance: NormalBalance}|null
     */
    public static function known(string $code): ?array
    {
        if (! isset(self::ACCOUNTS[$code])) {
            return null;
        }

        [$name, $type, , $flags] = self::ACCOUNTS[$code];
        $type = AccountType::from($type);
        $normal = match (true) {
            str_contains($flags, 'r') => NormalBalance::Credit,
            str_contains($flags, 'd') => NormalBalance::Debit,
            default => $type->normalBalance(),
        };

        return ['name' => $name, 'type' => $type, 'normal_balance' => $normal];
    }
}
