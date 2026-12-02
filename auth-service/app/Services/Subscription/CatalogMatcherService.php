<?php

/**
 * Author: Antigravity Team
 * Date: 2026-12-01
 * Task: Subscription Phase 1 - Catalog Auto-Matching Service
 */

namespace App\Services\Subscription;

use App\Models\Subscription\SaasSubscriptionCatalog;

class CatalogMatcherService
{
    /**
     * Resolve catalog entry and favicon/logo URL from vendor domain or name.
     *
     * @return array{catalog_id: int|null, vendor_domain: string|null, logo_url: string|null, category: string|null}
     */
    public function match(?string $name, ?string $vendorDomain = null, ?int $catalogId = null): array
    {
        $catalog = null;

        if ($catalogId) {
            $catalog = SaasSubscriptionCatalog::find($catalogId);
        }

        $normalizedDomain = $this->normalizeDomain($vendorDomain);

        if (! $catalog && $normalizedDomain) {
            $catalog = SaasSubscriptionCatalog::where('domain', $normalizedDomain)->first();
        }

        if (! $catalog && $name) {
            $needle = strtolower(trim($name));
            $catalog = SaasSubscriptionCatalog::whereRaw('LOWER(name) = ?', [$needle])
                ->orWhereRaw('LOWER(name) LIKE ?', ['%'.$needle.'%'])
                ->first();
        }

        $resolvedDomain = $normalizedDomain ?: $catalog?->domain;
        $resolvedLogo = $catalog?->logo_url;

        if (! $resolvedLogo && $resolvedDomain) {
            $resolvedLogo = 'https://www.google.com/s2/favicons?domain='.urlencode($resolvedDomain).'&sz=128';
        }

        return [
            'catalog_id' => $catalog?->id,
            'vendor_domain' => $resolvedDomain,
            'logo_url' => $resolvedLogo,
            'category' => $catalog?->category,
        ];
    }

    public function normalizeDomain(?string $domain): ?string
    {
        if (! $domain) {
            return null;
        }

        $clean = strtolower(trim($domain));
        $clean = preg_replace('#^https?://#', '', $clean) ?? $clean;
        $clean = explode('/', $clean)[0];
        $clean = preg_replace('/^www\./', '', $clean) ?? $clean;

        return $clean !== '' ? $clean : null;
    }
}
