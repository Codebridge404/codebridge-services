<?php

namespace Database\Seeders;

use App\Models\SmokeTest\SmokeCase;
use App\Models\SmokeTest\SmokeSuite;
use App\Policies\SmokeTestPolicy;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SmokeTestSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            $role = DB::table('roles')->where('slug', 'super_admin')->whereNull('tenant_id')->whereNull('company_id')->where('is_system', true)->value('id');
            foreach (SmokeTestPolicy::ACTIONS as $action) {
                $slug = 'smoke-tests.'.$action;
                $id = DB::table('permissions')->where('slug', $slug)->value('id');
                if (! $id) {
                    $id = DB::table('permissions')->insertGetId(['name' => 'Smoke tests '.$action, 'slug' => $slug, 'group' => 'Testing & Quality', 'created_at' => now(), 'updated_at' => now()]);
                    if ($role) {
                        DB::table('role_permissions')->insert(['role_id' => $role, 'permission_id' => $id]);
                    }
                }
            }
            $rows = json_decode(file_get_contents(__DIR__.'/smoke-tests.json'), true, flags: JSON_THROW_ON_ERROR);
            $ids = [];
            foreach ($rows as $row) {
                $code = $row['code'];
                $row['prerequisites'] = 'Use reset staging fixtures only. Use synthetic tenants A and B, an admin, a cashier, a known product, sandbox payments and test messaging destinations. Never take real payments. '.$row['prerequisites'];
                $row['steps'][] = 'Compare with the expected result. If a dependency is unavailable, mark Blocked and name it. Record sanitized evidence before cleanup.';
                $case = SmokeCase::withTrashed()->firstOrCreate(['code' => $code], $row + ['environments' => ['staging']]);
                if ($case->wasRecentlyCreated) {
                    $ids[] = $case->id;
                }
            }
            if (count($ids) === count($rows)) {
                SmokeSuite::firstOrCreate(['name' => 'Staging release checklist'])->cases()->syncWithoutDetaching($ids);
            }
        });
    }
}
