<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class Post extends Model
{
    use HasApiTokens, HasFactory, Notifiable;
    protected $fillable = [
        'code',
        'posts_uuid',
        'transNo',
        'caption',
        'shared_post_id',
        'is_repost',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $casts = ['is_repost' => 'boolean'];

    /** the post this repost points to (null when the original was deleted) */
    public function original(): BelongsTo
    {
        return $this->belongsTo(Post::class, 'shared_post_id');
    }

    /** reposts of this post */
    public function reposts(): HasMany
    {
        return $this->hasMany(Post::class, 'shared_post_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(Attachmentpost::class, 'posts_uuid', 'posts_uuid');
    }

    public function saves(): HasMany
    {
        return $this->hasMany(PostSave::class, 'post_id');
    }
}
