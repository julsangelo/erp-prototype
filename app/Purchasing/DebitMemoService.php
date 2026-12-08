<?php

namespace App\Purchasing;

use App\Inventory\Exceptions\DocumentStateException;
use App\Models\Company;
use App\Models\DebitMemo;
use App\Models\PurchasingSetting;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Purchasing\Enums\DebitMemoStatus;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Debit memos: drafts raised from invoice over-billing (or, later, returns to vendor) and their posting.
 *
 * Posting a memo for returned goods: Dr AP (total) / Cr GRNI (net) / Cr input VAT, all × fx rate.
 * Posting a memo for invoice over-billing writes no journal: the invoice itself was posted at the PO price,
 * so accounts payable already excludes the over-billed amount; the memo is the claim sent to the supplier.
 */
class DebitMemoService
{
    public const string PREFIX = 'DM';

    public const string SOD_MESSAGE = 'The person who raised this debit memo cannot post it.';

    public function __construct(
        private readonly PurchasingNumberer $numberer,
        private readonly PurchaseJournal $journal,
    ) {}

    /**
     * New draft memo. Must run inside the caller's transaction (numbering locks a sequence row).
     *
     * @param  array{amount: string, vat_amount: string, currency: string, fx_rate: string, reason: string}  $data
     */
    public function createDraft(User $user, Supplier $supplier, array $data, ?SupplierInvoice $invoice = null, ?int $vendorReturnId = null): DebitMemo
    {
        $companyId = Company::current()->id;
        $amount = BigDecimal::of($data['amount'])->toScale(4, RoundingMode::HalfUp);
        $vat = BigDecimal::of($data['vat_amount'])->toScale(4, RoundingMode::HalfUp);

        if (! $amount->plus($vat)->isPositive()) {
            throw new DocumentStateException('A debit memo needs an amount above zero.');
        }

        $memo = new DebitMemo([
            'amount' => (string) $amount,
            'vat_amount' => (string) $vat,
            'total' => (string) $amount->plus($vat),
            'currency' => $data['currency'],
            'fx_rate' => $data['fx_rate'],
            'reason' => $data['reason'],
        ]);
        $memo->company_id = $companyId;
        $memo->number = $this->numberer->next(self::PREFIX, $companyId, now()->year);
        $memo->supplier_id = $supplier->id;
        $memo->supplier_invoice_id = $invoice?->id;
        $memo->vendor_return_id = $vendorReturnId;
        $memo->status = DebitMemoStatus::Draft;
        $memo->created_by = $user->id;
        $memo->updated_by = $user->id;
        $memo->save();

        ActivityLogger::record('debit_memo.created', $memo, "Raised debit memo {$memo->number} for {$memo->currency} {$memo->total}.", [
            'after' => ['total' => $memo->total, 'supplier_invoice_id' => $memo->supplier_invoice_id],
        ]);

        return $memo;
    }

    public function post(DebitMemo $memo, User $user): DebitMemo
    {
        return DB::transaction(function () use ($memo, $user): DebitMemo {
            $memo = DebitMemo::query()->whereKey($memo->id)->lockForUpdate()->firstOrFail();

            if ($memo->status !== DebitMemoStatus::Draft) {
                throw new DocumentStateException("Debit memo {$memo->number} is already {$memo->status->label()}.");
            }

            if ($memo->created_by === $user->id) {
                throw new AuthorizationException(self::SOD_MESSAGE);
            }

            $memo->status = DebitMemoStatus::Posted;
            $memo->posted_by = $user->id;
            $memo->posted_at = now();
            $memo->updated_by = $user->id;
            $memo->save();

            if ($memo->supplier_invoice_id === null) {
                $settings = PurchasingSetting::current();
                $date = now()->toDateString();
                $text = "{$memo->number} · debit memo";
                $this->journal->record($memo, $date, $settings->account('ap'), $settings->account('grni'), $this->peso($memo->amount, $memo->fx_rate), $text);
                $this->journal->record($memo, $date, $settings->account('ap'), $settings->account('input_vat'), $this->peso($memo->vat_amount, $memo->fx_rate), $text);
            }

            app(VendorReturnService::class)->memoPosted($memo);

            ActivityLogger::record('debit_memo.posted', $memo, "Posted debit memo {$memo->number}.", [
                'before' => ['status' => DebitMemoStatus::Draft->value],
                'after' => ['status' => DebitMemoStatus::Posted->value],
            ]);

            return $memo;
        }, attempts: 3);
    }

    /**
     * An invoice is being voided: its draft debit memos are cancelled (the claim they carried is gone with
     * the invoice); a posted or applied memo was already sent to the supplier, so it blocks the void.
     * Runs inside the caller's transaction.
     */
    public function releaseForInvoice(SupplierInvoice $invoice, User $user): void
    {
        $memos = DebitMemo::query()->where('supplier_invoice_id', $invoice->id)->orderBy('id')->lockForUpdate()->get();
        $sent = $memos->first(fn (DebitMemo $memo): bool => in_array($memo->status, [DebitMemoStatus::Posted, DebitMemoStatus::Applied], true));

        if ($sent !== null) {
            throw new DocumentStateException("Debit memo {$sent->number} raised from {$invoice->number} is already {$sent->status->label()}; it cannot be undone here, so the invoice cannot be voided.", 'reason');
        }

        foreach ($memos as $memo) {
            if ($memo->status !== DebitMemoStatus::Draft) {
                continue;
            }

            $memo->status = DebitMemoStatus::Cancelled;
            $memo->updated_by = $user->id;
            $memo->save();

            ActivityLogger::record('debit_memo.cancelled', $memo, "Cancelled draft debit memo {$memo->number}: invoice {$invoice->number} was voided.", [
                'before' => ['status' => DebitMemoStatus::Draft->value],
                'after' => ['status' => DebitMemoStatus::Cancelled->value],
            ]);
        }
    }

    private function peso(string $amount, string $rate): string
    {
        return (string) BigDecimal::of($amount)->multipliedBy($rate)->toScale(4, RoundingMode::HalfUp);
    }
}
