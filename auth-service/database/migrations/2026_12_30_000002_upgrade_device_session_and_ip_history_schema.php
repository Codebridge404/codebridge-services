<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();
        $algorithm = $driver === 'sqlite' ? null : 'btree';

        if (Schema::hasTable('user_devices')) {
            Schema::table('user_devices', function (Blueprint $table) {
                if (! Schema::hasColumn('user_devices', 'os_family')) {
                    $table->string('os_family', 40)->nullable()->after('platform');
                }
            });

            if (! $this->hasIndex('user_devices', 'idx_btree_ud_user_os')) {
                Schema::table('user_devices', function (Blueprint $table) use ($algorithm) {
                    $table->index(['user_id', 'os_family'], 'idx_btree_ud_user_os', $algorithm);
                });
            }
        }

        if (Schema::hasTable('user_sessions')) {
            Schema::table('user_sessions', function (Blueprint $table) {
                if (! Schema::hasColumn('user_sessions', 'auth_scope')) {
                    $table->string('auth_scope', 40)->default('standard')->after('api_client_id');
                }
                if (! Schema::hasColumn('user_sessions', 'last_ip_changed_at')) {
                    $table->timestamp('last_ip_changed_at')->nullable()->after('ip_address');
                }
                if (! Schema::hasColumn('user_sessions', 'token_rotation_count')) {
                    $table->unsignedInteger('token_rotation_count')->default(0)->after('revocation_reason');
                }
                if (! Schema::hasColumn('user_sessions', 'active_slot_key')) {
                    $table->string('active_slot_key', 120)->nullable()->after('auth_scope');
                }
            });

            if (! $this->hasIndex('user_sessions', 'uq_us_active_slot_key')) {
                Schema::table('user_sessions', function (Blueprint $table) {
                    $table->unique('active_slot_key', 'uq_us_active_slot_key');
                });
            }

            if (! $this->hasIndex('user_sessions', 'idx_btree_us_user_dev_client_scope_rev')) {
                Schema::table('user_sessions', function (Blueprint $table) use ($algorithm) {
                    $table->index(
                        ['user_id', 'user_device_id', 'api_client_id', 'auth_scope', 'revoked_at'],
                        'idx_btree_us_user_dev_client_scope_rev',
                        $algorithm
                    );
                });
            }

            if (! $this->hasIndex('user_sessions', 'idx_btree_us_last_ip_changed')) {
                Schema::table('user_sessions', function (Blueprint $table) use ($algorithm) {
                    $table->index(['last_ip_changed_at'], 'idx_btree_us_last_ip_changed', $algorithm);
                });
            }
        }

        if (! Schema::hasTable('session_ip_histories')) {
            Schema::create('session_ip_histories', function (Blueprint $table) use ($algorithm) {
                $table->id();
                $table->foreignId('user_session_id')
                    ->constrained('user_sessions', 'id', 'sih_user_session_foreign')
                    ->cascadeOnDelete();
                $table->foreignId('user_id')
                    ->constrained('users', 'id', 'sih_user_foreign')
                    ->cascadeOnDelete();
                $table->unsignedBigInteger('tenant_id')->nullable();
                $table->string('previous_ip_address', 45)->nullable();
                $table->string('ip_address', 45);
                $table->string('location', 255)->nullable();
                $table->string('location_source', 32)->nullable();
                $table->string('user_agent', 512)->nullable();
                $table->string('event_type', 32)->default('ip_changed');
                $table->timestamp('observed_at');
                $table->timestamp('created_at')->nullable();

                $table->index(['user_session_id', 'observed_at'], 'idx_btree_sih_session_observed', $algorithm);
                $table->index(['user_id', 'observed_at'], 'idx_btree_sih_user_observed', $algorithm);
                $table->index(['tenant_id', 'observed_at'], 'idx_btree_sih_tenant_observed', $algorithm);
                $table->index(['observed_at'], 'idx_btree_sih_observed_at', $algorithm);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('session_ip_histories');

        if (Schema::hasTable('user_sessions')) {
            if ($this->hasIndex('user_sessions', 'uq_us_active_slot_key')) {
                Schema::table('user_sessions', function (Blueprint $table) {
                    $table->dropUnique('uq_us_active_slot_key');
                });
            }
            if ($this->hasIndex('user_sessions', 'idx_btree_us_user_dev_client_scope_rev')) {
                Schema::table('user_sessions', function (Blueprint $table) {
                    $table->dropIndex('idx_btree_us_user_dev_client_scope_rev');
                });
            }
            if ($this->hasIndex('user_sessions', 'idx_btree_us_last_ip_changed')) {
                Schema::table('user_sessions', function (Blueprint $table) {
                    $table->dropIndex('idx_btree_us_last_ip_changed');
                });
            }
            Schema::table('user_sessions', function (Blueprint $table) {
                $cols = array_values(array_filter(
                    ['auth_scope', 'active_slot_key', 'last_ip_changed_at', 'token_rotation_count'],
                    static fn (string $c): bool => Schema::hasColumn('user_sessions', $c)
                ));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }

        if (Schema::hasTable('user_devices')) {
            if ($this->hasIndex('user_devices', 'idx_btree_ud_user_os')) {
                Schema::table('user_devices', function (Blueprint $table) {
                    $table->dropIndex('idx_btree_ud_user_os');
                });
            }
            if (Schema::hasColumn('user_devices', 'os_family')) {
                Schema::table('user_devices', function (Blueprint $table) {
                    $table->dropColumn('os_family');
                });
            }
        }
    }

    private function hasIndex(string $tableName, string $indexName): bool
    {
        $names = array_column(Schema::getIndexes($tableName), 'name');

        return in_array($indexName, $names, true);
    }
};
