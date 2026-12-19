<?php

namespace App\Models\SmokeTest;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SmokeItem extends Model
{
    protected $table = 'smoke_test_items';

    protected $fillable = ['case_id', 'code', 'module', 'priority', 'title', 'snapshot'];

    protected $casts = ['snapshot' => 'array'];

    public function attempts(): HasMany
    {
        return $this->hasMany(SmokeResult::class, 'item_id')->orderBy('attempt');
    }

    public function latest(): HasOne
    {
        return $this->hasOne(SmokeResult::class, 'item_id')->latestOfMany('attempt');
    }
}
