<?php

namespace App\Http\Controllers\Follow;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use App\Models\Post;
use App\Models\Attachmentpost;
use App\Models\Resource;
use App\Models\Userprofile;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use App\Helpers\SharedRoutine;
use App\Helpers\PostVisibility;

class FollowController extends Controller
{

    public function reactToPostById(Request $request)
    {
        $userCode = Auth::user()->code; // authenticated user
        $postId = $request->post_id;
        $reactionType = $request->reaction;

        // Check if post_id is provided
        if (!$postId) {
            return response()->json([
                'success' => false,
                'message' => 'Post ID is required'
            ], 400);
        }

        // Check if the post exists in the database
        $post = DB::table('posts')->where('id', $postId)->first(['id', 'code', 'status']);

        if (!$post) {
            return response()->json([
                'success' => false,
                'message' => 'Post not found in the database'
            ], 404);
        }

        // privacy is enforced here, not only in the UI
        if (!PostVisibility::canView($post->code, $post->status, $userCode)) {
            return response()->json([
                'success' => false,
                'message' => "You can't react to this post."
            ], 403);
        }

        // Validate reaction (only the reactions the UI offers)
        $request->validate([
            'reaction' => ['required', 'string', \Illuminate\Validation\Rule::in(\App\Helpers\ReactionSummary::ALLOWED)],
        ]);

        // One reaction per user per post. The UNIQUE (post_id, code) index makes this atomic:
        // a repeated click or a double submit changes the reaction, it can never create a second row.
        DB::table('reactionpost')->upsert(
            [[
                'post_id'    => $postId,
                'code'       => (string) $userCode,
                'reaction'   => $reactionType,
                'create_at'  => now(),
                'updated_at' => now(),
            ]],
            ['post_id', 'code'],
            ['reaction', 'updated_at']
        );

        $summary = \App\Helpers\ReactionSummary::forPost((int) $postId, $userCode);

        return response()->json([
            'success'     => true,
            'message'     => 'Reaction saved successfully',
            'my_reaction' => $summary['mine'],
            'reactions'   => $summary,
        ]);
    }

    /** Comments plus replies on a post, the number shown next to the comment button. */
    private function commentTotal(string $postUuid): int
    {
        $comments = DB::table('commentposts')->where('post_uuidOrUind', $postUuid);
        $replies = DB::table('commentreplies')->whereIn('comment_uuid', (clone $comments)->select('comment_uuid'))->count();

        return (int) $comments->count() + (int) $replies;
    }

    // Remove the current user's reaction ("unlike")
    public function removeReactionByPostId(Request $request)
    {
        $request->validate(['post_id' => 'required|integer']);

        $removed = DB::table('reactionpost')
            ->where('post_id', $request->post_id)
            ->where('code', Auth::user()->code)
            ->delete();

        $summary = PostVisibility::canViewPostId($request->post_id, Auth::user()->code)
            ? \App\Helpers\ReactionSummary::forPost((int) $request->post_id, Auth::user()->code)
            : ['total' => 0, 'breakdown' => [], 'mine' => null];

        return response()->json([
            'success'     => true,
            'message'     => $removed ? 'Reaction removed.' : 'There was no reaction to remove.',
            'my_reaction' => $summary['mine'],
            'reactions'   => $summary,
        ]);
    }

    // Get current user's reaction for a post
    public function getReactionByPostId($id)
    {
        $userCode = Auth::user()->code;

        // Check if the post exists
        $post = DB::table('posts')->where('id', $id)->first(['id', 'code', 'status']);
        if (!$post) {
            return response()->json([
                'success' => false,
                'message' => 'Post not found'
            ], 404);
        }
        if (!PostVisibility::canView($post->code, $post->status, $userCode)) {
            return response()->json(['success' => false, 'message' => "You can't access this post."], 403);
        }

        // Get the user's reaction for the post
        $reaction = DB::table('reactionpost')
            ->where('post_id', $id)
            ->where('code', $userCode)
            ->value('reaction'); // returns null if no reaction

        return response()->json([
            'success'  => true,
            'reaction' => $reaction
        ]);
    }

    public function getFollowedPosts(Request $request)
    {
        $currentUserCode = Auth::user()->code;
        $page = $request->query('page', 1);
        $perPage = $request->query('per_page', 5);
        $since = $request->query('since'); // new posts timestamp
        $offset = ($page - 1) * $perPage;

        // Build base query
        $query = '
            SELECT 
                (SELECT up.photo_pic FROM userprofiles AS up WHERE up.code = p.code LIMIT 1) AS profile_pic,
                (SELECT u.fullname FROM users AS u WHERE u.code = p.code LIMIT 1) AS fullname,
                p.id,
                p.transNo,
                p.posts_uuid,
                p.caption,
                p.status,
                p.created_at,
                p.updated_at,
                p.code AS post_owner
            FROM posts AS p
            LEFT JOIN follows AS f1 
                ON f1.following_code = p.code AND f1.follower_code = ? AND f1.follow_status = "accepted"
            LEFT JOIN follows AS f2 
                ON f2.follower_code = p.code AND f2.following_code = ? AND f2.follow_status = "accepted"
            WHERE p.status IN (1, 2)
                AND (
                f1.follower_code IS NOT NULL
                OR f2.following_code IS NOT NULL
                OR p.code = ?
            )
        ';

        $bindings = [$currentUserCode, $currentUserCode, $currentUserCode];

        // If fetching new posts only
        if ($since) {
            $query .= ' AND p.created_at > ?';
            $bindings[] = $since;
        }

        $query .= ' ORDER BY p.created_at DESC';

        // Apply pagination only if not fetching new posts
        if (!$since) {
            $query .= ' LIMIT ? OFFSET ?';
            $bindings[] = $perPage;
            $bindings[] = $offset;
        }

        $data = DB::select($query, $bindings);

        $result = [];

        foreach ($data as $post) {
            $attachments = DB::table('attachmentposts')
                ->where('posts_uuid', $post->posts_uuid)
                ->get();
            \App\Helpers\MediaUrl::normalizeAll($attachments);

            $images = $attachments->where('posts_type', 'image')->values();
            $videos = $attachments->where('posts_type', 'video')->values();

            $result[] = [
                'id' => $post->id,
                'transNo' => $post->transNo,
                'profile_pic' => $post->profile_pic,
                'fullname' => $post->fullname,
                'is_owner' => (string) $post->post_owner === (string) $currentUserCode,
                'my_reaction' => DB::table('reactionpost')
                    ->where('post_id', $post->id)
                    ->where('code', $currentUserCode)
                    ->value('reaction'),
                'reaction_summary' => \App\Helpers\ReactionSummary::forPost((int) $post->id, $currentUserCode),
                'comments_count' => $this->commentTotal($post->posts_uuid),
                'posts_uuid' => $post->posts_uuid,
                'caption' => $post->caption,
                'status' => $post->status,
                'created_at' => $post->created_at,
                'updated_at' => $post->updated_at,
                'images' => $images,
                'videos' => $videos,
            ];
        }

        // reposts: the original inside, share counts, saved state and the post's links
        $result = \App\Helpers\PostSharing::decorate($result, $currentUserCode);

        return response()->json([
            'success' => true,
            'data' => $result
        ]);
    }


    public function index()
    {
        $currentUserCode = Auth::user()->code;

        $data = DB::select('
                SELECT 
                    (SELECT up.photo_pic FROM userprofiles AS up WHERE up.code = p.code LIMIT 1) AS profile_pic,
                    (SELECT u.fullname FROM users AS u WHERE u.code = p.code LIMIT 1) AS fullname,
                    p.posts_uuid,
                    p.caption,
                    p.status,
                    p.created_at,
                    p.updated_at,
                    p.code AS post_owner
                FROM posts AS p
                LEFT JOIN follows AS f1 
                    ON f1.following_code = p.code AND f1.follower_code = ? AND f1.follow_status = "accepted"
                LEFT JOIN follows AS f2 
                    ON f2.follower_code = p.code AND f2.following_code = ? AND f2.follow_status = "accepted"
                WHERE p.status IN (1, 2)
                    AND (
                    f1.follower_code IS NOT NULL
                    OR f2.following_code IS NOT NULL
                    OR p.code = ?
                )
                ORDER BY p.created_at DESC
            ', [$currentUserCode, $currentUserCode, $currentUserCode]);

        $result = [];

        foreach ($data as $post) {
            $attachments = DB::select('
                    SELECT * FROM attachmentposts
                    WHERE posts_uuid = ?
                ', [$post->posts_uuid]);
            \App\Helpers\MediaUrl::normalizeAll($attachments);

            $result[] = [
                "profile_pic" => $post->profile_pic,
                "Fullname" => $post->fullname,
                "posts_uuid" => $post->posts_uuid,
                "caption" => $post->caption,
                "status" => $post->status,
                "created_at" => $post->created_at,
                "updated_at" => $post->updated_at,
                "posts" => $attachments,
                "video"
            ];
        }

        return response()->json($result);
    }


    public function getPost()
    {
        $currentUserCode = Auth::user()->code;

        $data = DB::select("
                SELECT 
                    pf.photo_pic AS profile_pic,
                    CONCAT(u.fname, ' ', u.lname) AS fullname,
                    u.role_code,
                    u.is_online,
                    p.id,
                    p.code,
                    p.transNo,
                    p.posts_uuid,
                    p.caption,
                    p.status,
                    p.created_at,
                    p.updated_at,
                    p.code AS post_owner
                FROM posts AS p
                LEFT JOIN users AS u ON u.code = p.code
                LEFT JOIN userprofiles AS pf ON pf.code = u.code
                LEFT JOIN follows AS f1 
                    ON f1.following_code = p.code 
                    AND f1.follower_code = ? 
                    AND f1.follow_status = 'accepted'
                LEFT JOIN follows AS f2 
                    ON f2.follower_code = p.code 
                    AND f2.following_code = ? 
                    AND f2.follow_status = 'accepted'
                WHERE p.status IN (1, 2)
                    AND (
                    f1.follower_code IS NOT NULL
                    OR f2.following_code IS NOT NULL
                    OR p.code = ?
                    OR (p.status = 1 AND u.role_code IN ('DEF-ADMIN', 'DEF-MASTERADMIN')) 
                )
                " . \App\Services\BlockService::sqlNotIn('p.code', $currentUserCode) . "
                ORDER BY p.created_at DESC
            ", [$currentUserCode, $currentUserCode, $currentUserCode]);

        $result = [];

        foreach ($data as $post) {

            $attachments = DB::table('attachmentposts')
                ->where('posts_uuid', $post->posts_uuid)
                ->get();

            $images = $attachments->where('posts_type', 'image')->values();
            $videos = $attachments->where('posts_type', 'video')->values();

            $result[] = [
                "id" => $post->id,
                "transNo" => $post->transNo,
                "profile_pic" => $post->profile_pic,
                "fullname" => $post->fullname,
                "is_online" => $post->is_online,
                "role_code" => $post->role_code,
                "code" => $post->code,
                "posts_uuid" => $post->posts_uuid,
                "caption" => $post->caption,
                "status" => $post->status,
                "created_at" => $post->created_at,
                "updated_at" => $post->updated_at,
                "images" => $images,
                "videos" => $videos
            ];
        }

        return response()->json([
            'success' => true,
            'data' => $result
        ]);
    }

    public function create()
    {
        //
    }

    //follow or unfollow a user
    public function update(string $code)
    {
        $user = Auth::user();
        $followerCode = (string) $user->code;
        $code = (string) $code;

        // Prevent following yourself (compared as strings: the route gives a string, the user's code may be an int)
        if ($code === $followerCode) {
            return response()->json([
                'status' => false,
                'message' => 'You cannot follow yourself.'
            ], 400);
        }

        // no connection requests between blocked accounts (either direction)
        if (\App\Services\BlockService::isBlocked($followerCode, $code)) {
            return \App\Services\BlockService::denied();
        }

        DB::beginTransaction();

        try {

            $follow = DB::table('follows')
                ->where('follower_code', $followerCode)
                ->where('following_code', $code)
                ->first();

            /**
             * Existing follow record
             */
            if ($follow) {

                DB::table('follows')
                    ->where('id', $follow->id)
                    ->delete();

                DB::commit();

                return response()->json([
                    'status' => true,
                    'message' => $follow->follow_status === 'pending'
                        ? 'Follow request cancelled.'
                        : 'Unfollowed successfully.',
                    'follow_status' => 'none'
                ]);
            }

            /**
             * They already asked me: connecting back accepts their request (no second, duplicate row)
             */
            $incoming = DB::table('follows')
                ->where('follower_code', $code)
                ->where('following_code', $followerCode)
                ->first();

            if ($incoming) {
                if ($incoming->follow_status === 'pending') {
                    DB::table('follows')->where('id', $incoming->id)
                        ->update(['follow_status' => 'accepted', 'created_at' => now(), 'updated_at' => now()]);
                }
                DB::commit();

                return response()->json([
                    'status' => true,
                    'message' => 'You are now connected.',
                    'follow_status' => 'accepted',
                    'follow_id' => $incoming->id
                ]);
            }

            /**
             * Check connection limit
             */
            $connection = SharedRoutine::canAddConnection($followerCode);
            if (!$connection['status']) {
                DB::rollBack();
                return response()->json([
                    'status' => false,
                    'message' => $connection['message'],
                    'current_connections' => $connection['current'],
                    'connection_limit' => $connection['limit']
                ], 422);
            }

            /**
             * Create follow request
             */
            $newId = DB::table('follows')->insertGetId([
                'follower_code' => $followerCode,
                'following_code' => $code,
                'follow_status' => 'pending',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Follow request sent.',
                'follow_status' => 'pending',
                'follow_id' => $newId,
                'current_connections' => $connection['current'] + 1,
                'connection_limit' => $connection['limit']
            ]);
        } catch (\Exception $e) {

            DB::rollBack();

            return response()->json([
                'status' => false,
                'message' => 'Operation failed.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    // public function update(Request $request, string $id)
    // {
    //     $user = Auth::user();
    //     $followerCode = $user->code;

    //     // Cannot follow yourself
    //     if ($id == $followerCode) {
    //         return response()->json([
    //             'status' => false,
    //             'message' => 'You cannot follow yourself.'
    //         ], 400);
    //     }

    //     DB::beginTransaction();

    //     try {

    //         // Check if already following
    //         $followExists = DB::table('follows')
    //             ->where('follower_code', $followerCode)
    //             ->where('following_code', $id)
    //             ->exists();

    //         if ($followExists) {

    //             // UNFOLLOW
    //             DB::table('follows')
    //                 ->where('follower_code', $followerCode)
    //                 ->where('following_code', $id)
    //                 ->delete();

    //             DB::commit();

    //             return response()->json([
    //                 'status' => true,
    //                 'message' => 'Unfollowed successfully.',
    //                 'follow_status' => 'not_following'
    //             ]);
    //         }

    //         // CHECK CONNECTION LIMIT
    //       $connection = SharedRoutine::canAddConnection($followerCode);
    //         if (!$connection['status']) {

    //             DB::rollBack();

    //             return response()->json([
    //                 'status' => false,
    //                 'message' => $connection['message'],
    //                 'current_connections' => $connection['current'],
    //                 'connection_limit' => $connection['limit']
    //             ], 204);
    //         }

    //         // FOLLOW
    //         DB::table('follows')->insert([
    //             'follower_code' => $followerCode,
    //             'following_code' => $id,
    //             'follow_status' => 'pending',
    //             'created_at' => now(),
    //             'updated_at' => now(),
    //         ]);

    //         DB::commit();

    //         return response()->json([
    //             'status' => true,
    //             'message' => 'Follow request sent.',
    //             'follow_status' => 'pending',
    //             'current_connections' => $connection['current'] + 1,
    //             'connection_limit' => $connection['limit']
    //         ]);
    //     } catch (\Exception $e) {

    //         DB::rollBack();

    //         return response()->json([
    //             'status' => false,
    //             'message' => 'Operation failed.',
    //             'error' => $e->getMessage()
    //         ], 500);
    //     }
    // }

    public function updatexx(Request $request, string $id)
    {
        $followerCode = Auth::user()->code;

        if ($id === $followerCode) {
            return response()->json([
                'status' => false,
                'message' => 'You cannot follow yourself.'
            ], 400);
        }

        DB::beginTransaction();

        try {
            $followExists = DB::table('follows')
                ->where('follower_code', $followerCode)
                ->where('following_code', $id)
                ->exists();

            if ($followExists) {
                // Unfollow (delete record)
                DB::table('follows')
                    ->where('follower_code', $followerCode)
                    ->where('following_code', $id)
                    ->delete();

                $message = 'Unfollowed successfully.';
                $followStatus = 'not_following';
            } else {
                // Follow (insert record)
                DB::table('follows')->insert([
                    'follower_code' => $followerCode,
                    'following_code' => $id,
                    'follow_status' => 'pending',
                    'created_at' => now(),
                ]);

                $message = 'Follow request sent.';
                $followStatus = 'pending';
            }

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => $message,
                'follow_status' => $followStatus
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'status' => false,
                'message' => 'Operation failed.',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function destroy(string $id)
    {
        //
    }
}
