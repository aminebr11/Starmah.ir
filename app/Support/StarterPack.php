<?php

namespace App\Support;

use App\Models\CurriculumChapter;

/**
 * بسته‌ی آغازین: سؤال‌های ریاضی و فارسی، مهارتِ زندگی و مثال‌های حل‌شده.
 *
 * این‌ها فقط «پیشنهاد» هستند و در فایل می‌مانند. تا معلمی سؤالی را نخوانده و
 * تأیید نکرده باشد، نه در بانک است و نه به بچه‌ای نشان داده می‌شود.
 */
class StarterPack
{
    public const LIFE = 'مهارتِ زندگی';

    /** پیشوندِ برچسبی که روی سؤالِ تأییدشده می‌ماند تا دوباره پیشنهاد نشود. */
    public const TAG = 'starter:';

    private const DIFF = ['e' => 'easy', 'm' => 'medium', 'h' => 'hard'];

    /** @return array<int,array<string,mixed>> */
    public static function questions(): array
    {
        static $out = null;
        if ($out !== null) {
            return $out;
        }
        $out = [];
        $grade = $subject = null;
        foreach (self::lines('starter-questions.txt') as $line) {
            if (str_starts_with($line, '==')) {
                [$grade, $subject] = array_map('trim', explode('|', trim($line, '= ')));
                $grade = $grade === 'همه' ? null : $grade;

                continue;
            }
            $p = array_map('trim', explode(' | ', $line));
            $out[] = [
                'key' => substr(Curriculum::fingerprint(($grade ?? '') . ' ' . $p[3]), 0, 16),
                'fp' => Curriculum::fingerprint($p[3]),
                'grade' => $grade, 'subject' => $subject, 'chapter_no' => (int) $p[0], 'difficulty' => self::DIFF[$p[1]], 'topic' => $p[2],
                'type' => 'mc', 'prompt' => $p[3],
                'choices' => array_map(fn ($v, $i) => ['value' => $v, 'correct' => $i === 0], array_slice($p, 4, 4), range(0, 3)),
                'hint' => $p[8], 'explanation' => $p[9], 'check' => $p[10] ?? null,
            ];
        }

        return $out;
    }

    /** مثال‌های حل‌شده برای پایه‌های داده‌شده (خالی = همه). */
    public static function examples(array $grades = []): array
    {
        $out = [];
        foreach (self::lines('worked-examples.txt') as $line) {
            $p = array_map('trim', explode(' | ', $line));
            if (! $grades || in_array($p[0], $grades, true)) {
                $out[] = ['grade' => $p[0], 'subject' => $p[1], 'title' => $p[2], 'prompt' => $p[3],
                    'steps' => array_map('trim', explode('؛', $p[4])), 'answer' => $p[5]];
            }
        }

        return $out;
    }

    /** فصلِ سراسریِ متناظر، فقط اگر هنوز همان عنوانِ پیشنهادی را داشته باشد. */
    public static function chapterFor(array $q): ?CurriculumChapter
    {
        if (! $q['chapter_no'] || ! $q['grade']) {
            return null;
        }
        $title = \Database\Seeders\CurriculumChapterSeeder::data()[$q['grade']][$q['subject']][$q['chapter_no'] - 1]['title'] ?? null;

        return $title ? CurriculumChapter::whereNull('school_id')->where('grade', $q['grade'])->where('subject', $q['subject'])
            ->where('title', $title)->first() : null;
    }

    private static function lines(string $file): array
    {
        return array_values(array_filter(
            array_map('trim', file(database_path('data/' . $file), FILE_IGNORE_NEW_LINES)),
            fn ($l) => $l !== '' && $l[0] !== '#'
        ));
    }
}
