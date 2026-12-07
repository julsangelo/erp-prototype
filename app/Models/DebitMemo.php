<?php

namespace App\Models;

use App\Purchasing\Enums\DebitMemoStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A claim against a supplier: over-billing on an invoice or goods returned (returns to vendor).
 * "applied" is set by accounts payable once it exists.
 *
 * @property int $id
 * @property int $company_id
 * @property string $number
 * @property int $supplier_id
 * @property int|null $vendor_return_id
 * @property int|null $supplier_invoice_id
 * @property string $currency
 * @property string $fx_rate
 * @property string $amount
 * @property string $vat_amount
 * @property string $total
 * @property DebitMemoStatus $status
 * @property string $reason
 * @property int|null $posted_by
 * @property CarbonInterface|null $posted_at
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Supplier|null $supplier
 * @property-read SupplierInvoice|null $invoice
 * @property-read User|null $creator
 * @property-read User|null $poster
 * @property-read Collection<int, PurchaseJournalEntry> $journalEntries
 */
#[Fillable(['amount', 'vat_amount', 'total', 'currency', 'fx_rate', 'reason'])]
class DebitMemo extends Model
{
    protected $attributes = [
        'status' => 'draft',
        'currency' => 'PHP',
        'fx_rate' => '1',
    ];

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<SupplierInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    /** @return MorphMany<PurchaseJournalEntry, $this> */
    public function journalEntries(): MorphMany
    {
        return $this->morphMany(PurchaseJournalEntry::class, 'source')->orderBy('id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'supplier_id' => 'integer',
            'vendor_return_id' => 'integer',
            'supplier_invoice_id' => 'integer',
            'fx_rate' => 'decimal:6',
            'amount' => 'decimal:4',
            'vat_amount' => 'decimal:4',
            'total' => 'decimal:4',
            'status' => DebitMemoStatus::class,
            'posted_by' => 'integer',
            'posted_at' => 'datetime',
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
