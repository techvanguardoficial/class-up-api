<?php

namespace App\Models;

use App\Traits\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Banner extends Model
{
    use BelongsToSchool, SoftDeletes;
    protected $fillable = [
        'school_id',
        'name',
        'description',
        'image_url',
        'status',
        'position',
        'link',
    ];
}
