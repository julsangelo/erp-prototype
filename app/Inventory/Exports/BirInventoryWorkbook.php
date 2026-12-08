<?php

namespace App\Inventory\Exports;

use App\Models\Item;
use Brick\Math\BigDecimal;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The BIR annual inventory list as an .xlsx workbook: one sheet per class (RM / WIP / FG / Supplies), each with
 * the taxpayer header, the item rows and a total. Quantities and costs are real numeric cells with number formats;
 * text is always written as text, so a description starting with "=" never becomes a formula.
 */
class BirInventoryWorkbook
{
    public const string QTY_FORMAT = '#,##0.00##';

    public const string UNIT_COST_FORMAT = '#,##0.0000';

    public const string MONEY_FORMAT = '#,##0.00';

    /** Row of the column headings; item rows start below it. */
    public const int HEADING_ROW = 9;

    private const array HEADINGS = ['Item code', 'Description', 'UoM', 'Opening qty', 'In', 'Out', 'Closing qty', 'Unit cost', 'Total cost'];

    /**
     * @param  array<string, string>  $labels  tab key => sheet name
     * @param  array<string, list<array{item: Item, reference?: string, note?: string, opening: BigDecimal, in: BigDecimal, out: BigDecimal, closing: BigDecimal, unit_cost: BigDecimal, total: BigDecimal}>>  $tabs
     * @param  array{taxpayer: string, tin: string, branch: string, address: string, software: string, printed_by: string, printed_at: string}  $header
     */
    public function build(array $labels, array $tabs, array $header, int $year, bool $costs): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);
        $spreadsheet->getProperties()->setCreator($header['software'])->setTitle("BIR inventory list {$year}");

        foreach ($labels as $key => $label) {
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle(mb_substr((string) preg_replace('/[\\\\\/?*\[\]:]/', ' ', $label), 0, 31));
            $this->fill($sheet, $label, $tabs[$key] ?? [], $header, $year, $costs);
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    public function save(Spreadsheet $spreadsheet, string $path): void
    {
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();
    }

    /**
     * @param  list<array{item: Item, reference?: string, note?: string, opening: BigDecimal, in: BigDecimal, out: BigDecimal, closing: BigDecimal, unit_cost: BigDecimal, total: BigDecimal}>  $rows
     * @param  array{taxpayer: string, tin: string, branch: string, address: string, software: string, printed_by: string, printed_at: string}  $header
     */
    private function fill(Worksheet $sheet, string $label, array $rows, array $header, int $year, bool $costs): void
    {
        $top = [
            ['Taxpayer', $header['taxpayer']],
            ['TIN', $header['tin']],
            ['Branch', $header['branch']],
            ['Address', $header['address']],
            ['Software', $header['software']],
            ['Printed by', $header['printed_by'].' · '.$header['printed_at']],
            ['Inventory list', "{$label} · year {$year}"],
        ];

        foreach ($top as $index => [$name, $value]) {
            $this->text($sheet, 1, $index + 1, $name);
            $this->text($sheet, 2, $index + 1, $value);
        }

        $sheet->getStyle('A1:A7')->getFont()->setBold(true);

        foreach (self::HEADINGS as $index => $heading) {
            $this->text($sheet, $index + 1, self::HEADING_ROW, $heading);
        }

        $sheet->getStyle('A'.self::HEADING_ROW.':I'.self::HEADING_ROW)->getFont()->setBold(true);
        $sheet->getStyle('A'.self::HEADING_ROW.':I'.self::HEADING_ROW)->getBorders()->getBottom()->setBorderStyle(Border::BORDER_THIN);

        $line = self::HEADING_ROW;
        $total = BigDecimal::zero();

        foreach ($rows as $row) {
            $line++;
            $this->text($sheet, 1, $line, $row['reference'] ?? $row['item']->sku);
            $this->text($sheet, 2, $line, (isset($row['reference']) ? "{$row['item']->sku} · {$row['item']->name}" : $row['item']->name).(isset($row['note']) ? " ({$row['note']})" : ''));
            $this->text($sheet, 3, $line, $row['item']->baseUom->symbol ?? '');
            $this->number($sheet, 4, $line, $row['opening']);
            $this->number($sheet, 5, $line, $row['in']);
            $this->number($sheet, 6, $line, $row['out']);
            $this->number($sheet, 7, $line, $row['closing']);

            if ($costs) {
                $this->number($sheet, 8, $line, $row['unit_cost']);
                $this->number($sheet, 9, $line, $row['total']);
            }

            $total = $total->plus($row['total']);
        }

        $line++;
        $this->text($sheet, 1, $line, 'Total');

        if ($costs) {
            $this->number($sheet, 9, $line, $total);
        }

        $sheet->getStyle("A{$line}:I{$line}")->getFont()->setBold(true);
        $sheet->getStyle("A{$line}:I{$line}")->getBorders()->getTop()->setBorderStyle(Border::BORDER_THIN);

        $first = self::HEADING_ROW + 1;
        $sheet->getStyle("D{$first}:G{$line}")->getNumberFormat()->setFormatCode(self::QTY_FORMAT);
        $sheet->getStyle("H{$first}:H{$line}")->getNumberFormat()->setFormatCode(self::UNIT_COST_FORMAT);
        $sheet->getStyle("I{$first}:I{$line}")->getNumberFormat()->setFormatCode(self::MONEY_FORMAT);
        $sheet->freezePane('A'.$first);

        foreach (['A' => 16, 'B' => 42, 'C' => 8, 'D' => 14, 'E' => 14, 'F' => 14, 'G' => 14, 'H' => 14, 'I' => 16] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }
    }

    private function text(Worksheet $sheet, int $column, int $row, string $value): void
    {
        $sheet->setCellValueExplicit([$column, $row], $value, DataType::TYPE_STRING);
    }

    private function number(Worksheet $sheet, int $column, int $row, BigDecimal $value): void
    {
        $sheet->setCellValueExplicit([$column, $row], $value->toFloat(), DataType::TYPE_NUMERIC);
    }
}
