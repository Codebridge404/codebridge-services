<?php

namespace App\Console\Commands;

use App\Models\Auth\UserSession;
use App\Support\SchemaGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileDuplicateSessionsCommand extends Command
{
    protected $signature = 'sessions:reconcile-duplicates
                            {--apply : Actually revoke superseded duplicate sessions and backfill active_slot_key (default is dry-run audit)}';

    protected $description = 'Audit and safely reconcile duplicate active sessions per verified (user, device, application, scope) without merging by IP.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $hasScope = SchemaGuard::hasColumn('user_sessions', 'auth_scope');
        $hasSlotKey = SchemaGuard::hasColumn('user_sessions', 'active_slot_key');

        $groupCols = $hasScope
            ? ['user_id', 'user_device_id', 'api_client_id', 'auth_scope']
            : ['user_id', 'user_device_id', 'api_client_id'];

        $groups = DB::table('user_sessions')
            ->select(array_merge($groupCols, [DB::raw('COUNT(*) as active_count')]))
            ->whereNotNull('user_device_id')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->groupBy($groupCols)
            ->havingRaw('COUNT(*) > 1')
            ->get();

        $this->info(($apply ? '[APPLY]' : '[DRY-RUN]').' Duplicate active session groups found: '.$groups->count());

        $totalRevoked = 0;
        $totalRetained = 0;

        foreach ($groups as $group) {
            $scope = $hasScope ? (string) ($group->auth_scope ?? 'standard') : 'standard';

            $sessionsQuery = UserSession::where('user_id', $group->user_id)
                ->where('user_device_id', $group->user_device_id)
                ->where('api_client_id', $group->api_client_id)
                ->whereNull('revoked_at')
                ->where('expires_at', '>', now())
                ->orderByDesc('last_seen_at')
                ->orderByDesc('id');

            if ($hasScope) {
                $sessionsQuery->where('auth_scope', $scope);
            }

            $sessions = $sessionsQuery->get();
            if ($sessions->count() <= 1) {
                continue;
            }

            /** @var UserSession $keeper */
            $keeper = $sessions->first();
            $superseded = $sessions->slice(1);
            $totalRetained++;

            $this->line(sprintf(
                '  user=%d device=%d client=%d scope=%s -> keep=%s revoke=%d',
                $group->user_id,
                $group->user_device_id,
                $group->api_client_id,
                $scope,
                $keeper->uuid,
                $superseded->count()
            ));

            if ($apply) {
                foreach ($superseded as $old) {
                    $old->revoke('duplicate_session_cleanup');
                    $totalRevoked++;
                }

                if ($hasSlotKey) {
                    $slotKey = UserSession::computeActiveSlotKey(
                        (int) $keeper->user_id,
                        (int) $keeper->user_device_id,
                        (int) $keeper->api_client_id,
                        $scope
                    );
                    if ($slotKey !== null && $keeper->active_slot_key !== $slotKey) {
                        $keeper->update(['active_slot_key' => $slotKey]);
                    }
                }
            } else {
                $totalRevoked += $superseded->count();
            }
        }

        $this->info(sprintf(
            '%s complete: retained=%d, %s=%d (historical audit records preserved).',
            $apply ? 'Reconciliation' : 'Dry-run audit',
            $totalRetained,
            $apply ? 'revoked' : 'would_revoke',
            $totalRevoked
        ));

        return self::SUCCESS;
    }
}
