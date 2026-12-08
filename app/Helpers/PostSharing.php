<?php

namespace App\Helpers;

use Illuminate\Support\Facades\DB;

/**
 * Feed sharing rules and the data the feed shows for them. Enforced on the server; the UI only mirrors it.
 *
 *  - A repost is a post row with is_repost = 1 and shared_post_id = the ORIGINAL post (never another repost).
 *  - Only PUBLIC posts can be reposted or shared outside NEXSUZ. Friends / Private posts only offer "Copy link", and
 *    that link opens for people who may already see the post (PostVisibility), so nothing private leaks through it.
 *  - The original is shown inside a repost only to viewers who may see the original itself; otherwise the repost
 *    says "This content isn't available" (deleted, made private, blocked, ...).
 */
class PostSharing
{
    /** posts row (object or array) -> object */
    private static function obj($p): object { return is_array($p) ? (object) $p : $p; }

    /** the post a share of $post really points to: the original of a repost, else the post itself */
    public static function rootId($post): ?int
    {
        $p = self::obj($post);
        if (!empty($p->is_repost)) { return $p->shared_post_id ? (int) $p->shared_post_id : null; }

        return (int) $p->id;
    }

    /** may $viewer repost / share $post outside? */
    public static function canShare($post, $viewerCode): bool
    {
        $rootId = self::rootId($post);
        if (!$rootId) { return false; }
        $root = DB::table('posts')->where('id', $rootId)->first(['id', 'code', 'status']);

        return $root && (int) $root->status === PostVisibility::PUBLIC && PostVisibility::canView($root->code, $root->status, $viewerCode);
    }

    /**
     * The permanent, public address of a post: the app's /p/{uuid} page (FRONTEND_URL, e.g. https://nexsuz.com/p/{uuid}).
     * Anyone may open it; a visitor sees the post only when it is public.
     */
    public static function permalink(string $uuid): string
    {
        return rtrim((string) config('app.frontend_url'), '/') . '/p/' . $uuid;
    }

    /**
     * The link given to other sites (Facebook, Messenger, ...): the same canonical address. On the live site the
     * frontend's web server hands link-preview bots the Open Graph page (API: /og/p/{uuid}) for that address.
     */
    public static function shareUrl(string $uuid): string
    {
        return self::permalink($uuid);
    }

    /** a post's pictures and videos for signed-out visitors: the address and type only (no ids, codes or authors) */
    public static function publicMedia($rows): array
    {
        return collect($rows)->map(fn ($m) => ['path_url' => $m->path_url ?? null, 'posts_type' => $m->posts_type ?? null])->values()->all();
    }

    /** a post a signed-out visitor may see: public, and its author's account is active */
    public static function isPubliclyVisible(?object $p): bool
    {
        if (!$p || (int) $p->status !== PostVisibility::PUBLIC) { return false; }

        return DB::table('users')->where('code', $p->code)->value('status') === 'A';
    }

    public static function commentTotal(string $postUuid): int
    {
        $comments = DB::table('commentposts')->where('post_uuidOrUind', $postUuid);
        $replies = DB::table('commentreplies')->whereIn('comment_uuid', (clone $comments)->select('comment_uuid'))->count();

        return (int) $comments->count() + (int) $replies;
    }

    /** @return array{0:\Illuminate\Support\Collection,1:\Illuminate\Support\Collection} images, videos */
    public static function media(string $uuid): array
    {
        $a = DB::table('attachmentposts')->where('posts_uuid', $uuid)->get();
        MediaUrl::normalizeAll($a);

        return [$a->where('posts_type', 'image')->values(), $a->where('posts_type', 'video')->values()];
    }

    /** author name + photo for a set of codes */
    public static function authors(array $codes): array
    {
        $codes = array_values(array_unique(array_filter($codes, fn ($c) => $c !== null && $c !== '')));
        if (!$codes) { return []; }
        $users = DB::table('users')->whereIn('code', $codes)->get(['code', 'fullname', 'role_code'])->keyBy('code');
        $photos = DB::table('userprofiles')->whereIn('code', $codes)->pluck('photo_pic', 'code')->all();
        $out = [];
        foreach ($codes as $c) {
            $u = $users[$c] ?? null;
            $out[(string) $c] = ['fullname' => $u->fullname ?? null, 'photo_pic' => $photos[$c] ?? null, 'role_code' => $u->role_code ?? null];
        }

        return $out;
    }

    /** the original post as shown inside a repost, or ['available' => false] */
    public static function preview(?int $originalId, $viewerCode, bool $publicOnly = false): array
    {
        $o = $originalId ? DB::table('posts')->where('id', $originalId)->first(['id', 'code', 'posts_uuid', 'caption', 'status', 'created_at']) : null;
        $ok = $o && ($publicOnly ? (int) $o->status === PostVisibility::PUBLIC : PostVisibility::canView($o->code, $o->status, $viewerCode));
        if (!$ok) { return ['available' => false]; }

        [$images, $videos] = self::media($o->posts_uuid);
        $a = self::authors([$o->code])[(string) $o->code] ?? ['fullname' => null, 'photo_pic' => null];

        return [
            'available' => true, 'id' => (int) $o->id, 'posts_uuid' => $o->posts_uuid, 'author_code' => $o->code,
            'fullname' => $a['fullname'], 'photo_pic' => $a['photo_pic'], 'role_code' => $a['role_code'] ?? null, 'caption' => $o->caption, 'status' => (int) $o->status,
            'created_at' => $o->created_at, 'images' => $images, 'videos' => $videos,
        ];
    }

    /**
     * Add the sharing fields to feed items (arrays with id, posts_uuid, status, and the posts row's shared_post_id /
     * is_repost when known). Batched: one query for share counts and one for saves, whatever the page size.
     */
    public static function decorate(array $items, $viewerCode): array
    {
        if (!$items) { return $items; }
        $ids = array_map(fn ($i) => (int) $i['id'], $items);
        $rows = DB::table('posts')->whereIn('id', $ids)->get(['id', 'code', 'shared_post_id', 'is_repost'])->keyBy('id');
        // the author of each post, so its avatar and name can open their profile
        $roles = DB::table('users')->whereIn('code', $rows->pluck('code')->unique()->all())->pluck('role_code', 'code')->all();
        $saved = DB::table('post_saves')->where('code', $viewerCode)->whereIn('post_id', $ids)->pluck('post_id')->map(fn ($v) => (int) $v)->all();

        // shares are counted on the original: a repost's counter shows its original's shares
        $roots = [];
        foreach ($items as $i) {
            $r = $rows[(int) $i['id']] ?? null;
            $roots[(int) $i['id']] = $r && $r->is_repost ? ($r->shared_post_id ? (int) $r->shared_post_id : null) : (int) $i['id'];
        }
        $counts = DB::table('posts')->where('is_repost', 1)->whereIn('shared_post_id', array_filter(array_values($roots)))
            ->selectRaw('shared_post_id, count(*) c')->groupBy('shared_post_id')->pluck('c', 'shared_post_id')->all();

        foreach ($items as &$i) {
            $r = $rows[(int) $i['id']] ?? null;
            $isRepost = (bool) ($r->is_repost ?? false);
            $root = $roots[(int) $i['id']];
            $i['code'] = $r->code ?? ($i['code'] ?? null);
            $i['role_code'] = $r ? ($roles[$r->code] ?? null) : null;
            $i['is_repost'] = $isRepost;
            $i['shared'] = $isRepost ? self::preview($root, $viewerCode) : null;
            $i['shares_count'] = $root ? (int) ($counts[$root] ?? 0) : 0;
            $i['saved'] = in_array((int) $i['id'], $saved, true);
            $i['can_share'] = $root !== null && self::canShare(['id' => $i['id'], 'is_repost' => $isRepost, 'shared_post_id' => $r->shared_post_id ?? null], $viewerCode);
            $i['permalink'] = self::permalink($i['posts_uuid']);
            $i['share_url'] = self::shareUrl($i['posts_uuid']);
        }

        return $items;
    }

    /** one post in the same shape as a Home feed item (author, media, reactions, comments, sharing fields) */
    public static function item(object $p, $viewerCode): array
    {
        [$images, $videos] = self::media($p->posts_uuid);
        $a = self::authors([$p->code])[(string) $p->code] ?? ['fullname' => null, 'photo_pic' => null];
        $summary = ReactionSummary::forPost((int) $p->id, $viewerCode);

        $item = [
            'id' => (int) $p->id, 'transNo' => $p->transNo, 'profile_pic' => $a['photo_pic'], 'fullname' => $a['fullname'],
            'is_owner' => (string) $p->code === (string) $viewerCode, 'my_reaction' => $summary['mine'], 'reaction_summary' => $summary,
            'comments_count' => self::commentTotal($p->posts_uuid), 'posts_uuid' => $p->posts_uuid, 'caption' => $p->caption,
            'status' => (int) $p->status, 'created_at' => $p->created_at, 'updated_at' => $p->updated_at, 'images' => $images, 'videos' => $videos,
        ];

        return self::decorate([$item], $viewerCode)[0];
    }
}
