<?php

namespace Database\Seeders;

use App\Models\CurriculumBook;
use App\Models\CurriculumChapter;
use App\Support\Curriculum;
use Illuminate\Database\Seeder;

/**
 * فصل‌های «پیشنهادیِ» کتاب‌های دبستان — سراسری و قابلِ ویرایش در «ادمین کل → دروس و کتاب‌ها».
 *
 * فهرست در database/data/chapters.txt است. به کتابی که از قبل فصل دارد دست
 * نمی‌زند؛ تنها استثنا متن‌های قدیمیِ خودِ ماست (OLD و CORRECTIONS) و آن
 * هم فقط اگر کسی ویرایشش نکرده باشد: ردیف‌ها می‌مانند و عنوان و شماره‌شان
 * درست می‌شود تا سؤال‌هایی که به فصل وصل‌اند جابه‌جا نشوند.
 */
class CurriculumChapterSeeder extends Seeder
{
    /** فهرستِ قدیمی به ترتیبِ شماره → شماره‌ی همان مبحث در فهرستِ تازه. */
    private const OLD = [
        'چهارم' => ['عدد و الگوهای عددی' => 1, 'کسر' => 2, 'ضرب و تقسیم' => 3, 'اندازه‌گیری' => 4,
            'عددهای مخلوط و کسرهای اعشاری' => 5, 'محیط و مساحت' => 6, 'آمار و احتمال' => 7],
        'پنجم' => ['عدد و الگوهای عددی' => 1, 'کسر' => 2, 'عدد اعشاری' => 5, 'تقارن و مختصات' => 4,
            'اندازه‌گیری' => 6, 'تناسب و درصد' => 3, 'آمار و احتمال' => 7],
    ];

    /** اصلاح‌های بعدیِ فهرستِ خودمان: ردیف فقط اگر عیناً همان متنِ قدیمی باشد عوض می‌شود. [پایه، درس، شماره، عنوانِ قدیمی، درس‌های قدیمی] */
    private const CORRECTIONS = [
        ['پنجم', 'هدیه‌های آسمانی', 3, 'درس سوم (عنوان را از کتاب بنویسید)', []],
        ['پنجم', 'مطالعات اجتماعی', 2, 'سرزمین ما', ['جمعیت ایران', 'منابع آب ایران', 'نواحی صنعتی مهم ایران', 'راه‌ها و حمل و نقل ۱', 'راه‌ها و حمل و نقل ۲']],
    ];

    /** @return array<string,array<string,string>> پایه → درس → منبعِ فهرست (برای نمایش در پنل) */
    public static function sources(): array
    {
        $out = [];
        foreach (file(database_path('data/chapters.txt'), FILE_IGNORE_NEW_LINES) as $line) {
            if (str_starts_with($line, '==')) {
                [$g, $s, $src] = array_pad(array_map('trim', explode('|', trim($line, '= '))), 3, '');
                $out[$g][$s] = $src;
            }
        }

        return $out;
    }

    /** @return array<string,array<string,array<int,array{title:string,lessons:array<int,string>}>>> پایه → درس → فصل‌ها */
    public static function data(): array
    {
        $out = [];
        $grade = $subject = null;
        foreach (file(database_path('data/chapters.txt'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            if (str_starts_with($line, '==')) {
                [$grade, $subject] = array_map('trim', explode('|', trim($line, '= ')));   // بخشِ سوم: sources()

                continue;
            }
            $parts = array_map('trim', explode('؛', $line));
            $out[$grade][$subject][] = ['title' => array_shift($parts), 'lessons' => $parts];
        }

        return $out;
    }

    public function run(): void
    {
        $data = self::data();
        $this->correct($data);
        foreach ($data as $grade => $subjects) {
            $level = Curriculum::levelOf($grade);
            foreach ($subjects as $subject => $chapters) {
                $rows = CurriculumChapter::whereNull('school_id')->where('grade', $grade)->where('subject', $subject)->orderBy('number')->get();
                if ($rows->isNotEmpty()) {
                    $this->fixOld($rows, $subject === 'ریاضی' ? (self::OLD[$grade] ?? []) : [], $chapters);

                    continue;
                }
                $book = CurriculumBook::where('level', $level)->where('grade', $grade)->where('name', $subject)->value('id');
                foreach ($chapters as $i => $c) {
                    CurriculumChapter::create(['school_id' => null, 'grade' => $grade, 'subject' => $subject, 'number' => $i + 1,
                        'title' => $c['title'], 'lessons' => $c['lessons'] ?: null, 'level' => $level, 'curriculum_book_id' => $book]);
                }
            }
        }
    }

    private function correct(array $data): void
    {
        foreach (self::CORRECTIONS as [$grade, $subject, $number, $title, $lessons]) {
            $new = $data[$grade][$subject][$number - 1] ?? null;
            CurriculumChapter::whereNull('school_id')->where('grade', $grade)->where('subject', $subject)
                ->where('number', $number)->where('title', $title)->get()
                ->filter(fn ($r) => $new && array_values((array) $r->lessons) === $lessons)
                ->each(fn ($r) => $r->update(['title' => $new['title'], 'lessons' => $new['lessons'] ?: null]));
        }
    }

    private function fixOld($rows, array $old, array $chapters): void
    {
        $untouched = $old && $rows->pluck('title')->all() === array_keys($old)
            && $rows->every(fn ($r) => empty($r->lessons) && $r->is_active !== false);
        if (! $untouched) {
            return;
        }
        foreach ($rows as $r) {
            $n = $old[$r->title];
            $r->update(['number' => $n, 'title' => $chapters[$n - 1]['title'], 'lessons' => $chapters[$n - 1]['lessons'] ?: null]);
        }
    }
}
