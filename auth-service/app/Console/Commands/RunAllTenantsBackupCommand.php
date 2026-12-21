<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-18
 * Task: BE-20 / BE-39 - Cross-tenant encrypted platform backup command
 */

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class RunAllTenantsBackupCommand extends Command
{
    protected $signature = 'backup:run-all-tenants
                            {--type=scheduled : Backup type (manual|scheduled)}
                            {--service=auth-service : Service label for the backup run}
                            {--triggered-by= : User ID that triggered the backup}
                            {--run-id= : Existing platform_backup_runs ID to update}';

    protected $description = 'Creates an encrypted non-secret multi-tenant platform snapshot and records it in platform_backup_runs.';

    /**
     * Explicit non-secret table/column allowlist to prevent leaking credentials or tokens into archives.
     *
     * @var array<string, array<int, string>>
     */
    private const TABLE_ALLOWLIST = [
        'tenants' => ['id', 'uuid', 'name', 'slug', 'client_tier', 'status', 'currency', 'trial_ends_at', 'max_outlets', 'max_registers', 'max_users', 'created_at', 'updated_at'],
        'outlets' => ['id', 'uuid', 'tenant_id', 'name', 'code', 'business_type', 'is_active', 'created_at'],
        'tenant_users' => ['id', 'tenant_id', 'user_id', 'status', 'joined_at', 'left_at'],
        'tenant_modules' => ['id', 'tenant_id', 'module_id', 'is_active', 'activated_at'],
        'subscription_plans' => ['id', 'uuid', 'name', 'slug', 'price', 'currency', 'billing_cycle', 'is_active'],
        'tenant_subscriptions' => ['id', 'uuid', 'tenant_id', 'plan_id', 'plan_name', 'status', 'agreed_price', 'price', 'currency', 'billing_cycle', 'starts_at', 'expires_at', 'cancelled_at'],
        'subscription_payments' => ['id', 'uuid', 'tenant_subscription_id', 'provider_account_id', 'merchant_reference', 'expected_amount', 'expected_currency', 'paid_amount', 'paid_currency', 'status', 'paid_at', 'created_at'],
        'platform_feature_flags' => ['id', 'key', 'name', 'is_enabled', 'rollout_pct', 'target_tiers', 'target_tenant_ids'],
    ];

    public function handle(): int
    {
        $type = in_array($this->option('type'), ['manual', 'scheduled'], true) ? (string) $this->option('type') : 'scheduled';
        $service = substr(preg_replace('/[^a-zA-Z0-9._-]/', '', (string) ($this->option('service') ?: 'auth-service')) ?: 'auth-service', 0, 40);
        $triggeredBy = $this->option('triggered-by') !== null && $this->option('triggered-by') !== '' ? (int) $this->option('triggered-by') : null;
        $runId = $this->option('run-id') !== null && $this->option('run-id') !== '' ? (int) $this->option('run-id') : null;

        $run = self::executeBackup(
            backupType: $type,
            service: $service,
            triggeredBy: $triggeredBy,
            existingRunId: $runId
        );

        if ($run->status === 'completed') {
            $this->info("Encrypted platform backup completed: {$run->uuid} ({$run->size_bytes} bytes, SHA256: {$run->sha256})");

            return Command::SUCCESS;
        }

        $this->error('Encrypted platform backup failed: '.($run->error_message ?? 'Unknown error'));

        return Command::FAILURE;
    }

    /**
     * Execute a platform backup run and persist encrypted archive + metadata row.
     */
    public static function executeBackup(
        string $backupType = 'manual',
        string $service = 'auth-service',
        ?int $triggeredBy = null,
        ?int $existingRunId = null
    ): object {
        $hasRunsTable = Schema::hasTable('platform_backup_runs');
        $uuid = (string) Str::uuid();
        $startedAt = now();

        if ($hasRunsTable && $existingRunId !== null) {
            $existing = DB::table('platform_backup_runs')->where('id', $existingRunId)->first();
            if ($existing) {
                $uuid = (string) $existing->uuid;
                DB::table('platform_backup_runs')->where('id', $existingRunId)->update([
                    'status' => 'running',
                    'started_at' => $startedAt,
                    'updated_at' => $startedAt,
                ]);
                $runId = $existingRunId;
            } else {
                $runId = DB::table('platform_backup_runs')->insertGetId([
                    'uuid' => $uuid,
                    'service' => $service,
                    'backup_type' => $backupType,
                    'status' => 'running',
                    'triggered_by' => $triggeredBy,
                    'started_at' => $startedAt,
                    'created_at' => $startedAt,
                    'updated_at' => $startedAt,
                ]);
            }
        } elseif ($hasRunsTable) {
            $runId = DB::table('platform_backup_runs')->insertGetId([
                'uuid' => $uuid,
                'service' => $service,
                'backup_type' => $backupType,
                'status' => 'running',
                'triggered_by' => $triggeredBy,
                'started_at' => $startedAt,
                'created_at' => $startedAt,
                'updated_at' => $startedAt,
            ]);
        } else {
            $runId = null;
        }

        try {
            $snapshot = [
                'backup_uuid' => $uuid,
                'service' => $service,
                'backup_type' => $backupType,
                'created_at' => now()->toIso8601String(),
                'tables' => [],
            ];

            foreach (self::TABLE_ALLOWLIST as $table => $columns) {
                if (! Schema::hasTable($table)) {
                    continue;
                }
                $availableCols = array_values(array_filter($columns, fn (string $c) => Schema::hasColumn($table, $c)));
                if (empty($availableCols)) {
                    continue;
                }
                $snapshot['tables'][$table] = DB::table($table)
                    ->select($availableCols)
                    ->orderBy('id')
                    ->get()
                    ->all();
            }

            $json = json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            unset($snapshot);
            $encrypted = Crypt::encryptString($json);
            unset($json);
            $sha256 = hash('sha256', $encrypted);
            $sizeBytes = strlen($encrypted);

            $safeService = preg_replace('/[^a-zA-Z0-9_-]/', '_', $service) ?: 'auth-service';
            $filename = "backup_{$safeService}_".now()->format('Ymd_His').'_'.substr($uuid, 0, 8).'.json.enc';
            $filePath = "platform-backups/{$filename}";

            if (! Storage::disk('local')->put($filePath, $encrypted)) {
                throw new \RuntimeException('Backup archive write failed.');
            }

            $completedAt = now();
            if ($hasRunsTable && $runId !== null) {
                DB::table('platform_backup_runs')->where('id', $runId)->update([
                    'status' => 'completed',
                    'file_path' => $filePath,
                    'size_bytes' => $sizeBytes,
                    'sha256' => $sha256,
                    'error_message' => null,
                    'completed_at' => $completedAt,
                    'updated_at' => $completedAt,
                ]);

                return DB::table('platform_backup_runs')->where('id', $runId)->first();
            }

            return (object) [
                'id' => $runId,
                'uuid' => $uuid,
                'service' => $service,
                'backup_type' => $backupType,
                'status' => 'completed',
                'file_path' => $filePath,
                'size_bytes' => $sizeBytes,
                'sha256' => $sha256,
                'error_message' => null,
                'triggered_by' => $triggeredBy,
                'started_at' => $startedAt->toIso8601String(),
                'completed_at' => $completedAt->toIso8601String(),
            ];
        } catch (\Throwable $e) {
            Log::error('Platform backup failed', ['exception' => $e::class]);
            $failedAt = now();
            if ($hasRunsTable && $runId !== null) {
                DB::table('platform_backup_runs')->where('id', $runId)->update([
                    'status' => 'failed',
                    'error_message' => 'Backup archive creation failed.',
                    'completed_at' => $failedAt,
                    'updated_at' => $failedAt,
                ]);

                return DB::table('platform_backup_runs')->where('id', $runId)->first();
            }

            return (object) [
                'id' => $runId,
                'uuid' => $uuid,
                'service' => $service,
                'backup_type' => $backupType,
                'status' => 'failed',
                'error_message' => 'Backup archive creation failed.',
                'triggered_by' => $triggeredBy,
                'started_at' => $startedAt->toIso8601String(),
                'completed_at' => $failedAt->toIso8601String(),
            ];
        }
    }
}
