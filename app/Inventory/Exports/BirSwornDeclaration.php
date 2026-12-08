<?php

namespace App\Inventory\Exports;

use App\Inventory\Format;
use App\Models\Company;
use Brick\Math\BigDecimal;
use PhpOffice\PhpWord\ComplexType\TblWidth;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\SimpleType\Jc;

/**
 * The sworn declaration that accompanies the BIR annual inventory list, as a Word document: taxpayer details,
 * totals per class and a grand total, the "true and correct per the books" statement, a signature block and a
 * blank jurat for the notary.
 */
class BirSwornDeclaration
{
    private const string BLANK = '______________________________';

    private const string BLANK_SHORT = '______________';

    private const array BODY = ['size' => 11];

    private const array PARAGRAPH = ['alignment' => Jc::BOTH, 'spaceAfter' => 160, 'lineHeight' => 1.15];

    /**
     * @param  array<string, string>  $labels  tab key => class label
     * @param  array<string, array{count: int, total: BigDecimal}>  $totals  tab key => item count and total cost
     * @param  bool  $amounts  false leaves the amount cells blank (the user may not see costs)
     */
    public function build(Company $company, int $year, array $labels, array $totals, bool $amounts): PhpWord
    {
        $word = new PhpWord;
        $word->setDefaultFontName('Arial');
        $word->setDefaultFontSize(11);
        $word->getDocInfo()->setTitle("Sworn declaration – inventory list {$year}")->setCompany($company->name);
        $section = $word->addSection(['marginTop' => 1134, 'marginBottom' => 1134, 'marginLeft' => 1418, 'marginRight' => 1418]);

        $section->addText('REPUBLIC OF THE PHILIPPINES )', self::BODY);
        $section->addText('CITY/MUNICIPALITY OF '.self::BLANK.' ) S.S.', self::BODY, ['spaceAfter' => 240]);
        $section->addText('SWORN DECLARATION', ['size' => 14, 'bold' => true], ['alignment' => Jc::CENTER, 'spaceAfter' => 60]);
        $section->addText("Annual inventory list as of 31 December {$year}", ['size' => 11, 'italic' => true], ['alignment' => Jc::CENTER, 'spaceAfter' => 240]);

        $this->taxpayer($section, $company);

        $tin = $company->tin ?? self::BLANK;
        $section->addText(
            'I, '.self::BLANK.', of legal age, '.self::BLANK_SHORT.' (citizenship), with business address at '.($company->address ?? self::BLANK).', '
            .'being the taxpayer or the duly authorized representative of '.$company->name.' (TIN '.$tin.'), after having been '
            .'duly sworn in accordance with law, hereby depose and state that:',
            self::BODY,
            self::PARAGRAPH,
        );

        $statements = [
            "The attached inventory list of {$company->name} as of 31 December {$year}, consisting of raw materials, work in process, "
            .'finished goods and supplies, is submitted in compliance with the requirement of the Bureau of Internal Revenue (BIR) '
            .'for taxpayers to submit an annual inventory list;',
            'The inventory list is true and correct, and the quantities and costs stated therein are in accordance with the '
            .'books of accounts and inventory records of the taxpayer;',
            'The total cost of the inventory per class as of 31 December '.$year.' is as follows:',
        ];

        foreach ($statements as $index => $statement) {
            $section->addText(($index + 1).'. '.$statement, self::BODY, [...self::PARAGRAPH, 'indentation' => ['left' => 360, 'hanging' => 360]]);
        }

        $this->totals($section, $labels, $totals, $amounts);

        $section->addText(
            '4. I am executing this declaration to attest to the truth of the foregoing and for whatever legal purpose it may serve.',
            self::BODY,
            [...self::PARAGRAPH, 'indentation' => ['left' => 360, 'hanging' => 360]],
        );
        $section->addText(
            'IN WITNESS WHEREOF, I have hereunto set my hand this ____ day of ______________ '.($year + 1).' at '.self::BLANK.', Philippines.',
            self::BODY,
            [...self::PARAGRAPH, 'spaceBefore' => 120],
        );

        $this->signature($section, $tin);
        $this->jurat($section);

        return $word;
    }

    public function save(PhpWord $word, string $path): void
    {
        Settings::setOutputEscapingEnabled(true);
        IOFactory::createWriter($word, 'Word2007')->save($path);
    }

    private function taxpayer(Section $section, Company $company): void
    {
        $table = $section->addTable(['borderSize' => 6, 'borderColor' => '999999', 'cellMargin' => 80]);

        foreach ([
            'Registered name' => $company->name,
            'TIN' => $company->tin ?? '—',
            'Branch code' => $company->branch_code ?? 'Head office',
            'Registered address' => $company->address ?? '—',
        ] as $label => $value) {
            $table->addRow();
            $table->addCell(2600)->addText($label, ['bold' => true]);
            $table->addCell(6400)->addText($value);
        }

        $section->addTextBreak();
    }

    /**
     * @param  array<string, string>  $labels
     * @param  array<string, array{count: int, total: BigDecimal}>  $totals
     */
    private function totals(Section $section, array $labels, array $totals, bool $amounts): void
    {
        $table = $section->addTable(['borderSize' => 6, 'borderColor' => '999999', 'cellMargin' => 80, 'indent' => new TblWidth(360)]);
        $right = ['alignment' => Jc::END];
        $table->addRow();
        $table->addCell(4400)->addText('Inventory class', ['bold' => true]);
        $table->addCell(1600)->addText('Line items', ['bold' => true], $right);
        $table->addCell(2600)->addText('Total cost (PHP)', ['bold' => true], $right);
        $count = 0;
        $grand = BigDecimal::zero();

        foreach ($labels as $key => $label) {
            $row = $totals[$key] ?? ['count' => 0, 'total' => BigDecimal::zero()];
            $count += $row['count'];
            $grand = $grand->plus($row['total']);
            $table->addRow();
            $table->addCell(4400)->addText($label);
            $table->addCell(1600)->addText((string) $row['count'], null, $right);
            $table->addCell(2600)->addText($amounts ? Format::money($row['total']) : '', null, $right);
        }

        $table->addRow();
        $table->addCell(4400)->addText('Grand total', ['bold' => true]);
        $table->addCell(1600)->addText((string) $count, ['bold' => true], $right);
        $table->addCell(2600)->addText($amounts ? Format::money($grand) : '', ['bold' => true], $right);
        $section->addTextBreak();
    }

    private function signature(Section $section, string $tin): void
    {
        $section->addTextBreak(2);
        $block = ['indentation' => ['left' => 4800], 'spaceAfter' => 0];
        $section->addText(self::BLANK, self::BODY, $block);
        $section->addText('Signature over printed name', ['size' => 9], $block);
        $section->addText('Taxpayer / Authorized representative', ['size' => 9, 'bold' => true], $block);
        $section->addText('Position: ____________________', ['size' => 9], $block);
        $section->addText('TIN: '.$tin, ['size' => 9], [...$block, 'spaceAfter' => 360]);
    }

    private function jurat(Section $section): void
    {
        $section->addText(
            'SUBSCRIBED AND SWORN to before me this ____ day of ______________ 20___ at '.self::BLANK.', affiant exhibiting to me '
            .'competent evidence of identity '.self::BLANK.' issued on ______________ at ______________.',
            self::BODY,
            [...self::PARAGRAPH, 'spaceBefore' => 240],
        );
        $section->addTextBreak();
        $notary = ['indentation' => ['left' => 4800], 'spaceAfter' => 0];
        $section->addText(self::BLANK, self::BODY, $notary);
        $section->addText('NOTARY PUBLIC', ['size' => 9, 'bold' => true], [...$notary, 'spaceAfter' => 240]);

        foreach (['Doc. No. ______;', 'Page No. ______;', 'Book No. ______;', 'Series of ______.'] as $line) {
            $section->addText($line, ['size' => 9], ['spaceAfter' => 0]);
        }
    }
}
