<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Public job pages and the job seeker application flow. Additive only, nothing is dropped or renamed.
 *
 *  applied_jobs.cover_letter      optional cover letter sent with an application.
 *  applied_jobs (transNo, code)   one application per person per job, enforced by the database as well as by
 *                                 AppliedJobController (two quick clicks can no longer create two rows).
 *
 * The unique index is only added when no duplicates exist, so this migration can never fail on old data;
 * the controller check keeps protecting the table either way.
 */
return new class extends Migration
{
    private const INDEX = 'applied_jobs_transno_code_unique';

    public function up(): void
    {
        if (!Schema::hasColumn('applied_jobs', 'cover_letter')) {
            Schema::table('applied_jobs', function (Blueprint $table) {
                $table->text('cover_letter')->nullable()->after('fullname');
            });
        }

        $duplicates = DB::table('applied_jobs')->select('transNo', 'code')
            ->groupBy('transNo', 'code')->havingRaw('count(*) > 1')->count();

        if ($duplicates === 0 && !$this->hasIndex()) {
            Schema::table('applied_jobs', function (Blueprint $table) {
                $table->unique(['transNo', 'code'], self::INDEX);
            });
        }
    }

    public function down(): void
    {
        if ($this->hasIndex()) {
            Schema::table('applied_jobs', function (Blueprint $table) {
                $table->dropUnique(self::INDEX);
            });
        }
        if (Schema::hasColumn('applied_jobs', 'cover_letter')) {
            Schema::table('applied_jobs', function (Blueprint $table) {
                $table->dropColumn('cover_letter');
            });
        }
    }

    private function hasIndex(): bool
    {
        return collect(DB::select('SHOW INDEX FROM applied_jobs'))->contains(fn ($i) => $i->Key_name === self::INDEX);
    }
};
