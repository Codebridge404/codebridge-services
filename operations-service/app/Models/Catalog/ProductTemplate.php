<?php

namespace App\Models\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ProductTemplate extends Model
{
    protected $table = 'product_templates';

    protected $fillable = [
        'uuid',
        'category_template_id',
        'name',
        'slug',
        'item_type',
        'description',
        'image_url',
        'suggested_price',
        'currency',
        'barcode',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'suggested_price' => 'decimal:2',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }

    public function categoryTemplate(): BelongsTo
    {
        return $this->belongsTo(CategoryTemplate::class, 'category_template_id');
    }
}
