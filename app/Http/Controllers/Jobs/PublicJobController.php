<?php

namespace App\Http\Controllers\Jobs;

use App\Http\Controllers\Controller;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * PUBLIC job board: GET public/jobs and GET public/jobs/{slug}. No sign-in.
 *
 * Only jobs that are published (recordstatus = active) and still open (no deadline, or a deadline today or later)
 * are ever returned. Drafts, closed, expired and deleted jobs do not exist as far as these endpoints are concerned.
 *
 * Only what a job advert shows is returned. Never: the poster's account code or personal name, role, screening
 * settings (pass mark, auto screening, application limit), correct answers, template ids or anything about applicants.
 *
 * The slug is "<title>-<transNo>", e.g. "senior-full-stack-developer-tr-000007". The transNo part is what identifies
 * the job, so a link keeps working when the title is edited; the response carries the current slug so the page can
 * show the canonical address.
 */
class PublicJobController extends Controller
{
    /** columns a public visitor may see */
    private const PUBLIC_COLUMNS = [
        'job_id', 'transNo', 'job_name', 'job_position', 'company', 'job_image', 'location', 'work_type',
        'employment_type', 'experience_level', 'education', 'vacancies', 'currency', 'min_salary', 'max_salary',
        'salary_period', 'job_about', 'job_description', 'qualification', 'preferred_qualifications', 'required_skills',
        'benefits', 'application_deadline', 'allow_cv', 'application_limit', 'created_at', 'updated_at',
    ];

    /** the list cards need less */
    private const LIST_COLUMNS = [
        'job_id', 'transNo', 'job_name', 'job_position', 'company', 'job_image', 'location', 'work_type',
        'employment_type', 'experience_level', 'currency', 'min_salary', 'max_salary', 'salary_period',
        'application_deadline', 'created_at',
    ];

    public static function slugFor(?string $jobName, string $transNo): string
    {
        $title = Str::slug((string) $jobName);
        $id = Str::slug($transNo);

        return $title !== '' ? "{$title}-{$id}" : $id;
    }

    /** published and still open */
    public static function openJobs(): Builder
    {
        return DB::table('jobposting')
            ->where('recordstatus', 'active')
            ->where(fn ($q) => $q->whereNull('application_deadline')
                ->orWhereDate('application_deadline', '>=', now()->toDateString()));
    }

    /** GET public/jobs?q=&location=&employment_type=&work_type=&experience_level=&min_salary=&posted=&page=&per_page= */
    public function index(Request $request)
    {
        $v = $request->validate([
            'q' => 'nullable|string|max:100',
            'location' => 'nullable|string|max:100',
            'employment_type' => 'nullable|string|max:30',
            'work_type' => 'nullable|string|max:50',
            'experience_level' => 'nullable|string|max:40',
            'min_salary' => 'nullable|numeric|min:0',
            'posted' => 'nullable|integer|in:1,3,7,14,30',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer',
        ]);
        $perPage = max(1, min(50, (int) ($v['per_page'] ?? 12)));

        $query = self::openJobs()->select(self::LIST_COLUMNS);

        if (!empty($v['q'])) {
            $like = '%' . $this->escapeLike(trim($v['q'])) . '%';
            $query->where(fn ($q) => $q->where('job_name', 'like', $like)
                ->orWhere('job_position', 'like', $like)
                ->orWhere('company', 'like', $like)
                ->orWhere('required_skills', 'like', $like)
                ->orWhere('job_about', 'like', $like));
        }
        if (!empty($v['location'])) {
            $query->where('location', 'like', '%' . $this->escapeLike(trim($v['location'])) . '%');
        }
        foreach (['employment_type', 'work_type', 'experience_level'] as $col) {
            if (!empty($v[$col])) { $query->where($col, $v[$col]); }
        }
        if (isset($v['min_salary']) && $v['min_salary'] !== null && (float) $v['min_salary'] > 0) {
            $query->whereRaw('COALESCE(max_salary, min_salary) >= ?', [(float) $v['min_salary']]);
        }
        if (!empty($v['posted'])) {
            $query->where('created_at', '>=', now()->subDays((int) $v['posted']));
        }

        $jobs = $query->orderByDesc('created_at')->orderByDesc('job_id')->paginate($perPage)->withQueryString();
        $jobs->getCollection()->transform(fn ($j) => $this->card($j));

        return response()->json(['success' => true, 'data' => $jobs, 'filters' => $this->facets()]);
    }

    /** GET public/jobs/{slug} */
    public function show(string $slug)
    {
        $slug = Str::lower(trim($slug));
        if ($slug === '' || strlen($slug) > 300 || !preg_match('/^[a-z0-9-]+$/', $slug)) {
            return $this->notFound();
        }

        // every "-"-separated tail of the slug is a candidate transNo; the longest match wins (transNo is case-insensitive)
        $parts = explode('-', $slug);
        $candidates = [];
        for ($i = 0; $i < count($parts); $i++) {
            $candidates[] = implode('-', array_slice($parts, $i));
        }

        $job = self::openJobs()->whereIn('transNo', $candidates)->select(self::PUBLIC_COLUMNS)->get()
            ->sortByDesc(fn ($j) => strlen($j->transNo))->first();
        if (!$job) {
            return $this->notFound();
        }

        $applications = $job->application_limit ? DB::table('applied_jobs')->where('transNo', $job->transNo)->count() : 0;
        $full = $job->application_limit && $applications >= $job->application_limit;

        $owner = DB::table('jobposting')->where('transNo', $job->transNo)->value('code');
        $companyOpenJobs = $owner === null ? 1 : self::openJobs()->where('code', $owner)->count();

        $data = $this->detail($job);
        $data['accepting_applications'] = !$full;
        $data['closed_reason'] = $full ? 'This job has reached its application limit.' : null;
        $data['questions_count'] = DB::table('applied_questions')->where('transNo', $job->transNo)->count();
        $data['company_info'] = [
            'name' => $job->company,
            'logo' => $data['job_image'],
            'location' => $job->location,
            'open_jobs' => $companyOpenJobs,
            // the public company page (GET public/recruiters/{key}); never the account code itself
            'key' => $owner === null ? null : self::recruiterKey($owner, $job->company),
        ];

        return response()->json([
            'success' => true,
            'data' => $data,
            'related' => $this->related($job, $owner),
        ]);
    }

    /**
     * "<company>-<12 hex>": the hex part is an HMAC of the recruiter's account code with the app key, so the page address
     * never reveals the code and can't be guessed or counted through. The name part is only for people reading the link.
     */
    public static function recruiterKey($code, ?string $company): string
    {
        $name = Str::slug((string) $company) ?: 'company';

        return $name . '-' . self::recruiterHash($code);
    }

    private static function recruiterHash($code): string
    {
        return substr(hash_hmac('sha256', 'recruiter:' . $code, (string) config('app.key')), 0, 12);
    }

    /**
     * GET public/recruiters/{key}: a recruiter's public company page.
     *
     * Only recruiters with at least one published, still-open job have one. It shows business information
     * (company, industry, website, about, location, open jobs) and never an email address, phone number,
     * applicant data or screening settings. The recruiter's own profile is linked only when they opted in to
     * logged-out visitors (the same rule as /p/:code). Administrator accounts show only what their job adverts say.
     */
    public function recruiter(string $key)
    {
        if (!preg_match('/^(?:[a-z0-9-]*-)?([a-f0-9]{12})$/', Str::lower($key), $m)) {
            return $this->recruiterNotFound();
        }

        $code = self::openJobs()->distinct()->pluck('code')
            ->first(fn ($c) => hash_equals(self::recruiterHash($c), $m[1]));
        if ($code === null) {
            return $this->recruiterNotFound();
        }

        $user = DB::table('users')->where('code', $code)->first(['code', 'fullname', 'role_code', 'status']);
        if ($user && $user->status !== 'A') {
            return $this->recruiterNotFound();
        }
        $isAdmin = !$user || in_array($user->role_code, \App\Helpers\PostVisibility::ADMIN_ROLES, true);

        $jobs = self::openJobs()->where('code', $code)->select(self::LIST_COLUMNS)
            ->orderByDesc('created_at')->orderByDesc('job_id')->limit(50)->get();
        $latest = $jobs->first();

        $res = $isAdmin ? null : DB::table('resources')->where('code', $code)->first(['company', 'industry', 'companywebsite', 'current_location']);
        $prof = $isAdmin ? null : DB::table('userprofiles')->where('code', $code)->first(['photo_pic', 'summary', 'current_location']);

        $name = ($res->company ?? null) ?: ($latest->company ?? null) ?: 'Company';
        $website = $res->companywebsite ?? null;
        if ($website && !preg_match('#^https?://#i', $website)) { $website = 'https://' . $website; }
        if ($website && !filter_var($website, FILTER_VALIDATE_URL)) { $website = null; }

        $profileOpen = !$isAdmin && \App\Helpers\ProfilePrivacy::openToVisitors($code);

        return response()->json(['success' => true, 'data' => [
            'key' => self::recruiterKey($code, $name),
            'name' => $name,
            'logo' => $this->imageUrl(($prof->photo_pic ?? null) ?: ($latest->job_image ?? null)),
            'industry' => $res->industry ?? null,
            'website' => $website,
            'about' => $prof->summary ?? null,
            'location' => ($prof->current_location ?? null) ?: ($res->current_location ?? null) ?: ($latest->location ?? null),
            'open_jobs' => $jobs->count(),
            'jobs' => $jobs->map(fn ($j) => $this->card($j))->values(),
            // the person behind the account, only with their consent to logged-out visitors
            'recruiter' => $profileOpen ? ['name' => $user->fullname, 'profile_code' => (string) $code] : null,
        ]]);
    }

    private function recruiterNotFound()
    {
        return response()->json(['success' => false, 'message' => 'This company page is not available.'], 404);
    }

    // ---------------------------------------------------------------------------------------------------------------

    private function card(object $j): array
    {
        return [
            'job_id' => (int) $j->job_id,
            'transNo' => $j->transNo,
            'slug' => self::slugFor($j->job_name, $j->transNo),
            'job_name' => $j->job_name,
            'job_position' => $j->job_position,
            'company' => $j->company,
            'job_image' => $this->imageUrl($j->job_image),
            'location' => $j->location,
            'work_type' => $j->work_type,
            'employment_type' => $j->employment_type,
            'experience_level' => $j->experience_level,
            'currency' => $j->currency,
            'min_salary' => $j->min_salary !== null ? (float) $j->min_salary : null,
            'max_salary' => $j->max_salary !== null ? (float) $j->max_salary : null,
            'salary_period' => $j->salary_period,
            'application_deadline' => $j->application_deadline,
            'created_at' => $j->created_at,
        ];
    }

    private function detail(object $j): array
    {
        return $this->card($j) + [
            'education' => $j->education,
            'vacancies' => $j->vacancies !== null ? (int) $j->vacancies : null,
            'job_about' => $j->job_about,
            'job_description' => $j->job_description,
            'qualification' => $j->qualification,
            'preferred_qualifications' => $j->preferred_qualifications,
            'required_skills' => $j->required_skills ? (array_values(array_filter((array) json_decode($j->required_skills, true), 'is_string'))) : [],
            'benefits' => $j->benefits,
            'allow_cv' => $j->allow_cv === null ? true : (bool) $j->allow_cv,
            'updated_at' => $j->updated_at,
        ];
    }

    /** up to 6 other open jobs: same company or same position / employment type first */
    private function related(object $job, $owner): array
    {
        $rows = self::openJobs()->select(array_merge(self::LIST_COLUMNS, ['code']))
            ->where('transNo', '!=', $job->transNo)
            ->where(function ($q) use ($job, $owner) {
                if ($owner !== null) { $q->orWhere('code', $owner); }
                if ($job->job_position) { $q->orWhere('job_position', $job->job_position); }
                if ($job->employment_type) { $q->orWhere('employment_type', $job->employment_type); }
                if ($job->work_type) { $q->orWhere('work_type', $job->work_type); }
            })
            ->orderByDesc('created_at')->limit(6)->get();

        if ($rows->count() < 3) {   // a small board: fill up with the newest open jobs
            $more = self::openJobs()->select(array_merge(self::LIST_COLUMNS, ['code']))
                ->where('transNo', '!=', $job->transNo)->whereNotIn('transNo', $rows->pluck('transNo'))
                ->orderByDesc('created_at')->limit(6 - $rows->count())->get();
            $rows = $rows->concat($more);
        }

        return $rows->map(fn ($j) => $this->card($j))->values()->all();
    }

    /** distinct values that open jobs actually use, for the filter menus */
    private function facets(): array
    {
        $out = [];
        foreach (['employment_type', 'work_type', 'experience_level'] as $col) {
            $out[$col] = self::openJobs()->whereNotNull($col)->where($col, '!=', '')
                ->distinct()->orderBy($col)->pluck($col)->values()->all();
        }

        return $out;
    }

    private function notFound()
    {
        return response()->json(['success' => false, 'message' => 'This job is no longer available.'], 404);
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /** the shared public-media rule (App\Helpers\MediaUrl): current host, whatever host was saved */
    private function imageUrl(?string $path): ?string
    {
        return $path ? \App\Helpers\MediaUrl::normalize($path) : null;
    }
}
