<?php

namespace App\Support;

use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class ActivityLogger
{
    /**
     * Append an entry to the audit trail for the signed-in user.
     *
     * @param  array<string, mixed>  $properties  Conventionally `before`, `after` and any extra context.
     */
    public static function record(string $event, ?Model $subject, string $description, array $properties = []): ActivityLog
    {
        $actor = Auth::user();
        $subjectKey = $subject?->getKey();

        $entry = new ActivityLog([
            'event' => $event,
            'description' => $description,
            'properties' => $properties === [] ? null : $properties,
        ]);
        $company = Company::current();
        if ($subject !== null && ActivityPrivacy::isRestricted($event)) {
            $subjectCompany = $subject instanceof Company ? $subject->id : $subject->getAttribute('company_id');
            abort_if($subjectCompany !== null && (int) $subjectCompany !== $company->id, 404);
        }

        $entry->company_id = $company->id;
        $entry->user_id = $actor instanceof User ? $actor->id : null;
        $entry->subject_type = $subject?->getMorphClass();
        $entry->subject_id = is_numeric($subjectKey) ? (int) $subjectKey : null;
        $entry->ip_address = request()->ip();
        $entry->save();

        return $entry;
    }
}
