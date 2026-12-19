<?php

namespace App\Models\SmokeTest;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class SmokeCase extends Model
{
    use SoftDeletes;

    protected $table = 'smoke_test_cases';

    protected $fillable = ['code', 'module', 'title', 'priority', 'prerequisites', 'steps', 'expected_result', 'cleanup', 'environments'];

    protected $casts = ['steps' => 'array', 'environments' => 'array'];
}
