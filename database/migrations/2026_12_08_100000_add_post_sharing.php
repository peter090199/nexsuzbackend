<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Feed sharing.
 *  - posts.shared_post_id / is_repost: a repost is an ordinary post row (the sharer's message, privacy, reactions and
 *    comments) that REFERENCES the original post. Nothing of the original is copied (no caption, no attachments).
 *    When the original is deleted the reference becomes NULL and the repost shows "This content isn't available".
 *  - post_saves: posts a user bookmarked (Save post).
 * Likes (reactionpost) and comments (commentposts / commentreplies) already exist and are reused.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('posts', function (Blueprint $t) {
            if (!Schema::hasColumn('posts', 'shared_post_id')) {
                $t->unsignedBigInteger('shared_post_id')->nullable()->after('caption');
                $t->foreign('shared_post_id', 'posts_shared_post_id_fk')->references('id')->on('posts')->nullOnDelete();
                $t->index(['shared_post_id', 'created_at'], 'posts_shared_post_idx');
            }
            if (!Schema::hasColumn('posts', 'is_repost')) {
                $t->boolean('is_repost')->default(false)->after('shared_post_id');
            }
        });

        if (!Schema::hasTable('post_saves')) {
            Schema::create('post_saves', function (Blueprint $t) {
                $t->engine = 'InnoDB';
                $t->id();
                $t->unsignedBigInteger('post_id');
                $t->integer('code');                                   // users.code of who saved it (posts.code is int too)
                $t->timestamps();
                $t->unique(['post_id', 'code'], 'post_saves_post_code_unique');
                $t->index(['code', 'created_at'], 'post_saves_code_idx');
                $t->foreign('post_id', 'post_saves_post_fk')->references('id')->on('posts')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('post_saves');
        Schema::table('posts', function (Blueprint $t) {
            if (Schema::hasColumn('posts', 'shared_post_id')) {
                $t->dropForeign('posts_shared_post_id_fk');
                $t->dropIndex('posts_shared_post_idx');
                $t->dropColumn('shared_post_id');
            }
            if (Schema::hasColumn('posts', 'is_repost')) {
                $t->dropColumn('is_repost');
            }
        });
    }
};
