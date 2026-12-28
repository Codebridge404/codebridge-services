<?php

namespace App\Http\Requests\Role\Concerns;

use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;

/**
 * Strictly validates that every element in `permission_ids` is a positive integer
 * (or positive base-10 digit string), rejecting booleans, null, floats, arrays,
 * objects, and malformed strings, then verifies existence using one bulk query.
 */
trait ValidatesBulkPermissionIds
{
    protected function permissionIdRule(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (is_bool($value)) {
                $fail("The {$attribute} field must be a valid positive integer permission ID.");

                return;
            }

            if (is_int($value)) {
                if ($value <= 0) {
                    $fail("The {$attribute} field must be a valid positive integer permission ID.");
                }

                return;
            }

            if (is_string($value) && preg_match('/^[1-9]\d*$/', $value) === 1) {
                return;
            }

            $fail("The {$attribute} field must be a valid positive integer permission ID.");
        };
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $rawIds = $this->input('permission_ids');
            if (! is_array($rawIds) || $rawIds === []) {
                return;
            }

            $intByIndex = [];
            foreach ($rawIds as $index => $value) {
                if ($validator->errors()->has("permission_ids.{$index}")) {
                    continue;
                }
                if (is_bool($value)) {
                    continue;
                }
                if (is_int($value) && $value > 0) {
                    $intByIndex[$index] = $value;
                } elseif (is_string($value) && preg_match('/^[1-9]\d*$/', $value) === 1) {
                    $intByIndex[$index] = (int) $value;
                }
            }

            if ($intByIndex === []) {
                return;
            }

            $uniqueIds = array_values(array_unique(array_values($intByIndex)));
            $existingLookup = array_flip(
                DB::table('permissions')
                    ->whereIn('id', $uniqueIds)
                    ->pluck('id')
                    ->map(fn ($id) => (int) $id)
                    ->all()
            );

            foreach ($intByIndex as $index => $id) {
                if (! isset($existingLookup[$id])) {
                    $validator->errors()->add(
                        "permission_ids.{$index}",
                        "The selected permission_ids.{$index} is invalid."
                    );
                }
            }
        });
    }
}
