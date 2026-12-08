<?php

namespace App\Inventory;

use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Exceptions\StockRuleException;
use App\Models\Company;
use App\Models\Location;
use App\Models\Warehouse;
use App\Support\ActivityLogger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One subcontractor location per supplier: stock we own that sits at the supplier (components sent for a
 * subcontract production order). Called by Purchasing when a supplier is flagged as a subcontractor.
 *
 * The location (type subcontractor, code SUB-{code}) is placed under the company's first warehouse so that
 * warehouse-scoped reports keep working; it never creates a warehouse (so the multi-warehouse feature lock is not
 * affected). Stock there is valued and counted (valuation, BIR list, inventory book, stock counts) but never
 * available: it is excluded by location TYPE from available qty, reservations, picking, replenishment and planning
 * supply, and clerks cannot pick it on Inventory documents. Only the subcontract flows of ProductionOrderService
 * move stock in and out of it.
 */
class SubcontractorLocations
{
    public function forSupplier(int $supplierId, string $code, string $name): Location
    {
        if ($supplierId <= 0) {
            throw new StockRuleException('Choose a supplier.', 'supplier_id');
        }

        $company = Company::current();

        if (($existing = $this->find($company->id, $supplierId)) !== null) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($company, $supplierId, $code, $name): Location {
                $warehouse = Warehouse::query()->where('company_id', $company->id)->orderBy('id')->first()
                    ?? throw new StockRuleException('Set up a warehouse before adding subcontractors.', 'supplier_id');
                $location = new Location([
                    'company_id' => $company->id,
                    'warehouse_id' => $warehouse->id,
                    'supplier_id' => $supplierId,
                    'parent_id' => null,
                    'code' => $this->freeCode($company->id, $code, $supplierId),
                    'name' => Str::limit(trim($name) !== '' ? trim($name) : "Subcontractor {$supplierId}", 250, ''),
                    'type' => LocationType::Subcontractor,
                    'is_bin' => true,
                    'is_quarantine' => false,
                    'is_system' => false,
                    'status' => RecordStatus::Active,
                ]);
                $location->save();

                ActivityLogger::record('location.created', $location, "Created subcontractor location {$location->code}.", ['supplier_id' => $supplierId]);

                return $location;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            // A concurrent call created it first.
            return Location::query()->where('company_id', $company->id)->where('supplier_id', $supplierId)->first() ?? throw $exception;
        }
    }

    private function find(int $companyId, int $supplierId): ?Location
    {
        return Location::query()
            ->where('company_id', $companyId)
            ->where('supplier_id', $supplierId)
            ->where('type', LocationType::Subcontractor)
            ->first();
    }

    /** SUB-{CODE}; another location already using it gets a numeric suffix. */
    private function freeCode(int $companyId, string $code, int $supplierId): string
    {
        $segment = Str::upper(preg_replace('/[^A-Za-z0-9_-]+/', '-', trim($code)) ?? '');
        $segment = trim($segment, '-');
        $base = 'SUB-'.($segment !== '' ? Str::limit($segment, 40, '') : (string) $supplierId);
        $candidate = $base;
        $suffix = 2;

        while (Location::query()->where('company_id', $companyId)->where('code', $candidate)->exists()) {
            $candidate = "{$base}-{$suffix}";
            $suffix++;
        }

        return $candidate;
    }
}
