<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * موتورِ «تسلط» — برآوردِ این‌که دانش‌آموز هر درس و هر مبحث را چقدر یاد گرفته.
 *
 * ── چرا بازنویسی شد ──────────────────────────────────────────────────
 * تسلطِ قبلی فقط از جدولِ قدیمیِ student_skill_mastery می‌آمد که هیچ‌کدام از
 * فعالیت‌های فعلی (آزمونِ هوشمند، بازیِ آموزشی، مأموریت، نمره‌ی معلم، تکلیف)
 * در آن نمی‌نوشتند؛ پس همه‌جا «۰٪» نشان داده می‌شد.
 *
 * ── منطقِ علمی ───────────────────────────────────────────────────────
 * ۱) شواهد: هر پاسخ یک «مشاهده» است (درست=۱، غلط=۰، تشریحی/نمره = کسرِ ۰ تا ۱)
 *    با درس، مبحث، تاریخ و منبع.
 * ۲) وزنِ منبع: نمره‌ی معلم (ارزشیابیِ مستقیم) قوی‌ترین است، آزمون بعد از آن،
 *    مأموریت و تکلیف، و بازی (با راهنما و تلاشِ دوباره) کمی سبک‌تر.
 * ۳) دشواری (ایده‌ی نظریه‌ی سؤال-پاسخ): درست‌جواب‌دادنِ سؤالِ سخت شاهدِ قوی‌ترِ
 *    تسلط است و غلط‌زدنِ سؤالِ آسان شاهدِ قوی‌ترِ ضعف.
 * ۴) فراموشی (منحنیِ ابینگهاوس): وزنِ هر مشاهده با نیمه‌عمرِ ۴۵ روز کم می‌شود؛
 *    کارِ امروز از کارِ دو ماه پیش گویاتر است، ولی هیچ‌وقت کمتر از ۱۵٪ نمی‌شود.
 * ۵) برآوردِ بیزی (توزیعِ بتا با پیشینِ یکنواخت): تسلط = (Σوزن×نتیجه + ۱) / (Σوزن + ۲).
 *    با شواهدِ کم، عدد به ۵۰٪ نزدیک می‌ماند و با شواهدِ بیشتر به عملکردِ واقعی
 *    می‌رسد؛ یک سؤالِ غلط کسی را «صفر» نمی‌کند و یک سؤالِ درست «۱۰۰».
 * ۶) اطمینان: هرچه شواهد بیشتر، اطمینان بیشتر. زیرِ ۳ مشاهده عددی نمایش
 *    داده نمی‌شود و «هنوز کافی نیست» گفته می‌شود (نه صفر).
 * ۷) سطح‌ها بر پایه‌ی «یادگیری در حدِ تسلط» (بلوم، معیارِ ۸۰–۹۰٪) و با همان چهار
 *    عنوانِ ارزشیابیِ توصیفیِ دبستان: خیلی خوب / خوب / قابل قبول / نیاز به تلاش بیشتر.
 */
class MasteryService
{
    public const MIN_OBS = 3;
    /**
     * یا به‌جای ۳ نشانه، «وزنِ شواهد» دستِ‌کم این‌قدر باشد. یک نمره‌ی معلم
     * (ارزشیابیِ مستقیمِ کلِ یک مبحث) به‌تنهایی به این حد می‌رسد؛ چند پاسخِ
     * بازی نمی‌رسد. با برآوردِ بیزی، عدد هنوز به‌سمتِ ۵۰٪ کشیده می‌شود.
     */
    public const MIN_WEIGHT = 2.5;

    /** ارزشِ ارزیابی‌های متنیِ دفترِ کلاسی (کسرِ ۰ تا ۱) و ضریبِ وزنشان. */
    public const GRADE_TEXT = [
        'خیلی خوب' => [1.0, 1.0], 'خوب' => [0.8, 1.0], 'قابل قبول' => [0.6, 1.0], 'نیاز به تلاش' => [0.35, 1.0],
        // تکلیف: انجام‌دادن نشانه‌ی تمرین است، نه آزمونِ دانسته‌ها؛ پس وزنِ کمتر
        'کامل' => [0.9, 0.6], 'ناقص' => [0.55, 0.6], 'انجام نداده' => [0.2, 0.4],
        // «غایب» شاهدِ یادگیری نیست و حساب نمی‌شود
    ];

    /** کسرِ ۰ تا ۱ برای یک نمره‌ی دفترِ کلاسی، یا null اگر شاهدِ یادگیری نیست. */
    public static function gradeFraction(?string $type, $score, ?string $text, $max): ?float
    {
        if ($type === 'numeric') {
            return ($score === null || ! ($max > 0)) ? null : max(0.0, min(1.0, $score / $max));
        }

        return self::GRADE_TEXT[$text][0] ?? null;
    }
    private const HALF_LIFE_DAYS = 45;
    private const SOURCE_W = ['grade' => 2.5, 'exam' => 1.3, 'homework' => 1.1, 'mission' => 1.0, 'legacy' => 1.0, 'game' => 0.8];
    public const SOURCE_LABELS = ['exam' => 'آزمون', 'game' => 'بازی', 'mission' => 'مأموریت', 'grade' => 'نمره‌ی معلم', 'homework' => 'تکلیف', 'legacy' => 'تمرین'];

    public const LEVELS = [
        ['key' => 'master', 'min' => 85, 'label' => 'خیلی خوب', 'emoji' => '🏆', 'color' => '#1fa463',
            'kid' => 'این درس را خیلی خوب بلدی! حالا می‌توانی به دوستانت هم کمک کنی.'],
        ['key' => 'proficient', 'min' => 70, 'label' => 'خوب', 'emoji' => '🚀', 'color' => '#3d7bf0',
            'kid' => 'خیلی خوب پیش می‌روی؛ با کمی تمرینِ بیشتر مسلط می‌شوی.'],
        ['key' => 'developing', 'min' => 50, 'label' => 'قابل قبول', 'emoji' => '🌱', 'color' => '#e8862e',
            'kid' => 'داری یاد می‌گیری! مبحث‌هایی را که هنوز سخت‌اند یک بارِ دیگر تمرین کن.'],
        ['key' => 'beginning', 'min' => 0, 'label' => 'نیاز به تلاش بیشتر', 'emoji' => '💪', 'color' => '#e8505b',
            'kid' => 'این درس تازه دارد جوانه می‌زند؛ با بازی‌ها و مأموریت‌هایش شروع کن و هر جا خواستی از معلمت بپرس.'],
    ];

    public static function level(?int $m): ?array
    {
        if ($m === null) return null;
        foreach (self::LEVELS as $l) {
            if ($m >= $l['min']) return $l;
        }

        return end(self::LEVELS);
    }

    /* ================= API ================= */

    /** گزارشِ کاملِ یک دانش‌آموز (یک دقیقه کش). */
    public function forStudent(int $studentId): array
    {
        return Cache::remember("mastery:v2:$studentId", 60, fn () => $this->summarize($this->evidence([$studentId])[$studentId] ?? []));
    }

    /** خلاصه برای چند دانش‌آموز (فهرستِ کلاس) — شناسه => گزارش. */
    public function forStudents(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));
        if (! $ids) return [];
        $ev = $this->evidence($ids);
        $out = [];
        foreach ($ids as $id) $out[$id] = $this->summarize($ev[$id] ?? []);

        return $out;
    }

    /** فقط عددِ کلی (یا null) — برای جاهایی که یک عدد لازم است. */
    public function overall(int $studentId): ?int
    {
        return $this->forStudent($studentId)['overall'];
    }

    public static function forget(int $studentId): void
    {
        Cache::forget("mastery:v2:$studentId");
    }

    /**
     * اثرِ هر فعالیتِ دفترِ کلاسی بر تسلطِ دانش‌آموزان.
     *
     * برای هر فعالیت و هر دانش‌آموز، تسلطِ درسِ آن فعالیت یک‌بار با همه‌ی
     * شواهد و یک‌بار بدونِ نمره‌ی همین فعالیت برآورد می‌شود؛ تفاوتِ این دو
     * «سهمِ این نمره» در تسلط است. چون شواهدِ فعالیت‌های بعدی هم در عددِ
     * فعلی هست، این مقایسه منصفانه‌تر از «قبل/بعدِ زمانی» است.
     *
     * @param  array<int>  $studentIds
     * @param  array<int, array{id:int, lesson:?string, title:?string, topic:?string}>  $columns
     * @return array<int, array{subject:string, students: array<int, array>, avg_delta:?float}>
     */
    public function gradeImpact(array $studentIds, array $columns): array
    {
        $studentIds = array_values(array_unique(array_filter($studentIds)));
        if (! $studentIds || ! $columns) return [];
        $ev = $this->evidence($studentIds);

        // پیش‌پردازش (یک‌بار برای کلِ دفتر): شواهدِ هر دانش‌آموز به تفکیکِ درس، مجموع‌های برآورد،
        // سهمِ هر ستون و هر مبحث. «پیش از این نمره» = مجموعِ کل منهای سهمِ همین ستون؛ پس دیگر
        // برای هر ستون × دانش‌آموز کلِ سوابق از نو پیمایش نمی‌شود (۴–۵ ثانیه ← چند ده میلی‌ثانیه).
        $agg = [];   // [sid][subject] => ['all'=>sums, 'ref'=>[colId=>sums], 'topic'=>[t=>sums]]
        foreach ($studentIds as $sid) {
            foreach ($ev[$sid] ?? [] as $o) {
                $x = &$agg[$sid][$o['s']];
                $x['all'] = self::addObs($x['all'] ?? null, $o);
                if (($o['ref'] ?? null) !== null) {
                    $x['ref'][(int) $o['ref']] = self::addObs($x['ref'][(int) $o['ref']] ?? null, $o);
                }
                if ($o['t']) {
                    $x['topic'][$o['t']] = self::addObs($x['topic'][$o['t']] ?? null, $o);
                }
                unset($x);
            }
        }

        $out = [];
        foreach ($columns as $col) {
            $subject = self::subject($col['lesson'] ?: self::guessSubject($col['title'] ?? null));
            // فصلِ ستون (اگر انتخاب شده) همان واحدی است که شواهدِ این ستون زیرش ثبت شده‌اند
            $topic = self::clean((! empty($col['chapter_id']) ? \App\Support\Objectives::chapterName((int) $col['chapter_id']) : null) ?: ($col['topic'] ?? null));
            $cid = (int) $col['id'];
            $rows = []; $deltas = [];
            foreach ($studentIds as $sid) {
                $x = $agg[$sid][$subject] ?? null;
                $mine = $x['ref'][$cid] ?? null;
                if (! $mine) continue; // این دانش‌آموز در این فعالیت نمره‌ای ندارد
                $after = $this->fromSums($x['all']);
                $before = $this->fromSums(self::subSums($x['all'], $mine));
                $delta = ($after['mastery'] !== null && $before['mastery'] !== null) ? $after['mastery'] - $before['mastery'] : null;
                $topicNow = $topic && isset($x['topic'][$topic]) ? $this->fromSums($x['topic'][$topic])['mastery'] : null;
                $rows[$sid] = [
                    'after' => $after['mastery'], 'before' => $before['mastery'], 'delta' => $delta,
                    'n' => $after['n'], 'need' => $after['need'],
                    'level' => self::level($after['mastery']), 'topic' => $topicNow,
                ];
                if ($delta !== null) $deltas[] = $delta;
            }
            $out[$cid] = [
                'subject' => $subject,
                'students' => $rows,
                'avg_delta' => $deltas ? round(array_sum($deltas) / count($deltas), 1) : null,
            ];
        }

        return $out;
    }

    /** پاک‌کردنِ کشِ تسلطِ چند دانش‌آموز (پس از ثبت/ویرایشِ نمره). */
    public static function forgetMany(array $ids): void
    {
        foreach (array_unique($ids) as $id) self::forget((int) $id);
    }

    /* ================= جمع‌آوریِ شواهد ================= */

    /** @return array<int, array<int, array{s:string,t:?string,c:float,w:float,at:Carbon,src:string}>> */
    /** زمانِ «اکنون» یک‌بار برای هر جمع‌آوریِ شواهد (برای کاهشِ وزن با زمان). */
    private ?int $nowTs = null;

    protected function evidence(array $ids): array
    {
        $this->nowTs = now()->getTimestamp();
        $E = [];
        $push = function ($sid, $subject, $topic, float $c, float $w, $at, string $src, ?string $diff = null, ?int $ref = null) use (&$E) {
            $c = max(0.0, min(1.0, $c));
            $w *= self::SOURCE_W[$src] ?? 1.0;
            // دشواری: درستِ سخت سنگین‌تر، غلطِ آسان سنگین‌تر
            if ($diff === 'hard') $w *= $c >= 0.5 ? 1.25 : 0.8;
            elseif ($diff === 'easy') $w *= $c >= 0.5 ? 0.85 : 1.2;
            $when = Carbon::parse($at ?: now());
            // کاهشِ وزن با گذشتِ زمان یک‌بار همین‌جا حساب می‌شود (نه در هر برآورد — کندترین بخشِ دفترِ نمره بود)
            $E[$sid][] = ['s' => self::subject($subject), 't' => self::clean($topic), 'c' => $c, 'w' => $w, 'at' => $when, 'd' => $this->decay($when), 'src' => $src, 'ref' => $ref];
        };

        // واحدِ رصد «فصل» است: فصلِ سؤال ← فصلِ آزمون/بازی/ستون ← (اگر فصلی نبود) مبحث
        $chapterLabels = [];
        $unit = function ($qChapter, $pChapter, $pChapterText, $topic) use (&$chapterLabels) {
            $id = (int) ($qChapter ?: $pChapter);
            if ($id) {
                if (! array_key_exists($id, $chapterLabels)) {
                    $chapterLabels[$id] = \App\Support\Objectives::chapterName($id);
                }
                if ($chapterLabels[$id]) {
                    return $chapterLabels[$id];
                }
            }

            return trim((string) $pChapterText) !== '' ? $pChapterText : $topic;
        };

        // ۱) آزمونِ هوشمند — هر سؤال یک مشاهده
        if (\App\Support\DbSchema::hasTable('smart_exam_answers')) {
            DB::table('smart_exam_answers as a')
                ->join('smart_exam_attempts as t', 't.id', '=', 'a.attempt_id')
                ->join('smart_exams as e', 'e.id', '=', 't.smart_exam_id')
                ->leftJoin('smart_exam_questions as q', 'q.id', '=', 'a.question_id')
                ->whereIn('t.student_id', $ids)
                ->when(\App\Services\ShadowService::ready('smart_exam_attempts'), fn ($q) => $q->where('t.shadow', false))
                ->select('t.student_id', 'e.subject', 'e.topic as etopic', 'e.chapter as echapter', 'e.chapter_id as echapter_id', 'q.topic', 'q.difficulty', 'q.points', 'a.correct', 'a.awarded', 'a.created_at', 't.finished_at', 't.status')
                ->when(\App\Support\DbSchema::hasColumn('smart_exam_questions', 'chapter_id'), fn ($q) => $q->addSelect('q.chapter_id'))
                ->orderBy('a.id')->get()
                ->each(function ($r) use ($push, $unit) {
                    if ($r->correct !== null) $c = (float) $r->correct;
                    elseif ($r->status === 'completed' && $r->awarded !== null && $r->points > 0) $c = $r->awarded / $r->points;
                    else return; // تشریحیِ تصحیح‌نشده
                    $push($r->student_id, $r->subject, $unit($r->chapter_id ?? null, $r->echapter_id, $r->echapter, $r->topic ?: $r->etopic), $c, 1.0, $r->finished_at ?: $r->created_at, 'exam', $r->difficulty);
                });
        }

        // ۲) بازیِ آموزشی — پاسخِ هر سؤال در progress ذخیره است
        $attempts = DB::table('edu_game_attempts as a')->join('edu_games as g', 'g.id', '=', 'a.edu_game_id')
            ->whereIn('a.student_id', $ids)->when(\App\Services\ShadowService::ready('edu_game_attempts'), fn ($q) => $q->where('a.shadow', false))
            ->select('a.student_id', 'a.edu_game_id', 'a.progress', 'a.score', 'a.max_score', 'a.completed_at', 'a.updated_at', 'g.subject', 'g.topic', 'g.difficulty', 'g.chapter_id as gchapter_id', 'g.chapter as gchapter')->get();
        $qCols = ['edu_game_id', 'topic', 'difficulty'];
        if (\App\Support\DbSchema::hasColumn('edu_game_questions', 'chapter_id')) $qCols[] = 'chapter_id';
        $qs = DB::table('edu_game_questions')->whereIn('edu_game_id', $attempts->pluck('edu_game_id')->unique())
            ->orderBy('sort')->orderBy('id')->get($qCols)->groupBy('edu_game_id');
        foreach ($attempts as $a) {
            $answers = json_decode((string) $a->progress, true)['answers'] ?? null;
            $gq = ($qs[$a->edu_game_id] ?? collect())->values();
            if (is_array($answers) && $answers) {
                foreach ($answers as $i => $ans) {
                    if (! isset($ans['correct'])) continue;
                    $q = $gq[$i] ?? null;
                    $push($a->student_id, $a->subject, $unit($q->chapter_id ?? null, $a->gchapter_id, $a->gchapter, ($q->topic ?? null) ?: $a->topic), $ans['correct'] ? 1 : 0, 1.0, $a->completed_at ?: $a->updated_at, 'game', $q->difficulty ?? $a->difficulty);
                }
            } elseif ($a->max_score > 0 && $a->completed_at) {
                // تلاش‌های قدیمی که جزئیات ندارند: کسرِ امتیاز با وزنِ تعدادِ سؤال
                $n = max(1, min(10, $gq->count()));
                $push($a->student_id, $a->subject, $unit(null, $a->gchapter_id, $a->gchapter, $a->topic), $a->score / $a->max_score, $n, $a->completed_at, 'game', $a->difficulty);
            }
        }

        // ۳الف) پاسخ‌های سؤال‌به‌سؤالِ مأموریت و مرورِ روزانه — با «تلاشِ دوم» و «راهنما»
        //       (دقیق‌تر از نمره‌ی کلِ روز؛ هر پاسخ به هدفِ درسیِ خودش می‌رود)
        $detailed = [];
        if (\App\Support\DbSchema::hasTable('practice_answers')) {
            DB::table('practice_answers as p')->join('learning_objectives as o', 'o.id', '=', 'p.objective_id')
                ->leftJoin('smart_question_bank as b', 'b.id', '=', 'p.bank_id')
                ->whereIn('p.student_id', $ids)
                // شواهدِ بیش از یک سال پیش اثرِ ناچیزی دارند (وزنِ تازگی) — خواندنشان فقط گزارش‌ها را کند می‌کند
                ->where('p.created_at', '>=', now()->subDays(400))
                ->select('p.student_id', 'p.source', 'p.source_id', 'p.correct', 'p.first_try', 'p.hinted', 'p.created_at', 'o.subject', 'o.label', 'b.difficulty')
                ->orderBy('p.id')->get()
                ->each(function ($r) use ($push, &$detailed) {
                    $c = \App\Services\LearningService::credit((bool) $r->correct, (bool) $r->first_try, (bool) $r->hinted);
                    $push($r->student_id, $r->subject, $r->label, $c, 1.0, $r->created_at, 'mission', $r->difficulty);
                    if ($r->source === 'mission' && $r->source_id) {
                        $detailed[$r->student_id . '|' . $r->source_id . '|' . Carbon::parse($r->created_at)->toDateString()] = true;
                    }
                });
        }

        // ۳ب) مأموریت‌ها — نتیجه‌ی کلِ روز (فقط وقتی جزئیاتِ سؤال‌به‌سؤال ثبت نشده، تا دوبار شمرده نشود)
        DB::table('mission_completions as c')->join('missions as m', 'm.id', '=', 'c.mission_id')
            ->whereIn('c.student_id', $ids)->where('c.total', '>', 0)
            ->select('c.student_id', 'c.mission_id', 'c.play_date', 'c.score', 'c.total', 'c.created_at', 'm.subject', 'm.lesson_no', 'm.difficulty', 'm.title')->get()
            ->each(function ($r) use ($push, $detailed) {
                if (isset($detailed[$r->student_id . '|' . $r->mission_id . '|' . Carbon::parse($r->play_date)->toDateString()])) {
                    return;
                }
                $push($r->student_id, $r->subject ?: self::guessSubject($r->title), $r->lesson_no ? 'درسِ ' . $r->lesson_no : null,
                    $r->score / $r->total, min(10, (int) $r->total), $r->created_at, 'mission', $r->difficulty);
            });

        // ۴) نمره‌ی معلم در دفترِ نمره
        DB::table('grades as g')->join('grade_columns as c', 'c.id', '=', 'g.grade_column_id')
            ->whereIn('g.student_id', $ids)
            ->select('g.student_id', 'g.score', 'g.text', 'g.created_at', 'c.id as col_id', 'c.max', 'c.type', 'c.score_type', 'c.lesson', 'c.topic', 'c.title', 'c.graded_at')
            ->when(\App\Support\DbSchema::hasColumn('grade_columns', 'chapter_id'), fn ($q) => $q->addSelect('c.chapter_id'))->get()
            ->each(function ($r) use ($push, $unit) {
                $type = $r->score_type ?: $r->type;
                $c = self::gradeFraction($type, $r->score, $r->text, $r->max);
                if ($c === null) return; // «غایب» یا خالی شاهدِ یادگیری نیست
                $w = $type === 'numeric' ? 1.0 : (self::GRADE_TEXT[$r->text][1] ?? 1.0);
                $push($r->student_id, $r->lesson ?: self::guessSubject($r->title), $unit($r->chapter_id ?? null, null, null, $r->topic), $c, $w, $r->graded_at ?: $r->created_at, 'grade', null, (int) $r->col_id);
            });

        // ۵) تکلیف و آزمونِ کلاسی
        DB::table('assignment_submissions as s')->join('assignments as a', 'a.id', '=', 's.assignment_id')
            ->whereIn('s.student_id', $ids)->whereNotNull('s.submitted_at')
            ->select('s.student_id', 's.score', 's.max_score', 's.accuracy', 's.submitted_at', 'a.title', 'a.config', 'a.question_count')->get()
            ->each(function ($r) use ($push) {
                $c = $r->max_score > 0 ? $r->score / $r->max_score : ($r->accuracy !== null ? $r->accuracy / 100 : null);
                if ($c === null) return;
                $cfg = json_decode((string) $r->config, true) ?: [];
                $push($r->student_id, $cfg['subject'] ?? self::guessSubject($r->title), $cfg['topic'] ?? null, $c, max(1, min(10, (int) $r->question_count)), $r->submitted_at, 'homework');
            });

        // ۶) تمرین‌های قدیمیِ مهارت‌محور
        if (\App\Support\DbSchema::hasTable('activity_results') && \App\Support\DbSchema::hasTable('skills')) {
            $q = DB::table('activity_results as r')->leftJoin('skills as k', 'k.id', '=', 'r.skill_id')->leftJoin('topics as tp', 'tp.id', '=', 'k.topic_id');
            $hasSubjects = \App\Support\DbSchema::hasTable('subjects');
            if ($hasSubjects) $q->leftJoin('subjects as sb', 'sb.id', '=', 'tp.subject_id');
            $q->whereIn('r.student_id', $ids)
                ->select('r.student_id', 'r.score', 'r.max_score', 'r.accuracy', 'r.created_at', 'k.name as skill', 'tp.name as topic', $hasSubjects ? 'sb.name as subject' : DB::raw('NULL as subject'))
                ->get()->each(function ($r) use ($push) {
                    $c = $r->max_score > 0 ? $r->score / $r->max_score : ($r->accuracy !== null ? $r->accuracy / 100 : null);
                    if ($c !== null) $push($r->student_id, $r->subject ?: self::guessSubject($r->topic . ' ' . $r->skill), $r->skill ?: $r->topic, $c, 1.0, $r->created_at, 'legacy');
                });
        }

        return $E;
    }

    /* ================= محاسبه ================= */

    private function decay(Carbon $at): float
    {
        // حسابِ ساده با ثانیه (همان diffInDays اعشاری) — Carbon برای هزاران مشاهده کند بود
        $age = abs((($this->nowTs ?? now()->getTimestamp()) - $at->getTimestamp()) / 86400);

        return max(0.15, 0.5 ** ($age / self::HALF_LIFE_DAYS));
    }

    /** مجموع‌های لازم برای برآورد (جمع‌پذیر: برای «بدونِ یک ستون» کافی است سهمش کم شود). */
    private static function addObs(?array $s, array $o): array
    {
        $s ??= [0.0, 0.0, 0.0, 0.0, 0];
        $w = $o['w'] * ($o['d'] ?? 1.0);

        return [$s[0] + $w, $s[1] + $w * $o['c'], $s[2] + $o['c'], $s[3] + $o['w'], $s[4] + 1];
    }

    private static function subSums(array $a, array $b): array
    {
        return [$a[0] - $b[0], $a[1] - $b[1], $a[2] - $b[2], $a[3] - $b[3], $a[4] - $b[4]];
    }

    /** همان برآوردِ estimate() از روی مجموع‌ها. */
    private function fromSums(array $s): array
    {
        [$sw, $swc, $raw, $base, $n] = $s;
        $sw = max(0.0, $sw);
        $m = $n ? ($swc + 1) / ($sw + 2) : null;
        $rated = $n >= self::MIN_OBS || ($n > 0 && $base >= self::MIN_WEIGHT - 1e-9);

        return [
            'mastery' => $rated ? (int) round($m * 100) : null,
            'raw' => $n ? (int) round($raw / $n * 100) : null,
            'n' => $n,
            'weight' => round($sw, 2),
            'confidence' => $rated ? (int) round($sw / ($sw + 6) * 100) : 0,
            'need' => $rated ? 0 : max(1, self::MIN_OBS - $n),
        ];
    }

    /** برآوردِ بیزی + اطمینان برای یک دسته مشاهده. */
    private function estimate(array $obs): array
    {
        $sw = 0.0; $swc = 0.0; $raw = 0.0; $base = 0.0;
        foreach ($obs as $o) {
            $w = $o['w'] * ($o['d'] ?? $this->decay($o['at']));
            $sw += $w; $swc += $w * $o['c']; $raw += $o['c']; $base += $o['w'];
        }
        $n = count($obs);
        $m = $n ? ($swc + 1) / ($sw + 2) : null;
        $rated = $n >= self::MIN_OBS || ($n > 0 && $base >= self::MIN_WEIGHT);

        return [
            'mastery' => $rated ? (int) round($m * 100) : null,
            'raw' => $n ? (int) round($raw / $n * 100) : null, // درصدِ ساده‌ی درست (برای شفافیت)
            'n' => $n,
            'weight' => round($sw, 2),
            'confidence' => $rated ? (int) round($sw / ($sw + 6) * 100) : 0,
            // چند نشانه‌ی دیگر تا محاسبه (برای نمایشِ «هنوز کافی نیست»)
            'need' => $rated ? 0 : max(1, self::MIN_OBS - $n),
        ];
    }

    private function summarize(array $obs): array
    {
        $bySubject = [];
        foreach ($obs as $o) $bySubject[$o['s']][] = $o;

        $subjects = [];
        foreach ($bySubject as $name => $list) {
            $e = $this->estimate($list);
            // روند: دو هفته‌ی اخیر در برابرِ قبل از آن
            $recent = array_filter($list, fn ($o) => $o['at']->gte(now()->subDays(14)));
            $older = array_filter($list, fn ($o) => $o['at']->lt(now()->subDays(14)));
            $trend = null;
            if (count($recent) >= self::MIN_OBS && count($older) >= self::MIN_OBS) {
                $trend = $this->estimate(array_values($recent))['mastery'] - $this->estimate(array_values($older))['mastery'];
            }
            $topics = [];
            foreach (collect($list)->filter(fn ($o) => $o['t'])->groupBy('t') as $t => $tl) {
                $te = $this->estimate($tl->all());
                $topics[] = ['name' => $t, 'mastery' => $te['mastery'], 'raw' => $te['raw'], 'n' => $te['n'], 'level' => self::level($te['mastery'])];
            }
            usort($topics, fn ($a, $b) => ($a['mastery'] ?? 101) <=> ($b['mastery'] ?? 101));
            $sources = collect($list)->groupBy('src')->map(fn ($g) => count($g))->all();
            $last = collect($list)->max('at');

            $subjects[] = $e + [
                'name' => $name, 'level' => self::level($e['mastery']), 'trend' => $trend,
                'topics' => $topics, 'sources' => $sources, 'last' => $last?->toDateString(),
            ];
        }
        usort($subjects, fn ($a, $b) => ($b['mastery'] ?? -1) <=> ($a['mastery'] ?? -1) ?: $b['n'] <=> $a['n']);

        $rated = array_filter($subjects, fn ($s) => $s['mastery'] !== null);
        $overall = null;
        if ($rated) {
            $w = array_sum(array_map(fn ($s) => $s['weight'], $rated));
            $overall = (int) round(array_sum(array_map(fn ($s) => $s['mastery'] * $s['weight'], $rated)) / max(0.0001, $w));
        }
        $topicsAll = collect($subjects)->flatMap(fn ($s) => collect($s['topics'])->map(fn ($t) => $t + ['subject' => $s['name']]))
            ->filter(fn ($t) => $t['mastery'] !== null);

        return [
            'overall' => $overall,
            'level' => self::level($overall),
            'observations' => count($obs),
            'confidence' => $rated ? (int) round(array_sum(array_column($rated, 'confidence')) / count($rated)) : 0,
            'subjects' => $subjects,
            'strengths' => array_values(array_filter($subjects, fn ($s) => ($s['mastery'] ?? 0) >= 70)),
            'weaknesses' => array_values(array_reverse(array_filter($subjects, fn ($s) => $s['mastery'] !== null && $s['mastery'] < 70))),
            'weakTopics' => $topicsAll->sortBy('mastery')->filter(fn ($t) => $t['mastery'] < 70)->take(5)->values()->all(),
            'strongTopics' => $topicsAll->sortByDesc('mastery')->filter(fn ($t) => $t['mastery'] >= 85)->take(5)->values()->all(),
            'pending' => array_values(array_map(fn ($s) => ['name' => $s['name'], 'n' => $s['n'], 'need' => $s['need']], array_filter($subjects, fn ($s) => $s['mastery'] === null))),
        ];
    }

    /* ================= کمکی ================= */

    /** همان یکسان‌سازیِ نامِ مبحث که در گزارش‌ها به کار می‌رود. */
    public static function cleanTopic(?string $s): string
    {
        return (string) self::clean($s);
    }

    private static function clean(?string $s): ?string
    {
        $s = trim(str_replace(["\u{200f}", "ي", "ك"], ["", "ی", "ک"], (string) $s));
        $s = preg_replace('/\s+/u', ' ', $s);

        return $s === '' ? null : $s;
    }

    /** یکسان‌سازیِ نامِ درس (مثلاً «مطالعات اجتماعی» و «اجتماعی» یکی‌اند). */
    public static function subject(?string $s): string
    {
        $s = self::clean($s);
        if (! $s) return 'سایرِ فعالیت‌ها';
        $map = [
            '/ریاض|حساب|هندسه/u' => 'ریاضی', '/علوم|تجربی/u' => 'علوم', '/املا/u' => 'املا', '/نگارش|انشا/u' => 'نگارش',
            '/فارسی|بخوانیم|خوانداری/u' => 'فارسی', '/اجتماع|مطالعات/u' => 'مطالعات اجتماعی', '/قرآن/u' => 'قرآن',
            '/هدیه|دینی|پیامها/u' => 'هدیه‌های آسمانی', '/انگلیس/u' => 'انگلیسی', '/عربی/u' => 'عربی',
            '/تفکر|پژوهش/u' => 'تفکر و پژوهش', '/هنر/u' => 'هنر', '/ورزش|تربیت بدنی/u' => 'ورزش', '/فناوری|رایانه/u' => 'کار و فناوری',
        ];
        foreach ($map as $re => $name) {
            if (preg_match($re, $s)) return $name;
        }

        return mb_substr($s, 0, 40);
    }

    public static function guessSubject(?string $title): ?string
    {
        $t = self::clean($title);
        if (! $t) return null;
        $s = self::subject($t);

        // اگر از عنوان درسی شناخته نشد، در «سایر» حساب شود نه با نامِ خودِ فعالیت
        return $s === mb_substr($t, 0, 40) ? null : $s;
    }
}
