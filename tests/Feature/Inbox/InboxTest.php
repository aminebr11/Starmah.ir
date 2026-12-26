<?php

namespace Tests\Feature\Inbox;

use App\Models\Message;
use App\Models\ParentNote;
use App\Models\User;
use App\Services\Inbox;
use App\Services\MahooDesk;
use App\Support\Notifications;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

/** «مرکزِ پیام»: چه کسی چه می‌بیند، شمارنده‌ها، رسیدِ خواندن، جست‌وجو و پیامِ گروهی. */
class InboxTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    private User $teacher;

    private User $admin;

    private User $student;

    private User $parent;

    private $school;

    private $class;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seedRoles();
        $this->school = $this->makeSchool();
        [$this->teacher, $this->class, $this->student] = $this->makeClass($this->school);
        $this->admin = $this->makeUser($this->school, Roles::SCHOOL_ADMIN);
        $this->parent = $this->makeUser($this->school, Roles::PARENT);
        DB::table('parent_student')->insert(['parent_id' => $this->parent->id, 'student_id' => $this->student->id]);
    }

    private function f(User $staff): string
    {
        return Inbox::noteKey($this->student->id, $staff->id);
    }

    private function say(User $u, string $key, string $body, array $x = [])
    {
        return $this->actingAs($u)->post(route('messages.store'), ['to' => $key, 'body' => $body] + $x);
    }

    private function props(User $u, string $url): array
    {
        Notifications::forget();

        return $this->actingAs($u)->get($url)->assertOk()->viewData('page')['props'];
    }

    public function test_each_family_thread_belongs_to_one_staff_member_only(): void
    {
        $this->say($this->teacher, $this->f($this->teacher), 'رازِ معلم', ['topic' => 'study'])->assertSessionHasNoErrors();
        $this->say($this->admin, $this->f($this->admin), 'رازِ مدیر')->assertSessionHasNoErrors();

        foreach ([[$this->teacher, 'رازِ معلم', 'رازِ مدیر', $this->admin], [$this->admin, 'رازِ مدیر', 'رازِ معلم', $this->teacher]] as [$me, $mine, $notMine, $other]) {
            $body = json_encode($this->props($me, '/messages'), JSON_UNESCAPED_UNICODE);
            $this->assertStringContainsString($mine, $body);
            $this->assertStringNotContainsString($notMine, $body);
            // کلیدِ گفت‌وگوی دیگری را دستی هم بزند، باز نمی‌شود
            $this->assertNull($this->props($me, '/messages?t=' . $this->f($other))['thread']);
            $this->assertSame([], $this->actingAs($me)->getJson('/messages/search?q=' . urlencode($notMine))->json('items'));
        }
        $this->say($this->teacher, $this->f($this->admin), 'به نامِ مدیر')->assertForbidden();
    }

    public function test_student_never_gets_the_confidential_text(): void
    {
        $this->say($this->teacher, $this->f($this->teacher), 'متنِ محرمانه', ['topic' => 'behavior']);
        foreach (['/messages', '/messages?t=' . $this->f($this->teacher), '/notices', '/family', '/missions'] as $url) {
            $body = json_encode($this->props($this->student, $url), JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('متنِ محرمانه', $body, $url);
        }
        $this->assertSame([], $this->actingAs($this->student)->getJson('/messages/search?q=' . urlencode('محرمانه'))->json('items'));
        $this->actingAs($this->student)->getJson('/family/messages/search?q=x')->assertForbidden();
        $this->actingAs($this->student)->post('/family/messages', ['to' => $this->f($this->teacher), 'body' => 'x'])->assertForbidden();
        $this->say($this->student, $this->f($this->teacher), 'جای والد')->assertForbidden();
        // «خواندمِ» دانش‌آموز روی اعلانِ عمومی، رسیدِ خواندنِ والدین نیست
        $n = ParentNote::firstOrFail();
        $this->actingAs($this->student)->post(route('notices.read', 'f' . $n->id));
        $this->actingAs($this->student)->post(route('notices.read-all'));
        $this->assertNull($n->fresh()->read_at);
    }

    public function test_other_class_teacher_and_other_school_are_refused(): void
    {
        [$t2] = $this->makeClass($this->school);
        $other = $this->makeSchool('other');
        [$t3, , $s3] = $this->makeClass($other);
        $this->say($t2, Inbox::noteKey($this->student->id, $t2->id), 'x')->assertForbidden();
        $this->say($t3, 'u' . $this->student->id, 'x')->assertForbidden();
        $this->say($this->admin, 'u' . $s3->id, 'x')->assertForbidden();
        $this->say($this->parent, Inbox::noteKey($s3->id, $t3->id), 'x')->assertForbidden();
        $this->assertSame(0, Message::withoutGlobalScopes()->count() + ParentNote::count());
        // ستون‌ها و شناسه‌ی دست‌کاری‌شده
        $this->say($this->teacher, $this->f($this->teacher), 'سلام');
        $id = 'n' . ParentNote::max('id');
        $this->actingAs($t2)->put(route('messages.update', $id), ['body' => 'هک'])->assertNotFound();
        $this->actingAs($this->parent)->delete(route('messages.destroy', $id))->assertForbidden();
        $this->assertSame('سلام', ParentNote::firstOrFail()->body);
    }

    public function test_read_receipts_and_counts_agree_everywhere(): void
    {
        $this->say($this->teacher, $this->f($this->teacher), 'یک');
        $this->say($this->teacher, $this->f($this->teacher), 'دو');
        $p = $this->props($this->parent, '/messages');
        $this->assertSame(2, $p['inbox']['counts']['unread']);
        $this->assertSame(2, $p['unreadMessages']);
        $this->assertSame(1, collect(Notifications::unread($this->parent, 30))->where('kind', 'message')->count());

        $t = $this->props($this->teacher, '/messages?t=' . $this->f($this->teacher));
        $this->assertSame(2, $t['inbox']['counts']['unseen']);
        $this->assertNull($t['thread']['items'][0]['read']);

        // والد باز می‌کند → رسید برای معلم؛ شمارنده‌ی همان پاسخ هم صفر است
        $p = $this->props($this->parent, '/messages?t=' . $this->f($this->teacher));
        $this->assertSame(['یک', 'دو'], array_column($p['thread']['items'], 'body'));
        $this->assertSame('n' . ParentNote::min('id'), $p['thread']['firstUnread']);
        $this->assertSame(0, $p['inbox']['counts']['unread']);
        $this->assertSame(0, $p['unreadMessages']);
        $t = $this->props($this->teacher, '/messages?t=' . $this->f($this->teacher));
        $this->assertNotNull($t['thread']['items'][1]['read']);
        $this->assertSame(0, $t['inbox']['counts']['unseen']);

        // پاسخِ والد به معلم برای مدیر شمرده نمی‌شود
        $this->say($this->parent, $this->f($this->teacher), 'چشم');
        $this->assertSame(1, Inbox::unreadCount($this->teacher));
        $this->assertSame(0, Inbox::unreadCount($this->admin));
        $this->assertStringContainsString('۱ پیامِ نخوانده', app(MahooDesk::class)->messages($this->teacher));
        $row = $this->props($this->teacher, '/messages')['inbox']['threads'][0];
        $this->assertSame([1, 2, 1, true], [$row['unread'], $row['sent'], $row['received'], $row['waiting']]);
        $this->assertSame(1, $this->props($this->teacher, '/messages')['inbox']['counts']['waiting']);
    }

    public function test_family_section_behind_pin_uses_the_same_threads(): void
    {
        $this->say($this->teacher, $this->f($this->teacher), 'برای خانواده');
        $s = $this->withSession(["family_unlocked_{$this->student->id}" => true]);
        Notifications::forget();
        $p = $s->actingAs($this->student)->get('/family')->viewData('page')['props'];
        $this->assertSame(1, $p['inbox']['counts']['unread']);
        $this->assertNull(ParentNote::firstOrFail()->read_at, 'تا گفت‌وگو باز نشود خوانده نیست');
        $keys = array_column($p['inbox']['threads'], 'key');
        $this->assertEqualsCanonicalizing([$this->f($this->teacher), $this->f($this->admin)], $keys);
        $s->get('/family?t=' . $this->f($this->teacher));
        $this->assertNotNull(ParentNote::firstOrFail()->read_at);

        $s->post('/family/messages', ['to' => $this->f($this->admin), 'body' => 'فقط برای مدیر'])->assertSessionHasNoErrors();
        $this->assertSame(1, Inbox::unreadCount($this->admin));
        $this->assertSame(0, Inbox::unreadCount($this->teacher));
        $this->assertSame(0, Inbox::unreadCount($this->student), 'نشانِ منوی دانش‌آموز پیامِ والدین را نمی‌شمارد');
        $id = 'n' . ParentNote::max('id');
        $s->put('/family/messages/' . $id, ['body' => 'اصلاح شد'])->assertSessionHasNoErrors();
        $this->assertSame('اصلاح شد', ParentNote::latest('id')->first()->body);
        $s->delete('/family/messages/n' . ParentNote::min('id'))->assertForbidden();
    }

    public function test_group_message_read_list_and_manager_stats_without_text(): void
    {
        $s2 = $this->addStudent($this->school, $this->class);
        $keys = [$this->f($this->teacher), Inbox::noteKey($s2->id, $this->teacher->id), 'u999999', $this->f($this->admin)];
        $this->actingAs($this->teacher)->post(route('messages.group'), ['keys' => $keys, 'body' => 'جلسه‌ی والدین', 'topic' => 'office'])->assertSessionHasNoErrors();
        $this->assertSame(2, ParentNote::count());
        $this->props($this->parent, '/messages?t=' . $this->f($this->teacher));
        $box = Inbox::for($this->teacher);
        $g = $box->groups()[0];
        $this->assertSame([2, 1, 'office'], [$g['n'], $g['seen'], $g['topic']]);
        $rows = $this->actingAs($this->teacher)->getJson(route('messages.group.show', $g['id']))->json('rows');
        $this->assertNull($rows[0]['read']);
        $this->assertNotNull($rows[1]['read']);
        $this->assertSame([], Inbox::for($this->admin)->group($g['id']));
        $this->actingAs($this->parent)->post(route('messages.group'), ['keys' => [$this->f($this->teacher)], 'body' => 'x'])->assertForbidden();

        $this->say($this->parent, $this->f($this->teacher), 'متنِ خصوصیِ والد');
        $stats = Inbox::for($this->admin)->stats();
        $r = $stats['rows'][0];
        $this->assertSame([2, 1, 1, 1, 1], [$r['sent'], $r['seen'], $r['received'], $r['unread'], $r['waiting']]);
        $this->assertStringNotContainsString('خصوصی', json_encode($stats, JSON_UNESCAPED_UNICODE));
        // پیامِ گروهیِ بعدی، سؤالِ والد را «پاسخ‌داده» نمی‌کند؛ پاسخِ واقعی می‌کند
        $box->sendGroup([$this->f($this->teacher)], 'یادآوریِ عمومی', null);
        $this->assertSame(1, Inbox::for($this->teacher)->overview()['counts']['waiting']);
        $this->assertSame(1, Inbox::for($this->admin)->stats()['rows'][0]['waiting']);
        $this->say($this->teacher, $this->f($this->teacher), 'پاسخِ شما');
        $this->assertSame(0, Inbox::for($this->teacher)->overview()['counts']['waiting']);
        $this->assertSame(0, Inbox::for($this->admin)->stats()['rows'][0]['waiting']);
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        Inbox::for($this->teacher)->stats();
    }

    public function test_search_pin_archive_and_old_addresses(): void
    {
        $this->say($this->teacher, $this->f($this->teacher), 'تکلیفِ ریاضی فردا', ['topic' => 'study']);
        $this->say($this->teacher, 'u' . $this->student->id, 'كتاب را بياور');
        $q = fn (string $x) => $this->actingAs($this->teacher)->getJson('/messages/search?' . $x);
        $this->assertCount(1, $q('q=' . urlencode('کتاب را بیاور'))->json('items'));
        $this->assertCount(1, $q('topic=study')->json('items'));
        $this->assertCount(0, $q('q=' . urlencode('%'))->json('items'));
        $this->assertCount(0, $q('to=' . now()->subDay()->toDateString())->json('items'));
        $this->assertCount(2, $q('side=sent')->json('items'));
        $this->assertCount(0, $q('side=received')->json('items'));
        $this->assertNotEmpty($q('q=' . urlencode($this->student->name))->json('people'));

        $this->actingAs($this->teacher)->post(route('messages.state'), ['key' => 'u' . $this->student->id, 'pinned' => true]);
        $this->actingAs($this->teacher)->post(route('messages.state'), ['key' => $this->f($this->teacher), 'archived' => true]);
        $th = collect($this->props($this->teacher, '/messages')['inbox']['threads'])->keyBy('key');
        $this->assertTrue($th['u' . $this->student->id]['pinned']);
        $this->assertTrue($th[$this->f($this->teacher)]['archived']);
        // پیامِ تازه گفت‌وگو را از بایگانی بیرون می‌آورد
        $this->travel(2)->minutes();
        $this->say($this->parent, $this->f($this->teacher), 'ممنون');
        $this->assertFalse(collect($this->props($this->teacher, '/messages')['inbox']['threads'])->keyBy('key')[$this->f($this->teacher)]['archived']);

        $this->actingAs($this->teacher)->get('/family-notes?student=' . $this->student->id)->assertRedirect(route('messages.index', ['student' => $this->student->id]));
        $this->get('/messages?student=' . $this->student->id)->assertRedirect(route('messages.index', ['t' => $this->f($this->teacher)]));
        $this->get('/messages?with=' . $this->parent->id)->assertRedirect(route('messages.index', ['t' => $this->f($this->teacher)]));
        $this->actingAs($this->parent)->get('/messages?with=' . $this->teacher->id)->assertRedirect(route('messages.index', ['t' => $this->f($this->teacher)]));
        $this->actingAs($this->student)->get('/messages?with=' . $this->teacher->id)->assertRedirect(route('messages.index', ['t' => 'u' . $this->teacher->id]));
    }

    public function test_old_rows_are_given_an_owner_and_nothing_is_lost(): void
    {
        $n = fn (array $x) => DB::table('parent_notes')->insertGetId($x + ['school_id' => $this->school->id, 'student_id' => $this->student->id, 'body' => 'ب', 'created_at' => now(), 'updated_at' => now()]);
        $lost = $n(['from_parent' => true]);
        $a = $n(['from_parent' => false, 'sender_id' => $this->admin->id]);
        $b = $n(['from_parent' => true]);
        $c = $n(['from_parent' => false, 'sender_id' => $this->teacher->id]);
        $d = $n(['from_parent' => true]);
        $m = DB::table('messages')->insertGetId(['school_id' => $this->school->id, 'sender_id' => $this->parent->id, 'recipient_id' => $this->teacher->id, 'kind' => 'message', 'body' => 'قدیمی', 'created_at' => now()]);
        $k = DB::table('messages')->insertGetId(['school_id' => $this->school->id, 'sender_id' => $this->student->id, 'recipient_id' => $this->teacher->id, 'kind' => 'message', 'body' => 'بچه', 'created_at' => now()]);
        $mig = require database_path('migrations/2027_01_03_100000_create_inbox.php');
        $mig->up();
        $mig->up();
        $who = DB::table('parent_notes')->orderBy('id')->pluck('staff_id', 'id')->map(fn ($v) => $v === null ? null : (int) $v)->sortKeys()->all();
        $this->assertSame([$lost => null, $a => $this->admin->id, $b => $this->admin->id, $c => $this->teacher->id, $d => $this->teacher->id], $who);
        $this->assertEquals($this->student->id, DB::table('messages')->where('id', $m)->value('student_id'));
        $this->assertNull(DB::table('messages')->where('id', $k)->value('student_id'));

        // یک گفت‌وگو به‌جای دو تا؛ پیامِ بی‌صاحب را هر دو می‌بینند
        $t = $this->props($this->teacher, '/messages?t=' . $this->f($this->teacher));
        $this->assertEqualsCanonicalizing(['n' . $lost, 'n' . $c, 'n' . $d, 'm' . $m], array_column($t['thread']['items'], 'id'));
        $x = $this->props($this->admin, '/messages?t=' . $this->f($this->admin));
        $this->assertEqualsCanonicalizing(['n' . $lost, 'n' . $a, 'n' . $b], array_column($x['thread']['items'], 'id'));
    }

    public function test_history_stays_readable_after_class_change_but_not_writable(): void
    {
        $this->say($this->teacher, $this->f($this->teacher), 'پارسال');
        $this->class->students()->detach($this->student->id);
        $t = $this->props($this->teacher, '/messages?t=' . $this->f($this->teacher))['thread'];
        $this->assertCount(1, $t['items']);
        $this->assertFalse($t['canWrite']);
        $this->say($this->teacher, $this->f($this->teacher), 'امسال')->assertForbidden();
    }

    public function test_sms_reminder_needs_permission_and_unread(): void
    {
        $this->say($this->teacher, $this->f($this->teacher), 'x');
        $this->actingAs($this->teacher)->post(route('messages.remind'), ['keys' => [$this->f($this->teacher)]])->assertSessionHasErrors('sms');
        $this->assertSame([$this->f($this->teacher)], Inbox::for($this->teacher)->unseenOf([$this->f($this->teacher), $this->f($this->admin), 'u' . $this->student->id]));
        $this->actingAs($this->parent)->post(route('messages.remind'), ['keys' => ['u1']])->assertForbidden();
    }
}
