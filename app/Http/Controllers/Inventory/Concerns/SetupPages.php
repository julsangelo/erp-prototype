<?php

namespace App\Http\Controllers\Inventory\Concerns;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Shared helpers of the inventory setup screens (Settings › Inventory settings sub-pages).
 */
trait SetupPages
{
    private function actorId(Request $request): ?int
    {
        $user = $request->user();

        return $user instanceof User ? $user->id : null;
    }

    /** Trimmed string or null for an empty value. */
    private function nullableText(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function text(mixed $value): string
    {
        return $this->nullableText($value) ?? '';
    }

    /** Codes are compared upper case, so "cnt" must hit the unique rule of "CNT" instead of the database index. */
    private function normaliseCode(Request $request): void
    {
        if (is_string($request->input('code'))) {
            $request->merge(['code' => strtoupper(trim($request->string('code')->toString()))]);
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    /** Codes are stored upper case: "val/rm" and "VAL/RM" are the same location. */
    private function code(mixed $value): string
    {
        return strtoupper($this->text($value));
    }
}
