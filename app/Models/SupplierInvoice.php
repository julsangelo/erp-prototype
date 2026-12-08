<?php

namespace App\Models;

use App\Purchasing\Enums\InvoiceResolution;
use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\MatchStatus;
use App\Purchasing\Enums\SupplierInvoiceStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * @property int $id
 * @property int $company_id
 * @property string $number
 * @property int $supplier_id
 * @property string $supplier_invoice_no
 * @property CarbonInterface $invoice_date
 * @property CarbonInterface $due_date
 * @property string $currency
 * @property string $fx_rate
 * @property SupplierInvoiceStatus $status
 * @property MatchMode $match_mode
 * @property MatchStatus|null $exception_type
 * @property string $subtotal
 * @property string $vat_amount
 * @property string $ewt_amount
 * @property string $total
 * @property string $net_payable
 * @property string|null $notes
 * @property string|null $hold_reason
 * @property InvoiceResolution|null $resolution
 * @property int|null $resolved_by
 * @property CarbonInterface|null $resolved_at
 * @property int|null $posted_by
 * @property CarbonInterface|null $posted_at
 * @property int|null $voided_by
 * @property CarbonInterface|null $voided_at
 * @property string|null $void_reason
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Supplier|null $supplier
 * @property-read User|null $creator
 * @property-read User|null $resolver
 * @property-read User|null $poster
 * @property-read User|null $voider
 * @property-read Collection<int, SupplierInvoiceLine> $lines
 * @property-read Collection<int, DebitMemo> $debitMemos
 * @property-read Collection<int, PurchaseJournalEntry> $journalEntries
 */
#[Fillable(['supplier_invoice_no', 'invoice_date', 'due_date', 'currency', 'fx_rate', 'notes'])]
class SupplierInvoice extends Model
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

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    /** @return BelongsTo<User, $this> */
    public function voider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'voided_by');
    }

    /** @return HasMany<SupplierInvoiceLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(SupplierInvoiceLine::class)->orderBy('line_no');
    }

    /** @return HasMany<DebitMemo, $this> */
    public function debitMemos(): HasMany
    {
        return $this->hasMany(DebitMemo::class);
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
            'invoice_date' => 'date',
            'due_date' => 'date',
            'fx_rate' => 'decimal:6',
            'status' => SupplierInvoiceStatus::class,
            'match_mode' => MatchMode::class,
            'exception_type' => MatchStatus::class,
            'subtotal' => 'decimal:4',
            'vat_amount' => 'decimal:4',
            'ewt_amount' => 'decimal:4',
            'total' => 'decimal:4',
            'net_payable' => 'decimal:4',
            'resolution' => InvoiceResolution::class,
            'resolved_by' => 'integer',
            'resolved_at' => 'datetime',
            'posted_by' => 'integer',
            'posted_at' => 'datetime',
            'voided_by' => 'integer',
            'voided_at' => 'datetime',
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
