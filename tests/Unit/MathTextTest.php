<?php

namespace Tests\Unit;

use App\Support\MathText;
use PHPUnit\Framework\TestCase;

class MathTextTest extends TestCase
{
    public function test_math_stays_left_to_right_but_clock_and_words_are_untouched(): void
    {
        $nb = "\u{00A0}";
        $this->assertSame("حاصلِ \u{2066}۵۲{$nb}-{$nb}۱۷\u{2069} چند است؟", MathText::show('حاصلِ ۵۲ - ۱۷ چند است؟'));
        $this->assertSame("\u{2066}\u{202D}۳/۴{$nb}+{$nb}۱/۴{$nb}={$nb}؟\u{202C}\u{2069}", MathText::show('۳/۴ + ۱/۴ = ؟'));
        $this->assertSame("در کسرِ \u{2066}\u{202D}۳/۵{$nb}={$nb}؟/۱۰\u{202C}\u{2069}، جای خالی", MathText::show('در کسرِ ۳/۵ = ؟/۱۰، جای خالی'));
        $this->assertSame("\u{2066}□{$nb}+{$nb}۳{$nb}={$nb}۵\u{2069}", MathText::show('□ + ۳ = ۵'));
        $this->assertSame("آیا \u{2066}۲{$nb}+{$nb}۳\u{2069}؟", MathText::show('آیا ۲ + ۳؟'));
        foreach (['۸:۰۰ - ۹:۰۰ — علوم', '10:00 - 11:30', 'کتابِ فارسی - درسِ ۳', 'سه سیب', ''] as $s) {
            $this->assertSame($s, MathText::show($s), $s);
        }
        $this->assertSame('', MathText::show(null));
    }
}
