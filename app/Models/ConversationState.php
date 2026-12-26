<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** سنجاق و بایگانیِ هر کاربر روی گفت‌وگوهای خودش (مرکزِ پیام). */
class ConversationState extends Model
{
    protected $fillable = ['user_id', 'key', 'pinned', 'archived_at'];

    protected $casts = ['pinned' => 'boolean', 'archived_at' => 'datetime'];
}
