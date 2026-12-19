<?php

namespace App\Models\SmokeTest;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SmokeRun extends Model
{
    protected $table = 'smoke_test_runs';

    protected $fillable = ['submission_id', 'environment', 'branch', 'commit_sha', 'tester_id', 'creator_id', 'suite_name', 'parent_id', 'started_at'];

    protected $hidden = ['submission_id'];

    protected $casts = ['started_at' => 'datetime', 'finalized_at' => 'datetime'];

    public function items(): HasMany
    {
        return $this->hasMany(SmokeItem::class, 'run_id')->orderBy('id');
    }
}
