<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A post a user saved (bookmarked) from the feed. One row per user and post. */
class PostSave extends Model
{
    protected $table = 'post_saves';
    protected $fillable = ['post_id', 'code'];

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class, 'post_id');
    }
}
