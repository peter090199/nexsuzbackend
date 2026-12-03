<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Public job board (GET public/jobs, GET public/jobs/{slug}) and the job seeker application flow
 * (POST jobs/{transNo}/apply, GET individual/applications). Rolled-back transactions, fake private disk.
 */
class PublicJobBoardTest extends TestCase
{
    use DatabaseTransactions;

    private User $seeker;
    private User $other;
    private User $client;
    private User $master;
    private int $base;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        static $next = 940000;
        $this->base = $next += random_int(10, 50);
        $roles = ['seeker' => 'DEF-USERS', 'other' => 'DEF-USERS', 'client' => 'DEF-CLIENT', 'master' => 'DEF-MASTERADMIN'];
        $i = 0;
        foreach ($roles as $k => $role) {
            $code = $this->base + $i++;
            $this->$k = User::forceCreate(['fname' => $k, 'lname' => 'T', 'fullname' => "$k T", 'role_code' => $role, 'email' => "$k$code@example.test",
                'password' => bcrypt('pw'), 'status' => 'A', 'code' => $code, 'coverphoto' => '']);
        }
    }

    private function as(User $u): void { $this->app['auth']->forgetGuards(); Sanctum::actingAs(User::find($u->id)); }

    private function job(string $n, array $over = []): string
    {
        $transNo = "ZQ-{$this->base}-{$n}";
        DB::table('jobposting')->insert($over + [
            'transNo' => $transNo, 'code' => $this->client->code, 'role_code' => 'DEF-CLIENT', 'job_name' => "Zq Unique Board Job $n",
            'job_position' => 'Dev', 'job_description' => 'Build things', 'job_about' => 'About', 'qualification' => 'Skills',
            'work_type' => 'Remote', 'employment_type' => 'Full-time', 'company' => 'Zq Corp', 'location' => 'Zqville',
            'fullname' => 'Private Poster Name', 'recordstatus' => 'active', 'allow_cv' => 0, 'min_pass_score' => 80, 'auto_screen' => 0,
            'application_deadline' => now()->addDays(10)->toDateString(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $transNo;
    }

    private function apply(string $transNo, array $extra = [])
    {
        return $this->post("/api/jobs/{$transNo}/apply", $extra + [
            'email' => 'me@example.test', 'country_code' => '+63', 'phone_number' => '9171234567',
        ], ['Accept' => 'application/json']);
    }

    // ------------------------------------------------------------------ public list and details

    public function test_guests_see_only_published_open_jobs(): void
    {
        $open = $this->job('open');
        $draft = $this->job('draft', ['recordstatus' => 'draft']);
        $expired = $this->job('expired', ['application_deadline' => now()->subDay()->toDateString()]);
        $deleted = $this->job('deleted', ['recordstatus' => 'inactive']);

        $listed = collect($this->getJson('/api/public/jobs?q=Zq+Unique+Board&per_page=50')->assertOk()->json('data.data'))->pluck('transNo');

        $this->assertTrue($listed->contains($open));
        foreach ([$draft, $expired, $deleted] as $hidden) { $this->assertFalse($listed->contains($hidden)); }
    }

    public function test_search_and_filters(): void
    {
        $a = $this->job('a', ['location' => 'Zq North', 'employment_type' => 'Part-time', 'max_salary' => 5000]);
        $b = $this->job('b', ['location' => 'Zq South', 'employment_type' => 'Full-time', 'max_salary' => 90000]);

        $ids = fn ($qs) => collect($this->getJson('/api/public/jobs?q=Zq+Unique+Board&per_page=50&' . $qs)->assertOk()->json('data.data'))->pluck('transNo');

        $this->assertEquals([$a], $ids('location=North')->values()->all());
        $this->assertEquals([$b], $ids('employment_type=Full-time')->values()->all());
        $this->assertEquals([$b], $ids('min_salary=10000')->values()->all());
        $this->getJson('/api/public/jobs?per_page=1000')->assertOk()->assertJsonPath('data.per_page', 50);
    }

    public function test_details_by_slug_without_private_data(): void
    {
        $t = $this->job('d');
        $slug = strtolower("zq-unique-board-job-d-{$t}");

        $res = $this->getJson("/api/public/jobs/{$slug}")->assertOk()
            ->assertJsonPath('data.transNo', $t)
            ->assertJsonPath('data.slug', $slug)
            ->assertJsonPath('data.company_info.name', 'Zq Corp');

        $data = $res->json('data');
        foreach (['code', 'fullname', 'role_code', 'min_pass_score', 'auto_screen', 'application_limit', 'template_id'] as $private) {
            $this->assertArrayNotHasKey($private, $data);
        }
        $this->assertStringNotContainsString('Private Poster Name', $res->getContent());

        // an old title in the link still finds the job, and the response gives the current slug
        $this->getJson('/api/public/jobs/some-old-title-' . strtolower($t))->assertOk()->assertJsonPath('data.slug', $slug);
    }

    public function test_draft_and_expired_details_are_not_found(): void
    {
        $draft = $this->job('x', ['recordstatus' => 'draft']);
        $expired = $this->job('y', ['application_deadline' => now()->subDay()->toDateString()]);

        $this->getJson('/api/public/jobs/' . strtolower($draft))->assertNotFound();
        $this->getJson('/api/public/jobs/' . strtolower($expired))->assertNotFound();
        $this->getJson('/api/public/jobs/no-such-job-zz-0')->assertNotFound();
        $this->getJson('/api/public/jobs/' . urlencode('bad slug!'))->assertNotFound();
    }

    // ------------------------------------------------------------------ applying

    public function test_guests_cannot_apply(): void
    {
        $t = $this->job('g');
        $this->postJson("/api/jobs/{$t}/apply", [])->assertUnauthorized();
    }

    public function test_employers_and_admins_cannot_apply(): void
    {
        $t = $this->job('e', ['code' => $this->master->code]);
        foreach ([$this->client, $this->master] as $u) {
            $this->as($u);
            $this->apply($t)->assertStatus(403);
        }
        $this->assertSame(0, DB::table('applied_jobs')->where('transNo', $t)->count());
    }

    public function test_job_seeker_applies_once_with_reference_and_cover_letter(): void
    {
        $t = $this->job('s');
        $this->as($this->seeker);

        $res = $this->apply($t, ['cover_letter' => 'Hello, I am interested.'])->assertStatus(201)
            ->assertJsonPath('success', true)->assertJsonPath('application.status', 'applied_active');
        $this->assertMatchesRegularExpression('/^APP-\d{6,}$/', $res->json('application.reference'));
        $this->assertNotNull($res->json('application.applied_at'));

        $row = DB::table('applied_jobs')->where('transNo', $t)->where('code', $this->seeker->code)->first();
        $this->assertSame('Hello, I am interested.', $row->cover_letter);
        $this->assertSame('Zq Unique Board Job s', $row->job_name);

        $this->apply($t)->assertStatus(409);
        $this->assertSame(1, DB::table('applied_jobs')->where('transNo', $t)->where('code', $this->seeker->code)->count());
    }

    public function test_database_rejects_a_duplicate_application(): void
    {
        $t = $this->job('u');
        $row = ['transNo' => $t, 'job_name' => 'x', 'email' => 'a@b.c', 'country_code' => '63', 'phone_number' => '1234',
            'code' => (string) $this->seeker->code, 'role_code' => 'DEF-USERS', 'fullname' => 'x'];
        DB::table('applied_jobs')->insert($row);

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('applied_jobs')->insert($row);
    }

    public function test_expired_and_draft_jobs_refuse_applications(): void
    {
        $expired = $this->job('ex', ['application_deadline' => now()->subDay()->toDateString()]);
        $draft = $this->job('dr', ['recordstatus' => 'draft']);
        $this->as($this->seeker);

        $this->apply($expired)->assertStatus(409);
        $this->apply($draft)->assertStatus(404);
        $this->assertSame(0, DB::table('applied_jobs')->whereIn('transNo', [$expired, $draft])->count());
    }

    public function test_cv_upload_must_be_a_pdf(): void
    {
        $t = $this->job('cv', ['allow_cv' => 1]);
        $this->as($this->seeker);

        $this->apply($t, ['resume_pdf' => UploadedFile::fake()->create('cv.exe', 10, 'application/octet-stream')])->assertStatus(422);
        $this->apply($t, ['resume_pdf' => UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf')])->assertStatus(201);
    }

    // ------------------------------------------------------------------ public company / recruiter page

    public function test_guests_open_the_recruiter_company_page_from_a_job(): void
    {
        DB::table('resources')->insert(['code' => $this->client->code, 'fname' => 'C', 'lname' => 'T', 'fullname' => 'client T',
            'email' => 'secret-contact@example.test', 'contact_no' => '+63 999 000 1111', 'company' => 'Zq Corp', 'industry' => 'Software',
            'companywebsite' => 'zq.example', 'role_code' => 'DEF-CLIENT', 'created_at' => now(), 'updated_at' => now()]);
        $t = $this->job('co');
        $this->job('draftco', ['recordstatus' => 'draft']);

        $key = $this->getJson('/api/public/jobs/' . strtolower($t))->assertOk()->json('data.company_info.key');
        $this->assertNotNull($key);
        $this->assertStringNotContainsString((string) $this->client->code, $key);

        $res = $this->getJson("/api/public/recruiters/{$key}")->assertOk()
            ->assertJsonPath('data.name', 'Zq Corp')
            ->assertJsonPath('data.industry', 'Software')
            ->assertJsonPath('data.website', 'https://zq.example')
            ->assertJsonPath('data.recruiter', null);          // profile not opened to visitors
        $this->assertEquals([$t], collect($res->json('data.jobs'))->pluck('transNo')->all());   // open jobs only
        foreach (['secret-contact@example.test', '999 000 1111', 'Private Poster Name', '"code"'] as $private) {
            $this->assertStringNotContainsString($private, $res->getContent());
        }

        // any other key, a guessed one, or the bare account code: not found
        $this->getJson('/api/public/recruiters/zq-corp-000000000000')->assertNotFound();
        $this->getJson('/api/public/recruiters/' . $this->client->code)->assertNotFound();
    }

    public function test_recruiter_page_disappears_without_open_jobs(): void
    {
        $t = $this->job('gone');
        $key = $this->getJson('/api/public/jobs/' . strtolower($t))->assertOk()->json('data.company_info.key');
        DB::table('jobposting')->where('transNo', $t)->update(['recordstatus' => 'inactive']);

        $this->getJson("/api/public/recruiters/{$key}")->assertNotFound();
    }

    // ------------------------------------------------------------------ history

    public function test_application_history_is_private_to_its_owner(): void
    {
        $t = $this->job('h');
        $this->as($this->seeker);
        $this->apply($t)->assertStatus(201);

        $mine = collect($this->getJson('/api/individual/applications')->assertOk()->json('data'));
        $this->assertTrue($mine->pluck('trans_no')->contains($t));

        $this->as($this->other);
        $this->assertFalse(collect($this->getJson('/api/individual/applications')->assertOk()->json('data'))->pluck('trans_no')->contains($t));

        $this->as($this->client);
        $this->getJson('/api/individual/applications')->assertStatus(403);
    }
}
