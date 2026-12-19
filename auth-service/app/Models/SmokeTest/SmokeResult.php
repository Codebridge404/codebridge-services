<?php

namespace App\Models\SmokeTest;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SmokeResult extends Model
{
    protected $table = 'smoke_test_results';

    protected $fillable = ['attempt', 'status', 'actual_result', 'reason', 'bug_reference', 'trace_id', 'assignee_id', 'recorded_by'];

    public function comments(): HasMany
    {
        return $this->hasMany(SmokeComment::class, 'result_id')->orderBy('id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(SmokeAttachment::class, 'result_id')->orderBy('id');
    }
}
