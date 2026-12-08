<?php

namespace Tests\Support;

use App\Approvals\Approvable;
use App\Models\User;
use App\Purchasing\Enums\ApprovalDocumentType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Test-only Approvable document so the approval engine can be exercised before purchase
 * orders and purchase requests exist.
 *
 * @property int $id
 * @property string $document_type
 * @property int $revision
 * @property string $amount
 * @property int|null $department_id
 * @property int $created_by
 * @property string $status
 * @property int|null $approved_by
 * @property string|null $rejection_comment
 */
class FakeApprovalDocument extends Model implements Approvable
{
    protected $table = 'fake_approval_documents';

    protected $guarded = [];

    protected $attributes = [
        'document_type' => 'purchase_order',
        'revision' => 1,
        'status' => 'for_approval',
    ];

    /**
     * Create the table as a TEMPORARY table: on MySQL a plain CREATE TABLE commits the test's open
     * transaction implicitly (and drops its savepoints), while CREATE TEMPORARY TABLE does not.
     * Temporary tables are not listed by Schema::hasTable() on MySQL, so existence is probed with a query.
     */
    public static function createTable(): void
    {
        try {
            DB::table('fake_approval_documents')->limit(1)->exists();

            return;
        } catch (QueryException) {
            // Not there yet on this connection.
        }

        Schema::create('fake_approval_documents', function (Blueprint $table): void {
            $table->temporary();
            $table->id();
            $table->string('document_type');
            $table->unsignedInteger('revision')->default(1);
            $table->decimal('amount', 18, 4);
            $table->unsignedBigInteger('department_id')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->string('status');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->text('rejection_comment')->nullable();
            $table->timestamps();
        });
    }

    public function approvalDocumentType(): ApprovalDocumentType
    {
        return ApprovalDocumentType::from($this->document_type);
    }

    public function approvalDocumentId(): int
    {
        return $this->id;
    }

    public function approvalRevision(): int
    {
        return $this->revision;
    }

    public function approvalAmount(): string
    {
        return (string) $this->amount;
    }

    public function approvalDepartmentId(): ?int
    {
        return $this->department_id;
    }

    /** @return list<int> */
    public function approvalBlockedUserIds(): array
    {
        return [$this->created_by];
    }

    public function approvalLabel(): string
    {
        return 'FAKE-'.str_pad((string) $this->id, 4, '0', STR_PAD_LEFT);
    }

    public function approvalUrl(): string
    {
        return '/fake-documents/'.$this->id;
    }

    public function onFullyApproved(User $approver): void
    {
        $this->status = 'approved';
        $this->approved_by = $approver->id;
        $this->save();
    }

    public function onRejected(User $approver, string $comment): void
    {
        $this->status = 'rejected';
        $this->rejection_comment = $comment;
        $this->save();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'revision' => 'integer',
            'department_id' => 'integer',
            'created_by' => 'integer',
            'approved_by' => 'integer',
        ];
    }
}
