<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-17
 * Task: HRM-Phase-3 - Server-Authoritative Payroll, NSSF & Cambodia Salary Tax Calculator
 */

namespace App\Services\Hrm;

class HrmPayrollCalculator
{
    /**
     * Compute progressive Cambodia Tax on Salary (ToS) in USD from taxable monthly USD income.
     */
    public static function computeCambodiaSalaryTax(float $taxableUsd, float $exchangeRateKhr = 4100.0): float
    {
        if ($taxableUsd <= 0 || $exchangeRateKhr <= 0) {
            return 0.0;
        }

        $khr = $taxableUsd * $exchangeRateKhr;
        $taxKhr = 0.0;

        if ($khr <= 1500000) {
            $taxKhr = 0.0;
        } elseif ($khr <= 2000000) {
            $taxKhr = ($khr - 1500000) * 0.05;
        } elseif ($khr <= 8500000) {
            $taxKhr = (500000 * 0.05) + (($khr - 2000000) * 0.10);
        } elseif ($khr <= 12500000) {
            $taxKhr = (500000 * 0.05) + (6500000 * 0.10) + (($khr - 8500000) * 0.15);
        } else {
            $taxKhr = (500000 * 0.05) + (6500000 * 0.10) + (4000000 * 0.15) + (($khr - 12500000) * 0.20);
        }

        return round($taxKhr / $exchangeRateKhr, 2);
    }

    /**
     * Compute NSSF employee & employer contributions in USD subject to tenant KHR cap.
     *
     * @return array{employee: float, employer: float}
     */
    public static function computeNssf(
        float $grossUsd,
        float $employeeRatePct = 2.0,
        float $employerRatePct = 4.6,
        float $capKhr = 1200000.0,
        float $exchangeRateKhr = 4100.0
    ): array {
        if ($grossUsd <= 0 || $exchangeRateKhr <= 0) {
            return ['employee' => 0.0, 'employer' => 0.0];
        }

        $capUsd = $capKhr > 0 ? ($capKhr / $exchangeRateKhr) : $grossUsd;
        $contributory = min($grossUsd, $capUsd);

        return [
            'employee' => round($contributory * max(0, $employeeRatePct) / 100, 2),
            'employer' => round($contributory * max(0, $employerRatePct) / 100, 2),
        ];
    }

    /**
     * Render a clean printable HTML/PDF payslip view.
     */
    public static function renderPayslipHtml(object $slip, object $run, object $employee, ?string $tenantName): string
    {
        $e = static fn ($v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $fmt = static fn ($v): string => number_format((float) ($v ?? 0), 2);
        $company = $e($tenantName ?: 'CodeBridges Organization');
        $fullName = $e(trim(($employee->first_name ?? '').' '.($employee->last_name ?? '')));
        $cur = $e($run->currency ?: 'USD');

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8" />
<title>Payslip - {$fullName} - {$e($run->label)}</title>
<style>
  body { font-family: Arial, sans-serif; color: #0f172a; margin: 32px; background: #fff; }
  .header { display: flex; justify-content: space-between; border-bottom: 2px solid #0f172a; padding-bottom: 12px; margin-bottom: 20px; }
  .title { font-size: 20px; font-weight: 800; }
  .meta { font-size: 12px; color: #475569; margin-top: 4px; }
  .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 16px; margin-bottom: 20px; font-size: 12px; }
  .box { border: 1px solid #cbd5e1; border-radius: 8px; padding: 12px; }
  table { width: 100%; border-collapse: collapse; font-size: 12px; margin-bottom: 16px; }
  th, td { border-bottom: 1px solid #e2e8f0; padding: 8px 10px; text-align: left; }
  th { background: #f8fafc; font-size: 11px; text-transform: uppercase; color: #475569; }
  .num { text-align: right; font-family: monospace; }
  .total { font-weight: 800; background: #f1f5f9; }
  .net { font-size: 16px; font-weight: 900; text-align: right; padding: 12px; border: 2px solid #059669; color: #065f46; border-radius: 8px; }
  @media print { .no-print { display: none; } body { margin: 12px; } }
</style>
</head>
<body>
  <div class="header">
    <div>
      <div class="title">{$company}</div>
      <div class="meta">Official Employee Payslip • {$e($run->label)}</div>
    </div>
    <div style="text-align:right">
      <div style="font-weight:700;font-size:13px;">Period: {$e($run->period_start)} to {$e($run->period_end)}</div>
      <div class="meta">Pay Date: {$e($run->pay_date ?: 'Scheduled')} • Status: {$e(strtoupper($slip->status))}</div>
    </div>
  </div>
  <div class="grid">
    <div class="box">
      <strong>Employee:</strong> {$fullName}<br />
      <strong>Code:</strong> {$e($employee->employee_code)}<br />
      <strong>Position:</strong> {$e($employee->position ?: $employee->designation ?: 'Staff')}
    </div>
    <div class="box">
      <strong>Email:</strong> {$e($employee->email)}<br />
      <strong>Employment Type:</strong> {$e($employee->employment_type ?: 'full_time')}<br />
      <strong>Slip Ref:</strong> {$e($slip->uuid)}
    </div>
  </div>
  <table>
    <thead><tr><th>Earnings</th><th class="num">Amount ({$cur})</th></tr></thead>
    <tbody>
      <tr><td>Base Salary</td><td class="num">{$fmt($slip->base_salary)}</td></tr>
      <tr><td>Overtime Pay ({$fmt($slip->overtime_hours)} hrs)</td><td class="num">{$fmt($slip->overtime_pay)}</td></tr>
      <tr><td>Commissions &amp; Tips</td><td class="num">{$fmt($slip->commissions)}</td></tr>
      <tr><td>Approved Reimbursements</td><td class="num">{$fmt($slip->reimbursements)}</td></tr>
      <tr><td>Allowances / Adjustments</td><td class="num">{$fmt($slip->allowances)}</td></tr>
      <tr class="total"><td>Gross Pay</td><td class="num">{$fmt($slip->gross_pay)}</td></tr>
    </tbody>
  </table>
  <table>
    <thead><tr><th>Deductions</th><th class="num">Amount ({$cur})</th></tr></thead>
    <tbody>
      <tr><td>NSSF (Employee Share)</td><td class="num">{$fmt($slip->nssf_employee)}</td></tr>
      <tr><td>Tax on Salary (ToS)</td><td class="num">{$fmt($slip->salary_tax)}</td></tr>
      <tr><td>Salary Advance / Loan Installment</td><td class="num">{$fmt($slip->advance_deduction)}</td></tr>
      <tr><td>Other Deductions</td><td class="num">{$fmt($slip->other_deductions)}</td></tr>
      <tr class="total"><td>Total Deductions</td><td class="num">{$fmt($slip->total_deductions)}</td></tr>
    </tbody>
  </table>
  <div class="net">NET PAY: {$cur} {$fmt($slip->net_pay)}</div>
  <p class="meta" style="margin-top:12px;">Employer NSSF Contribution (informational): {$cur} {$fmt($slip->nssf_employer)}</p>
</body>
</html>
HTML;
    }

    /**
     * Neutralize spreadsheet formula-injection characters (CWE-1236) before writing CSV cells.
     */
    public static function writeSafeCsvRow($stream, array $cells): void
    {
        $safe = array_map(static function ($cell) {
            if (is_string($cell) && ! is_numeric($cell)
                && preg_match('/^(?:[\t\r\n]|[\x00-\x20]*[=+\-@])/D', $cell)) {
                return "'".$cell;
            }

            return $cell;
        }, $cells);

        fputcsv($stream, $safe, escape: '');
    }
}
