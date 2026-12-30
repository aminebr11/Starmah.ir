<?php

namespace Tests\Unit;

use Tests\TestCase;

/** بولد باید با فونتِ خودمان کشیده شود (از ۱۲۷ تا ۱۳۲ با فونتِ دستگاه کشیده می‌شد). */
class FontFacesTest extends TestCase
{
    public function test_every_weight_range_of_a_family_has_the_main_letters(): void
    {
        preg_match_all("/font-family:'([^']+)';src:url\\(([^)]+)\\).*?font-weight:([\\d ]+);.*?unicode-range:([^}]+)}/", view('partials.fonts')->render(), $m, PREG_SET_ORDER);
        $groups = [];
        foreach ($m as [, $family, $url, $weight, $range]) {
            $groups[$family][$weight][] = $range;
            $this->assertFileExists(public_path(ltrim($url, '/')));
        }
        $this->assertSame(['Vazirmatn', 'Starmah', 'Baloo Bhaijaan 2'], array_keys($groups));
        foreach ($groups as $family => $weights) {
            $edges = [];
            foreach ($weights as $w => $ranges) {
                // مرورگر فقط فایل‌های هم‌وزن را ترکیب می‌کند؛ پس «ی» و «ا» باید در هر بازه باشند
                $this->assertMatchesRegularExpression('/U\+06CC/', implode(',', $ranges), "{$family} {$w}");
                $this->assertMatchesRegularExpression('/U\+06(00|21)-0655/', implode(',', $ranges), "{$family} {$w}");
                $edges[] = array_map('intval', explode(' ', (string) $w)) + [1 => (int) $w];
            }
            sort($edges);
            for ($i = 1; $i < count($edges); $i++) {
                $this->assertGreaterThan($edges[$i - 1][1], $edges[$i][0], "بازه‌های وزنیِ {$family} روی هم افتاده‌اند");
            }
        }
    }
}
