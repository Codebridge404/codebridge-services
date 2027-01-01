<?php

namespace App\Services\Catalog;

use App\Models\Catalog\CategoryTemplate;
use App\Models\Catalog\IndustryType;
use App\Models\Catalog\ProductTemplate;
use App\Support\TenantCatalogCache;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class IndustryCatalogService
{
    /**
     * List all active industries with category and item counts.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listIndustries(bool $includeInactive = false): array
    {
        $query = IndustryType::query()->orderBy('sort_order')->orderBy('name');
        if (! $includeInactive) {
            $query->where('is_active', true);
        }

        $industries = $query->get();

        return $industries->map(function (IndustryType $ind) use ($includeInactive) {
            $catQuery = CategoryTemplate::where('industry_type_id', $ind->id);
            if (! $includeInactive) {
                $catQuery->where('is_active', true);
            }
            $allCatIds = (clone $catQuery)->pluck('id')->all();
            $parentCount = (clone $catQuery)->whereNull('parent_id')->count();
            $subCount = (clone $catQuery)->whereNotNull('parent_id')->count();

            $prodQuery = ProductTemplate::whereIn('category_template_id', $allCatIds);
            if (! $includeInactive) {
                $prodQuery->where('is_active', true);
            }

            return [
                'id' => $ind->id,
                'uuid' => $ind->uuid,
                'code' => $ind->code,
                'name' => $ind->name,
                'description' => $ind->description,
                'icon' => $ind->icon,
                'is_active' => $ind->is_active,
                'sort_order' => $ind->sort_order,
                'categories_count' => $parentCount,
                'subcategories_count' => $subCount,
                'items_count' => $prodQuery->count(),
            ];
        })->values()->all();
    }

    /**
     * List category templates (with nested subcategories and item counts) for an industry.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listCategoryTemplates(
        ?int $industryId,
        ?string $industryCode,
        ?int $tenantId = null,
        bool $includeInactive = false
    ): array {
        if (! $industryId && $industryCode) {
            $industryId = IndustryType::where('code', $industryCode)->value('id');
        }

        $query = CategoryTemplate::query()
            ->whereNull('parent_id')
            ->orderBy('sort_order')
            ->orderBy('name');

        if ($industryId) {
            $query->where('industry_type_id', $industryId);
        }
        if (! $includeInactive) {
            $query->where('is_active', true);
        }

        $parents = $query->with(['children' => function ($q) use ($includeInactive) {
            if (! $includeInactive) {
                $q->where('is_active', true);
            }
            $q->orderBy('sort_order')->orderBy('name');
        }])->get();

        $enabledCatTemplateIds = [];
        if ($tenantId && Schema::hasColumn('categories', 'category_template_id')) {
            $enabledCatTemplateIds = DB::table('categories')
                ->where('tenant_id', $tenantId)
                ->whereNotNull('category_template_id')
                ->pluck('category_template_id')
                ->flip()
                ->all();
        }

        return $parents->map(function (CategoryTemplate $parent) use ($enabledCatTemplateIds, $includeInactive) {
            $subIds = $parent->children->pluck('id')->all();
            $itemCountsBySub = ProductTemplate::query()
                ->whereIn('category_template_id', array_merge([$parent->id], $subIds))
                ->when(! $includeInactive, fn ($q) => $q->where('is_active', true))
                ->selectRaw('category_template_id, COUNT(*) as cnt')
                ->groupBy('category_template_id')
                ->pluck('cnt', 'category_template_id');

            $totalItems = (int) ($itemCountsBySub[$parent->id] ?? 0);
            $subcategories = $parent->children->map(function (CategoryTemplate $sub) use ($itemCountsBySub, $enabledCatTemplateIds, &$totalItems) {
                $cnt = (int) ($itemCountsBySub[$sub->id] ?? 0);
                $totalItems += $cnt;

                return [
                    'id' => $sub->id,
                    'uuid' => $sub->uuid,
                    'parent_id' => $sub->parent_id,
                    'name' => $sub->name,
                    'slug' => $sub->slug,
                    'image_url' => $sub->image_url,
                    'is_active' => $sub->is_active,
                    'items_count' => $cnt,
                    'already_enabled' => isset($enabledCatTemplateIds[$sub->id]),
                ];
            })->values()->all();

            return [
                'id' => $parent->id,
                'uuid' => $parent->uuid,
                'industry_type_id' => $parent->industry_type_id,
                'name' => $parent->name,
                'slug' => $parent->slug,
                'image_url' => $parent->image_url,
                'is_active' => $parent->is_active,
                'items_count' => $totalItems,
                'already_enabled' => isset($enabledCatTemplateIds[$parent->id]),
                'subcategories' => $subcategories,
            ];
        })->values()->all();
    }

    /**
     * List product templates for an industry / category / search query with tenant enablement status.
     *
     * @return array<string, mixed>
     */
    public function listProductTemplates(
        ?int $industryId,
        ?string $industryCode,
        ?int $categoryTemplateId,
        ?string $search,
        ?int $tenantId = null,
        int $perPage = 50,
        bool $includeInactive = false
    ): array {
        if (! $industryId && $industryCode) {
            $industryId = IndustryType::where('code', $industryCode)->value('id');
        }

        $query = ProductTemplate::query()
            ->with(['categoryTemplate.parent', 'categoryTemplate.industryType'])
            ->orderBy('sort_order')
            ->orderBy('name');

        if (! $includeInactive) {
            $query->where('is_active', true);
        }

        if ($categoryTemplateId) {
            $childIds = CategoryTemplate::where('parent_id', $categoryTemplateId)->pluck('id')->all();
            $query->whereIn('category_template_id', array_merge([$categoryTemplateId], $childIds));
        } elseif ($industryId) {
            $catIds = CategoryTemplate::where('industry_type_id', $industryId)->pluck('id')->all();
            $query->whereIn('category_template_id', $catIds);
        }

        if ($search && trim($search) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($search));
            $query->where('name', 'like', "%{$escaped}%");
        }

        $paginator = $query->paginate(min(100, max(1, $perPage)));

        $enabledProductMap = [];
        if ($tenantId && Schema::hasColumn('products', 'product_template_id')) {
            $enabledProductMap = DB::table('products')
                ->where('tenant_id', $tenantId)
                ->whereNotNull('product_template_id')
                ->get(['id', 'product_template_id', 'selling_price', 'is_active'])
                ->keyBy('product_template_id')
                ->all();
        }

        $items = collect($paginator->items())->map(function (ProductTemplate $tpl) use ($enabledProductMap) {
            $existing = $enabledProductMap[$tpl->id] ?? null;

            return [
                'id' => $tpl->id,
                'uuid' => $tpl->uuid,
                'category_template_id' => $tpl->category_template_id,
                'category_name' => $tpl->categoryTemplate?->name,
                'parent_category_name' => $tpl->categoryTemplate?->parent?->name,
                'industry_code' => $tpl->categoryTemplate?->industryType?->code,
                'name' => $tpl->name,
                'slug' => $tpl->slug,
                'item_type' => $tpl->item_type,
                'description' => $tpl->description,
                'image_url' => $tpl->image_url,
                'suggested_price' => $tpl->suggested_price !== null ? (float) $tpl->suggested_price : null,
                'currency' => $tpl->currency,
                'barcode' => $tpl->barcode,
                'is_active' => $tpl->is_active,
                'already_enabled' => $existing !== null,
                'tenant_product_id' => $existing ? (int) $existing->id : null,
                'tenant_selling_price' => $existing ? (float) $existing->selling_price : null,
                'tenant_is_active' => $existing ? (bool) $existing->is_active : null,
            ];
        })->values()->all();

        return [
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ];
    }

    /**
     * Copy a single ProductTemplate (and its CategoryTemplate hierarchy) into the tenant's private catalog.
     * Prevents duplicate products for the same (tenant_id, product_template_id).
     *
     * @param  array<string, mixed>  $payload
     * @return array{product: object, created: bool}
     */
    public function enableTemplate(int $tenantId, array $payload): array
    {
        $template = ProductTemplate::with(['categoryTemplate.parent'])
            ->where('id', (int) $payload['product_template_id'])
            ->where('is_active', true)
            ->first();

        if (! $template) {
            throw new ModelNotFoundException('Product template not found or inactive.');
        }

        $result = DB::transaction(function () use ($tenantId, $template, $payload) {
            // Check idempotency: already enabled for this tenant?
            $existing = DB::table('products')
                ->where('tenant_id', $tenantId)
                ->where('product_template_id', $template->id)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                $updates = ['updated_at' => now()];
                if (array_key_exists('selling_price', $payload) && $payload['selling_price'] !== null) {
                    $updates['selling_price'] = round((float) $payload['selling_price'], 2);
                }
                if (array_key_exists('cost_price', $payload) && $payload['cost_price'] !== null) {
                    $updates['cost_price'] = round((float) $payload['cost_price'], 2);
                }
                if (! (bool) $existing->is_active) {
                    $updates['is_active'] = true;
                }
                DB::table('products')->where('id', $existing->id)->update($updates);

                return [
                    'product' => DB::table('products')->where('id', $existing->id)->first(),
                    'created' => false,
                ];
            }

            // Ensure tenant category hierarchy exists for this template
            $categoryId = $this->ensureTenantCategoryFromTemplate($tenantId, $template->categoryTemplate);

            $sellingPrice = isset($payload['selling_price'])
                ? round((float) $payload['selling_price'], 2)
                : (float) ($template->suggested_price ?? 0.00);
            $costPrice = isset($payload['cost_price'])
                ? round((float) $payload['cost_price'], 2)
                : 0.00;

            $sku = ! empty($payload['sku'])
                ? trim((string) $payload['sku'])
                : 'TPL-'.$tenantId.'-'.$template->id.'-'.Str::upper(Str::random(4));

            $now = now();
            $productId = DB::table('products')->insertGetId([
                'tenant_id' => $tenantId,
                'category_id' => $categoryId,
                'product_template_id' => $template->id,
                'name' => ! empty($payload['name']) ? trim((string) $payload['name']) : $template->name,
                'sku' => $sku,
                'barcode' => $payload['barcode'] ?? $template->barcode,
                'description' => $payload['description'] ?? $template->description,
                'cost_price' => $costPrice,
                'selling_price' => $sellingPrice,
                'image_url' => $payload['image_url'] ?? $template->image_url,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            // Optional initial stock entry if outlet_id + stock are provided
            if (isset($payload['stock']) && (int) $payload['stock'] > 0 && ! empty($payload['outlet_id']) && Schema::hasTable('inventory')) {
                $outletId = (int) $payload['outlet_id'];
                $stock = (int) $payload['stock'];
                $invRow = [
                    'product_id' => $productId,
                    'outlet_id' => $outletId,
                    'quantity' => $stock,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (Schema::hasColumn('inventory', 'tenant_id')) {
                    $invRow['tenant_id'] = $tenantId;
                }
                DB::table('inventory')->insert($invRow);
            }

            return [
                'product' => DB::table('products')->where('id', $productId)->first(),
                'created' => true,
            ];
        });

        TenantCatalogCache::invalidate((string) $tenantId, ['categories', 'products']);

        return $result;
    }

    /**
     * Bulk-enable multiple product templates transactionally for a tenant.
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{enabled_count: int, existing_count: int, products: array<int, object>}
     */
    public function bulkEnableTemplates(int $tenantId, array $items): array
    {
        $enabledCount = 0;
        $existingCount = 0;
        $products = [];

        DB::transaction(function () use ($tenantId, $items, &$enabledCount, &$existingCount, &$products) {
            foreach ($items as $entry) {
                $res = $this->enableTemplate($tenantId, $entry);
                if ($res['created']) {
                    $enabledCount++;
                } else {
                    $existingCount++;
                }
                $products[] = $res['product'];
            }
        });

        TenantCatalogCache::invalidate((string) $tenantId, ['categories', 'products']);

        return [
            'enabled_count' => $enabledCount,
            'existing_count' => $existingCount,
            'products' => $products,
        ];
    }

    /**
     * Ensure the tenant has private category rows matching the CategoryTemplate (and its parent).
     */
    private function ensureTenantCategoryFromTemplate(int $tenantId, ?CategoryTemplate $template): ?int
    {
        if (! $template) {
            return null;
        }

        $parentCategoryId = null;
        if ($template->parent) {
            $parentCategoryId = $this->ensureTenantCategoryFromTemplate($tenantId, $template->parent);
        }

        $existing = DB::table('categories')
            ->where('tenant_id', $tenantId)
            ->where('category_template_id', $template->id)
            ->first();

        if ($existing) {
            if (Schema::hasColumn('categories', 'is_active') && ! (bool) $existing->is_active) {
                DB::table('categories')->where('id', $existing->id)->update(['is_active' => true, 'updated_at' => now()]);
            }

            return (int) $existing->id;
        }

        $baseSlug = $template->slug ?: Str::slug($template->name);
        $slug = $baseSlug.'-t'.$tenantId;
        $counter = 1;
        while (DB::table('categories')->where('slug', $slug)->exists()) {
            $slug = $baseSlug.'-t'.$tenantId.'-'.$counter++;
        }

        $row = [
            'tenant_id' => $tenantId,
            'name' => $template->name,
            'slug' => $slug,
            'parent_id' => $parentCategoryId,
            'category_template_id' => $template->id,
            'created_at' => now(),
            'updated_at' => now(),
        ];
        if (Schema::hasColumn('categories', 'is_active')) {
            $row['is_active'] = true;
        }

        return (int) DB::table('categories')->insertGetId($row);
    }
}
