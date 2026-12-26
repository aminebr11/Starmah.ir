<?php

namespace App\Services;

use App\Models\Classroom;
use App\Models\ConversationState;
use App\Models\Message;
use App\Models\ParentNote;
use App\Models\User;
use App\Support\DbSchema;
use App\Support\Jalali;
use App\Support\Notifications;
use App\Support\ParentPin;
use App\Support\Roles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * «مرکزِ پیام» — تنها جایی که گفت‌وگو، شمارنده، اجازه‌ی دسترسی، جست‌وجو و ارسال ساخته می‌شود.
 *
 * دو جنس گفت‌وگو:
 *   u{نفر}               گفت‌وگوی دونفره (جدولِ messages، بدونِ student_id)
 *   f{دانش‌آموز}-{معلم/مدیر}  گفت‌وگوی خانواده (parent_notes + پیام‌های قدیمیِ والد که student_id دارند)
 *
 * گفت‌وگوی خانواده فقط بینِ همان یک نفر از مدرسه و والدین است؛ نه همکار، نه مدیر و
 * نه خودِ دانش‌آموز متنش را نمی‌بینند. مدیر از کارِ معلم‌ها فقط عدد می‌بیند (stats).
 */
class Inbox
{
    public const TOPICS = ['study' => 'درسی', 'behavior' => 'رفتار', 'absence' => 'غیبت', 'praise' => 'تشویق', 'office' => 'اداری', 'other' => 'سایر'];

    /** staff = معلم/مدیر، family = والد (یا بخشِ والدینِ بازشده)، student، super */
    private string $mode;

    /** @var array<int> فرزندان (family) یا دانش‌آموزانِ در دسترس (staff) */
    private ?array $students = null;

    private function __construct(private User $me, ?string $mode = null)
    {
        $this->mode = $mode ?? match (true) {
            $me->hasRole(Roles::TEACHER), $me->hasRole(Roles::SCHOOL_ADMIN) => 'staff',
            $me->hasRole(Roles::SUPER_ADMIN) => 'super',
            $me->hasRole(Roles::PARENT) => 'family',
            default => 'student',
        };
    }

    public static function for(User $user): self
    {
        return new self($user);
    }

    /** والدین از داخلِ پرتالِ فرزند. صداکننده باید بازبودنِ قفل را سنجیده باشد. */
    public static function familyOf(User $student): self
    {
        $x = new self($student, 'family');
        $x->students = [(int) $student->id];

        return $x;
    }

    public static function ready(): bool
    {
        return DbSchema::hasColumn('parent_notes', 'staff_id') && DbSchema::hasColumn('messages', 'topic');
    }

    /** شمارِ نخوانده برای نشانِ منو. */
    public static function unreadCount(?User $user): int
    {
        return $user ? (int) rescue(fn () => self::for($user)->unread(), 0, false) : 0;
    }

    public function isStaff(): bool
    {
        return $this->mode === 'staff';
    }

    /** مخاطب‌های زیاد دارد و باید از پنجره‌ی «پیامِ تازه» انتخاب کند (والد و دانش‌آموز همه را در فهرست می‌بینند). */
    public function canStart(): bool
    {
        return in_array($this->mode, ['staff', 'super'], true);
    }

    public function isManager(): bool
    {
        return $this->mode === 'staff' && ! $this->me->hasRole(Roles::TEACHER);
    }

    // ── دامنه‌ی دید ─────────────────────────────────────────────

    private function studentIds(): array
    {
        return $this->students ??= match (true) {
            $this->mode === 'family' => $this->me->children()->pluck('users.id')->map(fn ($v) => (int) $v)->all(),
            $this->mode !== 'staff' => [],
            $this->isManager() => $this->me->school_id
                ? User::role(Roles::STUDENT)->where('school_id', $this->me->school_id)->pluck('id')->map(fn ($v) => (int) $v)->all() : [],
            default => DB::table('classroom_student')->join('classrooms', 'classrooms.id', '=', 'classroom_student.classroom_id')
                ->where('classrooms.teacher_id', $this->me->id)->distinct()->pluck('student_id')->map(fn ($v) => (int) $v)->all(),
        };
    }

    /** طرفِ مدرسه در parent_notes؛ پیش از مهاجرت برای پاسخِ والد نامعلوم است و مثلِ قبل همه می‌بینند. */
    private static function staffSql(): string
    {
        return self::ready() ? 'staff_id' : '(case when from_parent = 0 then sender_id else null end)';
    }

    private function notes(): Builder
    {
        $q = ParentNote::query();
        if ($this->mode === 'family') {
            return $q->whereIn('student_id', $this->studentIds() ?: [0]);
        }
        if ($this->mode !== 'staff') {
            return $q->whereRaw('1 = 0');
        }
        $s = self::staffSql();

        return $q->where(fn ($w) => $w->whereRaw("$s = ?", [$this->me->id])
            ->orWhere(fn ($o) => $o->whereRaw("$s is null")->whereIn('student_id', $this->studentIds() ?: [0])));
    }

    private function messages(): Builder
    {
        $q = Message::withoutGlobalScopes();
        // بخشِ والدین داخلِ پرتالِ فرزند، پیام‌های خودِ دانش‌آموز را نشان نمی‌دهد
        if ($this->mode === 'family' && ! $this->me->hasRole(Roles::PARENT)) {
            return $q->whereRaw('1 = 0');
        }

        return $q->where(fn ($w) => $w->where('sender_id', $this->me->id)->orWhere('recipient_id', $this->me->id))->whereNotNull('recipient_id');
    }

    /** پیامِ خودِ این طرف؟ (برای parent_notes) */
    private function noteMineSql(): string
    {
        return $this->mode === 'family' ? 'from_parent = 1' : 'from_parent = 0 and sender_id = ' . (int) $this->me->id;
    }

    private function noteTheirsSql(): string
    {
        return $this->mode === 'family' ? 'from_parent = 0' : 'from_parent = 1';
    }

    /** پیامِ گروهی و گزارشِ هفتگیِ خودکار «پاسخ» به سؤالِ والد حساب نمی‌شود. */
    private static function replySql(bool $notes = false): string
    {
        return (self::ready() ? 'batch_id is null' : '1 = 1') . ($notes ? " and (title is null or title not like '📬%')" : '');
    }

    public static function noteKey(int $student, ?int $staff): string
    {
        return 'f' . $student . '-' . (int) $staff;
    }

    /** @return array{0:string,1:int,2:?int}|null */
    public static function parseKey(?string $key): ?array
    {
        return match (true) {
            (bool) preg_match('/^u(\d{1,18})$/', (string) $key, $m) => ['u', (int) $m[1], null],
            (bool) preg_match('/^f(\d{1,18})-(\d{1,18})$/', (string) $key, $m) => ['f', (int) $m[1], (int) $m[2]],
            default => null,
        };
    }

    private function keyOfNote(object $n): string
    {
        // پاسخِ قدیمیِ بی‌صاحب در همان گفت‌وگوی من با این خانواده دیده می‌شود
        return self::noteKey((int) $n->student_id, $this->mode === 'staff' ? $this->me->id : (int) ($n->staff ?? $n->staff_id ?? 0));
    }

    private function keyOfMessage(object $m): string
    {
        $other = (int) ($m->sender_id == $this->me->id ? $m->recipient_id : $m->sender_id);

        return $m->student_id ? self::noteKey((int) $m->student_id, $this->mode === 'staff' ? $this->me->id : $other) : 'u' . $other;
    }

    // ── مخاطب‌ها ────────────────────────────────────────────────

    /** @var array<string,array>|null */
    private ?array $people = null;

    /** @return array<string,array{key:string,kind:string,name:string,role:string,sub:?string,classes:array,photo:?string}> */
    public function people(): array
    {
        if ($this->people !== null) {
            return $this->people;
        }
        $out = [];
        $put = function (string $key, string $kind, User $u, string $role, ?string $sub = null, array $classes = []) use (&$out) {
            $out[$key] ??= ['key' => $key, 'kind' => $kind, 'name' => ($kind === 'family' ? 'خانواده‌ی ' : '') . $u->name, 'role' => $role,
                'sub' => $sub, 'classes' => $classes, 'photo' => $u->avatar_url];
        };
        $cols = ['users.id', 'users.name', 'users.avatar', 'users.school_id'];

        if ($this->mode === 'staff') {
            $kids = User::whereIn('id', $this->studentIds() ?: [0])->with(['classrooms' => fn ($q) => $q->withoutGlobalScopes()->select('classrooms.id', 'classrooms.name')])->orderBy('name')->get([...$cols, 'users.settings']);
            $withParent = DB::table('parent_student')->whereIn('student_id', $this->studentIds() ?: [0])->pluck('student_id', 'student_id');
            foreach ($kids as $s) {
                $put(self::noteKey($s->id, $this->me->id), 'family', $s, 'خانواده', $s->classrooms->pluck('name')->implode('، '), $s->classrooms->pluck('id')->all());
                // راهِ دیدنِ پیام: رمزِ والدین یا حسابِ والد
                $out[self::noteKey($s->id, $this->me->id)]['reach'] = ParentPin::isSet($s) || isset($withParent[$s->id]);
            }
            foreach ($kids as $s) {
                $put('u' . $s->id, 'student', $s, 'دانش‌آموز', $s->classrooms->pluck('name')->implode('، '), $s->classrooms->pluck('id')->all());
            }
            if ($this->isManager() && $this->me->school_id) {
                $class = Classroom::withoutGlobalScopes()->where('school_id', $this->me->school_id)->whereNotNull('teacher_id')->get(['id', 'name', 'teacher_id'])->groupBy('teacher_id');
                foreach (User::role(Roles::TEACHER)->where('school_id', $this->me->school_id)->where('id', '!=', $this->me->id)->orderBy('name')->get($cols) as $t) {
                    $put('u' . $t->id, 'staff', $t, 'معلم', ($class[$t->id] ?? collect())->pluck('name')->implode('، '), ($class[$t->id] ?? collect())->pluck('id')->all());
                }
            } else {
                foreach ($this->managers($this->me->school_id) as $a) {
                    $put('u' . $a->id, 'staff', $a, 'مدیرِ مدرسه');
                }
            }
        } elseif ($this->mode === 'super') {
            foreach (User::role(Roles::SCHOOL_ADMIN)->with('school:id,name')->orderBy('name')->get($cols) as $a) {
                $put('u' . $a->id, 'staff', $a, 'مدیرِ مدرسه', $a->school?->name);
            }
        } elseif ($this->mode === 'family') {
            foreach (User::whereIn('id', $this->studentIds() ?: [0])->orderBy('name')->get($cols) as $child) {
                foreach ($this->teachersOf($child->id) as $t) {
                    $put(self::noteKey($child->id, $t->id), 'staff', $t, 'معلم', 'درباره‌ی ' . $child->name);
                }
                foreach ($this->managers($child->school_id) as $a) {
                    $put(self::noteKey($child->id, $a->id), 'staff', $a, 'مدیرِ مدرسه', 'درباره‌ی ' . $child->name);
                }
            }
        } else {
            foreach ($this->teachersOf($this->me->id) as $t) {
                $put('u' . $t->id, 'staff', $t, 'معلم');
            }
            foreach ($this->managers($this->me->school_id) as $a) {
                $put('u' . $a->id, 'staff', $a, 'مدیرِ مدرسه');
            }
        }

        return $this->people = $out;
    }

    private function teachersOf(int $studentId): Collection
    {
        $ids = DB::table('classroom_student')->join('classrooms', 'classrooms.id', '=', 'classroom_student.classroom_id')
            ->where('student_id', $studentId)->whereNotNull('teacher_id')->distinct()->pluck('teacher_id');

        return User::whereIn('id', $ids)->orderBy('name')->get(['id', 'name', 'avatar']);
    }

    private function managers(?int $schoolId): Collection
    {
        return $schoolId ? User::role(Roles::SCHOOL_ADMIN)->where('school_id', $schoolId)->orderBy('id')->get(['id', 'name', 'avatar']) : collect();
    }

    /** @var array<int,?User> */
    private array $users = [];

    /** نام و نقشِ همه‌ی طرف‌ها با یک پرس‌وجو. */
    private function load(array $keys): void
    {
        $ids = [];
        foreach ($keys as $k) {
            [, $a, $b] = self::parseKey($k);
            array_push($ids, $a, (int) $b);
        }
        if ($need = array_diff(array_unique(array_filter($ids)), array_keys($this->users))) {
            $this->users += User::with('roles:id,name')->whereIn('id', $need)->get(['id', 'name', 'avatar'])->keyBy('id')->all() + array_fill_keys($need, null);
        }
    }

    /** نام و نقشِ گفت‌وگویی که طرفش دیگر در فهرستِ مخاطب‌ها نیست (کلاس عوض شده، معلمِ پارسال و …). */
    private function formerPerson(string $key): array
    {
        [$t, $a, $b] = self::parseKey($key);
        $family = $t === 'f' && $this->mode === 'staff';
        $this->load([$key]);
        $u = $this->users[$family || $t === 'u' ? $a : $b] ?? null;
        $roles = $u?->roles->pluck('name')->all() ?? [];
        $role = match (true) {
            $family => 'خانواده',
            in_array(Roles::SUPER_ADMIN, $roles, true) => 'پشتیبانیِ سایت',
            in_array(Roles::SCHOOL_ADMIN, $roles, true) => 'مدیرِ مدرسه',
            in_array(Roles::TEACHER, $roles, true) => 'معلم',
            in_array(Roles::STUDENT, $roles, true) => 'دانش‌آموز',
            in_array(Roles::PARENT, $roles, true) => 'والد',
            default => 'مدرسه',
        };

        return ['key' => $key, 'kind' => $family ? 'family' : ($role === 'دانش‌آموز' ? 'student' : 'staff'), 'name' => ($family ? 'خانواده‌ی ' : '') . ($u?->name ?? 'مدرسه'),
            'role' => $role, 'sub' => $t === 'f' && ! $family ? 'درباره‌ی ' . (($this->users[$a] ?? null)?->name ?? 'فرزند') : null, 'classes' => [], 'photo' => $u?->avatar_url];
    }

    private function person(string $key): array
    {
        return $this->people()[$key] ?? $this->formerPerson($key);
    }

    /** نوشتن فقط به مخاطبِ امروز؛ سابقه‌ی قدیمی خواندنی می‌ماند. پیامِ پشتیبانیِ سایت هم پاسخ‌دادنی است. */
    public function canWrite(string $key): bool
    {
        if (isset($this->people()[$key])) {
            return true;
        }
        $k = self::parseKey($key);

        return $k && $k[0] === 'u' && $this->isManager() && $this->messages()->where('sender_id', $k[1])->exists()
            && (bool) User::find($k[1])?->hasRole(Roles::SUPER_ADMIN);
    }

    // ── فهرستِ گفت‌وگوها و شمارنده‌ها ───────────────────────────

    public function unread(): int
    {
        return (clone $this->notes())->whereRaw($this->noteTheirsSql())->whereNull('read_at')->count()
            + $this->messages()->where('recipient_id', $this->me->id)->whereNull('read_at')->count();
    }

    /** @return array{threads:array,counts:array} */
    public function overview(): array
    {
        $since = now()->subDays(30)->toDateTimeString();
        $rows = [];
        $sum = fn (string $w) => "sum(case when $w then 1 else 0 end)";
        $add = function (string $key, object $g, string $src) use (&$rows) {
            $r = $rows[$key] ?? ['sent' => 0, 'received' => 0, 'unread' => 0, 'unseen' => 0, 'sent30' => 0, 'received30' => 0, 'ids' => [], 'in' => ['', 0], 'out' => ['', 0]];
            foreach (['sent', 'received', 'unread', 'unseen', 'sent30', 'received30'] as $f) {
                $r[$f] += (int) $g->$f;
            }
            $r['ids'][] = [$src, (int) $g->last_id];
            $r['in'] = max($r['in'], [(string) $g->in_at, (int) $g->in_id]);
            $r['out'] = max($r['out'], [(string) $g->out_at, (int) $g->out_id]);
            $rows[$key] = $r;
        };

        $m = $this->noteMineSql();
        $t = $this->noteTheirsSql();
        $st = self::staffSql();
        $agg = fn ($mine, $theirs, $reply) => "max(id) as last_id, max(case when $theirs then created_at end) as in_at, max(case when $theirs then id end) as in_id, "
            . "max(case when $mine and $reply then created_at end) as out_at, max(case when $mine and $reply then id end) as out_id, " . $sum($mine) . ' as sent, ' . $sum($theirs) . ' as received, '
            . $sum("$theirs and read_at is null") . ' as unread, ' . $sum("$mine and read_at is null") . ' as unseen, '
            . $sum("$mine and created_at >= '$since'") . ' as sent30, ' . $sum("$theirs and created_at >= '$since'") . ' as received30';
        foreach ($this->notes()->toBase()->selectRaw("student_id, $st as staff, " . $agg($m, $t, self::replySql(true)))->groupBy('student_id', DB::raw($st))->get() as $g) {
            $add($this->keyOfNote($g), $g, 'n');
        }
        $id = (int) $this->me->id;
        foreach ($this->messages()->toBase()->selectRaw('sender_id, recipient_id, student_id, ' . $agg("sender_id = $id", "recipient_id = $id", self::replySql()))
            ->groupBy('sender_id', 'recipient_id', 'student_id')->get() as $g) {
            $add($this->keyOfMessage($g), $g, 'm');
        }

        $last = $this->lastOf($rows);
        $this->load(array_keys(array_diff_key($rows, $this->people())));
        $states = DbSchema::hasTable('conversation_states') ? ConversationState::where('user_id', $this->me->id)->get()->keyBy('key') : collect();
        $threads = [];
        foreach ($rows as $key => $r) {
            $l = $last[$key] ?? null;
            $s = $states->get($this->stateKey($key));
            $archived = $s?->archived_at && $l && $l['at'] <= $s->archived_at->timestamp;
            $threads[] = $this->person($key) + ['last' => $l, 'unread' => $r['unread'], 'unseen' => $r['unseen'], 'sent' => $r['sent'], 'received' => $r['received'],
                'pinned' => (bool) $s?->pinned, 'archived' => $archived,
                // «منتظرِ پاسخ»: بعد از آخرین حرفِ طرفِ مقابل، من پاسخی ننوشته‌ام. بایگانی یعنی «پاسخ لازم ندارد».
                'waiting' => ! $archived && $r['received'] > 0 && $r['in'] > $r['out']];
        }
        // خانواده و دانش‌آموز چند مخاطبِ مشخص دارند: از اول در فهرست باشند تا شروعِ گفت‌وگو یک لمس باشد
        if (in_array($this->mode, ['family', 'student'], true)) {
            foreach (array_diff_key($this->people(), $rows) as $p) {
                $threads[] = $p + ['last' => null, 'unread' => 0, 'unseen' => 0, 'sent' => 0, 'received' => 0, 'pinned' => false, 'archived' => false, 'waiting' => false];
            }
        }
        usort($threads, fn ($a, $b) => [$b['pinned'], $b['last']['at'] ?? 0] <=> [$a['pinned'], $a['last']['at'] ?? 0]);

        $col = collect($threads);

        return ['threads' => $threads, 'counts' => [
            'unread' => $col->sum('unread'), 'waiting' => $col->where('waiting', true)->count(), 'unseen' => $col->sum('unseen'),
            'sent' => $col->sum('sent'), 'received' => $col->sum('received'),
            'sent30' => array_sum(array_column($rows, 'sent30')), 'received30' => array_sum(array_column($rows, 'received30')),
        ]];
    }

    /** آخرین پیامِ هر گفت‌وگو، با دو پرس‌وجو برای همه. */
    private function lastOf(array $rows): array
    {
        $ids = ['n' => [], 'm' => []];
        foreach ($rows as $r) {
            foreach ($r['ids'] as [$src, $id]) {
                $ids[$src][] = $id;
            }
        }
        $all = [];
        foreach (array_chunk($ids['n'], 500) as $c) {
            foreach (ParentNote::whereIn('id', $c)->with('sender:id,name')->get() as $n) {
                $all[] = [$this->keyOfNote($n), $this->noteRow($n)];
            }
        }
        foreach (array_chunk($ids['m'], 500) as $c) {
            foreach (Message::withoutGlobalScopes()->whereIn('id', $c)->with('sender:id,name')->get() as $m) {
                $all[] = [$this->keyOfMessage($m), $this->messageRow($m)];
            }
        }
        $out = [];
        foreach ($all as [$key, $r]) {
            if (! isset($out[$key]) || $r['at'] >= $out[$key]['at']) {
                $out[$key] = ['text' => Str::limit(trim(($r['title'] ? $r['title'] . ' — ' : '') . preg_replace('/\s+/u', ' ', $r['body'])), 90), 'at' => $r['at'],
                    'mine' => $r['mine'], 'read' => $r['read'] !== null, 'topic' => $r['topic'], 'when' => $r['when']];
            }
        }

        return $out;
    }

    // ── یک گفت‌وگو ──────────────────────────────────────────────

    /** @return array{0:Builder,1:Builder} نوت‌ها و پیام‌های همین گفت‌وگو در محدوده‌ی دیدِ من */
    private function inThread(string $key): array
    {
        [$t, $a, $b] = self::parseKey($key) ?? ['u', 0, null];
        $notes = $this->notes();
        $msgs = $this->messages();
        if ($t === 'u') {
            return [$notes->whereRaw('1 = 0'), $msgs->whereNull('student_id')->where(fn ($w) => $w->where('sender_id', $a)->orWhere('recipient_id', $a))];
        }
        $notes->where('student_id', $a);
        $msgs->where('student_id', $a);
        if ($this->mode === 'family') {
            $st = self::staffSql();
            $b ? $notes->whereRaw("$st = ?", [$b]) : $notes->whereRaw("$st is null");
            $msgs->where(fn ($w) => $w->where('sender_id', $b)->orWhere('recipient_id', $b));
        }

        return [$notes, $msgs];
    }

    /** گفت‌وگو مالِ من هست؟ (مخاطبِ امروز، یا سابقه‌ای که خودم طرفش بوده‌ام) */
    public function canSee(?string $key): bool
    {
        $k = self::parseKey($key);
        if (! $k || ($k[0] === 'f' && $this->mode === 'staff' && $k[2] !== (int) $this->me->id)
            || ($k[0] === 'f' && $this->mode === 'family' && ! in_array($k[1], $this->studentIds(), true))) {
            return false;
        }
        if (isset($this->people()[$key])) {
            return true;
        }
        [$n, $m] = $this->inThread($key);

        return $n->exists() || $m->exists();
    }

    /**
     * پیام‌های یک گفت‌وگو؛ بازکردنش یعنی «خواندم».
     *
     * @param  string|null  $around  پیامی که از جست‌وجو آمده و باید در همین صفحه باشد
     */
    public function thread(string $key, int $limit = 60, ?string $around = null, bool $markRead = true): array
    {
        [$n, $m] = $this->inThread($key);
        $total = (clone $n)->count() + (clone $m)->count();
        if ($around && ($hit = $this->rowOf($around))) {
            $at = $hit->created_at;
            $limit = max($limit, (clone $n)->where('created_at', '>=', $at)->count() + (clone $m)->where('created_at', '>=', $at)->count() + 15);
        }
        $limit = min($limit, 1500);
        $items = (clone $n)->with('sender:id,name')->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get()->map(fn ($x) => $this->noteRow($x))
            ->concat((clone $m)->with('sender:id,name')->orderByDesc('created_at')->orderByDesc('id')->limit($limit)->get()->map(fn ($x) => $this->messageRow($x)))
            ->sort(fn ($a, $b) => [$a['at'], $a['n']] <=> [$b['at'], $b['n']])->values()->slice(-$limit)->values();
        $first = $items->first(fn ($x) => ! $x['mine'] && $x['read'] === null)['id'] ?? null;

        if ($markRead) {
            $done = (clone $n)->whereRaw($this->noteTheirsSql())->whereNull('read_at')->update(['read_at' => now()])
                + (clone $m)->where('recipient_id', $this->me->id)->whereNull('read_at')->update(['read_at' => now()]);
            if ($done) {
                Notifications::forget($this->me);
            }
        }

        return $this->person($key) + ['items' => $items->map(fn ($x) => collect($x)->except('n')->all())->all(), 'more' => $total > $items->count(), 'total' => $total,
            'firstUnread' => $first, 'canWrite' => $this->canWrite($key), 'reach' => $this->reach($key)];
    }

    /** خانواده راهی برای دیدنِ پیام دارد؟ (حسابِ والد یا رمزِ والدین) — null یعنی به این گفت‌وگو مربوط نیست. */
    private function reach(string $key): ?bool
    {
        $k = self::parseKey($key);
        if ($this->mode !== 'staff' || $k[0] !== 'f' || ! ($s = User::find($k[1]))) {
            return null;
        }

        return ParentPin::isSet($s) || $s->parents()->exists();
    }

    private function noteRow(ParentNote $n): array
    {
        $mine = $this->mode === 'family' ? $n->from_parent : (! $n->from_parent && (int) $n->sender_id === (int) $this->me->id);

        return $this->row('n', $n, $mine, $n->from_parent ? 'والدین' : ($n->sender?->name ?? 'مدرسه'))
            // والد فقط پیامی را که از همین راه فرستاده عوض می‌کند
            + ['own' => $mine && ($this->mode !== 'family' || (int) $n->sender_id === $this->familySender())];
    }

    private function familySender(): int
    {
        return $this->me->hasRole(Roles::PARENT) ? (int) $this->me->id : 0;
    }

    private function messageRow(Message $m): array
    {
        $mine = (int) $m->sender_id === (int) $this->me->id;

        return $this->row('m', $m, $mine, $m->sender?->name ?? 'کاربر') + ['own' => $mine];
    }

    private function row(string $src, ParentNote|Message $x, bool $mine, string $from): array
    {
        $at = $x->created_at ?? now();

        return ['id' => $src . $x->id, 'n' => (int) $x->id, 'mine' => $mine, 'from' => $from, 'title' => $x->title ?? null, 'body' => (string) $x->body,
            'topic' => isset(self::TOPICS[$x->topic ?? '']) ? $x->topic : null, 'group' => (bool) ($x->batch_id ?? null), 'at' => $at->timestamp,
            'day' => self::day($at), 'time' => Jalali::fa($at->format('H:i')), 'when' => self::when($at),
            'read' => $x->read_at ? self::when($x->read_at) : null, 'edited' => (bool) ($x->edited_at ?? null)];
    }

    private static function day(Carbon $at): string
    {
        return $at->isToday() ? 'امروز' : ($at->isYesterday() ? 'دیروز' : Jalali::format($at, true));
    }

    /** کوتاه: امروز فقط ساعت، دیروز، وگرنه تاریخ. */
    private static function when(Carbon $at): string
    {
        $h = Jalali::fa($at->format('H:i'));

        return $at->isToday() ? $h : ($at->isYesterday() ? 'دیروز ' . $h : Jalali::format($at));
    }

    // ── نوشتن ───────────────────────────────────────────────────

    public function send(string $key, string $body, ?string $topic = null, ?string $batch = null): ParentNote|Message
    {
        abort_unless($this->canWrite($key), 403);
        [$t, $a, $b] = self::parseKey($key);
        $extra = self::ready() ? ['topic' => isset(self::TOPICS[$topic ?? '']) ? $topic : null, 'batch_id' => $batch] : [];
        if ($t === 'u') {
            $row = Message::create(['school_id' => $this->me->school_id ?: User::whereKey($a)->value('school_id'), 'sender_id' => $this->me->id,
                'recipient_id' => $a, 'kind' => 'message', 'body' => trim($body)] + $extra);
        } else {
            $family = $this->mode === 'family';
            $row = ParentNote::create(['school_id' => $this->me->school_id ?: User::whereKey($a)->value('school_id'), 'student_id' => $a, 'staff_id' => $b ?: null,
                'sender_id' => $family ? ($this->familySender() ?: null) : $this->me->id, 'from_parent' => $family, 'body' => trim($body)] + $extra);
        }
        if (! $batch) {   // در پیامِ گروهی نبضِ ۲۰ ثانیه‌ایِ زنگوله کافی است
            $this->touched($key);
        }

        return $row;
    }

    /** زنگوله‌ی طرفِ مقابل بی‌درنگ تازه شود (نبض ۲۰ ثانیه حافظه دارد). */
    private function touched(string $key): void
    {
        rescue(function () use ($key) {
            [$t, $a, $b] = self::parseKey($key);
            $ids = $t === 'u' ? [$a] : ($this->mode === 'family' ? [$b] : [$a, ...DB::table('parent_student')->where('student_id', $a)->pluck('parent_id')->all()]);
            foreach (User::whereIn('id', array_filter($ids))->get() as $u) {
                Notifications::forget($u);
            }
        }, null, false);
    }

    private function rowOf(string $id): ParentNote|Message|null
    {
        return match (true) {
            (bool) preg_match('/^n(\d{1,18})$/', $id, $m) => $this->notes()->find((int) $m[1]),
            (bool) preg_match('/^m(\d{1,18})$/', $id, $m) => $this->messages()->find((int) $m[1]),
            default => null,
        };
    }

    private function ownRow(string $id): ParentNote|Message
    {
        $x = $this->rowOf($id);
        abort_unless($x, 404);
        abort_unless(($x instanceof ParentNote ? $this->noteRow($x) : $this->messageRow($x))['own'], 403);

        return $x;
    }

    public function edit(string $id, string $body): void
    {
        $this->ownRow($id)->update(['body' => trim($body), 'edited_at' => now()]);
    }

    public function delete(string $id): void
    {
        $this->ownRow($id)->delete();
    }

    private function stateKey(string $key): string
    {
        // دانش‌آموز و والدینش یک حساب دارند؛ سنجاقِ بخشِ والدین جداست
        return $this->mode === 'family' && ! $this->me->hasRole(Roles::PARENT) ? 'p' . $key : $key;
    }

    public function setState(string $key, ?bool $pinned, ?bool $archived): void
    {
        abort_unless($this->canSee($key), 403);
        if (! DbSchema::hasTable('conversation_states')) {
            return;
        }
        ConversationState::updateOrCreate(['user_id' => $this->me->id, 'key' => $this->stateKey($key)],
            ($pinned !== null ? ['pinned' => $pinned] : []) + ($archived !== null ? ['archived_at' => $archived ? now() : null] : []));
    }

    // ── جست‌وجو در سابقه ────────────────────────────────────────

    /** @param array{q?:?string,topic?:?string,from?:?string,to?:?string,side?:?string} $f */
    public function search(array $f, int $limit = 60): array
    {
        $q = trim((string) ($f['q'] ?? ''));
        // ی/ي، ک/ك و نیم‌فاصله در متن‌های مردم قاطی است؛ هرکدام یک نویسه‌ی آزاد حساب می‌شود
        $like = $q === '' ? null : '%' . preg_replace(['/[یيىئ]/u', '/[کك]/u', '/[\s\x{200C}]+/u'], ['_', '_', '%'], addcslashes($q, '\\%_')) . '%';
        $ready = self::ready();
        $names = $like ? collect($this->people())->filter(fn ($p) => str_contains(self::plain($p['name']), self::plain($q)))->keys()->all() : [];

        $apply = function (Builder $b, string $mine, bool $titled) use ($f, $like, $ready) {
            $b->when($like, fn ($x) => $x->where(fn ($w) => $w->where('body', 'like', $like)->when($titled, fn ($o) => $o->orWhere('title', 'like', $like))))
                ->when($ready && ! empty($f['topic']), fn ($x) => $x->where('topic', $f['topic']))
                ->when(! empty($f['from']), fn ($x) => $x->where('created_at', '>=', Carbon::parse($f['from'])->startOfDay()))
                ->when(! empty($f['to']), fn ($x) => $x->where('created_at', '<=', Carbon::parse($f['to'])->endOfDay()));
            if (($f['side'] ?? null) === 'sent') {
                $b->whereRaw("($mine)");
            } elseif (($f['side'] ?? null) === 'received') {
                $b->whereRaw("not ($mine)");
            }

            return $b;
        };
        $rows = $apply($this->notes(), $this->noteMineSql(), true)->with('sender:id,name')->latest()->limit($limit)->get()
            ->map(fn ($n) => ['key' => $this->keyOfNote($n)] + $this->noteRow($n))
            ->concat($apply($this->messages(), 'sender_id = ' . (int) $this->me->id, false)->with('sender:id,name')->latest()->limit($limit)->get()
                ->map(fn ($m) => ['key' => $this->keyOfMessage($m)] + $this->messageRow($m)))
            ->sortByDesc('at')->take($limit)->values();

        return [
            'people' => array_values(array_map(fn ($k) => $this->people()[$k], array_slice($names, 0, 8))),
            'items' => $rows->map(fn ($r) => ['key' => $r['key'], 'id' => $r['id'], 'name' => $this->person($r['key'])['name'], 'mine' => $r['mine'],
                'text' => self::excerpt(trim(($r['title'] ? $r['title'] . ' — ' : '') . $r['body']), $q), 'topic' => $r['topic'], 'when' => $r['when'], 'read' => $r['read'] !== null])->all(),
            'full' => $rows->count() >= $limit,
        ];
    }

    private static function plain(string $s): string
    {
        return preg_replace('/[\s\x{200C}]+/u', ' ', strtr(mb_strtolower($s), ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'آ' => 'ا']));
    }

    /** تکه‌ای از متن که کلمه‌ی جست‌وجو در آن است. */
    private static function excerpt(string $text, string $q): string
    {
        $text = preg_replace('/\s+/u', ' ', $text);
        $p = $q !== '' ? mb_strpos(self::plain($text), self::plain($q)) : false;
        $from = $p !== false && $p > 60 ? $p - 40 : 0;

        return ($from ? '…' : '') . Str::limit(mb_substr($text, $from), 150);
    }

    // ── پیامِ گروهی ─────────────────────────────────────────────

    /** @param array<string> $keys گفت‌وگوهایی از people() */
    public function sendGroup(array $keys, string $body, ?string $topic): array
    {
        abort_unless($this->isStaff() && self::ready(), 403);
        $keys = array_values(array_intersect(array_unique($keys), array_keys($this->people())));
        if (! $keys) {
            return ['n' => 0, 'batch' => null];
        }
        $batch = (string) Str::ulid();
        DB::transaction(function () use ($keys, $body, $topic, $batch) {
            foreach ($keys as $k) {
                $this->send($k, $body, $topic, $batch);
            }
        });

        return ['n' => count($keys), 'batch' => $batch];
    }

    /** پیام‌های گروهیِ من: هرکدام چند گیرنده دارد و چند نفر خوانده‌اند. */
    public function groups(int $limit = 20): array
    {
        if (! $this->isStaff() || ! self::ready()) {
            return [];
        }
        $out = [];
        foreach ([$this->notes()->whereRaw($this->noteMineSql()), $this->messages()->where('sender_id', $this->me->id)] as $q) {
            foreach ($q->toBase()->whereNotNull('batch_id')->groupBy('batch_id')
                ->selectRaw('batch_id, count(*) as n, sum(case when read_at is not null then 1 else 0 end) as seen, min(created_at) as at, min(body) as body, min(topic) as topic')
                ->orderByDesc('at')->limit($limit)->get() as $g) {
                $r = $out[$g->batch_id] ?? ['id' => $g->batch_id, 'n' => 0, 'seen' => 0, 'at' => Carbon::parse($g->at)->timestamp, 'when' => self::when(Carbon::parse($g->at)),
                    'body' => Str::limit($g->body, 220), 'topic' => $g->topic];
                $r['n'] += (int) $g->n;
                $r['seen'] += (int) $g->seen;
                $out[$g->batch_id] = $r;
            }
        }
        usort($out, fn ($a, $b) => $b['at'] <=> $a['at']);

        return array_slice($out, 0, $limit);
    }

    /** چه کسی خوانده و چه کسی نه. نخوانده‌ها اول. */
    public function group(string $batch): array
    {
        abort_unless($this->isStaff() && self::ready(), 403);
        $rows = $this->notes()->whereRaw($this->noteMineSql())->where('batch_id', $batch)->get()->map(fn ($n) => ['key' => $this->keyOfNote($n), 'read' => $n->read_at])
            ->concat($this->messages()->where('sender_id', $this->me->id)->where('batch_id', $batch)->get()->map(fn ($m) => ['key' => $this->keyOfMessage($m), 'read' => $m->read_at]));

        return $rows->map(fn ($r) => ['key' => $r['key'], 'name' => $this->person($r['key'])['name'], 'sub' => $this->person($r['key'])['sub'], 'read' => $r['read'] ? self::when($r['read']) : null])
            ->sortBy(fn ($r) => [$r['read'] ? 1 : 0, $r['name']])->values()->all();
    }

    /** از این گفت‌وگوها، آن‌هایی که پیامِ نخوانده‌ی من را دارند. */
    public function unseenOf(array $keys): array
    {
        return array_values(array_filter(array_unique($keys), function ($k) {
            if (! $this->canSee($k)) {
                return false;
            }
            [$n, $m] = $this->inThread($k);

            return $n->whereRaw($this->noteMineSql())->whereNull('read_at')->exists() || $m->where('sender_id', $this->me->id)->whereNull('read_at')->exists();
        }));
    }

    // ── خلاصه برای زنگوله، ماهو و بات ───────────────────────────

    /** پیام‌های نخوانده، هر گفت‌وگو یک ردیف. @return array<int,array{key:string,name:string,role:string,n:int,last:array}> */
    public function unreadRows(int $limit = 40): array
    {
        $rows = $this->notes()->whereRaw($this->noteTheirsSql())->whereNull('read_at')->with('sender:id,name')->latest('id')->limit(300)->get()
            ->map(fn ($n) => ['key' => $this->keyOfNote($n)] + $this->noteRow($n))
            ->concat($this->messages()->where('recipient_id', $this->me->id)->whereNull('read_at')->with('sender:id,name')->latest('id')->limit(300)->get()
                ->map(fn ($m) => ['key' => $this->keyOfMessage($m)] + $this->messageRow($m)));

        $this->load($rows->pluck('key')->unique()->all());

        return $rows->groupBy('key')->map(fn ($g, $key) => collect($this->formerPerson($key))->only(['name', 'role', 'kind', 'sub'])->all()
            + ['key' => $key, 'n' => $g->count(), 'last' => $g->sortByDesc('at')->first(), 'items' => $g->sortBy('at')->values()->all()])
            ->sortByDesc(fn ($r) => $r['last']['at'])->take($limit)->values()->all();
    }

    public function markRead(string $key): void
    {
        if ($this->canSee($key)) {
            $this->thread($key, 1);
        }
    }

    // ── آمارِ مدیر: فقط عدد، بدونِ متن ──────────────────────────

    public function stats(): array
    {
        abort_unless($this->isManager(), 403);
        $teachers = User::role(Roles::TEACHER)->where('school_id', $this->me->school_id)->orderBy('name')->get(['id', 'name', 'avatar']);
        $ids = $teachers->pluck('id')->all() ?: [0];
        $admins = $this->managers($this->me->school_id)->pluck('id')->all();
        $since = now()->subDays(30);
        $zero = ['sent' => 0, 'received' => 0, 'seen' => 0, 'unread' => 0, 'waiting' => 0, 'families' => 0, 'oldest' => null, 'last' => null];
        $S = array_fill_keys($ids, $zero);
        $st = self::staffSql();

        foreach (ParentNote::whereRaw("$st in (" . implode(',', array_map('intval', $ids)) . ')')->where('created_at', '>=', $since)->toBase()
            ->selectRaw("$st as t, from_parent, count(*) as n, sum(case when read_at is not null then 1 else 0 end) as r, max(created_at) as at")->groupBy(DB::raw($st), 'from_parent')->get() as $g) {
            $this->tally($S[$g->t], ! $g->from_parent, $g);
        }
        foreach ([['sender_id', 'recipient_id', true], ['recipient_id', 'sender_id', false]] as [$t, $o, $sent]) {
            foreach (Message::withoutGlobalScopes()->whereIn($t, $ids)->whereNotNull($o)->whereNotIn($o, $admins)->where('created_at', '>=', $since)->toBase()
                ->selectRaw("$t as t, count(*) as n, sum(case when read_at is not null then 1 else 0 end) as r, max(created_at) as at")->groupBy($t)->get() as $g) {
                $this->tally($S[$g->t], $sent, $g);
            }
        }
        // «بی‌پاسخ»: بعد از آخرین پیامِ خانواده یا دانش‌آموز، معلم پاسخی ننوشته است
        $reply = self::replySql(true);
        foreach (ParentNote::whereRaw("$st in (" . implode(',', array_map('intval', $ids)) . ')')->toBase()->selectRaw("$st as t, student_id, "
            . "max(case when from_parent = 1 then id end) as in_id, max(case when from_parent = 1 then created_at end) as in_at, max(case when from_parent = 0 and $reply then id end) as out_id")
            ->groupBy(DB::raw($st), 'student_id')->get() as $g) {
            $S[$g->t]['families']++;
            if ($g->in_id > (int) $g->out_id) {
                $this->waits($S[$g->t], Carbon::parse($g->in_at));
            }
        }
        $pairs = [];
        foreach (Message::withoutGlobalScopes()->where(fn ($w) => $w->whereIn('sender_id', $ids)->orWhereIn('recipient_id', $ids))->whereNotNull('recipient_id')
            ->whereNotIn('sender_id', $admins)->whereNotIn('recipient_id', $admins)->toBase()
            ->selectRaw('sender_id, recipient_id, max(created_at) as at, max(case when ' . self::replySql() . ' then created_at end) as said')->groupBy('sender_id', 'recipient_id')->get() as $g) {
            $t = isset($S[$g->recipient_id]) ? $g->recipient_id : $g->sender_id;
            $o = $t == $g->recipient_id ? $g->sender_id : $g->recipient_id;
            $pairs["$t-$o"][$t == $g->recipient_id ? 'in' : 'out'] = $t == $g->recipient_id ? $g->at : $g->said;
        }
        foreach ($pairs as $k => $p) {
            if (isset($p['in']) && $p['in'] > ($p['out'] ?? '')) {
                $this->waits($S[(int) $k], Carbon::parse($p['in']));
            }
        }

        $rows = $teachers->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'photo' => $t->avatar_url,
            'oldest' => $S[$t->id]['oldest'] ? (int) $S[$t->id]['oldest']->diffInDays(now()) : null,
            'last' => $S[$t->id]['last'] ? self::when(Carbon::parse($S[$t->id]['last'])) : null] + $S[$t->id])->all();

        return ['days' => 30, 'rows' => $rows];
    }

    private function tally(array &$s, bool $sent, object $g): void
    {
        $s[$sent ? 'sent' : 'received'] += (int) $g->n;
        $s[$sent ? 'seen' : 'unread'] += $sent ? (int) $g->r : (int) $g->n - (int) $g->r;
        if ($sent && $g->at > ($s['last'] ?? '')) {
            $s['last'] = $g->at;
        }
    }

    private function waits(array &$s, Carbon $at): void
    {
        $s['waiting']++;
        if (! $s['oldest'] || $at->lt($s['oldest'])) {
            $s['oldest'] = $at;
        }
    }
}
