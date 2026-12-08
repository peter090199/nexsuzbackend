<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Feed sharing: the post page, Share to Feed (repost), Save post, the public view and the link-preview page.
 * Only InnoDB tables are written (posts, follows, users, post_saves); rolled back after each test.
 */
class PostSharingApiTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;
    private User $friend;
    private User $stranger;
    private array $post = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->owner = $this->makeUser('Olive');
        $this->friend = $this->makeUser('Frank');
        $this->stranger = $this->makeUser('Sam');
        DB::table('follows')->insert(['follower_code' => $this->friend->code, 'following_code' => $this->owner->code, 'follow_status' => 'accepted']);

        $this->as($this->owner);
        foreach (['public' => 1, 'friends' => 2, 'private' => 0] as $name => $status) {
            $this->postJson('/api/savePost', ['caption' => "Share test $name", 'status' => $status])->assertOk();
            $this->post[$name] = DB::table('posts')->where('code', $this->owner->code)->where('caption', "Share test $name")->first();
        }
    }

    private function makeUser(string $name): User
    {
        static $next = 870000;
        $code = $next += random_int(1, 40);

        return User::forceCreate([
            'fname' => $name, 'lname' => 'Sharer', 'fullname' => "$name Sharer", 'role_code' => 'DEF-USERS',
            'email' => strtolower($name) . $code . '@example.test', 'password' => bcrypt('secret-pass'),
            'status' => 'A', 'code' => $code, 'coverphoto' => '',
        ]);
    }

    private function as(User $user): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);
    }

    private function repost(string $uuid, array $body = ['status' => 1])
    {
        return $this->postJson("/api/posts/$uuid/repost", $body);
    }

    // ---------------------------------------------------------------- the post page

    public function test_the_post_page_respects_privacy(): void
    {
        $this->as($this->stranger);
        $this->getJson('/api/posts/' . $this->post['public']->posts_uuid)->assertOk()->assertJsonPath('data.caption', 'Share test public');
        $this->getJson('/api/posts/' . $this->post['friends']->posts_uuid)->assertNotFound();
        $this->getJson('/api/posts/' . $this->post['private']->posts_uuid)->assertNotFound();

        $this->as($this->friend);
        $this->getJson('/api/posts/' . $this->post['friends']->posts_uuid)->assertOk()->assertJsonPath('data.can_share', false);
        $this->getJson('/api/posts/' . $this->post['private']->posts_uuid)->assertNotFound();

        $this->as($this->owner);
        $this->getJson('/api/posts/' . $this->post['private']->posts_uuid)->assertOk()->assertJsonPath('data.is_owner', true);
    }

    public function test_signed_out_visitors_only_get_public_posts(): void
    {
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/public/posts/' . $this->post['public']->posts_uuid)->assertOk()
            ->assertJsonPath('data.fullname', 'Olive Sharer')->assertJsonMissingPath('data.is_owner');
        $this->getJson('/api/public/posts/' . $this->post['friends']->posts_uuid)->assertNotFound();
        $this->getJson('/api/public/posts/' . $this->post['private']->posts_uuid)->assertNotFound();
        $this->getJson('/api/posts/' . $this->post['public']->posts_uuid)->assertUnauthorized();
    }

    // ---------------------------------------------------------------- repost

    public function test_a_repost_references_the_original_without_copying_it(): void
    {
        $this->as($this->friend);
        $res = $this->repost($this->post['public']->posts_uuid, ['caption' => 'Worth reading', 'status' => 1])->assertCreated();

        $row = DB::table('posts')->where('posts_uuid', $res->json('data.posts_uuid'))->first();
        $this->assertSame((int) $this->post['public']->id, (int) $row->shared_post_id);
        $this->assertSame(1, (int) $row->is_repost);
        $this->assertSame('Worth reading', $row->caption);
        $this->assertSame(0, DB::table('attachmentposts')->where('posts_uuid', $row->posts_uuid)->count());

        $res->assertJsonPath('data.is_repost', true)->assertJsonPath('data.shared.available', true)
            ->assertJsonPath('data.shared.caption', 'Share test public')->assertJsonPath('data.shared.fullname', 'Olive Sharer')
            ->assertJsonPath('data.shares_count', 1);
    }

    public function test_only_public_posts_can_be_reposted(): void
    {
        $this->as($this->friend);
        $this->repost($this->post['friends']->posts_uuid)->assertForbidden();
        $this->repost($this->post['private']->posts_uuid)->assertNotFound();
        $this->repost($this->post['public']->posts_uuid, ['status' => 7])->assertStatus(422);
        $this->assertSame(0, DB::table('posts')->where('code', $this->friend->code)->count());
    }

    public function test_sharing_a_repost_shares_the_original_and_double_submits_are_one_share(): void
    {
        $this->as($this->friend);
        $first = $this->repost($this->post['public']->posts_uuid)->assertCreated()->json('data.posts_uuid');
        $this->repost($this->post['public']->posts_uuid)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertSame(1, DB::table('posts')->where('code', $this->friend->code)->count());

        $this->as($this->stranger);
        $second = $this->repost($first)->assertCreated()->json('data.posts_uuid');
        $this->assertSame((int) $this->post['public']->id, (int) DB::table('posts')->where('posts_uuid', $second)->value('shared_post_id'));
    }

    public function test_the_original_is_hidden_inside_a_repost_when_it_becomes_private_or_is_deleted(): void
    {
        $this->as($this->friend);
        $uuid = $this->repost($this->post['public']->posts_uuid)->json('data.posts_uuid');

        DB::table('posts')->where('id', $this->post['public']->id)->update(['status' => 0]);
        $this->as($this->stranger);
        $this->getJson("/api/posts/$uuid")->assertOk()->assertJsonPath('data.shared.available', false)
            ->assertJsonMissingPath('data.shared.caption')->assertJsonPath('data.can_share', false);

        $this->as($this->owner);
        DB::table('posts')->where('id', $this->post['public']->id)->delete();
        $this->as($this->friend);
        $this->getJson("/api/posts/$uuid")->assertOk()->assertJsonPath('data.shared.available', false);
        $this->assertNull(DB::table('posts')->where('posts_uuid', $uuid)->value('shared_post_id'));
    }

    public function test_only_the_sharer_edits_a_repost(): void
    {
        $this->as($this->friend);
        $uuid = $this->repost($this->post['public']->posts_uuid)->json('data.posts_uuid');
        $this->putJson("/api/posts/$uuid/repost", ['caption' => 'Changed', 'status' => 2])->assertOk()->assertJsonPath('data.caption', 'Changed');

        $this->as($this->owner);   // a friend of the sharer may see it, but it is not theirs
        $this->putJson("/api/posts/$uuid/repost", ['caption' => 'Hijack', 'status' => 1])->assertForbidden();
        $this->putJson('/api/posts/' . $this->post['public']->posts_uuid . '/repost', ['status' => 1])->assertForbidden();
    }

    public function test_the_feed_shows_reposts_with_the_original_and_share_counts(): void
    {
        $this->as($this->friend);
        $uuid = $this->repost($this->post['public']->posts_uuid, ['caption' => 'Look', 'status' => 1])->json('data.posts_uuid');

        $feed = collect($this->getJson('/api/posts/followed')->assertOk()->json('data'))->keyBy('posts_uuid');
        $this->assertTrue($feed[$uuid]['is_repost']);
        $this->assertSame($this->post['public']->posts_uuid, $feed[$uuid]['shared']['posts_uuid']);
        $this->assertSame(1, $feed[$this->post['public']->posts_uuid]['shares_count']);
        $this->assertTrue($feed[$this->post['public']->posts_uuid]['can_share']);
        $this->assertFalse($feed[$this->post['friends']->posts_uuid]['can_share']);
        $this->assertStringEndsWith('/posts/' . $uuid, $feed[$uuid]['permalink']);
    }

    // ---------------------------------------------------------------- save

    public function test_save_and_unsave_are_idempotent_and_private_to_viewers(): void
    {
        $this->as($this->friend);
        $uuid = $this->post['friends']->posts_uuid;
        $this->postJson("/api/posts/$uuid/save")->assertOk()->assertJsonPath('saved', true);
        $this->postJson("/api/posts/$uuid/save")->assertOk();
        $this->assertSame(1, DB::table('post_saves')->where('code', $this->friend->code)->count());
        $this->getJson('/api/posts/saved')->assertOk()->assertJsonPath('data.0.posts_uuid', $uuid)->assertJsonPath('data.0.saved', true);

        $this->deleteJson("/api/posts/$uuid/save")->assertOk()->assertJsonPath('saved', false);
        $this->assertSame(0, DB::table('post_saves')->where('code', $this->friend->code)->count());

        $this->as($this->stranger);
        $this->postJson("/api/posts/$uuid/save")->assertNotFound();
    }

    // ---------------------------------------------------------------- link previews

    public function test_link_preview_page_shows_public_posts_only_and_people_are_redirected(): void
    {
        $this->app['auth']->forgetGuards();
        $this->get('/p/' . $this->post['public']->posts_uuid, ['User-Agent' => 'Mozilla/5.0 Chrome'])
            ->assertRedirect(rtrim(config('app.frontend_url'), '/') . '/posts/' . $this->post['public']->posts_uuid);

        $bot = ['User-Agent' => 'facebookexternalhit/1.1'];
        $this->get('/p/' . $this->post['public']->posts_uuid, $bot)->assertOk()
            ->assertSee('property="og:title"', false)->assertSee('Share test public', false);
        $this->get('/p/' . $this->post['private']->posts_uuid, $bot)->assertOk()->assertDontSee('Share test private', false);
        $this->get('/p/' . $this->post['friends']->posts_uuid, $bot)->assertOk()->assertDontSee('Share test friends', false);
    }

    public function test_link_preview_has_every_open_graph_tag_and_points_at_itself(): void
    {
        $this->app['auth']->forgetGuards();
        $uuid = $this->post['public']->posts_uuid;
        $html = $this->get('/p/' . $uuid, ['User-Agent' => 'facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)'])
            ->assertOk()->getContent();

        $og = [];
        preg_match_all('/<meta property="og:([a-z:_]+)" content="([^"]*)"/', $html, $m, PREG_SET_ORDER);
        foreach ($m as $row) { $og[$row[1]] = html_entity_decode($row[2]); }

        // og:url is this preview page (Facebook re-reads the og:url page; the app's own page has no tags)
        $this->assertSame(rtrim(config('app.url'), '/') . '/p/' . $uuid, $og['url'] ?? null);
        $this->assertSame('article', $og['type'] ?? null);
        $this->assertStringContainsString('Olive Sharer', $og['title'] ?? '');
        $this->assertSame('Share test public', $og['description'] ?? null);
        // a post without a photo still gets a picture (the logo), as a full address
        $this->assertMatchesRegularExpression('#^https?://#', $og['image'] ?? '');

        // Meta's newer crawler is a bot too; a hidden post shows nothing of its own, but still a valid preview
        $hidden = $this->get('/p/' . $this->post['private']->posts_uuid, ['User-Agent' => 'meta-externalagent/1.1'])->assertOk();
        $hidden->assertDontSee('Share test private', false)->assertDontSee('Olive', false)->assertSee('property="og:image"', false);
    }
}
