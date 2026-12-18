<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-17
 * Task: HRM-Phases-1-5 - Complete HRM Suite Schema Migration
 */

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('hrm_settings')) {
            Schema::create('hrm_settings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->unique()->constrained('tenants')->cascadeOnDelete();
                $table->decimal('daily_work_hours', 4, 2)->default(8.00);
                $table->unsignedSmallInteger('grace_minutes')->default(15);
                $table->decimal('weekday_ot_multiplier', 4, 2)->default(1.50);
                $table->decimal('weekend_ot_multiplier', 4, 2)->default(2.00);
                $table->decimal('holiday_ot_multiplier', 4, 2)->default(2.00);
                $table->decimal('nssf_employee_rate', 5, 2)->default(2.00);
                $table->decimal('nssf_employer_rate', 5, 2)->default(4.60);
                $table->decimal('nssf_cap_khr', 14, 2)->default(1200000.00);
                $table->decimal('exchange_rate_khr', 10, 2)->default(4100.00);
                $table->decimal('leave_carry_over_max', 5, 2)->default(5.00);
                $table->json('working_days')->nullable();
                $table->json('alert_channels')->nullable();
                $table->json('alert_rules')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('hrm_holidays')) {
            Schema::create('hrm_holidays', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('outlet_id')->nullable()->constrained('outlets')->nullOnDelete();
                $table->string('name', 150);
                $table->date('holiday_date');
                $table->boolean('is_recurring')->default(false);
                $table->string('country_code', 10)->default('KH');
                $table->string('notes', 500)->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'holiday_date']);
            });
        }

        if (! Schema::hasTable('hrm_leave_types')) {
            Schema::create('hrm_leave_types', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->string('code', 40);
                $table->string('name', 100);
                $table->decimal('default_days', 5, 2)->default(18.00);
                $table->boolean('is_paid')->default(true);
                $table->boolean('requires_attachment')->default(false);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
                $table->unique(['tenant_id', 'code']);
            });
        }

        if (! Schema::hasTable('hrm_leave_balances')) {
            Schema::create('hrm_leave_balances', function (Blueprint $table) {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                $table->foreignId('leave_type_id')->constrained('hrm_leave_types')->cascadeOnDelete();
                $table->unsignedSmallInteger('year');
                $table->decimal('allocated_days', 6, 2)->default(0);
                $table->decimal('carried_over_days', 6, 2)->default(0);
                $table->decimal('used_days', 6, 2)->default(0);
                $table->timestamps();
                $table->unique(['tenant_id', 'employee_id', 'leave_type_id', 'year'], 'hrm_lb_unique');
            });
        }

        if (! Schema::hasTable('hrm_leave_requests')) {
            Schema::create('hrm_leave_requests', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                $table->foreignId('leave_type_id')->constrained('hrm_leave_types')->cascadeOnDelete();
                $table->date('start_date');
                $table->date('end_date');
                $table->decimal('total_days', 5, 2)->default(1.00);
                $table->text('reason')->nullable();
                $table->string('status', 30)->default('pending');
                $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->string('review_notes', 500)->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'status']);
                $table->index(['tenant_id', 'employee_id', 'start_date']);
            });
        }

        if (! Schema::hasTable('hrm_shift_schedules')) {
            Schema::create('hrm_shift_schedules', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                $table->foreignId('outlet_id')->nullable()->constrained('outlets')->nullOnDelete();
                $table->date('shift_date');
                $table->string('start_time', 10)->nullable();
                $table->string('end_time', 10)->nullable();
                $table->string('shift_name', 80)->default('Regular Shift');
                $table->boolean('is_rest_day')->default(false);
                $table->string('notes', 400)->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'shift_date']);
                $table->index(['tenant_id', 'employee_id', 'shift_date']);
            });
        }

        if (! Schema::hasTable('hrm_documents')) {
            Schema::create('hrm_documents', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                $table->string('title', 180);
                $table->string('category', 50)->default('contract');
                $table->string('file_path', 500);
                $table->string('disk', 40)->default('local');
                $table->string('original_name', 255);
                $table->string('mime_type', 120)->nullable();
                $table->unsignedBigInteger('file_size')->default(0);
                $table->date('expires_at')->nullable();
                $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('notes', 500)->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'employee_id']);
                $table->index(['tenant_id', 'expires_at']);
            });
        }

        if (! Schema::hasTable('hrm_advances')) {
            Schema::create('hrm_advances', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                $table->string('type', 30)->default('advance');
                $table->decimal('amount', 14, 2);
                $table->string('currency', 10)->default('USD');
                $table->unsignedSmallInteger('installments')->default(1);
                $table->decimal('remaining_amount', 14, 2);
                $table->string('reason', 500)->nullable();
                $table->string('status', 30)->default('pending');
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'status']);
            });
        }

        if (! Schema::hasTable('hrm_payroll_runs')) {
            Schema::create('hrm_payroll_runs', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->string('label', 120);
                $table->date('period_start');
                $table->date('period_end');
                $table->date('pay_date')->nullable();
                $table->string('currency', 10)->default('USD');
                $table->string('status', 30)->default('draft');
                $table->unsignedInteger('employee_count')->default(0);
                $table->decimal('total_gross', 14, 2)->default(0);
                $table->decimal('total_deductions', 14, 2)->default(0);
                $table->decimal('total_net', 14, 2)->default(0);
                $table->decimal('total_nssf_employer', 14, 2)->default(0);
                $table->string('ledger_voucher_ref', 120)->nullable();
                $table->timestamp('ledger_posted_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();
                $table->index(['tenant_id', 'period_start']);
            });
        }

        if (! Schema::hasTable('hrm_reimbursements')) {
            Schema::create('hrm_reimbursements', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                $table->string('title', 180);
                $table->string('category', 60)->default('general');
                $table->decimal('amount', 14, 2);
                $table->string('currency', 10)->default('USD');
                $table->date('expense_date')->nullable();
                $table->string('receipt_path', 500)->nullable();
                $table->string('status', 30)->default('pending');
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('payroll_run_id')->nullable()->constrained('hrm_payroll_runs')->nullOnDelete();
                $table->timestamps();
                $table->index(['tenant_id', 'status']);
            });
        }

        if (! Schema::hasTable('hrm_payroll_slips')) {
            Schema::create('hrm_payroll_slips', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('payroll_run_id')->constrained('hrm_payroll_runs')->cascadeOnDelete();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                $table->decimal('base_salary', 14, 2)->default(0);
                $table->decimal('overtime_hours', 6, 2)->default(0);
                $table->decimal('overtime_pay', 14, 2)->default(0);
                $table->decimal('commissions', 14, 2)->default(0);
                $table->decimal('reimbursements', 14, 2)->default(0);
                $table->decimal('allowances', 14, 2)->default(0);
                $table->decimal('gross_pay', 14, 2)->default(0);
                $table->decimal('nssf_employee', 14, 2)->default(0);
                $table->decimal('nssf_employer', 14, 2)->default(0);
                $table->decimal('salary_tax', 14, 2)->default(0);
                $table->decimal('advance_deduction', 14, 2)->default(0);
                $table->decimal('other_deductions', 14, 2)->default(0);
                $table->decimal('total_deductions', 14, 2)->default(0);
                $table->decimal('net_pay', 14, 2)->default(0);
                $table->string('adjustment_notes', 400)->nullable();
                $table->string('status', 30)->default('draft');
                $table->timestamps();
                $table->unique(['payroll_run_id', 'employee_id']);
                $table->index(['tenant_id', 'employee_id']);
            });
        }

        if (! Schema::hasTable('hrm_reviews')) {
            Schema::create('hrm_reviews', function (Blueprint $table) {
                $table->id();
                $table->char('uuid', 36)->unique();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
                $table->foreignId('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('review_type', 40)->default('probation');
                $table->string('period_label', 80);
                $table->date('review_date');
                $table->decimal('overall_score', 4, 2)->default(0);
                $table->json('kpi_scores')->nullable();
                $table->text('strengths')->nullable();
                $table->text('improvements')->nullable();
                $table->decimal('salary_recommendation', 14, 2)->nullable();
                $table->string('status', 30)->default('draft');
                $table->timestamps();
                $table->index(['tenant_id', 'employee_id']);
            });
        }

        if (Schema::hasTable('employees')) {
            Schema::table('employees', function (Blueprint $table) {
                if (! Schema::hasColumn('employees', 'probation_ends_at')) {
                    $table->date('probation_ends_at')->nullable()->after('hire_date');
                }
                if (! Schema::hasColumn('employees', 'terminated_at')) {
                    $table->timestamp('terminated_at')->nullable()->after('status');
                }
                if (! Schema::hasColumn('employees', 'termination_reason')) {
                    $table->string('termination_reason', 500)->nullable()->after('terminated_at');
                }
            });
        }

        if (Schema::hasTable('outlets')) {
            Schema::table('outlets', function (Blueprint $table) {
                if (! Schema::hasColumn('outlets', 'latitude')) {
                    $table->decimal('latitude', 10, 7)->nullable();
                }
                if (! Schema::hasColumn('outlets', 'longitude')) {
                    $table->decimal('longitude', 10, 7)->nullable();
                }
                if (! Schema::hasColumn('outlets', 'geofence_radius_m')) {
                    $table->unsignedInteger('geofence_radius_m')->nullable();
                }
            });
        }

        if (Schema::hasTable('attendances')) {
            Schema::table('attendances', function (Blueprint $table) {
                if (! Schema::hasColumn('attendances', 'attendance_method')) {
                    $table->string('attendance_method', 30)->default('manual');
                }
                if (! Schema::hasColumn('attendances', 'verified_lat')) {
                    $table->decimal('verified_lat', 10, 7)->nullable();
                }
                if (! Schema::hasColumn('attendances', 'verified_lng')) {
                    $table->decimal('verified_lng', 10, 7)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('attendances')) {
            $cols = array_values(array_filter(
                ['attendance_method', 'verified_lat', 'verified_lng'],
                fn (string $c) => Schema::hasColumn('attendances', $c)
            ));
            if (! empty($cols)) {
                Schema::table('attendances', fn (Blueprint $table) => $table->dropColumn($cols));
            }
        }

        if (Schema::hasTable('outlets')) {
            $cols = array_values(array_filter(
                ['latitude', 'longitude', 'geofence_radius_m'],
                fn (string $c) => Schema::hasColumn('outlets', $c)
            ));
            if (! empty($cols)) {
                Schema::table('outlets', fn (Blueprint $table) => $table->dropColumn($cols));
            }
        }

        if (Schema::hasTable('employees')) {
            $cols = array_values(array_filter(
                ['probation_ends_at', 'terminated_at', 'termination_reason'],
                fn (string $c) => Schema::hasColumn('employees', $c)
            ));
            if (! empty($cols)) {
                Schema::table('employees', fn (Blueprint $table) => $table->dropColumn($cols));
            }
        }

        Schema::dropIfExists('hrm_reviews');
        Schema::dropIfExists('hrm_payroll_slips');
        Schema::dropIfExists('hrm_reimbursements');
        Schema::dropIfExists('hrm_payroll_runs');
        Schema::dropIfExists('hrm_advances');
        Schema::dropIfExists('hrm_documents');
        Schema::dropIfExists('hrm_shift_schedules');
        Schema::dropIfExists('hrm_leave_requests');
        Schema::dropIfExists('hrm_leave_balances');
        Schema::dropIfExists('hrm_leave_types');
        Schema::dropIfExists('hrm_holidays');
        Schema::dropIfExists('hrm_settings');
    }
};
