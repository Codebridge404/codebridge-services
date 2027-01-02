<?php

namespace Tests\Feature\Catalog;

use App\Models\Catalog\CategoryTemplate;
use App\Models\Catalog\IndustryType;
use App\Models\Catalog\ProductTemplate;
use App\Models\User;
use Database\Seeders\IndustryCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class IndustryCatalogTemplatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_populates_six_industries_30_categories_90_subcategories_and_360_items_idempotently(): void
    {
        $this->seed(IndustryCatalogSeeder::class);

        $this->assertSame(6, IndustryType::count());
        $this->assertSame(30, CategoryTemplate::whereNull('parent_id')->count());
        $this->assertSame(90, CategoryTemplate::whereNotNull('parent_id')->count());
        $this->assertSame(360, ProductTemplate::count());
        $this->assertSame(300, ProductTemplate::where('item_type', 'product')->count());
        $this->assertSame(60, ProductTemplate::where('item_type', 'service')->count());
        $this->assertSame(0, ProductTemplate::whereNotNull('suggested_price')->count());

        // Simulate Super Admin edit + disable, then re-seed
        $latte = ProductTemplate::where('name', 'Iced Latte')->firstOrFail();
        $latte->update(['name' => 'Signature Iced Latte', 'is_active' => false]);

        $this->seed(IndustryCatalogSeeder::class);

        $this->assertSame(6, IndustryType::count());
        $this->assertSame(30, CategoryTemplate::whereNull('parent_id')->count());
        $this->assertSame(90, CategoryTemplate::whereNotNull('parent_id')->count());
        $this->assertSame(360, ProductTemplate::count());

        $latte->refresh();
        $this->assertSame('Signature Iced Latte', $latte->name);
        $this->assertFalse($latte->is_active);
    }

    public function test_tenant_can_browse_and_enable_templates_with_isolation_and_status_toggle(): void
    {
        $this->seed(IndustryCatalogSeeder::class);

        // Browse public library endpoints
        $industriesRes = $this->getJson('/api/v1/catalog/industries')->assertOk();
        $this->assertCount(6, $industriesRes->json('data'));

        $catsRes = $this->getJson('/api/v1/catalog/templates/categories?industry_code=restaurant_cafe_bar')->assertOk();
        $this->assertCount(5, $catsRes->json('data'));

        $prodsRes = $this->getJson('/api/v1/catalog/templates/products?industry_code=restaurant_cafe_bar&q=Latte')->assertOk();
        $this->assertGreaterThanOrEqual(1, count($prodsRes->json('data')));

        $latte = ProductTemplate::where('name', 'Iced Latte')->firstOrFail();
        $burger = ProductTemplate::where('name', 'Chicken Burger')->firstOrFail();

        // Tenant A enables Iced Latte at $2.50
        $userA = User::factory()->create(['role' => 'organization']);
        $userA->setAttribute('tenant_id', 101);
        Sanctum::actingAs($userA, ['*']);

        $enableA1 = $this->postJson('/api/v1/catalog/templates/enable', [
            'product_template_id' => $latte->id,
            'selling_price' => 2.50,
        ])->assertStatus(201);

        $productAId = (int) $enableA1->json('data.id');
        $this->assertSame(2.5, (float) $enableA1->json('data.selling_price'));

        // Re-enabling the same template for Tenant A does NOT create a duplicate product
        $this->postJson('/api/v1/catalog/templates/enable', [
            'product_template_id' => $latte->id,
            'selling_price' => 2.75,
        ])->assertStatus(200)->assertJsonPath('created', false);

        $this->assertSame(1, DB::table('products')->where('tenant_id', 101)->where('product_template_id', $latte->id)->count());

        // Bulk enable for Tenant A (1 existing + 1 new)
        $bulkRes = $this->postJson('/api/v1/catalog/templates/bulk-enable', [
            'items' => [
                ['product_template_id' => $latte->id, 'selling_price' => 2.75],
                ['product_template_id' => $burger->id, 'selling_price' => 3.50],
            ],
        ])->assertStatus(201);

        $this->assertSame(1, $bulkRes->json('data.enabled_count'));
        $this->assertSame(1, $bulkRes->json('data.existing_count'));

        // Tenant B enables the SAME template independently at $3.00
        $userB = User::factory()->create(['role' => 'organization']);
        $userB->setAttribute('tenant_id', 202);
        Sanctum::actingAs($userB, ['*']);

        $enableB = $this->postJson('/api/v1/catalog/templates/enable', [
            'product_template_id' => $latte->id,
            'selling_price' => 3.00,
        ])->assertStatus(201);

        $this->assertSame(3.0, (float) $enableB->json('data.selling_price'));

        // Tenant B cannot toggle Tenant A's product status
        $this->patchJson("/api/v1/products/{$productAId}/status", ['is_active' => false])
            ->assertStatus(403);

        // Tenant A toggles its own product status (disables without deleting)
        Sanctum::actingAs($userA, ['*']);
        $this->patchJson("/api/v1/products/{$productAId}/status", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.is_active', false);

        $this->assertFalse((bool) DB::table('products')->where('id', $productAId)->value('is_active'));

        // Super Admin template update preserves Tenant A & B customizations
        $latte->update(['name' => 'Master Latte Renamed']);
        $this->assertSame('Iced Latte', DB::table('products')->where('id', $productAId)->value('name'));
    }

    public function test_super_admin_catalog_template_updates_accept_uuid_only(): void
    {
        $this->seed(IndustryCatalogSeeder::class);

        $superAdmin = new User([
            'id' => 1,
            'tenant_id' => 1,
            'role' => 'super_admin',
            'name' => 'CodeBridges',
            'email' => 'admin@codebridge.test',
        ]);
        $superAdmin->id = 1;
        Sanctum::actingAs($superAdmin, ['*']);

        $product = ProductTemplate::firstOrFail();
        $category = CategoryTemplate::firstOrFail();

        // Numeric ID is rejected (404) — UUID only
        $this->putJson("/api/v1/catalog/admin/products/{$product->id}", ['is_active' => false])
            ->assertStatus(404);
        $this->putJson("/api/v1/catalog/admin/categories/{$category->id}", ['is_active' => false])
            ->assertStatus(404);

        // Valid UUID succeeds and records audit log with UUID
        $this->putJson("/api/v1/catalog/admin/products/{$product->uuid}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.uuid', $product->uuid)
            ->assertJsonPath('data.is_active', false);

        $this->putJson("/api/v1/catalog/admin/categories/{$category->uuid}", ['is_active' => false])
            ->assertOk()
            ->assertJsonPath('data.uuid', $category->uuid)
            ->assertJsonPath('data.is_active', false);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'catalog.admin.product_template.updated',
            'auditable_type' => 'ProductTemplate',
            'auditable_id' => $product->uuid,
        ]);
    }
}
