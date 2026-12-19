<?php

namespace App\Models\SmokeTest;

use Illuminate\Database\Eloquent\Model;

class SmokeComment extends Model
{
    protected $table = 'smoke_test_comments';

    protected $fillable = ['body', 'user_id'];
}
