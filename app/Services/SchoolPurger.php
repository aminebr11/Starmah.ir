<?php

namespace App\Services;

use App\Models\School;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * حذفِ کاملِ یک مدرسه و همه‌ی داده‌هایش.
 *
 * چرا این کلاس لازم شد: پیش از این هیچ راهی برای حذفِ مدرسه وجود نداشت
 * (نه مسیر، نه متد، نه دکمه)، و چون داده‌های مدرسه در ۲۸ جدولِ مستقیم و
 * ۲۱ جدولِ وابسته به کاربر پخش است، حذفِ ساده‌ی ردیفِ schools رکوردهای
 * یتیمِ فراوانی به‌جا می‌گذاشت.
 *
 * ترتیبِ حذف از برگ به ریشه است تا هیچ کلیدِ خارجی‌ای نشکند.
 */
class SchoolPurger
{
    /** جدول‌هایی که مستقیم ستونِ school_id دارند. */
    private const SCHOOL_TABLES = [
        'payment_transactions', 'parent_notes', 'team_points', 'missions',
        'bank_shares', 'worksheets', 'smart_question_bank', 'smart_exam_ai_requests',
        'smart_exam_media', 'smart_exams', 'edu_games', 'exam_questions',
        'audit_logs', 'attendance_records', 'announcements', 'class_contents',
        'grade_columns', 'discipline_records', 'discipline_topics', 'schedule_entries',
        'class_activities', 'school_requests', 'messages', 'assignments',
        'seasons', 'classrooms', 'subjects',
        // users آخر از همه، چون جدول‌های دیگر به آن ارجاع دارند
    ];

    /** جدول‌هایی که با شناسه‌ی کاربر پاک می‌شوند (ستون => نامِ جدول‌ها). */
    private const USER_TABLES = [
        'student_id' => [
            'classroom_student', 'assignment_submissions', 'activity_results',
            'xp_ledger', 'student_skill_mastery', 'student_badges', 'activity_awards',
            'grades', 'edu_game_targets', 'edu_game_attempts', 'smart_exam_targets',
            'smart_exam_attempts', 'smart_exam_recommendations', 'smart_exam_rewards',
            'content_views', 'worksheet_submissions', 'mission_completions',
        ],
        'user_id' => ['sessions', 'announcement_recipients', 'announcement_dismissals'],
        'parent_id' => ['parent_student'],
    ];

    /** بخش‌های تازه‌تر (گالری، املا، کلاسِ آنلاین، مسابقه، مرور، پیامک، بات، بازدید): ستون => جدول‌ها. */
    private const NEWER = [
        'student_id' => ['audio_submissions', 'family_cheers', 'live_contest_answers', 'live_contest_players', 'live_contest_results', 'mission_combos',
            'objective_reviews', 'practice_answers', 'remediations', 'review_completions', 'screen_times', 'shadow_marks', 'student_sms_settings', 'weekly_reports'],
        'user_id' => ['ai_usages', 'bot_links', 'bot_logs', 'notification_hides', 'notification_reads', 'online_messages', 'online_net_events',
            'online_participants', 'online_poll_answers', 'visits'],
        'school_id' => ['ai_usages', 'audio_tasks', 'class_supervisors', 'curriculum_chapters', 'gallery_albums', 'live_contests', 'live_tracks',
            'objective_reviews', 'online_books', 'online_hosts', 'online_recordings', 'online_rooms', 'online_schools', 'point_batches', 'practice_answers',
            'remediations', 'sms_messages', 'student_sms_settings', 'visit_hours', 'visit_pages', 'visits', 'weekly_reports'],
    ];

    /** ردیف‌های فرزندِ کلاسِ آنلاین و کلاس‌ها: جدول => [ستون، جدولِ والد]. */
    private const CHILDREN = [
        'online_board_pages' => ['room_id', 'online_rooms'], 'online_exams' => ['room_id', 'online_rooms'], 'online_messages' => ['room_id', 'online_rooms'],
        'online_net_events' => ['room_id', 'online_rooms'], 'online_participants' => ['room_id', 'online_rooms'], 'online_polls' => ['room_id', 'online_rooms'],
        'online_signals' => ['room_id', 'online_rooms'], 'online_book_pages' => ['book_id', 'online_books'],
        'classroom_prefs' => ['classroom_id', 'classrooms'], 'remediation_plans' => ['classroom_id', 'classrooms'],
        'edu_game_questions' => ['edu_game_id', 'edu_games'],
    ];

    /** ستون‌هایی که مسیرِ فایلِ آپلودی در آن‌ها ذخیره می‌شود. */
    private const FILE_COLUMNS = [
        'users'          => ['avatar'],
        'class_contents' => ['file_path'],   // گالریِ کلاس هم همین‌جاست
        'worksheets'     => ['file_path', 'image_path', 'files'],
        'worksheet_submissions' => ['file_path', 'marked_path'],
        'smart_exam_media' => ['path'],
        'audio_tasks'    => ['audio_path'],
        'audio_submissions' => ['file_path', 'marked_path'],
        'content_views'  => ['photo_path'],
        'live_tracks'    => ['path'],
        'edu_games'      => ['cover_path'],
        'smart_question_bank' => ['media_path'],
    ];

    /**
     * شمارشِ آنچه حذف خواهد شد — برای نمایش به مدیر پیش از تأیید.
     *
     * @return array<string,int>
     */
    public function preview(School $school): array
    {
        $userIds = $this->userIds($school);

        return array_filter([
            'دانش‌آموز' => DB::table('users')->where('school_id', $school->id)
                ->whereIn('id', fn ($q) => $q->select('model_id')->from('model_has_roles')
                    ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                    ->where('roles.name', 'student'))->count(),
            'کاربر (همه‌ی نقش‌ها)' => count($userIds),
            'کلاس'        => $this->count('classrooms', $school->id),
            'تکلیف'       => $this->count('assignments', $school->id),
            'آزمون هوشمند' => $this->count('smart_exams', $school->id),
            'بازی'        => $this->count('edu_games', $school->id),
            'کاربرگ'      => $this->count('worksheets', $school->id),
            'محتوای کلاسی' => $this->count('class_contents', $school->id),
            'رکورد حضور و غیاب' => $this->count('attendance_records', $school->id),
            'رکورد انضباطی' => $this->count('discipline_records', $school->id),
            'اطلاعیه'     => $this->count('announcements', $school->id),
            'پیام'        => $this->count('messages', $school->id),
            'تراکنش مالی' => $this->count('payment_transactions', $school->id),
        ], fn ($n) => $n > 0);
    }

    /**
     * حذفِ کاملِ مدرسه. همه‌چیز در یک تراکنش انجام می‌شود، پس اگر
     * در میانه خطایی رخ دهد هیچ‌چیز نیمه‌کاره باقی نمی‌ماند.
     *
     * @return array<string,int> شمارشِ ردیف‌های حذف‌شده به تفکیکِ جدول
     */
    public function purge(School $school): array
    {
        $userIds = $this->userIds($school);
        $files   = $this->collectFiles($school, $userIds);
        $private = $this->privatePaths($school);
        $deleted = [];

        DB::transaction(function () use ($school, $userIds, &$deleted) {
            // ۰) بخش‌های تازه‌تر — اول فرزندها، بعد خودشان
            foreach (self::CHILDREN as $table => [$column, $parent]) {
                if ($this->hasTable($table) && $this->hasTable($parent)) {
                    $this->drop($deleted, $table, DB::table($table)->whereIn($column, fn ($q) => $q->select('id')->from($parent)->where('school_id', $school->id)));
                }
            }
            foreach (self::NEWER as $column => $tables) {
                foreach ($tables as $table) {
                    if ($this->hasTable($table) && \Illuminate\Support\Facades\Schema::hasColumn($table, $column)) {
                        $column === 'school_id' ? $this->drop($deleted, $table, DB::table($table)->where('school_id', $school->id))
                            : $this->drop($deleted, $table, DB::table($table)->whereIn($column, $userIds ?: [0]));
                    }
                }
            }

            // ۱) جدول‌های وابسته به کاربر
            foreach (self::USER_TABLES as $column => $tables) {
                foreach ($tables as $table) {
                    if (! $this->hasTable($table) || empty($userIds)) {
                        continue;
                    }
                    $n = DB::table($table)->whereIn($column, $userIds)->delete();
                    if ($n) {
                        $deleted[$table] = ($deleted[$table] ?? 0) + $n;
                    }
                }
            }

            // parent_student دو ستونِ کاربری دارد
            if ($this->hasTable('parent_student') && $userIds) {
                $n = DB::table('parent_student')->whereIn('student_id', $userIds)->delete();
                if ($n) {
                    $deleted['parent_student'] = ($deleted['parent_student'] ?? 0) + $n;
                }
            }

            // ۲) پاسخ‌های آزمونِ هوشمند (از راهِ تلاش‌ها که بالاتر حذف شدند)
            if ($this->hasTable('smart_exam_answers')) {
                $n = DB::table('smart_exam_answers')
                    ->whereNotIn('attempt_id', fn ($q) => $q->select('id')->from('smart_exam_attempts'))
                    ->delete();
                if ($n) {
                    $deleted['smart_exam_answers'] = $n;
                }
            }

            // ۳) سؤال‌های آزمونِ هوشمندِ همین مدرسه
            if ($this->hasTable('smart_exam_questions')) {
                $n = DB::table('smart_exam_questions')
                    ->whereIn('smart_exam_id', fn ($q) => $q->select('id')->from('smart_exams')->where('school_id', $school->id))
                    ->delete();
                if ($n) {
                    $deleted['smart_exam_questions'] = $n;
                }
            }

            // ۴) نقش‌های Spatie برای کاربرانِ این مدرسه
            if ($userIds && $this->hasTable('model_has_roles')) {
                $n = DB::table('model_has_roles')
                    ->where('model_type', \App\Models\User::class)
                    ->whereIn('model_id', $userIds)->delete();
                if ($n) {
                    $deleted['model_has_roles'] = $n;
                }
            }
            if ($userIds && $this->hasTable('personal_access_tokens')) {
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', \App\Models\User::class)
                    ->whereIn('tokenable_id', $userIds)->delete();
            }

            // ۵) جدول‌های مستقیمِ مدرسه
            foreach (self::SCHOOL_TABLES as $table) {
                if (! $this->hasTable($table)) {
                    continue;
                }
                $n = DB::table($table)->where('school_id', $school->id)->delete();
                if ($n) {
                    $deleted[$table] = $n;
                }
            }

            // ۶) کاربرانِ مدرسه
            if ($userIds) {
                $deleted['users'] = DB::table('users')->whereIn('id', $userIds)->delete();
            }

            // ۷) خودِ مدرسه
            DB::table('schools')->where('id', $school->id)->delete();
            $deleted['schools'] = 1;
        });

        // ۸) فایل‌ها — بیرون از تراکنش، چون حذفِ فایل برگشت‌پذیر نیست
        $deleted['_files'] = $this->deleteFiles($this->unused($files)) + $this->deletePrivate($private);

        return $deleted;
    }

    // ───────────────────────── کمکی‌ها ─────────────────────────

    private function drop(array &$deleted, string $table, \Illuminate\Database\Query\Builder $q): void
    {
        if ($n = $q->delete()) {
            $deleted[$table] = ($deleted[$table] ?? 0) + $n;
        }
    }

    /** فایل‌های خصوصیِ کلاسِ آنلاین (تخته، عکس، ضبط، کتاب). @return array{dirs:string[],files:string[]} */
    private function privatePaths(School $school): array
    {
        $ids = fn (string $t) => $this->hasTable($t) ? DB::table($t)->where('school_id', $school->id)->pluck('id') : collect();
        $rooms = $ids('online_rooms');
        $files = $this->hasTable('online_recordings') ? DB::table('online_recordings')->where('school_id', $school->id)->pluck('path') : collect();
        if ($rooms->isNotEmpty()) {
            $files = $files->merge(DB::table('online_rooms')->whereIn('id', $rooms)->pluck('recording_path'));
        }

        return ['dirs' => $rooms->map(fn ($id) => "online/{$id}")->merge($ids('online_books')->map(fn ($id) => "online-books/{$id}"))->all(),
            'files' => $files->filter()->unique()->values()->all()];
    }

    private function deletePrivate(array $private): int
    {
        $disk = Storage::disk('local');
        $n = 0;
        foreach ($private['files'] as $f) {
            $n += $disk->exists($f) && $disk->delete($f) ? 1 : 0;
        }
        foreach ($private['dirs'] as $dir) {
            $n += count($disk->allFiles($dir));
            $disk->deleteDirectory($dir);
        }

        return $n;
    }

    /** فایلی که مدرسه‌ی دیگری هم به آن اشاره می‌کند (بانکِ مشترک، کپیِ کاربرگ) پاک نمی‌شود. */
    private function unused(array $paths): array
    {
        $tables = array_diff_key(self::FILE_COLUMNS, ['users' => 1]) + ['smart_exam_questions' => ['media_path'], 'edu_game_questions' => ['media_path']];

        return array_values(array_filter($paths, function ($p) use ($tables) {
            foreach ($tables as $table => $columns) {
                foreach ($columns as $c) {
                    if ($this->hasTable($table) && \Illuminate\Support\Facades\Schema::hasColumn($table, $c)
                        && DB::table($table)->where($c, 'like', '%' . addcslashes(basename($p), '%_') . '%')->exists()) {
                        return false;
                    }
                }
            }

            return true;
        }));
    }

    /** @return int[] */
    private function userIds(School $school): array
    {
        return DB::table('users')->where('school_id', $school->id)->pluck('id')->all();
    }

    private function count(string $table, int $schoolId): int
    {
        return $this->hasTable($table)
            ? DB::table($table)->where('school_id', $schoolId)->count()
            : 0;
    }

    private function hasTable(string $table): bool
    {
        static $cache = [];

        return $cache[$table] ??= \Illuminate\Support\Facades\Schema::hasTable($table);
    }

    /**
     * مسیرِ همه‌ی فایل‌های آپلودیِ این مدرسه.
     *
     * @return string[]
     */
    private function collectFiles(School $school, array $userIds): array
    {
        $paths = [];

        if ($school->logo) {
            $paths[] = $school->logo;
        }

        foreach (self::FILE_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                if (! $this->hasTable($table) || ! \Illuminate\Support\Facades\Schema::hasColumn($table, $column)) {
                    continue;
                }

                $q = DB::table($table)->whereNotNull($column);
                if ($table === 'users') {
                    $q->whereIn('id', $userIds ?: [0]);
                } elseif (\Illuminate\Support\Facades\Schema::hasColumn($table, 'school_id')) {
                    $q->where('school_id', $school->id);
                } elseif (\Illuminate\Support\Facades\Schema::hasColumn($table, 'student_id')) {
                    $q->whereIn('student_id', $userIds ?: [0]);
                } else {
                    continue;
                }

                foreach ($q->pluck($column) as $v) {
                    // چند صفحه در یک ستون (JSON) یا نشانیِ «/storage/…»؛ لینکِ بیرونی فایلِ ما نیست
                    $list = str_starts_with((string) $v, '[') ? (array) json_decode($v, true) : [$v];
                    foreach ($list as $p) {
                        $p = is_array($p) ? ($p['path'] ?? null) : $p;
                        if (is_string($p) && $p !== '' && ! preg_match('#^(https?:|data:)#i', $p)) {
                            $paths[] = preg_replace('#^/?storage/#', '', $p);
                        }
                    }
                }
            }
        }

        return array_values(array_unique(array_filter($paths)));
    }

    /** @param string[] $paths */
    private function deleteFiles(array $paths): int
    {
        $disk = Storage::disk('public');
        $n = 0;

        foreach ($paths as $p) {
            if ($disk->exists($p) && $disk->delete($p)) {
                $n++;
            }
        }

        return $n;
    }
}
