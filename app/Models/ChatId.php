<?php

namespace App\Models;

use Backpack\CRUD\app\Models\Traits\CrudTrait;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ChatId extends Model
{
    use CrudTrait;
    use SoftDeletes;

    protected $fillable = ['full_name', 'telegram_id', 'is_active'];
}
