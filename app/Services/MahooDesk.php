<?php

namespace App\Services;

use App\Models\AttendanceRecord;
use App\Models\Classroom;
use App\Models\Message;
use App\Models\ParentNote;
use App\Models\Remediation;
use App\Models\ScheduleEntry;
use App\Models\User;
use App\Services\Bot\BotData;
use App\Services\Bot\BotReports;
use App\Services\Bot\TeacherBot;
use App\Support\Bot\BotParser as P;
use App\Support\Bot\NameMatch;
use App\Support\DbSchema;
use App\Support\FamilySummary;
use App\Support\Jalali;
use App\Support\MahooAbilities;
use App\Support\MahooGuide;
use App\Support\Roles;
use App\Support\Today;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * «میزِ کارِ ماهو»: پرسش‌های روزمره‌ی هر نقش با داده‌ی واقعی و بدونِ هوش مصنوعی.
 *
 * معلم: چه کسی غایب بود، چه کسی نفرستاده، چه چیزی منتظرِ تصحیح است، وضعیتِ یک دانش‌آموز.
 * مدیر: حضورِ امروزِ کلاس‌ها، فعالیتِ معلم‌ها، کلاس‌های نیازمندِ توجه.
 * دانش‌آموز: کارهای امروز، برنامه، مرورها. والد: امروزِ فرزند. ادمینِ کل: نبضِ سامانه.
 *
 * همین متدها ابزارِ خواندنیِ هوش مصنوعی هم هستند (MahooBrain)، پس هر دو راه یک عدد می‌گویند.
 * هر جواب می‌تواند «next» داشته باشد: قدم‌های بعدی که کاربر با یک لمس برمی‌دارد.
 */
class MahooDesk
{
    /** @var array<int,array{0:Collection,1:BotData,2:BotReports,3:array<int,string>}> */
    private array $staff = [];

    private static function fa($n): string
    {
        return Jalali::fa((string) $n);
    }

    /** @return array{0:Collection,1:BotData,2:BotReports,3:array<int,string>} [کلاس‌ها، داده، گزارش‌ها، نامِ بچه‌ها] */
    public function staff(User $u): array
    {
        return $this->staff[$u->id] ??= (function () use ($u) {
            $bot = new TeacherBot('site');
            $classes = $bot->classes($u);
            $roster = [];
            foreach ($classes as $c) {
                $roster += $c->students()->orderBy('name')->pluck('name', 'users.id')->all();
            }

            return [$classes, new BotData($u, $bot), new BotReports($u, $classes), $roster];
        })();
    }

    /**
     * جوابِ آماده برای پرسشِ روشن. null = این‌جا جوابی نیست (برود سراغِ هوش مصنوعی یا راهنما).
     *
     * @return array{reply:string,next?:array}|null
     */
    public function answer(User $u, string $message, ?string $page = null): ?array
    {
        $m = MahooActions::norm($message);

        if (preg_match('/(این ?جا|این صفحه|این بخش|صفحه ی فعلی)/u', $m) && preg_match('/(چیه|چیست|چی کار|چیکار|چه کار|چکار|به چه درد|چطور|چی داره|راهنما)/u', $m)) {
            $p = MahooGuide::at($u, $page);

            return $p ? ['reply' => "📍 این‌جا «{$p['label']}» است.\n{$p['desc']}"] : null;
        }

        return match (MahooAbilities::roleOf($u)) {
            'teacher' => $this->teacher($u, $m),
            'school_admin' => $this->manager($u, $m),
            'student' => $this->student($u, $m),
            'parent' => $this->guardian($u, $m),
            'super_admin' => $this->platform($u, $m),
            default => null,
        };
    }

    private const HELLO = '/^(سلام|درود|صبح ?بخیر|صبح بخیر|عصر بخیر|ظهر بخیر|شب بخیر|وقت بخیر)(\s?(ماهو|جان|عزیزم|خوبی|چطوری|خوب هستی|دوباره))*[\s!.؟?]*$/u';

    private const TODAY = '/چه خبر|(خلاصه|گزارش|کار ?های?|برنامه ی کار)\s?(ی )?(من )?امروز|امروز\s?.{0,12}(چه ?کار|چیکار|چی کار|چکار|چی دارم|چه دارم)|(الان|حالا) (چه ?کار|چیکار|چی کار|چکار) (کنم|باید)/u';

    private const ASK = '/(?<!\p{L})(کی|کیا|کی ها|چه کسی|چه کسانی|کدام|کدوم|چند|لیست|فهرست|آیا|نشون بده|نشان بده|بگو)(?!\p{L})|[?؟]/u';

    /* ═══════════════ معلم ═══════════════ */

    private function teacher(User $u, string $m): ?array
    {
        if (preg_match(self::HELLO, $m) || preg_match(self::TODAY, $m)) {
            return $this->todayReply($u, preg_match(self::HELLO, $m) === 1);
        }
        if (preg_match('/(منتظر|در انتظار|صف|باید|مانده|مونده).{0,14}تصحیح|تصحیح ?(نشده|نکرده)|چی.{0,8}تصحیح کنم/u', $m)) {
            return ['reply' => $this->pending($u), 'next' => [$this->go('📥 باز کردنِ کاربرگ‌ها', '/teacher/worksheet-inbox'), $this->go('🎧 املا و روخوانی', '/teacher/audio')]];
        }
        if (preg_match('/نفرستاد|نفرستاده|تحویل ?نداد|انجام ?نداد|نداده ?اند|ننوشت/u', $m) && ! preg_match('/چرا|پیام/u', $m)) {
            $kind = preg_match('/املا|دیکته/u', $m) ? 'dictation' : (str_contains($m, 'روخوانی') ? 'reading' : (str_contains($m, 'کاربرگ') ? 'worksheet' : 'any'));

            return ['reply' => $this->missing($u, $kind), 'next' => [['t' => '📣 یادآوری به کلاس', 'fill' => 'به کلاس بگو: یادتان نرود تکلیف را امروز بفرستید.']]];
        }
        if ($r = $this->absences($u, $m)) {
            return $r;
        }
        if (preg_match('/پیام\s?(ها)?(ی)?\s?(جدید|تازه|نخوانده|خوانده نشده|نخونده)|(کی|چه کسی) پیام داد/u', $m)) {
            return ['reply' => $this->messages($u), 'next' => [$this->go('💬 باز کردنِ پیام‌ها', '/messages')]];
        }
        if (preg_match('/نیاز(مند)? ?(به )?ی? ?توجه|عقب ?(افتاد|مانده|مونده)|افت کرد|نگران(شان|شون)? ?(باشم|کننده)|هشدار/u', $m)) {
            return ['reply' => $this->attention($u), 'next' => [$this->go('📈 گزارش‌ها', '/teacher/reports'), ['t' => '🎯 مأموریت برای درسِ نیازمندِ تمرین', 'q' => 'یک مأموریت برای درسی که بیشتر تمرین می‌خواهد بساز']]];
        }
        if (preg_match('/(برترین|فعال ?ترین|بیشترین امتیاز|بی ?امتیاز)/u', $m)) {
            return ['reply' => $this->staff($u)[2]->xp(), 'next' => [$this->go('⚡ مرکزِ امتیاز', '/teacher/points')]];
        }

        return $this->aboutStudent($u, $m) ?? $this->scheduleAsk($u, $m);
    }

    /** حضور و غیاب: پرسش درباره‌ی امروز، دیروز یا این هفته. */
    private function absences(User $u, string $m): ?array
    {
        if (! preg_match('/غایب|غیبت|نیومد|نیامد|حضور ?و? ?غیاب|تاخیر|تأخیر/u', $m) || ! preg_match(self::ASK, $m) && ! preg_match('/^(غایب|غیبت|حضور)/u', $m)
            || preg_match('/چطور|چگونه|از کجا|کجا/u', $m)) {
            return null;
        }
        [$classes, , $rep, $roster] = $this->staff($u);
        if (preg_match('/هفته|۷ روز|7 روز|چند روز/u', $m)) {
            return ['reply' => $rep->attendanceWeek()];
        }
        $who = P::namesIn($m, $roster)['ids'];
        if (count($who) === 1 && ! preg_match('/(?<!\p{L})(کی|کیا|چه کس)/u', $m)) {
            return $this->studentReply($u, $who[0]);
        }
        $date = str_contains($m, 'دیروز') ? now()->subDay() : (str_contains($m, 'پریروز') ? now()->subDays(2) : now());
        $href = $u->hasRole(Roles::TEACHER) ? '/teacher/attendance' : '/school/attendance';
        $next = [$this->go('✅ باز کردنِ حضور و غیاب', $href)];
        if ($u->hasRole(Roles::TEACHER) && $date->isToday()) {
            $next[] = ['t' => '✍️ همین‌جا ثبت کنم', 'fill' => 'امروز  غایب است', 'caret' => 6];
        }

        return ['reply' => $this->attendanceOn($u, $date->toDateString()), 'next' => $next];
    }

    public function attendanceOn(User $u, string $date): string
    {
        [$classes, $data] = $this->staff($u);
        if ($classes->isEmpty()) {
            return 'هنوز کلاسی ثبت نشده است.';
        }
        $r = $data->run('attendance', ['date' => $date]);
        $L = ['📋 **حضور و غیابِ ' . ($r['date'] ?? '') . '**'];
        $none = [];
        foreach ($r['classes'] ?? [] as $c) {
            if (! $c['recorded']) {
                $none[] = $c['class'];

                continue;
            }
            $parts = [self::fa($c['present']) . ' حاضر'];
            foreach (['absent' => 'غایب', 'late' => 'تأخیر', 'excused' => 'غیبتِ موجه'] as $k => $label) {
                if ($c[$k]) {
                    $parts[] = $label . ': ' . implode('، ', array_slice($c[$k], 0, 12));
                }
            }
            $L[] = "• {$c['class']} — " . implode(' · ', $parts) . ($c['absent'] || $c['late'] || $c['excused'] ? '' : ' · همه آمده‌اند 👏');
        }
        if ($none) {
            $L[] = '• هنوز ثبت نشده: ' . implode('، ', array_slice($none, 0, 20));
        }

        return implode("\n", $L);
    }

    public function pending(User $u): string
    {
        [$ws, $au] = $this->staff($u)[2]->pendingCounts();
        if ($ws + $au === 0) {
            return '✍️ هیچ کاری منتظرِ تصحیح نیست 👏';
        }

        return "✍️ **منتظرِ تصحیح**\n" . implode("\n", array_filter([
            $ws ? '• ' . self::fa($ws) . ' کاربرگ ← [کاربرگ‌های ارسالی](/teacher/worksheet-inbox)' : null,
            $au ? '• ' . self::fa($au) . ' املا و روخوانی ← [املا و روخوانی](/teacher/audio)' : null,
        ]));
    }

    public function missing(User $u, string $kind = 'any'): string
    {
        $r = $this->staff($u)[1]->run('missing_submissions', ['kind' => $kind]);
        if (empty($r['tasks'])) {
            return 'تکلیف، املا یا کاربرگِ منتشرشده‌ای پیدا نکردم که منتظرِ ارسال باشد.';
        }
        $L = ['📭 **چه کسی هنوز نفرستاده**'];
        foreach ($r['tasks'] as $t) {
            $L[] = "• {$t['kind']} «{$t['task']}»" . ($t['class'] ? " ({$t['class']})" : '') . ' — ' . self::fa($t['sent']) . ' از ' . self::fa($t['total']) . ' فرستاده‌اند. '
                . ($t['not_sent'] ? 'مانده: ' . implode('، ', array_slice($t['not_sent'], 0, 15)) . (count($t['not_sent']) > 15 ? ' و ' . self::fa(count($t['not_sent']) - 15) . ' نفرِ دیگر' : '') : 'همه فرستاده‌اند 👏');
        }

        return implode("\n", $L);
    }

    public function messages(User $u): string
    {
        $rows = Message::where('recipient_id', $u->id)->whereNull('read_at')->with('sender:id,name')->latest()->limit(5)->get();
        $n = Message::where('recipient_id', $u->id)->whereNull('read_at')->count();
        $notes = $this->unreadNotes($u);
        if (! $n && ! $notes) {
            return '💬 پیامِ نخوانده‌ای نیست.';
        }
        $L = $n ? ['💬 **' . self::fa($n) . ' پیامِ نخوانده**'] : [];
        foreach ($rows as $x) {
            $L[] = '• ' . ($x->sender?->name ?? 'کاربر') . ' — ' . mb_strimwidth(trim((string) $x->body), 0, 90, '…');
        }
        if ($notes) {
            $L[] = '🔐 ' . self::fa($notes) . ' پیامِ محرمانه از خانواده‌ها ← [پیامِ محرمانه به والدین](/family-notes)';
        }

        return implode("\n", $L);
    }

    private function unreadNotes(User $u): int
    {
        return (int) rescue(fn () => ParentNote::whereIn('student_id', array_keys($this->staff($u)[3]))->where('from_parent', true)->whereNull('read_at')->count(), 0, false);
    }

    /** هشدارِ زودهنگامِ کلاس‌های همین کاربر. */
    public function attention(User $u): string
    {
        if (! $u->school_id) {
            return 'هنوز داده‌ای برای بررسی نیست.';
        }
        $ids = $this->staff($u)[0]->pluck('id')->all();
        $alerts = collect(app(EarlyWarningService::class)->forSchool((int) $u->school_id)['alerts'] ?? [])->whereIn('classroom_id', $ids)->take(6);
        if ($alerts->isEmpty()) {
            return '✅ در کلاس‌ها افتِ مهمی دیده نمی‌شود.';
        }
        $L = ['🚨 **نیازمندِ توجه**'];
        foreach ($alerts as $a) {
            $L[] = '• ' . (['crit' => '🔴', 'warn' => '🟠'][$a['level']] ?? '🔵') . " {$a['classroom']} — {$a['title']}. {$a['detail']} 💡 {$a['tip']}";
        }

        return implode("\n", $L);
    }

    /** «وضعیتِ سارا» / «سارا محمدی چطوره؟» / فقط نامِ یک دانش‌آموز. */
    private function aboutStudent(User $u, string $m): ?array
    {
        $roster = $this->staff($u)[3];
        $r = P::namesIn($m, $roster);
        $rest = trim(preg_replace('/[^\p{L}\s]+/u', ' ', $m) ?? '');
        $asks = preg_match('/وضعیت|وضع|کارنامه|گزارش|پرونده|نمره|چطور ?(ه|است|پیش)|درباره|در مورد|حال و روز/u', $m) === 1;
        if (! $asks && ! ($r['ids'] || $r['ambiguous']) || ! $asks && count(preg_split('/\s+/u', $rest)) > 3) {
            return null;
        }
        // فقط نام، بدونِ هیچ کلمه‌ی دیگر: همه‌ی کلمه‌ها باید بخشی از نامِ همان دانش‌آموز باشند
        if (! $asks) {
            $full = ' ' . P::norm(implode(' ', $r['ids'] ? array_map(fn ($i) => $roster[$i], $r['ids']) : array_merge(...array_values($r['ambiguous'])))) . ' ';
            foreach (preg_split('/\s+/u', P::norm($rest)) as $w) {
                if (! str_contains($full, " {$w} ")) {
                    return null;
                }
            }
        }
        if (count($r['ids']) === 1) {
            return $this->studentReply($u, $r['ids'][0]);
        }
        if ($r['ambiguous'] && ! $r['ids']) {
            $names = array_slice(array_unique(array_merge(...array_values($r['ambiguous']))), 0, 6);

            return ['reply' => 'چند نفر با این نام هست؛ کدام؟', 'next' => array_map(fn ($n) => ['t' => $n, 'q' => 'وضعیت ' . $n], $names)];
        }
        // غلطِ تایپی: «وضعیت سارا محمدیی»
        if ($asks && ! $r['ids'] && preg_match('/(?:وضعیت|کارنامه|پرونده|گزارش|نمره ?های?|درباره ?ی?)\s+(\p{L}[\p{L}\s]{2,30}?)(?:\s+(?:چطوره|چیه|رو|را|بده|چطور است).*)?[?؟.!]*$/u', $m, $mm)) {
            $f = NameMatch::best(trim($mm[1]), $roster);
            if ($f['id'] && $f['score'] >= 0.8) {
                return $this->studentReply($u, $f['id']);
            }
        }

        return null;
    }

    private function studentReply(User $u, int $id): array
    {
        $name = $this->staff($u)[3][$id] ?? '';
        $next = [];
        if (MahooAbilities::allowed($u, 'award')) {
            $next[] = ['t' => '⭐ تشویقش کن', 'q' => "به {$name} 5 امتیاز بده"];
        }
        if (MahooAbilities::allowed($u, 'parent_note')) {
            $next[] = ['t' => '🔐 پیام به خانواده', 'fill' => "به خانواده‌ی {$name} بگو: "];
        }
        if ($u->hasRole(Roles::TEACHER)) {
            $next[] = $this->go('🎓 پرونده‌ی کامل', '/teacher/students');
        }

        return ['reply' => $this->studentText($u, $id), 'next' => $next];
    }

    public function studentText(User $u, int $id): string
    {
        $s = isset($this->staff($u)[3][$id]) ? User::find($id) : null;
        if (! $s) {
            return 'این دانش‌آموز در کلاس‌های شما نیست.';
        }
        $txt = $this->staff($u)[2]->student($s);
        $open = rescue(fn () => Remediation::where('student_id', $id)->where('status', 'open')->count(), 0, false);
        $week = (int) DB::table('xp_ledger')->where('student_id', $id)->where('created_at', '>=', now()->subDays(7))->sum('amount');

        return $txt . "\n⚡ امتیازِ هفت روزِ اخیر: " . self::fa($week) . ($open ? "\n🔁 مرورهای باز: " . self::fa($open) : '');
    }

    /** «فردا چه درسی داریم؟» / «برنامه‌ی امروزِ کلاس». */
    private function scheduleAsk(User $u, string $m): ?array
    {
        if (! preg_match('/(امروز|فردا|پس ?فردا).{0,20}(درس|زنگ|برنامه|کلاس)|(درس|زنگ|برنامه).{0,14}(امروز|فردا|پس ?فردا)/u', $m) || preg_match('/بساز|طراحی|پیشنهاد/u', $m)) {
            return null;
        }
        $d = now()->addDays(preg_match('/پس ?فردا/u', $m) ? 2 : (str_contains($m, 'فردا') ? 1 : 0));

        return ['reply' => $this->schedule($u, $d)];
    }

    public function schedule(User $u, \Illuminate\Support\Carbon $d): string
    {
        $rooms = $u->isStudent() ? $u->classrooms()->get(['classrooms.id', 'classrooms.name']) : $this->staff($u)[0];
        $dow = ((int) $d->format('w') + 1) % 7;
        $rows = DbSchema::hasTable('schedule_entries') ? ScheduleEntry::withoutGlobalScopes()->whereIn('classroom_id', $rooms->pluck('id'))->where('kind', '!=', 'recess')
            ->where(fn ($q) => $q->where(fn ($w) => $w->whereNull('specific_date')->where('day_of_week', $dow))->orWhereDate('specific_date', $d->toDateString()))
            ->orderByRaw('start_time IS NULL, start_time')->orderBy('period')->limit(40)->get() : collect();
        $day = Jalali::format($d, true);
        if ($rows->isEmpty()) {
            return "🗓️ برای {$day} برنامه‌ای ثبت نشده است.";
        }

        return "🗓️ **{$day}**\n" . $rows->map(fn ($r) => '• ' . ($r->time_range ?: ($r->start_time ? substr($r->start_time, 0, 5) : 'زنگِ ' . self::fa($r->period))) . ' — ' . $r->title
            . ($rooms->count() > 1 ? ' (' . $rooms->firstWhere('id', $r->classroom_id)?->name . ')' : ''))->implode("\n");
    }

    /* ═══════════════ مدیرِ مدرسه ═══════════════ */

    private function manager(User $u, string $m): ?array
    {
        if (preg_match(self::HELLO, $m) || preg_match(self::TODAY, $m)) {
            return $this->todayReply($u, preg_match(self::HELLO, $m) === 1);
        }
        if (preg_match('/(معلم|همکار).{0,25}(فعال|فعالیت|کم ?کار|سر ?(زده|نزده)|نیامده|وارد|عملکرد|مشارکت|وضعیت)|(فعالیت|عملکرد|وضعیت|مشارکت)\s.{0,8}(معلم|همکار)/u', $m)) {
            return ['reply' => $this->teachers($u), 'next' => [$this->go('👁️ بازدید و مشارکت', '/school/visits'), ['t' => '📢 اطلاعیه به معلم‌ها', 'fill' => 'اطلاعیه بده برای معلم ها: ']]];
        }
        if ($r = $this->absences($u, $m)) {
            return $r;
        }
        if (preg_match('/نیاز(مند)? ?(به )?ی? ?توجه|عقب ?(افتاد|مانده)|افت ?(کرد|داشت)|هشدار|نگران ?کننده|مشکل ?دار/u', $m)) {
            return ['reply' => $this->attention($u), 'next' => [$this->go('🚨 هشدارِ زودهنگام', '/school/early-warning')]];
        }
        if (preg_match('/مقایسه|کدا?وم کلاس|کدام کلاس|(وضعیت|عملکرد) ?ی? ?کلاس/u', $m)) {
            return ['reply' => $this->compare($u), 'next' => [$this->go('🚨 هشدارِ زودهنگام', '/school/early-warning'), $this->go('📈 گزارش‌ها', '/school/reports')]];
        }
        if (preg_match('/پیام\s?(ها)?(ی)?\s?(جدید|تازه|نخوانده|خوانده نشده|نخونده)|(کی|چه کسی) پیام داد/u', $m)) {
            return ['reply' => $this->messages($u), 'next' => [$this->go('💬 باز کردنِ پیام‌ها', '/messages')]];
        }

        return $this->aboutStudent($u, $m) ?? $this->scheduleAsk($u, $m);
    }

    /** فعالیتِ هفت‌روزه‌ی معلم‌ها: چه ساخته‌اند و آخرین بار کِی آمده‌اند. */
    public function teachers(User $u): string
    {
        $rows = User::role(Roles::TEACHER)->where('school_id', $u->school_id)->orderBy('name')->get(['id', 'name', 'last_seen_at']);
        if ($rows->isEmpty()) {
            return 'هنوز معلمی در مدرسه ثبت نشده. از [معلم‌ها و کلاس‌ها](/school/teachers) اضافه کنید.';
        }
        $from = now()->subDays(7);
        $made = [];
        foreach (['missions', 'class_contents', 'edu_games', 'smart_exams', 'grade_columns', 'worksheets', 'audio_tasks'] as $t) {
            $c = rescue(fn () => DbSchema::hasTable($t) ? DB::table($t)->whereIn('teacher_id', $rows->pluck('id'))->where('created_at', '>=', $from)
                ->selectRaw('teacher_id, COUNT(*) as c')->groupBy('teacher_id')->pluck('c', 'teacher_id')->all() : [], [], false);
            foreach ($c as $id => $n) {
                $made[$id] = ($made[$id] ?? 0) + (int) $n;
            }
        }
        $quiet = $rows->filter(fn ($t) => empty($made[$t->id]));
        $L = ['👩‍🏫 **معلم‌ها در هفت روزِ اخیر**'];
        foreach ($rows->filter(fn ($t) => ! empty($made[$t->id]))->sortByDesc(fn ($t) => $made[$t->id])->take(10) as $t) {
            $L[] = "• {$t->name} — " . self::fa($made[$t->id]) . ' فعالیتِ تازه (مأموریت، تکلیف، آزمون، نمره…)';
        }
        if ($quiet->isNotEmpty()) {
            $L[] = '• بدونِ فعالیتِ تازه: ' . $quiet->take(12)->map(fn ($t) => $t->name . ($t->last_seen_at ? ' (آخرین ورود ' . Jalali::format($t->last_seen_at) . ')' : ' (هنوز وارد نشده)'))->implode('، ');
        }

        return implode("\n", $L);
    }

    public function compare(User $u): string
    {
        $rows = collect(app(EarlyWarningService::class)->forSchool((int) $u->school_id)['classes'] ?? []);
        if ($rows->isEmpty()) {
            return 'هنوز کلاسی ثبت نشده است.';
        }
        $L = ['🏫 **کلاس‌ها در یک نگاه** (هفت روزِ اخیر)'];
        foreach ($rows->take(12) as $c) {
            $L[] = '• ' . (['crit' => '🔴', 'warn' => '🟠', 'info' => '🔵'][$c['level']] ?? '🟢') . " {$c['classroom']}" . ($c['teacher'] ? " ({$c['teacher']})" : '') . ' — '
                . implode(' · ', array_filter([
                    'فعال ' . self::fa($c['active']) . '٪',
                    $c['accuracy'] !== null ? 'پاسخِ درست ' . self::fa($c['accuracy']) . '٪' : null,
                    $c['grade'] !== null ? 'نمره ' . self::fa($c['grade']) . '٪' : null,
                    $c['absence'] !== null ? 'غیبت ' . self::fa($c['absence']) . '٪' : null,
                ]));
        }

        return implode("\n", $L);
    }

    /* ═══════════════ دانش‌آموز ═══════════════ */

    private function student(User $u, string $m): ?array
    {
        if (preg_match(self::HELLO, $m) || preg_match(self::TODAY, $m)) {
            return $this->todayReply($u, preg_match(self::HELLO, $m) === 1);
        }
        if (preg_match('/(مرور|اشتباه)\s?(ها)?(ی)?\s?(من|هام|هایم|م)|اشتباه ?هام|چی رو (باید )?مرور کنم/u', $m)) {
            return ['reply' => $this->mistakes($u), 'next' => array_merge([$this->go('🔁 شروعِ مرور', '/review')], $this->practiceChip($u))];
        }

        return $this->scheduleAsk($u, $m);
    }

    /** @return array<int,array> */
    public function practiceChip(User $u): array
    {
        return MahooAbilities::allowed($u, 'practice') ? [['t' => '🧠 یک سؤال از من بپرس', 'q' => 'یک سؤال از من بپرس']] : [];
    }

    public function mistakes(User $u): string
    {
        $s = app(RemediationService::class)->summary($u);
        if (empty($s['enabled']) || ! $s['open']) {
            return '🎉 الان اشتباهی برای مرور نمانده است. آفرین!';
        }

        return '🔁 ' . ($s['due'] ? self::fa($s['due']) . ' سؤال امروز آماده‌ی مرور است' : 'امروز مروری نداری' . ($s['next'] ? '؛ بعدی ' . $s['next'] : '')) . '.'
            . (count($s['chapters']) ? "\n• از: " . collect($s['chapters'])->implode('، ') : '')
            . ($s['xp_left'] > 0 ? "\n• با مرورشان تا " . self::fa($s['xp_left']) . ' امتیازِ جامانده برمی‌گردد.' : '');
    }

    /* ═══════════════ والد ═══════════════ */

    private function guardian(User $u, string $m): ?array
    {
        if (preg_match(self::HELLO, $m) || preg_match(self::TODAY, $m) || preg_match('/امروز|امشب|تکلیف|چطوره|چطور است/u', $m) && ! preg_match('/چطور (با|به|می)|پیام|معلم|کجا|کمک/u', $m)) {
            return $this->todayReply($u, preg_match(self::HELLO, $m) === 1);
        }
        // «در خانه چه کمکی کنم؟»؛ پرسشِ مشخص‌تر («چطور کسر را یادش بدهم؟») به هوش مصنوعی می‌رود
        if (preg_match('/(خانه|خونه|منزل).{0,20}(کمک|چه ?کار|چیکار|تمرین)|(چه|چطور) کمک/u', $m)) {
            $kids = $u->children()->take(3)->get();

            return $kids->isEmpty() ? null : ['reply' => $kids->map(fn ($c) => $this->homeHelp($c))->implode("\n\n"), 'next' => [$this->go('👨‍👩‍👧 ده دقیقه با فرزندم', '/parent'), ['t' => '🌞 کارهای امروزش', 'q' => 'امروز چه خبر؟']]];
        }

        return null;
    }

    private function homeHelp(User $c): string
    {
        $s = FamilySummary::for($c);
        $a = $s['activity'];

        return "🏠 **ده دقیقه‌ی امشب با {$c->name}**\n• {$s['lines'][2]['text']}"
            . (! empty($a['steps']) ? "\n" . implode("\n", array_map(fn ($x) => "• {$x}", array_slice((array) $a['steps'], 0, 3))) : (! empty($a['text']) ? "\n• {$a['text']}" : ''))
            . "\n• اگر گیر کرد جواب را نگویید؛ بپرسید «تا این‌جا چه فهمیدی؟»\n• آخرش یک «آفرینِ خانواده» از «وضعیتِ فرزندِ من» بفرستید.";
    }

    /** سه جمله‌ی ساده + کارهای امروزِ یک فرزند. */
    public function child(User $c): string
    {
        $L = ["👧 **{$c->name}**"];
        $att = rescue(fn () => AttendanceRecord::withoutGlobalScopes()->where('student_id', $c->id)->whereDate('date', now()->toDateString())->value('status'), null, false);
        if ($att) {
            $L[] = '• حضورِ امروز: ' . (['present' => 'حاضر ✅', 'absent' => 'غایب', 'late' => 'با تأخیر رسیده', 'excused' => 'غیبتِ موجه'][$att] ?? '—');
        }
        $t = Today::for($c);
        $L[] = $t['items']
            ? '• کارهای امروز: ' . collect($t['items'])->map(fn ($i) => "«{$i['title']}» ({$i['hint']})")->implode('، ') . ($t['more'] ? ' و ' . self::fa($t['more']) . ' کارِ دیگر' : '')
            : '• کارِ مانده‌ای برای امروز نیست' . ($t['done'] ? '؛ امروز ' . self::fa($t['done']) . ' کار انجام داده 👏' : '') . '.';
        foreach (rescue(fn () => FamilySummary::for($c)['lines'], [], false) as $l) {
            $L[] = "• {$l['icon']} {$l['text']}";
        }

        return implode("\n", $L);
    }

    /* ═══════════════ ادمینِ کل ═══════════════ */

    private function platform(User $u, string $m): ?array
    {
        return preg_match(self::HELLO, $m) || preg_match(self::TODAY, $m) || preg_match('/(وضعیت|آمار|نبض|خلاصه) ?ی? ?(سامانه|سایت|سیستم|پلتفرم)/u', $m)
            ? $this->todayReply($u, preg_match(self::HELLO, $m) === 1) : null;
    }

    public function platformText(): string
    {
        $seen = fn (string $role, int $days) => User::role($role)->where('last_seen_at', '>=', now()->subDays($days))->count();
        $ending = \App\Models\School::whereNotNull('subscription_ends_at')->whereBetween('subscription_ends_at', [now()->toDateString(), now()->addDays(14)->toDateString()])->orderBy('subscription_ends_at')->limit(6)->get(['name', 'subscription_ends_at']);

        return implode("\n", array_filter([
            '🌍 **نبضِ سامانه**',
            '• امروز فعال: ' . self::fa($seen(Roles::STUDENT, 1)) . ' دانش‌آموز و ' . self::fa($seen(Roles::TEACHER, 1)) . ' معلم',
            '• در هفت روز: ' . self::fa($seen(Roles::STUDENT, 7)) . ' دانش‌آموز و ' . self::fa($seen(Roles::TEACHER, 7)) . ' معلم',
            '• کاربرِ تازه در هفت روز: ' . self::fa(User::where('created_at', '>=', now()->subDays(7))->count()),
            $ending->isNotEmpty() ? '• اشتراکِ رو به پایان: ' . $ending->map(fn ($s) => $s->name . ' (' . Jalali::format($s->subscription_ends_at) . ')')->implode('، ') : null,
        ]));
    }

    /* ═══════════════ امروز ═══════════════ */

    private function todayReply(User $u, bool $hello): array
    {
        $role = MahooAbilities::roleOf($u);
        $todo = $this->todo($u);
        $hi = $hello ? 'سلام ' . (explode(' ', trim($u->name))[0] ?: '') . "! 🌙\n" : '';
        $body = match ($role) {
            'parent' => ($kids = $u->children()->take(3)->get())->isEmpty() ? 'هنوز فرزندی به این حساب وصل نشده است؛ از مدرسه بخواهید وصلش کند.' : $kids->map(fn ($c) => $this->child($c))->implode("\n\n"),
            'super_admin' => $this->platformText(),
            default => null,
        };
        if ($body === null) {
            $body = $todo
                ? ($role === 'student' ? '🎯 **کارهای امروزت:**' : '🗂️ **کارهای امروز:**') . "\n" . implode("\n", array_map(fn ($t) => "• {$t['icon']} {$t['t']}", $todo))
                : ($role === 'student' ? '🎉 همه‌ی کارهای امروزت انجام شده! اگر دوست داری یک تمرینِ کوچک با هم بکنیم.' : '✅ کارِ مانده‌ای برای امروز نمی‌بینم.');
        }
        $next = array_map(fn ($t) => array_intersect_key($t, ['q' => 1, 'href' => 1]) + ['t' => $t['icon'] . ' ' . ($t['cta'] ?? $t['t'])], array_slice($todo, 0, 3));
        if ($role === 'student') {
            $next = array_merge($next, $this->practiceChip($u));
        } elseif ($role === 'parent' && MahooAbilities::allowed($u, 'message_teacher')) {
            $next[] = ['t' => '✉️ پیام به معلم', 'fill' => 'به معلم بگو: '];
        }

        return ['reply' => $hi . $body, 'next' => $next];
    }

    /**
     * کارهای روی میزِ همین کاربر، هر کدام با یک لمس: href = باز کردنِ صفحه، q = پرسیدن از ماهو.
     *
     * @return array<int,array{icon:string,t:string,cta?:string,href?:string,q?:string}>
     */
    public function todo(User $u): array
    {
        $T = [];
        // هر بخش جدا: نبودنِ یک جدول بقیه را از کار نمی‌اندازد
        $add = function (callable $f) use (&$T) {
            $T = array_merge($T, rescue($f, [], false) ?? []);
        };

        switch (MahooAbilities::roleOf($u)) {
            case 'student':
                $add(fn () => array_map(fn ($i) => ['icon' => $i['icon'], 't' => "{$i['title']} — {$i['hint']}", 'cta' => $i['title'], 'href' => $i['href']], Today::for($u)['items']));
                break;
            case 'teacher':
                $add(function () use ($u) {
                    $date = now();
                    // جمعه یاد‌آوریِ حضور و غیاب نمی‌خواهد
                    if ($date->isFriday()) {
                        return [];
                    }
                    $rooms = Classroom::where('teacher_id', $u->id)->whereHas('students')->get(['id', 'name']);
                    $done = AttendanceRecord::withoutGlobalScopes()->whereIn('classroom_id', $rooms->pluck('id'))->whereDate('date', $date->toDateString())->distinct()->pluck('classroom_id')->all();
                    $left = $rooms->whereNotIn('id', $done);

                    return $left->isEmpty() ? [] : [['icon' => '📋', 't' => 'حضور و غیابِ امروز ثبت نشده: ' . $left->pluck('name')->take(4)->implode('، '), 'cta' => 'حضور و غیاب', 'href' => '/teacher/attendance']];
                });
                $add(function () use ($u) {
                    [$ws, $au] = $this->staff($u)[2]->pendingCounts();

                    return array_values(array_filter([
                        $ws ? ['icon' => '📥', 't' => self::fa($ws) . ' کاربرگ منتظرِ تصحیح', 'cta' => 'تصحیحِ کاربرگ', 'href' => '/teacher/worksheet-inbox'] : null,
                        $au ? ['icon' => '🎧', 't' => self::fa($au) . ' املا و روخوانی منتظرِ تصحیح', 'cta' => 'تصحیحِ املا', 'href' => '/teacher/audio'] : null,
                    ]));
                });
                $add(fn () => $this->inboxTodo($u));
                break;
            case 'school_admin':
                $add(function () use ($u) {
                    if (now()->isFriday()) {
                        return [];
                    }
                    $rooms = Classroom::where('school_id', $u->school_id)->whereHas('students')->pluck('name', 'id');
                    $done = AttendanceRecord::withoutGlobalScopes()->whereIn('classroom_id', $rooms->keys())->whereDate('date', now()->toDateString())->distinct()->pluck('classroom_id')->all();
                    $left = $rooms->except($done);

                    return $left->isEmpty() ? [] : [['icon' => '📋', 't' => self::fa($left->count()) . ' کلاس هنوز حضور و غیابِ امروز را ثبت نکرده', 'cta' => 'کدام کلاس‌ها؟', 'q' => 'غایب‌های امروز کی هستند؟']];
                });
                $add(function () use ($u) {
                    $c = app(EarlyWarningService::class)->forSchool((int) $u->school_id)['counts'] ?? [];
                    $n = ($c['crit'] ?? 0) + ($c['warn'] ?? 0);

                    return $n ? [['icon' => '🚨', 't' => self::fa($n) . ' هشدار درباره‌ی کلاس‌ها', 'cta' => 'هشدارها', 'q' => 'کدام کلاس‌ها نیازمند توجه‌اند؟']] : [];
                });
                $add(fn () => $this->inboxTodo($u));
                break;
            case 'parent':
                $add(function () use ($u) {
                    $n = Message::where('recipient_id', $u->id)->whereNull('read_at')->count();

                    return $n ? [['icon' => '💬', 't' => self::fa($n) . ' پیامِ تازه از مدرسه', 'cta' => 'خواندنِ پیام', 'href' => '/messages']] : [];
                });
                $add(fn () => $u->children()->take(3)->get()->map(function ($c) {
                    $n = count(Today::for($c)['items']);

                    return $n ? ['icon' => '🎯', 't' => "{$c->name}: " . self::fa($n) . ' کار برای امروز', 'cta' => 'کارهای امروز', 'q' => 'امروز چه خبر؟'] : null;
                })->filter()->values()->all());
                break;
            case 'super_admin':
                $add(function () {
                    $n = DbSchema::hasTable('online_spaces') ? \App\Models\OnlineSpace::where('status', 'pending')->count() : 0;

                    return $n ? [['icon' => '🔗', 't' => self::fa($n) . ' درخواستِ کلاسِ آنلاینِ مستقل', 'cta' => 'درخواست‌ها', 'href' => '/admin/online/spaces']] : [];
                });
                $add(function () {
                    $n = DbSchema::hasTable('school_requests') ? \App\Models\SchoolRequest::where('status', 'pending')->count() : 0;

                    return $n ? [['icon' => '🏫', 't' => self::fa($n) . ' درخواستِ مدرسه‌ی تازه', 'cta' => 'مدارس', 'href' => '/admin/schools']] : [];
                });
        }

        return array_slice($T, 0, 4);
    }

    private function inboxTodo(User $u): array
    {
        $n = Message::where('recipient_id', $u->id)->whereNull('read_at')->count();
        $f = $this->unreadNotes($u);

        return array_values(array_filter([
            $n ? ['icon' => '💬', 't' => self::fa($n) . ' پیامِ نخوانده', 'cta' => 'پیام‌ها', 'href' => '/messages'] : null,
            $f ? ['icon' => '🔐', 't' => self::fa($f) . ' پیامِ محرمانه از خانواده‌ها', 'cta' => 'پیامِ خانواده‌ها', 'href' => '/family-notes'] : null,
        ]));
    }

    private function go(string $t, string $href): array
    {
        return ['t' => $t, 'href' => $href];
    }
}
