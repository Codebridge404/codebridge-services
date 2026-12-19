<?php

namespace App\Models\SmokeTest;

use Illuminate\Database\Eloquent\Model;

class SmokeAttachment extends Model
{
    protected $table = 'smoke_test_attachments';

    protected $fillable = ['path', 'digest', 'user_id'];

    protected $hidden = ['path', 'digest'];
}
