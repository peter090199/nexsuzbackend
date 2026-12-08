<?php

namespace App\Policies;

use App\Helpers\PostSharing;
use App\Helpers\PostVisibility;
use App\Models\Post;
use App\Models\User;

/**
 * Who may do what with a feed post. Visibility itself lives in PostVisibility (also used by reactions and comments).
 * Registered in AuthServiceProvider; controllers call $this->authorize() / Gate::allows().
 */
class PostPolicy
{
    public const MODERATOR_ROLES = PostVisibility::ADMIN_ROLES;

    public function view(User $user, Post $post): bool
    {
        return PostVisibility::canView($post->code, $post->status, $user->code);
    }

    /** repost to one's feed / share outside: public originals only */
    public function share(User $user, Post $post): bool
    {
        return $this->view($user, $post) && PostSharing::canShare($post, $user->code);
    }

    public function update(User $user, Post $post): bool
    {
        return (string) $post->code === (string) $user->code;
    }

    /** the owner, or an administrator removing an inappropriate post they can see */
    public function delete(User $user, Post $post): bool
    {
        return $this->update($user, $post) || $this->moderate($user, $post);
    }

    public function moderate(User $user, Post $post): bool
    {
        return in_array($user->role_code, self::MODERATOR_ROLES, true) && $this->view($user, $post);
    }
}
