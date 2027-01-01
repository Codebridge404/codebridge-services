<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('industry_types')) {
            Schema::create('industry_types', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('code', 100)->unique();
                $table->string('name', 150);
                $table->string('description', 500)->nullable();
                $table->string('icon', 80)->nullable();
                $table->boolean('is_active')->default(true);
                $table->integer('sort_order')->default(0);
                $table->timestamps();

                $table->index(['is_active', 'sort_order'], 'idx_industry_types_active_sort');
            });
        }

        if (! Schema::hasTable('category_templates')) {
            Schema::create('category_templates', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('industry_type_id')->constrained('industry_types')->cascadeOnDelete();
                $table->foreignId('parent_id')->nullable()->constrained('category_templates')->nullOnDelete();
                $table->string('name', 150);
                $table->string('slug', 150);
                $table->string('image_url', 500)->nullable();
                $table->boolean('is_active')->default(true);
                $table->integer('sort_order')->default(0);
                $table->timestamps();

                $table->unique(['industry_type_id', 'slug'], 'uq_category_templates_industry_slug');
                $table->index(['industry_type_id', 'parent_id', 'is_active'], 'idx_cat_tpl_industry_parent_active');
            });
        }

        if (! Schema::hasTable('product_templates')) {
            Schema::create('product_templates', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('category_template_id')->constrained('category_templates')->cascadeOnDelete();
                $table->string('name', 255);
                $table->string('slug', 180);
                $table->string('item_type', 20)->default('product'); // product | service
                $table->text('description')->nullable();
                $table->string('image_url', 500)->nullable();
                $table->decimal('suggested_price', 14, 2)->nullable();
                $table->char('currency', 3)->default('USD');
                $table->string('barcode', 100)->nullable();
                $table->boolean('is_active')->default(true);
                $table->integer('sort_order')->default(0);
                $table->timestamps();

                $table->unique(['category_template_id', 'slug'], 'uq_product_templates_cat_slug');
                $table->index(['category_template_id', 'is_active', 'sort_order'], 'idx_prod_tpl_cat_active_sort');
                $table->index(['item_type', 'is_active'], 'idx_prod_tpl_type_active');
            });
        }

        if (Schema::hasTable('categories')) {
            Schema::table('categories', function (Blueprint $table) {
                if (! Schema::hasColumn('categories', 'category_template_id')) {
                    $table->foreignId('category_template_id')->nullable()->after('parent_id')
                        ->constrained('category_templates')->nullOnDelete();
                    $table->unique(['tenant_id', 'category_template_id'], 'uq_categories_tenant_template');
                }
                if (! Schema::hasColumn('categories', 'is_active')) {
                    $table->boolean('is_active')->default(true)->after('slug');
                    $table->index(['tenant_id', 'is_active'], 'idx_categories_tenant_active');
                }
            });
        }

        if (Schema::hasTable('products')) {
            Schema::table('products', function (Blueprint $table) {
                if (! Schema::hasColumn('products', 'product_template_id')) {
                    $table->foreignId('product_template_id')->nullable()->after('category_id')
                        ->constrained('product_templates')->nullOnDelete();
                    $table->unique(['tenant_id', 'product_template_id'], 'uq_products_tenant_template');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('products') && Schema::hasColumn('products', 'product_template_id')) {
            Schema::table('products', function (Blueprint $table) {
                $table->dropUnique('uq_products_tenant_template');
                $table->dropConstrainedForeignId('product_template_id');
            });
        }

        if (Schema::hasTable('categories')) {
            Schema::table('categories', function (Blueprint $table) {
                if (Schema::hasColumn('categories', 'category_template_id')) {
                    $table->dropUnique('uq_categories_tenant_template');
                    $table->dropConstrainedForeignId('category_template_id');
                }
                if (Schema::hasColumn('categories', 'is_active')) {
                    $table->dropIndex('idx_categories_tenant_active');
                    $table->dropColumn('is_active');
                }
            });
        }

        Schema::dropIfExists('product_templates');
        Schema::dropIfExists('category_templates');
        Schema::dropIfExists('industry_types');
    }
};
