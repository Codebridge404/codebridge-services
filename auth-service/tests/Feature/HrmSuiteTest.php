<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-17
 * Task: HRM-Phase-6 - Automated PHPUnit Feature & Security Test Suite for HRM Phases 1-5
 */

namespace Tests\Feature;

use App\Http\Controllers\Hrm\HrmScheduleDocumentQrController;
use App\Services\Hrm\HrmPayrollCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class HrmSuiteTest extends TestCase
{
    use RefreshDatabase;

    private function seedTenantAndUser(string $role, string $email, ?int $tenantId = null): array
    {
        $now = now();
        if (! $tenantId) {
            $tenantId = DB::table('tenants')->insertGetId([
                'name' => 'Org '.Str::random(5),
                'slug' => 'org-'.Str::lower(Str::random(8)),
                'status' => 'active',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $userId = DB::table('users')->insertGetId([
            'name' => ucfirst($role).' User',
            'email' => $email,
            'password' => Hash::make('Password@123'),
            'tenant_id' => $tenantId,
            'role' => $role,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if (\Illuminate\Support\Facades\Schema::hasTable('tenant_users')) {
            DB::table('tenant_users')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'role' => $role,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return [$tenantId, \App\Models\Auth\User::find($userId)];
    }

    public function test_cambodia_salary_tax_and_nssf_calculator(): void
    {
        // 1,500,000 KHR / 4100 = ~$365.85 -> 0% tax
        $this->assertSame(0.0, HrmPayrollCalculator::computeCambodiaSalaryTax(300.0, 4100.0));
        // Higher salary should compute strictly positive progressive tax
        $tax1000 = HrmPayrollCalculator::computeCambodiaSalaryTax(1000.0, 4100.0);
        $this->assertGreaterThan(50.0, $tax1000);

        // NSSF capped at 1,200,000 KHR / 4100 (~$292.68)
        $nssf = HrmPayrollCalculator::computeNssf(1000.0, 2.0, 4.6, 1200000.0, 4100.0);
        $this->assertEqualsWithDelta(5.85, $nssf['employee'], 0.05);
        $this->assertEqualsWithDelta(13.46, $nssf['employer'], 0.05);
    }

    public function test_rotating_qr_token_verification_enforces_tenant_and_outlet(): void
    {
        $bucket = (int) floor(time() / 300);
        $token = HrmScheduleDocumentQrController::generateQrToken(10, 5, $bucket);

        $this->assertSame(5, HrmScheduleDocumentQrController::verifyQrToken($token, 10, 5));
        $this->assertNull(HrmScheduleDocumentQrController::verifyQrToken($token, 11, 5));
        $this->assertNull(HrmScheduleDocumentQrController::verifyQrToken($token, 10, 6));

        $expired = HrmScheduleDocumentQrController::generateQrToken(10, 5, $bucket - 5);
        $this->assertNull(HrmScheduleDocumentQrController::verifyQrToken($expired, 10, 5));
    }

    public function test_csv_formula_injection_neutralization(): void
    {
        $stream = fopen('php://temp', 'r+');
        HrmPayrollCalculator::writeSafeCsvRow($stream, ['=SUM(A1:A2)', '+123', '-cmd', '@evil', 'Normal', '42.50']);
        rewind($stream);
        $row = fgetcsv($stream);
        fclose($stream);

        $this->assertSame("'=SUM(A1:A2)", $row[0]);
        $this->assertSame('+123', $row[1]);
        $this->assertSame("'-cmd", $row[2]);
        $this->assertSame("'@evil", $row[3]);
        $this->assertSame('Normal', $row[4]);
    }
}
