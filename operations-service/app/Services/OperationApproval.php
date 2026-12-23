<?php

namespace App\Services;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class OperationApproval
{
    public function __construct(private AuthServiceClient $auth) {}

    /**
     * Resolve policy before locking business rows. Bind both decisions to the
     * validated action and current rule. Never include credentials in the action.
     */
    public function run(Request $request, int $tenant, string $domain, float $amount, array $action, Closure $commit, ?object $supervisor = null): JsonResponse
    {
        $context = $request->attributes->get('auth_context');
        abort_unless($tenant > 0 && ($context['authorized'] ?? false)
            && (int) ($context['tenant_id'] ?? 0) === $tenant, 403, 'A specific workspace is required.');

        $approval = $request->validate(['approval_id' => ['sometimes', 'uuid']])['approval_id'] ?? null;
        $rule = $this->auth->approvalRule($tenant, $domain, round($amount, 2), $request->header('X-App-Key'));
        if ($rule === null) {
            abort_if($approval !== null, 409, 'Approval policy changed.');

            return $commit();
        }

        $roles = $supervisor ? ($supervisor->roles ?? []) : $context['roles'];
        $actor = (int) ($supervisor ? $supervisor->id : $request->user()->id);
        abort_unless($actor > 0 && in_array($rule['required_role'], $roles, true), 403, 'Required approval role is missing.');
        if (! $rule['require_dual_approval']) {
            abort_if($approval !== null, 409, 'Approval policy changed.');

            return $commit();
        }

        $hash = hash('sha256', json_encode([$rule, $amount, $action], JSON_THROW_ON_ERROR));
        if ($approval === null) {
            $uuid = (string) Str::uuid();
            DB::table('operation_approvals')->insert([
                'uuid' => $uuid, 'tenant_id' => $tenant, 'domain' => $domain,
                'action_hash' => $hash, 'first_approver' => $actor,
                'expires_at' => now()->addMinutes(30), 'created_at' => now(), 'updated_at' => now(),
            ]);

            return response()->json(['status' => 'pending', 'data' => ['approval_id' => $uuid],
                'message' => 'A different approver must repeat this action with approval_id within 30 minutes.'], 202);
        }

        return DB::transaction(function () use ($approval, $actor, $hash, $tenant, $domain, $commit) {
            $query = DB::table('operation_approvals')->where('uuid', $approval)
                ->where('tenant_id', $tenant)->where('domain', $domain)
                ->where('action_hash', $hash)->whereNull('second_approver')->where('expires_at', '>', now());
            $pending = $query->lockForUpdate()->first();
            abort_unless($pending !== null, 409, 'Approval is invalid, expired, or already used.');
            abort_if((int) $pending->first_approver === $actor, 403, 'A different approver is required.');
            $result = $commit();
            if ($result->isSuccessful()) {
                $consumed = $query->update(['second_approver' => $actor, 'updated_at' => now()]);
                abort_unless($consumed === 1, 409, 'Approval was already used.');
            }

            return $result;
        });
    }
}
