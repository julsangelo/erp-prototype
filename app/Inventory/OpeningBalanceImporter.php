<?php

namespace App\Inventory;

use App\Inventory\Enums\ItemType;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\OpeningBalanceStatus;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Exceptions\UomConversionException;
use App\Models\Item;
use App\Models\Location;
use App\Models\OpeningBalanceImport;
use App\Models\OpeningBalanceImportRow;
use App\Models\Uom;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Reads an opening-balance CSV into import rows and checks every row.
 * Errors block posting; warnings (unusual cost, expiry before the balance date, blank cost) only need review.
 */
class OpeningBalanceImporter
{
    /** Template columns, in order. */
    public const array COLUMNS = ['sku', 'location_code', 'lot_no', 'expiry_date', 'qty', 'uom', 'unit_cost'];

    private const array REQUIRED_COLUMNS = ['sku', 'location_code', 'qty'];

    public const int MAX_ROWS = 5000;

    /** A unit cost this many times the item's current cost raises a warning. */
    private const int COST_WARNING_FACTOR = 4;

    public function __construct(private readonly UomConverter $converter) {}

    /**
     * Parse the CSV at $path into rows of $import.
     *
     * @throws ValidationException when the file has no header, misses required columns, or has no or too many rows
     */
    public function read(OpeningBalanceImport $import, string $path): void
    {
        $contents = file_get_contents($path);

        if ($contents === false) {
            throw ValidationException::withMessages(['file' => 'The file could not be read.']);
        }

        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            throw ValidationException::withMessages(['file' => 'The file could not be read.']);
        }

        fwrite($handle, $this->utf8($contents));
        rewind($handle);

        try {
            $header = fgetcsv($handle, escape: '');

            if (! is_array($header) || $header === [null]) {
                throw ValidationException::withMessages(['file' => 'The file is empty. Start from the template.']);
            }

            $columns = array_map(fn ($name): string => strtolower(trim((string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $name))), $header);
            $missing = array_diff(self::REQUIRED_COLUMNS, $columns);

            if ($missing !== []) {
                throw ValidationException::withMessages(['file' => 'Missing column(s): '.implode(', ', $missing).'. Start from the template.']);
            }

            $rows = [];
            $line = 1;

            while (($values = fgetcsv($handle, escape: '')) !== false) {
                $line++;

                if ($values === [null] || implode('', array_map(fn ($value): string => trim((string) $value), $values)) === '') {
                    continue;
                }

                if (count($rows) >= self::MAX_ROWS) {
                    throw ValidationException::withMessages(['file' => 'The file has more than '.self::MAX_ROWS.' rows. Split it into smaller files.']);
                }

                $row = ['row_no' => $line];

                foreach (self::COLUMNS as $column) {
                    $index = array_search($column, $columns, true);
                    $value = $index === false ? null : trim((string) ($values[$index] ?? ''));
                    $row[$column] = $value === '' ? null : $value;
                }

                $rows[] = $row;
            }
        } finally {
            fclose($handle);
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['file' => 'The file has no rows below the header.']);
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            $import->rows()->createMany($chunk);
        }
    }

    /**
     * Excel saves CSV as UTF-8 with a BOM, UTF-16 ("Unicode text") or Windows-1252. Bring all of them to
     * plain UTF-8 so a quoted first header and accented text survive, and refuse binary files.
     */
    private function utf8(string $contents): string
    {
        if (str_starts_with($contents, "\xFF\xFE") || str_starts_with($contents, "\xFE\xFF")) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'UTF-16');
        } elseif (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }

        if (str_contains($contents, "\0")) {
            throw ValidationException::withMessages(['file' => 'The file is not a text CSV file.']);
        }

        if (! mb_check_encoding($contents, 'UTF-8')) {
            $contents = mb_convert_encoding($contents, 'UTF-8', 'Windows-1252');
        }

        return $contents;
    }

    /**
     * Check every row, store its issues and resolved ids, and update the import stats.
     */
    public function validate(OpeningBalanceImport $import): void
    {
        $companyId = $import->company_id;
        $balanceDate = CarbonImmutable::parse($import->balance_date)->startOfDay();
        $items = Item::query()->with('baseUom')->where('company_id', $companyId)->get()->keyBy(fn (Item $item): string => strtoupper($item->sku));
        $locations = Location::query()->where('company_id', $companyId)->where('is_system', false)->get()->keyBy(fn (Location $location): string => strtoupper($location->code));
        $binParents = Location::query()->where('company_id', $companyId)->where('is_bin', true)->where('status', RecordStatus::Active)
            ->whereNotNull('parent_id')->distinct()->pluck('parent_id')->map(fn ($id): int => (int) $id)->all();
        $uoms = Uom::query()->where('company_id', $companyId)->get();
        $seen = [];
        $stats = ['rows' => 0, 'valid' => 0, 'warnings' => 0, 'errors' => 0];
        $total = BigDecimal::zero();

        foreach ($import->rows()->get() as $row) {
            $issues = [];
            $add = function (string $column, string $level, string $message) use (&$issues): void {
                $issues[] = ['column' => $column, 'level' => $level, 'message' => $message];
            };
            $row->item_id = null;
            $row->location_id = null;

            // Item
            $item = $row->sku === null ? null : $items->get(strtoupper($row->sku));

            if ($row->sku === null) {
                $add('sku', 'error', 'Required.');
            } elseif ($item === null) {
                $add('sku', 'error', 'Item not found.');
            } elseif ($item->status !== RecordStatus::Active) {
                $add('sku', 'error', 'Item is archived.');
                $item = null;
            } elseif ($item->type === ItemType::Service) {
                $add('sku', 'error', 'Services do not hold stock.');
                $item = null;
            } elseif ($item->isSerialTracked()) {
                $add('sku', 'error', 'Serial-tracked items need one line per serial number: bring them in with a receipt.');
                $item = null;
            }

            // Location
            $location = $row->location_code === null ? null : $locations->get(strtoupper($row->location_code));

            if ($row->location_code === null) {
                $add('location_code', 'error', 'Required.');
            } elseif ($location === null) {
                $add('location_code', 'error', 'Location not found.');
            } elseif ($location->warehouse_id !== $import->warehouse_id) {
                $add('location_code', 'error', 'Location is not in the selected warehouse.');
                $location = null;
            } elseif ($location->status !== RecordStatus::Active || $location->type !== LocationType::Internal) {
                $add('location_code', 'error', 'Location is not an active stock location.');
                $location = null;
            } elseif (in_array($location->id, $binParents, true)) {
                $add('location_code', 'error', 'Bin needed: location has bins.');
                $location = null;
            }

            // Quantity
            $qty = $this->decimal($row->qty);

            if ($qty === null || $qty->isNegativeOrZero()) {
                $add('qty', 'error', 'Quantity must be a number greater than zero.');
                $qty = null;
            } elseif ($qty->getScale() > 4) {
                $add('qty', 'error', 'Use at most 4 decimals.');
                $qty = null;
            }

            // Unit of measure and conversion to the base unit
            $uom = null;
            $qtyBase = null;

            if ($item !== null) {
                $uom = $row->uom === null
                    ? $item->baseUom
                    : ($uoms->first(fn (Uom $candidate): bool => $candidate->symbol === $row->uom)
                        ?? $uoms->first(fn (Uom $candidate): bool => strtolower($candidate->symbol) === strtolower((string) $row->uom)));

                if ($uom === null) {
                    $add('uom', 'error', 'Unit not found.');
                } elseif ($qty !== null) {
                    try {
                        $qtyBase = BigDecimal::of($this->converter->toBase($item, $uom, (string) $qty));
                    } catch (UomConversionException $exception) {
                        $exception->field() === 'qty'
                            ? $add('qty', 'error', $exception->getMessage())
                            : $add('uom', 'error', "Unit \"{$uom->symbol}\" has no conversion for this item.");
                        $uom = $exception->field() === 'qty' ? $uom : null;
                    }
                }
            }

            // Lot and expiry
            $expiry = null;

            if ($row->expiry_date !== null) {
                $expiry = $this->date($row->expiry_date);

                if ($expiry === null) {
                    $add('expiry_date', 'error', 'Use the date format YYYY-MM-DD.');
                } elseif ($expiry->lessThan($balanceDate)) {
                    $add('expiry_date', 'warning', 'Expiry is before the balance date.');
                }
            }

            if ($item !== null && $item->isLotTracked()) {
                if ($row->lot_no === null) {
                    $add('lot_no', 'error', 'Required: item is lot-tracked.');
                } elseif ($item->has_expiry && $row->expiry_date === null) {
                    $add('expiry_date', 'error', 'Required: item has an expiry date.');
                }
            } elseif ($item !== null && $row->lot_no !== null) {
                $add('lot_no', 'warning', 'Ignored: item is not lot-tracked.');
            }

            // Unit cost (per unit of the row's UoM)
            $cost = null;

            if ($row->unit_cost === null) {
                $add('unit_cost', 'warning', "Blank: the item's standard or average cost will be used.");
            } else {
                $cost = $this->decimal($row->unit_cost);

                if ($cost === null || $cost->isNegative()) {
                    $add('unit_cost', 'error', 'Unit cost must be a number of zero or more.');
                    $cost = null;
                } elseif ($cost->getScale() > 6) {
                    $add('unit_cost', 'error', 'Use at most 6 decimals.');
                    $cost = null;
                }
            }

            $reference = $item === null ? null : $this->referenceCost($item);

            if ($cost !== null && $qty !== null && $qtyBase !== null && $reference !== null && $qtyBase->isPositive()) {
                $baseCost = $cost->multipliedBy($qty)->dividedBy($qtyBase, 6, RoundingMode::HalfUp);

                if ($baseCost->isGreaterThan($reference->multipliedBy(self::COST_WARNING_FACTOR))) {
                    $add('unit_cost', 'warning', 'Cost is more than '.self::COST_WARNING_FACTOR.'× the item\'s current cost ('.Format::cost($reference).' per '.($item->baseUom->symbol ?? 'unit').').');
                }
            }

            // Duplicates: same item, location and lot appear once (checked among rows that are otherwise valid).
            if ($item !== null && $location !== null && ! collect($issues)->contains('level', 'error')) {
                $key = $item->id.'|'.$location->id.'|'.($item->isLotTracked() ? strtoupper((string) $row->lot_no) : '');

                if (isset($seen[$key])) {
                    $add('sku', 'error', "Duplicate of row {$seen[$key]} (same item, location and lot).");
                } else {
                    $seen[$key] = $row->row_no;
                }
            }

            $hasError = collect($issues)->contains('level', 'error');
            $stats['rows']++;
            $stats[$hasError ? 'errors' : 'valid']++;

            if (! $hasError && collect($issues)->contains('level', 'warning')) {
                $stats['warnings']++;
            }

            if (! $hasError && $item !== null && $location !== null && $qty !== null) {
                $row->item_id = $item->id;
                $row->location_id = $location->id;
                $row->qty = (string) $qty;
                $row->uom = $uom?->symbol;
                $row->expiry_date = $expiry?->toDateString();
                $row->unit_cost = $cost === null ? null : (string) $cost;
                $total = $total->plus($cost !== null
                    ? $cost->multipliedBy($qty)
                    : ($reference ?? BigDecimal::zero())->multipliedBy($qtyBase ?? BigDecimal::zero()));
            }

            $row->issues = $issues === [] ? null : $issues;
            $row->save();
        }

        $import->stats = [...$stats, 'total_value' => (string) $total->toScale(4, RoundingMode::HalfUp)];
        $import->status = OpeningBalanceStatus::Validated;
        $import->save();
    }

    /** Errors on the import rows (posting is blocked while > 0). */
    public function errorCount(OpeningBalanceImport $import): int
    {
        return $import->rows()->get()->filter(fn (OpeningBalanceImportRow $row): bool => collect($row->issues ?? [])->contains('level', 'error'))->count();
    }

    /** The item's current cost per base unit: moving average, else standard cost; null when unknown. */
    private function referenceCost(Item $item): ?BigDecimal
    {
        $average = BigDecimal::of($item->average_cost);

        if ($average->isPositive()) {
            return $average;
        }

        return $item->standard_cost !== null && BigDecimal::of($item->standard_cost)->isPositive() ? BigDecimal::of($item->standard_cost) : null;
    }

    /** "1,500.25" → 1500.25; null when not a plain non-negative/negative decimal. */
    private function decimal(?string $value): ?BigDecimal
    {
        if ($value === null) {
            return null;
        }

        $clean = str_replace([',', ' '], '', $value);

        return preg_match('/^-?\d+(\.\d+)?$/', $clean) === 1 ? BigDecimal::of($clean)->strippedOfTrailingZeros() : null;
    }

    private function date(string $value): ?CarbonImmutable
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== null && $date->format('Y-m-d') === $value ? $date : null;
    }
}
