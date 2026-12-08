<?php

namespace App\Http\Controllers\Posts;

use App\Helpers\PostSharing;
use App\Helpers\PostVisibility;
use App\Http\Controllers\Controller;
use App\Http\Requests\Posts\RepostRequest;
use App\Models\Post;
use App\Models\PostSave;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Feed sharing: one post's page, Share to Feed (repost), Save post, and the public / link-preview views of a post.
 *
 *   GET    posts/{uuid}                 the post, for whoever may see it (the app's /post/{uuid} page)
 *   POST   posts/{uuid}/repost          Share to Feed with an optional message      (public posts only)
 *   PUT    posts/{uuid}/repost          edit my repost's message / privacy
 *   POST   posts/{uuid}/save            save           DELETE posts/{uuid}/save   unsave
 *   GET    posts/saved?page=            my saved posts, newest save first
 *   GET    public/posts/{uuid}          signed-out view: PUBLIC posts only, no personal data beyond the author's name/photo
 *   GET    /p/{uuid}  (web)             old shared links on the API domain: 301 to the app's /p/{uuid} (FRONTEND_URL)
 *   GET    /og/p/{uuid}  (web)          Open Graph page of a post, read by the frontend's server for link-preview bots
 */
class PostShareController extends Controller
{
    private const PER_PAGE = 10;

    private function me(): string { return (string) Auth::user()->code; }

    private function find(string $uuid): ?Post
    {
        return Post::where('posts_uuid', $uuid)->first();
    }

    /** the same answer for "missing" and "not allowed": a private post's existence is not revealed */
    private function unavailable(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => "This post isn't available. It may have been removed, or you don't have permission to see it."], 404);
    }

    public function show(string $uuid): JsonResponse
    {
        $post = $this->find($uuid);
        if (!$post || Gate::denies('view', $post)) { return $this->unavailable(); }

        return response()->json(['success' => true, 'data' => PostSharing::item((object) $post->getAttributes(), $this->me())]);
    }

    /** Share to Feed: a new post of mine that points to the original. Nothing is copied. */
    public function repost(RepostRequest $request, string $uuid): JsonResponse
    {
        $target = $this->find($uuid);
        if (!$target || Gate::denies('view', $target)) { return $this->unavailable(); }

        // sharing a repost shares its original (no chains of reposts)
        $original = $target->is_repost ? ($target->shared_post_id ? Post::find($target->shared_post_id) : null) : $target;
        if (!$original) {
            return response()->json(['success' => false, 'message' => 'The original post is no longer available, so it cannot be shared.'], 422);
        }
        if (Gate::denies('share', $original)) {
            return response()->json(['success' => false, 'message' => 'Only public posts can be shared.'], 403);
        }

        $me = Auth::user();
        // one share at a time per user and post: a double click or a retried request cannot create two reposts
        $lock = Cache::lock("repost:{$me->code}:{$original->id}", 10);
        if (!$lock->get()) {
            return response()->json(['success' => false, 'message' => 'Your share is already being posted.'], 429);
        }
        try {
            $caption = trim((string) $request->input('caption', '')) ?: null;
            $recent = Post::where('code', $me->code)->where('is_repost', 1)->where('shared_post_id', $original->id)
                ->where('created_at', '>=', now()->subSeconds(30))->latest('id')->first();
            if ($recent && (string) $recent->caption === (string) $caption) {
                // the same share again within seconds: answer with the one already made
                return response()->json(['success' => true, 'duplicate' => true, 'message' => 'Shared to your feed.',
                    'data' => PostSharing::item((object) $recent->getAttributes(), $me->code)]);
            }

            $post = DB::transaction(function () use ($me, $original, $caption, $request) {
                $transNo = ((int) Post::lockForUpdate()->max('transNo')) + 1;

                return Post::create([
                    'code' => $me->code, 'posts_uuid' => (string) Str::uuid(), 'transNo' => $transNo, 'caption' => $caption,
                    'shared_post_id' => $original->id, 'is_repost' => true, 'status' => (int) $request->input('status'),
                    'created_by' => $me->fullname, 'updated_by' => '',
                ]);
            });
        } finally {
            $lock->release();
        }

        // the same "something was published" signal a normal post sends (private posts are not announced)
        try {
            if ((int) $post->status !== PostVisibility::PRIVATE) {
                event(new \App\Events\NewPostCreated(['transNo' => $post->transNo, 'code' => $me->code, 'status' => (int) $post->status, 'created_at' => now()]));
            }
        } catch (\Throwable $e) {
            Log::warning('NewPostCreated broadcast failed (repost): ' . $e->getMessage());
        }

        return response()->json(['success' => true, 'message' => 'Shared to your feed.',
            'data' => PostSharing::item((object) $post->fresh()->getAttributes(), $me->code)], 201);
    }

    /** edit my repost: only my message and its privacy (the original is not mine to change) */
    public function updateRepost(RepostRequest $request, string $uuid): JsonResponse
    {
        $post = $this->find($uuid);
        if (!$post || Gate::denies('view', $post)) { return $this->unavailable(); }
        if (!$post->is_repost || Gate::denies('update', $post)) {
            return response()->json(['success' => false, 'message' => 'You can only edit your own shares.'], 403);
        }
        $post->caption = trim((string) $request->input('caption', '')) ?: null;
        $post->status = (int) $request->input('status');
        $post->updated_by = Auth::user()->fullname;
        $post->save();

        return response()->json(['success' => true, 'message' => 'Your share was updated.', 'data' => PostSharing::item((object) $post->getAttributes(), $this->me())]);
    }

    public function save(string $uuid): JsonResponse
    {
        $post = $this->find($uuid);
        if (!$post || Gate::denies('view', $post)) { return $this->unavailable(); }
        PostSave::query()->insertOrIgnore(['post_id' => $post->id, 'code' => (int) $this->me(), 'created_at' => now(), 'updated_at' => now()]);

        return response()->json(['success' => true, 'saved' => true, 'message' => 'Post saved.']);
    }

    public function unsave(string $uuid): JsonResponse
    {
        $post = $this->find($uuid);
        if ($post) { PostSave::where('post_id', $post->id)->where('code', (int) $this->me())->delete(); }

        return response()->json(['success' => true, 'saved' => false, 'message' => 'Removed from saved posts.']);
    }

    /** my saved posts that I may still see, newest save first */
    public function saved(Request $request): JsonResponse
    {
        $me = $this->me();
        $page = max(1, (int) $request->query('page', 1));
        $rows = DB::table('post_saves as s')->join('posts as p', 'p.id', '=', 's.post_id')->where('s.code', (int) $me)
            ->orderByDesc('s.created_at')->orderByDesc('s.id')->select('p.*')
            ->forPage($page, self::PER_PAGE + 1)->get();
        $hasMore = $rows->count() > self::PER_PAGE;
        $items = $rows->take(self::PER_PAGE)->filter(fn ($p) => PostVisibility::canView($p->code, $p->status, $me))
            ->map(fn ($p) => PostSharing::item($p, $me))->values()->all();

        return response()->json(['success' => true, 'data' => $items, 'has_more' => $hasMore]);
    }

    /** signed-out view: public posts only; a repost shows its original only when that is public too */
    public function publicShow(string $uuid): JsonResponse
    {
        $p = DB::table('posts')->where('posts_uuid', $uuid)->first();
        if (!PostSharing::isPubliclyVisible($p)) {
            return response()->json(['success' => false, 'message' => 'This post is not available. It may have been deleted or made private.'], 404);
        }
        [$images, $videos] = PostSharing::media($p->posts_uuid);
        $images = PostSharing::publicMedia($images);
        $videos = PostSharing::publicMedia($videos);
        // the original inside a repost: what a visitor needs to see it, never internal ids or account codes
        $shared = null;
        if ($p->is_repost) {
            $shared = PostSharing::preview($root = ($p->shared_post_id ? (int) $p->shared_post_id : null), null, true);
            if ($shared['available'] ?? false) {
                $shared = array_intersect_key($shared, array_flip(['available', 'posts_uuid', 'fullname', 'photo_pic', 'caption', 'status', 'created_at']))
                    + ['images' => PostSharing::publicMedia($shared['images']), 'videos' => PostSharing::publicMedia($shared['videos'])];
            }
        }
        $a = PostSharing::authors([$p->code])[(string) $p->code];
        $summary = \App\Helpers\ReactionSummary::forPost((int) $p->id, null);
        $root = $p->is_repost ? ($p->shared_post_id ? (int) $p->shared_post_id : null) : (int) $p->id;

        return response()->json(['success' => true, 'data' => [
            'posts_uuid' => $p->posts_uuid, 'fullname' => $a['fullname'], 'profile_pic' => $a['photo_pic'], 'caption' => $p->caption,
            'status' => (int) $p->status, 'created_at' => $p->created_at, 'images' => $images, 'videos' => $videos,
            'reaction_summary' => ['total' => $summary['total'], 'breakdown' => $summary['breakdown'], 'mine' => null],
            'comments_count' => PostSharing::commentTotal($p->posts_uuid),
            'shares_count' => $root ? DB::table('posts')->where('is_repost', 1)->where('shared_post_id', $root)->count() : 0,
            'is_repost' => (bool) $p->is_repost, 'shared' => $shared,
            'can_share' => !$p->is_repost || (bool) ($shared['available'] ?? false),
            'permalink' => PostSharing::permalink($p->posts_uuid), 'share_url' => PostSharing::shareUrl($p->posts_uuid),
        ]])->header('Cache-Control', 'no-store');
    }

    /**
     * /p/{uuid} on the API domain (links shared before the move, e.g. https://api.nexsuz.com/p/{uuid}): a permanent
     * redirect to the app's address, https://nexsuz.com/p/{uuid}, for people and link-preview bots alike.
     * Only this path is redirected (never /api/*). If FRONTEND_URL is this same host the redirect would loop, so the
     * Open Graph page is shown instead.
     */
    public function legacyLink(Request $request, string $uuid)
    {
        $target = PostSharing::permalink($uuid);
        $targetHost = strtolower((string) parse_url($target, PHP_URL_HOST)) . ':' . (parse_url($target, PHP_URL_PORT) ?: '');
        $hereHost = strtolower($request->getHost()) . ':' . ($request->getPort() && !in_array((int) $request->getPort(), [80, 443], true) ? $request->getPort() : '');
        if (rtrim($targetHost, ':') === rtrim($hereHost, ':')) {
            return $this->og($request, $uuid);
        }

        return redirect()->away($target, 301)->header('Cache-Control', 'public, max-age=86400');
    }

    /**
     * /og/p/{uuid}: the Open Graph page of a post (title, text, picture, and og:url = the app's /p/{uuid} address).
     * The frontend's web server returns this to Facebook, Messenger, WhatsApp, LinkedIn, ... when they read a shared
     * https://nexsuz.com/p/{uuid} link (the Angular app itself has no tags). Public posts only; anything else gets a
     * generic page that says nothing about the post.
     */
    public function og(Request $request, string $uuid)
    {
        $target = PostSharing::permalink($uuid);

        $p = DB::table('posts')->where('posts_uuid', $uuid)->first();
        $public = PostSharing::isPubliclyVisible($p);
        try {
            $site = (string) (app(\App\Services\BusinessProfileService::class)->record()['business_name'] ?? '') ?: 'NEXSUZ';
        } catch (\Throwable) {
            $site = 'NEXSUZ';
        }
        $title = $site;
        $description = 'See this post on ' . $site . '.';
        // og:url and canonical: the app's public address. Its web server answers bots with this same page.
        $url = $target;
        $image = null;
        if ($public) {
            $author = PostSharing::authors([$p->code])[(string) $p->code]['fullname'] ?? 'Someone';
            $caption = trim((string) $p->caption);
            $shownId = (int) $p->id;
            $shownUuid = $p->posts_uuid;
            if ($p->is_repost && $p->shared_post_id) {
                $orig = DB::table('posts')->where('id', $p->shared_post_id)->where('status', PostVisibility::PUBLIC)->first();
                if ($orig) { $shownUuid = $orig->posts_uuid; $shownId = (int) $orig->id; if ($caption === '') { $caption = trim((string) $orig->caption); } }
            }
            $title = $author . ($p->is_repost ? ' shared a post' : '') . ' on ' . $site;
            $description = $caption !== '' ? Str::limit(preg_replace('/\s+/', ' ', $caption), 200) : $description;
            [$images] = PostSharing::media($shownUuid);
            $image = $images->first()->path_url ?? null;
            $imageAlt = $image ? 'Photo from the post by ' . $author : null;
        }
        // every preview gets a picture: the post's first photo, else the company logo (never anything from a hidden post)
        if (!$image) {
            try {
                $svc = app(\App\Services\BusinessProfileService::class);
                $image = $svc->logoUrl($svc->record()['logo_path'] ?? null);
            } catch (\Throwable) {
                $image = null;
            }
            $image = $image ?: asset('nexsuzlogo.png');
            $imageAlt = $site . ' logo';
        }
        if (!preg_match('#^https?://#i', $image)) { $image = url($image); }   // crawlers need a full address
        $imageAlt = $imageAlt ?? $site;

        return response()->view('post-share', compact('title', 'description', 'image', 'imageAlt', 'target', 'url', 'site'))
            ->header('Cache-Control', 'public, max-age=300');
    }
}
