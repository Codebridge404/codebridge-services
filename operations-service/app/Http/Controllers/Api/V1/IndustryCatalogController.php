<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Catalog\CategoryTemplate;
use App\Models\Catalog\ProductTemplate;
use App\Services\Catalog\IndustryCatalogService;
use App\Services\OperationsAuditService;
use App\Traits\ResolvesTenantContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class IndustryCatalogController extends Controller
{
    use ResolvesTenantContext;

    public function __construct(
        private readonly IndustryCatalogService $catalogService
    ) {}

    /**
     * GET /api/v1/catalog/industries
     */
    public function listIndustries(Request $request): JsonResponse
    {
        $includeInactive = $request->boolean('include_inactive', false);

        return response()->json([
            'status' => 'success',
            'data' => $this->catalogService->listIndustries($includeInactive),
        ]);
    }

    /**
     * GET /api/v1/catalog/templates/categories
     */
    public function listCategoryTemplates(Request $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request, false);
        $resolvedTenantId = is_numeric($tenantId) ? (int) $tenantId : null;
        $industryId = $request->filled('industry_type_id') ? (int) $request->query('industry_type_id') : null;
        $industryCode = $request->query('industry_code') ?: $request->query('industry');
        $includeInactive = $request->boolean('include_inactive', false);

        return response()->json([
            'status' => 'success',
            'data' => $this->catalogService->listCategoryTemplates(
                $industryId,
                is_string($industryCode) ? $industryCode : null,
                $resolvedTenantId,
                $includeInactive
            ),
        ]);
    }

    /**
     * GET /api/v1/catalog/templates/products
     */
    public function listProductTemplates(Request $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request, false);
        $resolvedTenantId = is_numeric($tenantId) ? (int) $tenantId : null;
        $industryId = $request->filled('industry_type_id') ? (int) $request->query('industry_type_id') : null;
        $industryCode = $request->query('industry_code') ?: $request->query('industry');
        $categoryTemplateId = $request->filled('category_template_id') ? (int) $request->query('category_template_id') : null;
        $search = $request->query('q') ?? $request->query('search');
        $perPage = (int) $request->query('per_page', 50);
        $includeInactive = $request->boolean('include_inactive', false);

        $result = $this->catalogService->listProductTemplates(
            $industryId,
            is_string($industryCode) ? $industryCode : null,
            $categoryTemplateId,
            is_string($search) ? $search : null,
            $resolvedTenantId,
            $perPage,
            $includeInactive
        );

        return response()->json([
            'status' => 'success',
            'data' => $result['data'],
            'meta' => $result['meta'],
        ]);
    }

    /**
     * POST /api/v1/catalog/templates/enable
     */
    public function enableTemplate(Request $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request, true);
        if (! is_numeric($tenantId)) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 422);
        }

        $validated = $request->validate([
            'product_template_id' => ['required', 'integer', 'exists:product_templates,id'],
            'name' => ['nullable', 'string', 'max:255'],
            'selling_price' => ['nullable', 'numeric', 'min:0'],
            'cost_price' => ['nullable', 'numeric', 'min:0'],
            'stock' => ['nullable', 'integer', 'min:0'],
            'outlet_id' => ['nullable', 'integer'],
            'sku' => ['nullable', 'string', 'max:100'],
            'barcode' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $result = $this->catalogService->enableTemplate((int) $tenantId, $validated);
        } catch (ModelNotFoundException $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 404);
        }

        OperationsAuditService::record(
            request: $request,
            action: 'catalog.template.enabled',
            module: 'catalog',
            auditableType: 'Product',
            auditableId: $result['product']->id ?? null,
            newValues: [
                'product_template_id' => $validated['product_template_id'],
                'name' => $result['product']->name ?? null,
                'selling_price' => $result['product']->selling_price ?? null,
                'created' => $result['created'],
            ],
            tenantId: (int) $tenantId
        );

        return response()->json([
            'status' => 'success',
            'message' => $result['created']
                ? 'Item enabled and added to your organization catalog.'
                : 'Item was already enabled in your organization catalog.',
            'created' => $result['created'],
            'data' => $result['product'],
        ], $result['created'] ? 201 : 200);
    }

    /**
     * POST /api/v1/catalog/templates/bulk-enable
     */
    public function bulkEnableTemplates(Request $request): JsonResponse
    {
        $tenantId = $this->getTenantId($request, true);
        if (! is_numeric($tenantId)) {
            return response()->json(['status' => 'error', 'message' => 'Tenant context is required.'], 422);
        }

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_template_id' => ['required', 'integer', 'exists:product_templates,id'],
            'items.*.name' => ['nullable', 'string', 'max:255'],
            'items.*.selling_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.cost_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.stock' => ['nullable', 'integer', 'min:0'],
            'items.*.outlet_id' => ['nullable', 'integer'],
            'items.*.sku' => ['nullable', 'string', 'max:100'],
            'items.*.barcode' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $result = $this->catalogService->bulkEnableTemplates((int) $tenantId, $validated['items']);
        } catch (ModelNotFoundException $e) {
            return response()->json(['status' => 'error', 'message' => $e->getMessage()], 404);
        }

        OperationsAuditService::record(
            request: $request,
            action: 'catalog.templates.bulk_enabled',
            module: 'catalog',
            auditableType: 'ProductTemplate',
            newValues: [
                'enabled_count' => $result['enabled_count'],
                'existing_count' => $result['existing_count'],
                'requested_count' => count($validated['items']),
            ],
            tenantId: (int) $tenantId
        );

        return response()->json([
            'status' => 'success',
            'message' => "{$result['enabled_count']} item(s) enabled in your catalog.",
            'data' => $result,
        ], 201);
    }

    /**
     * Super Admin: POST /api/v1/catalog/admin/categories
     */
    public function storeCategoryTemplate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'industry_type_id' => ['required', 'integer', 'exists:industry_types,id'],
            'parent_id' => ['nullable', 'integer', 'exists:category_templates,id'],
            'name' => ['required', 'string', 'max:150'],
            'slug' => ['nullable', 'string', 'max:150'],
            'image_url' => ['nullable', 'string', 'max:500'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer'],
        ]);

        $slug = ! empty($validated['slug']) ? Str::slug($validated['slug']) : Str::slug($validated['name']);
        $template = CategoryTemplate::create([
            'industry_type_id' => $validated['industry_type_id'],
            'parent_id' => $validated['parent_id'] ?? null,
            'name' => $validated['name'],
            'slug' => $slug,
            'image_url' => $validated['image_url'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
            'sort_order' => $validated['sort_order'] ?? 0,
        ]);

        OperationsAuditService::record(
            request: $request,
            action: 'catalog.admin.category_template.created',
            module: 'catalog',
            auditableType: 'CategoryTemplate',
            auditableId: $template->uuid,
            newValues: ['name' => $template->name, 'industry_type_id' => $template->industry_type_id]
        );

        return response()->json(['status' => 'success', 'data' => $template], 201);
    }

    /**
     * Super Admin: PUT /api/v1/catalog/admin/categories/{uuid}
     */
    public function updateCategoryTemplate(Request $request, string $uuid): JsonResponse
    {
        $template = CategoryTemplate::where('uuid', $uuid)->first();
        if (! $template) {
            return response()->json(['status' => 'error', 'message' => 'Category template not found.'], 404);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:150'],
            'image_url' => ['nullable', 'string', 'max:500'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer'],
        ]);

        $oldValues = $template->only(array_keys($validated));
        $template->update($validated);

        OperationsAuditService::record(
            request: $request,
            action: 'catalog.admin.category_template.updated',
            module: 'catalog',
            auditableType: 'CategoryTemplate',
            auditableId: $template->uuid,
            oldValues: $oldValues,
            newValues: array_merge(['name' => $template->name], $validated)
        );

        return response()->json(['status' => 'success', 'data' => $template->fresh()]);
    }

    /**
     * Super Admin: POST /api/v1/catalog/admin/products
     */
    public function storeProductTemplate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_template_id' => ['required', 'integer', 'exists:category_templates,id'],
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:180'],
            'item_type' => ['nullable', 'in:product,service'],
            'description' => ['nullable', 'string'],
            'image_url' => ['nullable', 'string', 'max:500'],
            'suggested_price' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
            'barcode' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer'],
        ]);

        $slug = ! empty($validated['slug']) ? Str::slug($validated['slug']) : Str::slug($validated['name']);
        $template = ProductTemplate::create([
            'category_template_id' => $validated['category_template_id'],
            'name' => $validated['name'],
            'slug' => $slug,
            'item_type' => $validated['item_type'] ?? 'product',
            'description' => $validated['description'] ?? null,
            'image_url' => $validated['image_url'] ?? null,
            'suggested_price' => $validated['suggested_price'] ?? null,
            'currency' => strtoupper((string) ($validated['currency'] ?? 'USD')),
            'barcode' => $validated['barcode'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
            'sort_order' => $validated['sort_order'] ?? 0,
        ]);

        OperationsAuditService::record(
            request: $request,
            action: 'catalog.admin.product_template.created',
            module: 'catalog',
            auditableType: 'ProductTemplate',
            auditableId: $template->uuid,
            newValues: ['name' => $template->name, 'item_type' => $template->item_type]
        );

        return response()->json(['status' => 'success', 'data' => $template], 201);
    }

    /**
     * Super Admin: PUT /api/v1/catalog/admin/products/{uuid}
     */
    public function updateProductTemplate(Request $request, string $uuid): JsonResponse
    {
        $template = ProductTemplate::where('uuid', $uuid)->first();
        if (! $template) {
            return response()->json(['status' => 'error', 'message' => 'Product template not found.'], 404);
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'item_type' => ['sometimes', 'in:product,service'],
            'description' => ['nullable', 'string'],
            'image_url' => ['nullable', 'string', 'max:500'],
            'suggested_price' => ['nullable', 'numeric', 'min:0'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'barcode' => ['nullable', 'string', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer'],
        ]);

        $oldValues = $template->only(array_keys($validated));
        $template->update($validated);

        OperationsAuditService::record(
            request: $request,
            action: 'catalog.admin.product_template.updated',
            module: 'catalog',
            auditableType: 'ProductTemplate',
            auditableId: $template->uuid,
            oldValues: $oldValues,
            newValues: array_merge(['name' => $template->name], $validated)
        );

        return response()->json(['status' => 'success', 'data' => $template->fresh()]);
    }
}
