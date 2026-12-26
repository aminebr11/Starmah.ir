<?php

namespace App\Services;

use App\Models\SmartQuestionBank;
use App\Models\User;
use App\Support\BankAccess;
use App\Support\Bot\BotParser as P;
use App\Support\DbSchema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * «یک سؤال از من بپرس»: تمرینِ کوتاه و بی‌نمره وسطِ گفت‌وگو با ماهو.
 *
 * سؤال از بانکِ معلمِ همین بچه می‌آید (اول از درسی که مرور لازم دارد). دو فرصت: بعد از اشتباهِ اول
 * فقط راهنما، بعد از دومی جواب و توضیح. جوابِ درست هیچ‌وقت پیش از آن به مرورگر نمی‌رود.
 */
class MahooPractice
{
    private const TTL = 3600;

    public function __construct(private ReviewMissionBuilder $review) {}

    /** @return array{reply:string,action?:array,next?:array} */
    public function ask(User $student, string $message = ''): array
    {
        $rooms = $student->classrooms()->with('teacher')->get();
        $teacher = $rooms->pluck('teacher')->filter()->first();
        if (! $teacher) {
            return ['reply' => 'هنوز عضوِ کلاسی نیستی؛ وقتی کلاست مشخص شد با هم تمرین می‌کنیم.'];
        }
        $lesson = collect(P::LESSONS)->first(fn ($l) => P::has($message, $l));
        $seen = Cache::get($this->key($student), []);
        $q = $lesson ? null : $this->fromReview($student, $seen);
        $base = fn () => $this->bank($teacher, $rooms->pluck('grade')->filter()->unique()->values()->all())
            ->when($lesson, fn ($w) => $w->where(fn ($x) => $x->where('subject', 'like', "%{$lesson}%")->orWhere('book', 'like', "%{$lesson}%")));
        $q ??= $this->pick($base()->when($seen, fn ($w) => $w->whereNotIn('id', $seen)));
        if (! $q && $seen && ($q = $this->pick($base()))) {
            $seen = [];   // همه را دیده؛ از اول
        }
        if (! $q) {
            return ['reply' => ($lesson ? "در بانکِ سؤالِ کلاست هنوز سؤالِ {$lesson} نیست." : 'در بانکِ سؤالِ کلاست هنوز سؤالی نیست.') . ' تا معلمت اضافه کند، «آزمایشگاه» یا «دنیای بازی‌ها» را امتحان کن 🎮'];
        }
        Cache::put($this->key($student), array_slice([...$seen, $q->id], -40), now()->addHours(6));

        $order = array_keys(array_filter($q->choices ?? [], fn ($c) => trim((string) ($c['value'] ?? '')) !== ''));
        shuffle($order);

        return [
            'reply' => '🧠 این یک تمرینِ دوستانه است؛ نمره ندارد و دو فرصت داری.',
            'action' => ['type' => 'quiz', 'about' => trim(implode(' · ', array_filter([$q->subject, $q->topic ?: $q->chapter]))),
                'prompt' => (string) $q->prompt, 'choices' => array_map(fn ($i) => (string) $q->choices[$i]['value'], $order),
                'token' => $this->token($student, $q->id, $order, 0)],
        ];
    }

    /** @return array{ok:bool,done:bool,reply:string,right?:int,token?:string,next?:array} */
    public function answer(User $student, string $token, int $choice): array
    {
        $d = rescue(fn () => json_decode(Crypt::decryptString($token), true), null, false);
        if (! is_array($d) || ($d['k'] ?? '') !== 'practice' || (int) ($d['u'] ?? 0) !== $student->id || ($d['x'] ?? 0) < time()
            || ! ($q = SmartQuestionBank::withoutGlobalScopes()->find((int) $d['b']))) {
            return ['ok' => false, 'done' => true, 'reply' => 'این سؤال قدیمی شده؛ یکی دیگر بپرسم؟', 'next' => $this->again($q ?? null)];
        }
        $right = -1;
        foreach ($d['o'] as $pos => $i) {
            if (! empty($q->choices[$i]['correct'])) {
                $right = $pos;
            }
        }
        $why = trim((string) $q->explanation);
        if ($choice === $right) {
            return ['ok' => true, 'done' => true, 'right' => $right, 'next' => $this->again($q),
                'reply' => ($d['n'] ? '👏 آفرین! در تلاشِ دوم پیدایش کردی.' : '🎉 آفرین، درست است!') . ($why !== '' ? "\n💡 {$why}" : '')];
        }
        if ((int) $d['n'] === 0) {
            $hint = trim((string) $q->hint);

            return ['ok' => false, 'done' => false, 'token' => $this->token($student, $q->id, $d['o'], 1),
                'reply' => '🤔 هنوز نه؛ یک فرصتِ دیگر داری.' . ($hint !== '' ? "\n💡 راهنما: {$hint}" : ' سؤال را یک بار آرام بخوان و گزینه‌های نادرست را کنار بگذار.')];
        }
        $ans = $right >= 0 ? (string) $q->choices[$d['o'][$right]]['value'] : '';

        return ['ok' => false, 'done' => true, 'right' => $right, 'next' => $this->again($q),
            'reply' => "🌱 اشکالی ندارد، همین‌طور یاد می‌گیریم.\n✅ جواب: {$ans}" . ($why !== '' ? "\n💡 {$why}" : '')];
    }

    private function again(?SmartQuestionBank $q): array
    {
        $next = [['t' => '🧠 سؤالِ بعدی', 'q' => $q?->subject ? "یک سؤالِ {$q->subject} دیگر بپرس" : 'یک سؤال دیگر بپرس']];
        if ($q?->subject) {
            $next[] = ['t' => '🔀 از یک درسِ دیگر', 'q' => 'یک سؤال از من بپرس'];
        }

        return $next;
    }

    /** اول چیزی که موتورِ مرور می‌گوید این بچه لازم دارد. */
    private function fromReview(User $student, array $seen): ?SmartQuestionBank
    {
        $items = rescue(fn () => $this->review->build($student, 6), [], false);
        $busy = $this->inExams(array_map(fn ($i) => $i['bank']->id, $items));

        return collect($items)->pluck('bank')->first(fn ($q) => ! in_array($q->id, $seen, true) && ! in_array($q->id, $busy, true) && $this->usable($q));
    }

    private function bank(User $teacher, array $grades)
    {
        return BankAccess::visibleQuery($teacher)->whereIn('type', ['mc', 'tf'])
            ->where(fn ($q) => $q->whereNull('approval')->orWhere('approval', 'approved'))
            ->whereNull('media_path')
            ->when($grades, fn ($q) => $q->where(fn ($w) => $w->whereNull('grade')->orWhereIn('grade', $grades)));
    }

    private function pick($query): ?SmartQuestionBank
    {
        $rows = $query->inRandomOrder()->limit(12)->get();
        $busy = $this->inExams($rows->pluck('id')->all());

        return $rows->first(fn ($q) => ! in_array($q->id, $busy, true) && $this->usable($q));
    }

    /** سؤالِ آزمونی که هنوز تمام نشده در تمرین نمی‌آید (جوابش لو نرود). @return array<int,int> */
    private function inExams(array $ids): array
    {
        return $ids && DbSchema::hasTable('smart_exam_questions') ? rescue(fn () => DB::table('smart_exam_questions')->join('smart_exams', 'smart_exams.id', '=', 'smart_exam_questions.smart_exam_id')
            ->whereIn('bank_id', $ids)->whereIn('smart_exams.status', ['draft', 'published'])->pluck('bank_id')->map(fn ($v) => (int) $v)->all(), [], false) : [];
    }

    private function usable(SmartQuestionBank $q): bool
    {
        // شکلِ درونِ متن در گفت‌وگو کشیده نمی‌شود
        return RemediationService::playable(['type' => $q->type, 'choices' => $q->choices]) && ! str_contains((string) $q->prompt, '<svg') && blank($q->media_path);
    }

    private function token(User $s, int $bank, array $order, int $tries): string
    {
        return Crypt::encryptString(json_encode(['k' => 'practice', 'u' => $s->id, 'b' => $bank, 'o' => $order, 'n' => $tries, 'x' => time() + self::TTL]));
    }

    private function key(User $s): string
    {
        return "mahoo-practice:{$s->id}";
    }
}
