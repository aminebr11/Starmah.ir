<?php

namespace Tests\Feature\Assistant;

use App\Models\Setting;
use App\Models\XpEntry;
use App\Support\Pii;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

/** ماهو: اطلاعاتِ شخصی به هوش مصنوعی نمی‌رود، نمی‌پرسد و به‌جای جوابِ آماده راهنمایی می‌کند. */
class MahooPrivacyTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    public function test_numbers_are_hidden_but_math_is_not(): void
    {
        $map = [];
        $s = Pii::hide('شماره‌ام ۰۹۱۲۱۲۳۴۵۶۷ و کدِ ملی 0499370899 و ایمیلم ali@test.com است، دوباره ۰۹۱۲۱۲۳۴۵۶۷', $map);
        $this->assertCount(3, $map);
        $this->assertStringNotContainsString('۰۹۱۲', $s);
        $this->assertStringNotContainsString('0499370899', $s);
        $this->assertStringNotContainsString('ali@', $s);
        $this->assertStringContainsString('۰۹۱۲۱۲۳۴۵۶۷', strtr($s, $map));
        $this->assertTrue(Pii::found('0912 123 4567'));
        $this->assertTrue(Pii::found('+98 912 123 4567'));
        foreach (['۱۲۳۴۵۶۷۸۹۰ را به حروف بنویس', '۲۳۴۵ × ۱۲ چند می‌شود؟', '۱ ۲ ۳ ۴ ۵ ۶ ۷ ۸ ۹ ۱۰ را بشمار', '5000000000'] as $math) {
            $this->assertFalse(Pii::found($math), $math);
        }
    }

    public function test_ai_gets_masked_text_small_context_and_the_rules(): void
    {
        $this->seedRoles();
        [$teacher, $classroom, $student] = $this->makeClass($this->makeSchool());
        $student->forceFill(['name' => 'پارسا نمونه‌ای'])->save();
        $classroom->forceFill(['name' => 'کلاسِ یاس'])->save();
        Setting::put('smart_scope', 'all');
        Setting::put('ai_provider', 'anthropic');
        Setting::put('anthropic_key', 'k');
        $sent = null;
        Http::fake(function ($r) use (&$sent) {
            $sent = json_encode($r->data(), JSON_UNESCAPED_UNICODE);

            return Http::response(['content' => [['type' => 'text', 'text' => 'باشد [کاربر]']], 'choices' => [['message' => ['content' => 'باشد [کاربر]'], 'finish_reason' => 'stop']]]);
        });

        $res = $this->actingAs($student)->postJson(route('assistant.chat'), [
            'message' => 'کسر چیست؟ شماره‌ام ۰۹۱۲۱۲۳۴۵۶۷ است', 'history' => [['role' => 'user', 'content' => 'من پارسا نمونه‌ای هستم 0499370899']],
        ])->assertOk()->json();

        $this->assertNotNull($sent, 'هوش مصنوعی باید صدا زده شود');
        foreach (['۰۹۱۲۱۲۳۴۵۶۷', '0499370899', 'پارسا', 'کلاسِ یاس', 'حضور و غیابِ', 'رتبه در کلاس'] as $x) {
            $this->assertStringNotContainsString($x, $sent, $x);
        }
        $this->assertStringContainsString('جوابِ آماده نده', $sent);
        $this->assertStringContainsString('کدِ ملی، عکس یا رمز نپرس', $sent);
        $this->assertStringContainsString('پارسا نمونه‌ای', $res['reply']);
        $this->assertStringContainsString('🔒', $res['reply']);
    }

    public function test_rank_question_compares_the_child_with_themself(): void
    {
        $this->seedRoles();
        $school = $this->makeSchool();
        [, $classroom, $student] = $this->makeClass($school);
        foreach ([500, 400, 300, 200] as $i => $xp) {
            XpEntry::create(['student_id' => $this->addStudent($school, $classroom)->id, 'amount' => $xp, 'reason' => 'x', 'source_type' => 't', 'source_id' => $i + 1]);
        }
        XpEntry::create(['student_id' => $student->id, 'amount' => 50, 'reason' => 'x', 'source_type' => 't', 'source_id' => 9]);
        $ask = fn () => $this->actingAs($student)->postJson(route('assistant.chat'), ['message' => 'رتبه‌ام چنده؟'])->assertOk()->json('reply');
        $this->assertStringContainsString('با خودت مقایسه', $ask());
        $this->assertStringNotContainsString('از ۵', $ask());
        XpEntry::create(['student_id' => $student->id, 'amount' => 900, 'reason' => 'x', 'source_type' => 't', 'source_id' => 10]);
        $this->assertStringContainsString('نفرِ ۱ کلاسی', $ask());
    }
}
