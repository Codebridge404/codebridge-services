<?php

namespace App\Models\SmokeTest;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class SmokeSuite extends Model
{
    protected $table = 'smoke_test_suites';

    protected $fillable = ['name'];

    public function cases(): BelongsToMany
    {
        return $this->belongsToMany(SmokeCase::class, 'smoke_test_suite_cases', 'suite_id', 'case_id');
    }
}
