<?php

use App\Http\Controllers\Api\V1\BrandController;
use App\Http\Controllers\Api\V1\CategoryController;
use App\Http\Controllers\Api\V1\CouponController;
use App\Http\Controllers\Api\V1\DiscountController;
use App\Http\Controllers\Api\V1\IndustryCatalogController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ProductExportController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Catalog Management Mutations & Exports (Protected Staff & Manager Group)
|--------------------------------------------------------------------------
| Note: Declared first so static routes like /products/export take precedence
| over parameterized wildcard routes like /products/{id}.
*/
Route::middleware(['auth:sanctum', 'role:organization,admin,super_admin,outlet_manager,inventory_clerk', 'module:inventory'])->group(function () {
    // Product Catalog Export (Tenant Scoped)
    Route::get('/products/export', [ProductExportController::class, 'export']);

    // Products CRUD
    Route::post('/products', [ProductController::class, 'store']);
    Route::post('/products/bulk', [ProductController::class, 'bulkStore']);
    Route::post('/products/{id}/image', [ProductController::class, 'uploadImage'])->whereNumber('id');
    Route::patch('/products/{id}/status', [ProductController::class, 'updateStatus'])->whereNumber('id');
    Route::post('/products/{id}', [ProductController::class, 'update'])->whereNumber('id');
    Route::put('/products/{id}', [ProductController::class, 'update'])->whereNumber('id');
    Route::delete('/products/{id}', [ProductController::class, 'destroy'])->whereNumber('id');

    Route::post('/discounts', [DiscountController::class, 'store'])
        ->middleware('role:organization,admin,super_admin,outlet_manager');

    // Categories CRUD
    Route::post('/categories', [CategoryController::class, 'store']);
    Route::patch('/categories/{id}/status', [CategoryController::class, 'updateStatus'])->whereNumber('id');
    Route::put('/categories/{id}', [CategoryController::class, 'update'])->whereNumber('id');
    Route::delete('/categories/{id}', [CategoryController::class, 'destroy'])->whereNumber('id');

    // Industry-Based Catalog Templates (Tenant Enablement)
    Route::post('/catalog/templates/enable', [IndustryCatalogController::class, 'enableTemplate']);
    Route::post('/catalog/templates/bulk-enable', [IndustryCatalogController::class, 'bulkEnableTemplates']);

    // Brands CRUD
    Route::post('/brands', [BrandController::class, 'store']);
    Route::put('/brands/{id}', [BrandController::class, 'update'])->whereNumber('id');
    Route::delete('/brands/{id}', [BrandController::class, 'destroy'])->whereNumber('id');
});

/*
|--------------------------------------------------------------------------
| Public Catalog & Pricing Endpoints (Storefront & Read-Only)
|--------------------------------------------------------------------------
*/
Route::get('/products', [ProductController::class, 'index']);
Route::get('/products/{id}', [ProductController::class, 'show'])->whereNumber('id');
Route::get('/barcodes/{code}', [ProductController::class, 'showByBarcode']);
Route::get('/categories', [CategoryController::class, 'index']);
Route::get('/brands', [BrandController::class, 'index']);
Route::get('/discounts', [DiscountController::class, 'index']);
Route::post('/coupons/validate', [CouponController::class, 'validateCoupon']);

// Industry-Based Catalog Templates (Library Browsing)
Route::get('/catalog/industries', [IndustryCatalogController::class, 'listIndustries']);
Route::get('/catalog/templates/categories', [IndustryCatalogController::class, 'listCategoryTemplates']);
Route::get('/catalog/templates/products', [IndustryCatalogController::class, 'listProductTemplates']);

// Super Admin Master Catalog Management (UUID-only resource identifiers)
Route::middleware(['auth:sanctum', 'role:super_admin'])->prefix('catalog/admin')->group(function () {
    Route::post('/categories', [IndustryCatalogController::class, 'storeCategoryTemplate']);
    Route::put('/categories/{uuid}', [IndustryCatalogController::class, 'updateCategoryTemplate'])->whereUuid('uuid');
    Route::post('/products', [IndustryCatalogController::class, 'storeProductTemplate']);
    Route::put('/products/{uuid}', [IndustryCatalogController::class, 'updateProductTemplate'])->whereUuid('uuid');
});
