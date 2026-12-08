<?php

namespace App\Models;

use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\InventoryBootstrapper;
use Carbon\CarbonInterface;
use Database\Factories\LocationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;

/**
 * `code` is the full path (VAL/RM/A-01), unique per company and permanent after the first move.
 * Virtual locations are system rows (V/SUP, V/CUS, V/PRD, V/TRN, V/SCR, V/ADJ).
 *
 * @property int $id
 * @property int $company_id
 * @property int|null $warehouse_id
 * @property int|null $supplier_id Purchasing supplier of a subcontractor location (no foreign key)
 * @property int|null $parent_id
 * @property string $code
 * @property string $name
 * @property LocationType $type
 * @property bool $is_bin
 * @property bool $is_quarantine
 * @property bool $is_system
 * @property RecordStatus $status
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Warehouse|null $warehouse
 * @property-read Location|null $parent
 * @property-read Collection<int, Location> $children
 */
#[Fillable(['company_id', 'warehouse_id', 'supplier_id', 'parent_id', 'code', 'name', 'type', 'is_bin', 'is_quarantine', 'is_system', 'status'])]
class Location extends Model
{
    /** @use HasFactory<LocationFactory> */
    use HasFactory;

    protected $attributes = [
        'type' => 'internal',
        'status' => 'active',
    ];

    /**
     * The system (virtual) location of a type for the current company, created on first use.
     */
    public static function system(LocationType $type): self
    {
        $code = $type->systemCode() ?? throw new InvalidArgumentException('Internal locations are not system locations.');
        $company = Company::current();
        $location = self::query()->where('company_id', $company->id)->where('code', $code)->first();

        if ($location === null) {
            app(InventoryBootstrapper::class)->ensureForCompany($company);
            $location = self::query()->where('company_id', $company->id)->where('code', $code)->firstOrFail();
        }

        return $location;
    }

    /** Internal, transit and subcontractor locations hold owned stock. */
    public function holdsStock(): bool
    {
        return $this->type->holdsStock();
    }

    /** Stock we own held at a subcontractor: valued and counted, never available or pickable. */
    public function isSubcontractor(): bool
    {
        return $this->type === LocationType::Subcontractor;
    }

    public function isInternal(): bool
    {
        return $this->holdsStock();
    }

    public function label(): string
    {
        return $this->is_system ? "{$this->code} · {$this->name}" : $this->code;
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<Location, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'warehouse_id' => 'integer',
            'supplier_id' => 'integer',
            'parent_id' => 'integer',
            'type' => LocationType::class,
            'is_bin' => 'boolean',
            'is_quarantine' => 'boolean',
            'is_system' => 'boolean',
            'status' => RecordStatus::class,
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
