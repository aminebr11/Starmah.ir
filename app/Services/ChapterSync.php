<?php

namespace App\Services;

use App\Models\CurriculumBook;
use App\Models\CurriculumChapter;
use App\Support\Curriculum;
use App\Support\DbSchema;
use Database\Seeders\CurriculumChapterSeeder;
use Illuminate\Support\Facades\DB;

/**
 * تطبیقِ فصل‌های ثبت‌شده با فهرستِ کتاب (database/data/chapters.txt).
 *
 * فقط پیشنهاد می‌دهد؛ هر تغییر با تیکِ ادمین اعمال می‌شود. شناسه‌ی ردیف‌ها عوض
 * نمی‌شود تا سؤال‌ها به فصلِ خودشان وصل بمانند، و هیچ فصلی حذف نمی‌شود: فصلِ
 * اضافه‌ی بی‌سؤال فقط پنهان می‌شود.
 */
class ChapterSync
{
    private const USED_IN = ['smart_question_bank', 'smart_exams', 'smart_exam_questions', 'edu_games', 'edu_game_questions', 'grade_columns', 'learning_objectives'];

    /** @return array<int,array{grade:string,subject:string,source:string,total:int,changes:array}> */
    public function compare(array $grades): array
    {
        $data = CurriculumChapterSeeder::data();
        $sources = CurriculumChapterSeeder::sources();
        $rows = CurriculumChapter::whereNull('school_id')->whereIn('grade', $grades)->where('is_active', true)
            ->orderBy('number')->orderBy('id')->get()->groupBy(fn ($r) => $r->grade . '|' . $r->subject);
        $used = $this->usage($rows->flatten()->pluck('id')->all());

        $out = [];
        foreach ($grades as $grade) {
            foreach (CurriculumBook::where('grade', $grade)->where('is_active', true)->orderBy('sort')->pluck('name') as $subject) {
                $book = $data[$grade][$subject] ?? null;
                $out[] = ['grade' => $grade, 'subject' => $subject, 'source' => $sources[$grade][$subject] ?? '', 'total' => count($book ?? []),
                    'changes' => $book ? $this->diff($book, $rows->get($grade . '|' . $subject, collect()), $used) : []];
            }
        }

        return $out;
    }

    private function diff(array $book, $rows, array $used): array
    {
        $fp = fn ($s) => Curriculum::fingerprint($s);
        $left = $rows->keyBy('id');
        $pair = [];
        // اول هم‌نام‌ها، بعد هم‌شماره‌هایی که نامشان فرق دارد
        foreach ($book as $i => $c) {
            $hit = $left->first(fn ($r) => $fp($r->title) === $fp($c['title']));
            if ($hit) {
                $pair[$i] = $hit;
                $left->forget($hit->id);
            }
        }
        foreach ($book as $i => $c) {
            if (! isset($pair[$i]) && ($hit = $left->first(fn ($r) => $r->number === $i + 1))) {
                $pair[$i] = $hit;
                $left->forget($hit->id);
            }
        }

        $out = [];
        foreach ($book as $i => $c) {
            $new = ['number' => $i + 1, 'title' => $c['title'], 'lessons' => $c['lessons']];
            $r = $pair[$i] ?? null;
            if (! $r) {
                $out[] = ['key' => 'n' . ($i + 1), 'kind' => 'add', 'old' => null, 'new' => $new, 'used' => 0, 'safe' => true];

                continue;
            }
            $old = ['number' => $r->number, 'title' => $r->title, 'lessons' => array_values((array) $r->lessons)];
            $sameTitle = $fp($old['title']) === $fp($new['title']);
            $sameLessons = $fp(implode('|', $old['lessons'])) === $fp(implode('|', $new['lessons']));
            if ($sameTitle && $sameLessons && $old['number'] === $new['number']) {
                continue;
            }
            $n = $used[$r->id] ?? 0;
            // «امن»: نامِ فصل همان است، یا هنوز سؤالی به آن وصل نیست
            $out[] = ['key' => 'c' . $r->id, 'kind' => $sameTitle ? 'fix' : 'rename', 'old' => $old, 'new' => $new, 'used' => $n, 'safe' => $sameTitle || $n === 0];
        }
        foreach ($left as $r) {
            $n = $used[$r->id] ?? 0;
            $out[] = ['key' => 'x' . $r->id, 'kind' => 'extra', 'old' => ['number' => $r->number, 'title' => $r->title, 'lessons' => array_values((array) $r->lessons)],
                'new' => null, 'used' => $n, 'safe' => false];
        }

        return $out;
    }

    /** فقط تغییرهایی که هنوز در مقایسه‌ی تازه هستند و ادمین تیکشان زده. @return int تعدادِ تغییرِ اعمال‌شده */
    public function apply(string $grade, string $subject, array $keys): int
    {
        $set = collect($this->compare([$grade]))->firstWhere('subject', $subject);
        $level = Curriculum::levelOf($grade);
        $book = CurriculumBook::where('level', $level)->where('grade', $grade)->where('name', $subject)->value('id');

        return DB::transaction(function () use ($set, $keys, $grade, $subject, $level, $book) {
            $n = 0;
            foreach ($set['changes'] ?? [] as $c) {
                if (! in_array($c['key'], $keys, true)) {
                    continue;
                }
                $new = $c['new'] ? ['number' => $c['new']['number'], 'title' => $c['new']['title'], 'lessons' => $c['new']['lessons'] ?: null] : null;
                if ($c['kind'] === 'add') {
                    CurriculumChapter::create($new + ['school_id' => null, 'grade' => $grade, 'subject' => $subject, 'level' => $level, 'curriculum_book_id' => $book]);
                } elseif ($c['kind'] === 'extra') {
                    if ($c['used'] > 0) {
                        continue;
                    }
                    CurriculumChapter::whereKey((int) substr($c['key'], 1))->update(['is_active' => false]);
                } else {
                    CurriculumChapter::findOrFail((int) substr($c['key'], 1))->update($new);
                }
                $n++;
            }

            return $n;
        });
    }

    /** @return array<int,int> شناسه‌ی فصل → تعدادِ چیزهایی که به آن وصل‌اند */
    private function usage(array $ids): array
    {
        $out = [];
        foreach ($ids ? self::USED_IN : [] as $t) {
            if (! DbSchema::hasColumn($t, 'chapter_id')) {
                continue;
            }
            foreach (DB::table($t)->whereIn('chapter_id', $ids)->groupBy('chapter_id')->selectRaw('chapter_id, count(*) as n')->get() as $r) {
                $out[$r->chapter_id] = ($out[$r->chapter_id] ?? 0) + (int) $r->n;
            }
        }

        return $out;
    }
}
