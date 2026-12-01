<?php

namespace Tests\Feature;

use App\Models\JoinedRoom;
use App\Models\MessageRoom;
use App\Models\PushSubscription;
use App\Models\RoomView;
use App\Models\User;
use App\Push\PushGateway;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AccountHelpers;
use Tests\Support\FakePushGateway;
use Tests\TestCase;

/**
 * 「正看著這間房」的回報:同帳號一台在看,整個帳號都不推;其他台得知是哪一間(決策 9vsz-4、13vsz-7b)。
 * 已讀與未讀數在 UnreadCountTest。
 * 每一台各記一筆,一台回報離開只清掉自己那一筆,立刻恢復推送(決策 11vsz-2c、2d、2e)。
 */
class RoomViewingTest extends TestCase
{
    use AccountHelpers, RefreshDatabase;

    private FakePushGateway $gateway;

    private MessageRoom $room;

    private User $sender;

    private User $mate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gateway = new FakePushGateway;
        $this->app->instance(PushGateway::class, $this->gateway);

        $this->room = MessageRoom::factory()->create();
        $this->sender = User::factory()->joined($this->room)->create();
        $this->mate = User::factory()->joined($this->room)->create();
        foreach (['mate-laptop', 'mate-phone'] as $device) {
            $endpoint = "https://fcm.googleapis.com/fcm/send/{$device}";
            $this->mate->pushSubscriptions()->create([
                'endpoint' => $endpoint,
                'endpoint_hash' => PushSubscription::hashEndpoint($endpoint),
                'p256dh' => 'k',
                'auth' => 'a',
            ]);
        }
    }

    private function reportViewing(User $user, ?string $roomId = null, string $viewer = 'tab-1'): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user)->postJson(route('room-views.store'), [
            'room_id' => $roomId ?? $this->room->id,
            'viewer' => $viewer,
            'last_message_id' => null,
        ]);
    }

    private function reportLeaving(User $user, ?string $roomId = null, string $viewer = 'tab-1'): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($user)->postJson(route('room-views.leave'), [
            'room_id' => $roomId ?? $this->room->id,
            'viewer' => $viewer,
        ]);
    }

    private function senderPosts(string $text = 'hi'): void
    {
        $this->actingAs($this->sender)->postJson(route('rooms.messages.store', $this->room), ['message_content' => $text])->assertCreated();
    }

    // ── 回報(9vsz-4a)─────────────────────────────────

    public function test_a_logged_in_account_reports_that_it_is_viewing_its_room(): void
    {
        $this->reportViewing($this->mate)->assertOk();
    }

    public function test_guests_cannot_report(): void
    {
        $this->useDatabaseSessions();
        $this->browserJson('POST', '/api/room-views', ['room_id' => $this->room->id, 'viewer' => 'tab-1'])
            ->assertUnauthorized();
    }

    /** 回報沒加入(或已離開)的房,不算正看著任何一間 */
    public function test_reporting_a_room_the_account_has_not_joined_is_refused_and_does_not_silence_pushes(): void
    {
        $elsewhere = MessageRoom::factory()->create();

        $this->reportViewing($this->mate, $elsewhere->id)->assertNotFound();
        $this->senderPosts();

        $this->assertCount(2, $this->gateway->sent);
    }

    // ── 推送前的跳過(9vsz-4a、4b)──────────────────────────

    public function test_while_any_device_of_an_account_is_viewing_no_device_of_that_account_gets_the_push(): void
    {
        $this->reportViewing($this->mate)->assertOk();

        $this->travel(59)->seconds();
        $this->senderPosts();

        $this->assertSame([], $this->gateway->sent);
    }

    public function test_viewing_one_room_does_not_silence_another_accounts_pushes(): void
    {
        $third = User::factory()->joined($this->room)->create();
        $endpoint = 'https://fcm.googleapis.com/fcm/send/third-phone';
        $third->pushSubscriptions()->create([
            'endpoint' => $endpoint, 'endpoint_hash' => PushSubscription::hashEndpoint($endpoint), 'p256dh' => 'k', 'auth' => 'a',
        ]);

        $this->reportViewing($this->mate)->assertOk();
        $this->senderPosts();

        $this->assertSame([$endpoint], $this->gateway->endpoints());
    }

    /** 「正看著就不推」只看那一間:這個帳號此刻正看著另一間,這間照推(決策 13vsz-5a) */
    public function test_viewing_another_joined_room_does_not_silence_this_one(): void
    {
        $other = MessageRoom::factory()->create();
        JoinedRoom::join($this->mate->id, $other->id);
        $this->reportViewing($this->mate, $other->id)->assertOk();

        $this->senderPosts();

        $this->assertCount(2, $this->gateway->sent);
    }

    public function test_more_than_a_minute_after_the_last_report_pushes_go_out_again(): void
    {
        $this->reportViewing($this->mate)->assertOk();

        $this->travel(61)->seconds();
        $this->senderPosts();

        $this->assertCount(2, $this->gateway->sent);
    }

    public function test_reporting_again_keeps_the_account_silenced(): void
    {
        $this->reportViewing($this->mate)->assertOk();
        $this->travel(40)->seconds();
        $this->reportViewing($this->mate, viewer: 'tab-2')->assertOk();
        $this->travel(40)->seconds();

        $this->senderPosts();

        $this->assertSame([], $this->gateway->sent);
    }

    public function test_content_silenced_while_viewing_is_not_pushed_later(): void
    {
        $this->reportViewing($this->mate)->assertOk();
        $this->senderPosts('看的時候傳的');
        $this->assertSame([], $this->gateway->sent);

        $this->travel(61)->seconds();
        $this->senderPosts('離開之後傳的');

        // 只送離開之後那一則:兩台各一次
        $this->assertCount(2, $this->gateway->sent);
    }

    // ── 離開了(11vsz-2c、2d、2e)─────────────────────────────

    public function test_a_logged_in_account_reports_that_it_left(): void
    {
        $this->reportViewing($this->mate)->assertOk();

        $this->reportLeaving($this->mate)->assertNoContent();
    }

    public function test_guests_cannot_report_leaving(): void
    {
        $this->useDatabaseSessions();
        $this->browserJson('POST', '/api/room-views/leave', ['room_id' => $this->room->id, 'viewer' => 'tab-1'])
            ->assertUnauthorized();
    }

    public function test_when_the_only_viewing_device_leaves_the_next_content_is_pushed_right_away(): void
    {
        $this->reportViewing($this->mate, viewer: 'laptop')->assertOk();
        $this->reportLeaving($this->mate, viewer: 'laptop')->assertNoContent();

        $this->senderPosts();

        $this->assertCount(2, $this->gateway->sent);
    }

    public function test_when_one_of_two_viewing_devices_leaves_the_account_stays_silenced(): void
    {
        $this->reportViewing($this->mate, viewer: 'laptop')->assertOk();
        $this->reportViewing($this->mate, viewer: 'phone')->assertOk();

        $this->reportLeaving($this->mate, viewer: 'laptop')->assertNoContent();
        $this->senderPosts();

        $this->assertSame([], $this->gateway->sent);
    }

    public function test_a_device_that_never_says_it_left_still_counts_as_gone_a_minute_after_its_last_report(): void
    {
        $this->reportViewing($this->mate, viewer: 'laptop')->assertOk();
        $this->reportViewing($this->mate, viewer: 'phone')->assertOk();
        $this->reportLeaving($this->mate, viewer: 'laptop')->assertNoContent();

        $this->travel(61)->seconds();
        $this->senderPosts();

        $this->assertCount(2, $this->gateway->sent);
    }

    /** 這一台說不看了的時候,帳號已在別台離開那間房:照收(11vsz-2e) */
    public function test_a_tab_may_report_leaving_a_room_the_account_has_since_left(): void
    {
        $this->reportViewing($this->mate, viewer: 'laptop')->assertOk();
        $this->deleteJson(route('joined-rooms.destroy', $this->room))->assertNoContent();

        $this->reportLeaving($this->mate, viewer: 'laptop')->assertNoContent();
    }

    public function test_leaving_one_room_does_not_clear_the_same_tab_viewing_another_room(): void
    {
        $previous = MessageRoom::factory()->create();
        JoinedRoom::join($this->mate->id, $previous->id);
        $this->reportViewing($this->mate, $previous->id, 'laptop')->assertOk();
        $this->reportViewing($this->mate, viewer: 'laptop')->assertOk();

        $this->reportLeaving($this->mate, $previous->id, 'laptop')->assertNoContent();
        $this->senderPosts();

        $this->assertSame([], $this->gateway->sent);
    }

    /** 沒說離開就消失的分頁(關掉、當機)不會一直留著:同帳號下一次回報時清掉過期的那幾筆(11vsz-2d) */
    public function test_stale_entries_of_tabs_that_never_said_they_left_are_cleaned_up(): void
    {
        $this->reportViewing($this->mate, viewer: 'closed-tab')->assertOk();
        $this->travel(61)->seconds();

        $this->reportViewing($this->mate, viewer: 'new-tab')->assertOk();

        $this->assertSame(['new-tab'], RoomView::where('user_id', $this->mate->id)->pluck('viewer')->all());
    }

    // ── 帳號自己的頻道只有本人訂得到(13vsz-7b、3a)────────────────────

    public function test_only_the_account_itself_can_listen_on_its_channel(): void
    {
        $this->useDatabaseSessions();
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);
        $this->app->make(BroadcastManager::class)->forgetDrivers();
        require base_path('routes/channels.php');

        $this->actAsOwnerInBrowser();
        $owner = User::where('role', User::ROLE_OWNER)->sole();
        $subscribe = fn (User $whose) => $this->browserJson('POST', '/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-users.{$whose->id}",
        ]);

        $subscribe($owner)->assertOk();
        $subscribe($this->mate)->assertForbidden();
    }

    public function test_guests_cannot_listen_on_any_accounts_channel(): void
    {
        $this->useDatabaseSessions();
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);
        $this->app->make(BroadcastManager::class)->forgetDrivers();
        require base_path('routes/channels.php');

        $this->browserJson('POST', '/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => "private-users.{$this->mate->id}",
        ])->assertForbidden();
    }
}
