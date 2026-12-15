<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PosPricing
{
    public static function totals(float $subtotal, float $discount, mixed $settings): array
    {
        $settings = is_string($settings) ? json_decode($settings, true) : (array) $settings;
        $base = round(max(0, $subtotal - $discount), 2);
        $rate = filter_var($settings['taxEnabled'] ?? config('services.pos.tax_enabled', false), FILTER_VALIDATE_BOOLEAN)
            ? min(100, max(0, (float) ($settings['taxRate'] ?? config('services.pos.tax_rate', 0)))) / 100
            : 0.0;
        $inclusive = ($settings['taxCalculationMode'] ?? null) === 'inclusive';
        $tax = round($inclusive ? $base - $base / (1 + $rate) : $base * $rate, 2);

        return [$tax, $inclusive ? $base : round($base + $tax, 2)];
    }

    public static function coupon(string $code, ?string $tenantId, float $subtotal, bool $redeem = false): array
    {
        $query = DB::table('coupons')->whereRaw('UPPER(code) = ?', [strtoupper(trim($code))])->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $tenantId))
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', now()));
        $coupon = ($redeem ? $query->lockForUpdate() : $query)->first();
        if (! $coupon || $subtotal < (float) $coupon->min_spend
            || ($coupon->usage_limit !== null && $coupon->used_count >= $coupon->usage_limit)) {
            throw ValidationException::withMessages(['coupon_code' => 'This coupon is expired, unavailable or ineligible for this order.']);
        }

        $amount = $coupon->discount_type === 'percentage'
            ? $subtotal * (float) $coupon->discount_value / 100
            : (float) $coupon->discount_value;

        if ($redeem) {
            DB::table('coupons')->where('id', $coupon->id)->increment('used_count');
        }

        return [$coupon, round(min($subtotal, max(0, $amount)), 2)];
    }
}
