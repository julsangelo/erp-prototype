<?php

namespace App\Models;

use App\Support\ActivityPrivacy;
use App\Support\AppendOnlyQueryBuilder;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder;
use LogicException;

/**
 * Append-only audit trail entry.
 *
 * @property int $id
 * @property int|null $company_id
 * @property int|null $user_id
 * @property string $event
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property string $description
 * @property array<string, mixed>|null $properties
 * @property string|null $ip_address
 * @property CarbonInterface|null $created_at
 * @property-read User|null $user
 */
#[Fillable(['event', 'description', 'properties'])]
class ActivityLog extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'activity_log';

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return MorphTo<Model, $this> */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /** @param EloquentBuilder<ActivityLog> $query */
    #[Scope]
    protected function generalEvents(EloquentBuilder $query): void
    {
        $query->whereNotLike('event', 'hr.%')->whereNotLike('event', 'payroll.%');
    }

    protected function newBaseQueryBuilder(): Builder
    {
        $connection = $this->getConnection();

        return new AppendOnlyQueryBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor());
    }

    protected static function booted(): void
    {
        static::creating(ActivityPrivacy::mask(...));
        static::retrieved(ActivityPrivacy::mask(...));

        static::updating(function (): never {
            throw new LogicException('Activity log entries cannot be changed.');
        });

        static::deleting(function (): never {
            throw new LogicException('Activity log entries cannot be deleted.');
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'user_id' => 'integer',
            'subject_id' => 'integer',
            'properties' => 'array',
        ];
    }
}
