<?php

namespace App\Http\Controllers;

use App\Models\LabRun;
use App\Models\Mission;
use App\Models\MissionCompletion;
use App\Support\Lab;
use App\Support\MissionAccess;
use App\Support\Roles;
use App\Support\XpRules;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** «🔬 آزمایشگاه»: بازیِ آزاد با ابزارها و چالش‌هایی که سرور می‌سازد و بررسی می‌کند. */
class LabController extends Controller
{
    /** دو فرصت برای هر چالش؛ بعد جواب با توضیح نشان داده می‌شود. */
    private const TRIES = 2;

    public function show(Request $request, ?string $tool = null): Response
    {
        abort_if($tool !== null && ! isset(Lab::TOOLS[$tool]), 404);
        $user = $request->user();
        $student = $user->hasRole(Roles::STUDENT);
        $mission = $student && $tool && $request->integer('mission') ? $this->mission($user, $request->integer('mission'), $tool) : null;

        return Inertia::render('Lab', [
            'tools' => collect(Lab::TOOLS)->map(fn ($t, $k) => ['key' => $k] + $t)->values(),
            'tool' => $tool,
            'line' => array_combine(['min', 'max', 'minor', 'major', 'div'], Lab::lineRange($this->grade($user, $student))),
            'isStudent' => $student,
            'solved' => $student && $tool ? LabRun::solvedToday($user->id, $tool) : 0,
            'mission' => $mission,
        ]);
    }

    private function mission($user, int $id, string $tool): ?array
    {
        if (! LabRun::ready()) {
            return null;
        }
        $m = MissionAccess::availableFor($user)->whereKey($id)->where('type', 'lab')->where('tool', $tool)->first();

        return $m ? [
            'id' => $m->id, 'title' => $m->title, 'need' => (int) $m->question_count,
            'xp' => XpRules::apply($user, 'mission', (int) $m->xp_reward),
            'done' => MissionCompletion::where('mission_id', $m->id)->where('student_id', $user->id)->whereDate('play_date', now()->toDateString())->exists(),
        ] : null;
    }

    private function grade($user, bool $student): int
    {
        $g = $student
            ? ($user->classrooms()->value('classrooms.grade') ?: $user->grade)
            : \App\Models\Classroom::where('teacher_id', $user->id)->orderBy('id')->value('grade');

        return Lab::gradeNo($g);
    }

    public function challenge(Request $request, string $tool): JsonResponse
    {
        abort_unless(isset(Lab::TOOLS[$tool]), 404);
        $user = $request->user();
        $old = $request->session()->get("lab.$tool.prompt");
        $c = Lab::challenge($tool, $this->grade($user, $user->hasRole(Roles::STUDENT)), $old);
        $c['id'] = random_int(1, 2_000_000_000);
        $c['tries'] = 0;
        $request->session()->put("lab.$tool", $c);

        return response()->json(['id' => $c['id'], 'prompt' => $c['prompt'], 'goal' => $c['goal']]);
    }

    public function check(Request $request, string $tool): JsonResponse
    {
        abort_unless(isset(Lab::TOOLS[$tool]), 404);
        $data = $request->validate(['id' => ['required', 'integer'], 'answer' => ['present']]);
        $c = $request->session()->get("lab.$tool");
        abort_if(! $c || $c['id'] !== (int) $data['id'], 409, 'این چالش قدیمی است؛ یک چالشِ تازه بگیر.');

        $res = Lab::check($tool, $c, $data['answer']);
        $c['tries']++;
        $done = $res['ok'] || $c['tries'] >= self::TRIES;
        // چالشِ تمام‌شده دوباره شمرده نشود؛ متنش می‌ماند تا بعدی تکراری نباشد
        $request->session()->put("lab.$tool", $done ? ['id' => null, 'prompt' => $c['prompt']] : $c);

        $user = $request->user();
        $solved = null;
        if ($user->hasRole(Roles::STUDENT) && LabRun::ready()) {
            $run = LabRun::firstOrCreate(['student_id' => $user->id, 'tool' => $tool, 'day' => now()->toDateString()]);
            if ($done) {
                $run->increment('tried');
            }
            if ($res['ok']) {
                $run->increment('solved');
            }
            $solved = (int) $run->solved;
        }

        return response()->json([
            'ok' => $res['ok'], 'done' => $done, 'solved' => $solved,
            'note' => $res['ok'] ? null : $res['note'],
            'hint' => $done ? null : $c['hint'],
            'why' => $done ? $c['why'] : null,
            'answer' => $done && ! $res['ok'] ? Lab::answerText($tool, $c) : null,
        ]);
    }
}
