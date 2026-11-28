<?php

namespace Tests\Feature;

use App\Events\RoomViewed;
use App\Models\MessageRoom;
use App\Models\PushSubscription;
use App\Models\User;
use App\Push\PushGateway;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\Support\AccountHelpers;
use Tests\Support\FakePushGateway;
use Tests\TestCase;

/**
 * 「正看著這間房」的回報:同帳號一台在看,整個帳號都不推;其他台得知「這間房已看過」(票 12vsz,決策 9vsz-4、9vsz-5b)。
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
        $this->sender = User::factory()->create(['current_room_id' => $this->room->id]);
        $this->mate = User::factory()->create(['current_room_id' => $this->room->id]);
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
        ]);
    }

    private function senderPosts(string $text = 'hi'): void
    {
        $this->actingAs($this->sender)->postJson(route('messages.store'), ['message_content' => $text])->assertCreated();
    }

    // ── 回報(9vsz-4a)─────────────────────────────────

    public function test_a_logged_in_account_reports_that_it_is_viewing_its_room(): void
    {
        $this->reportViewing($this->mate)->assertNoContent();
    }

    public function test_guests_cannot_report(): void
    {
        $this->useDatabaseSessions();
        $this->browserJson('POST', '/api/room-views', ['room_id' => $this->room->id, 'viewer' => 'tab-1'])
            ->assertUnauthorized();
    }

    /** 停在別間房的那台(帳號已在另一台換房)回報舊房間,不能把現在這間當成「有人在看」 */
    public function test_reporting_a_room_the_account_is_not_in_is_refused_and_does_not_silence_pushes(): void
    {
        $elsewhere = MessageRoom::factory()->create();

        $this->reportViewing($this->mate, $elsewhere->id)->assertForbidden();
        $this->senderPosts();

        $this->assertCount(2, $this->gateway->sent);
    }

    // ── 推送前的跳過(9vsz-4a、4b)──────────────────────────

    public function test_while_any_device_of_an_account_is_viewing_no_device_of_that_account_gets_the_push(): void
    {
        $this->reportViewing($this->mate)->assertNoContent();

        $this->travel(59)->seconds();
        $this->senderPosts();

        $this->assertSame([], $this->gateway->sent);
    }

    public function test_viewing_one_room_does_not_silence_another_accounts_pushes(): void
    {
        $third = User::factory()->create(['current_room_id' => $this->room->id]);
        $endpoint = 'https://fcm.googleapis.com/fcm/send/third-phone';
        $third->pushSubscriptions()->create([
            'endpoint' => $endpoint, 'endpoint_hash' => PushSubscription::hashEndpoint($endpoint), 'p256dh' => 'k', 'auth' => 'a',
        ]);

        $this->reportViewing($this->mate)->assertNoContent();
        $this->senderPosts();

        $this->assertSame([$endpoint], $this->gateway->endpoints());
    }

    public function test_having_just_viewed_another_room_does_not_silence_this_one(): void
    {
        $previous = MessageRoom::factory()->create();
        $this->mate->update(['current_room_id' => $previous->id]);
        $this->reportViewing($this->mate, $previous->id)->assertNoContent();

        $this->mate->update(['current_room_id' => $this->room->id]);
        $this->senderPosts();

        $this->assertCount(2, $this->gateway->sent);
    }

    public function test_more_than_a_minute_after_the_last_report_pushes_go_out_again(): void
    {
        $this->reportViewing($this->mate)->assertNoContent();

        $this->travel(61)->seconds();
        $this->senderPosts();

        $this->assertCount(2, $this->gateway->sent);
    }

    public function test_reporting_again_keeps_the_account_silenced(): void
    {
        $this->reportViewing($this->mate)->assertNoContent();
        $this->travel(40)->seconds();
        $this->reportViewing($this->mate, viewer: 'tab-2')->assertNoContent();
        $this->travel(40)->seconds();

        $this->senderPosts();

        $this->assertSame([], $this->gateway->sent);
    }

    public function test_content_silenced_while_viewing_is_not_pushed_later(): void
    {
        $this->reportViewing($this->mate)->assertNoContent();
        $this->senderPosts('看的時候傳的');
        $this->assertSame([], $this->gateway->sent);

        $this->travel(61)->seconds();
        $this->senderPosts('離開之後傳的');

        // 只送離開之後那一則:兩台各一次
        $this->assertCount(2, $this->gateway->sent);
    }

    // ── 其他台得知「這間房已看過」(9vsz-5b)────────────────────

    public function test_a_report_tells_the_accounts_own_channel_which_room_was_viewed_and_by_which_tab(): void
    {
        Event::fake([RoomViewed::class]);

        $this->reportViewing($this->mate, viewer: 'laptop-tab')->assertNoContent();

        Event::assertDispatched(RoomViewed::class, function (RoomViewed $event) {
            $channels = array_map(fn ($c) => $c->name, $event->broadcastOn());

            return $channels === ["private-users.{$this->mate->id}"]
                && $event->broadcastWith() === ['room_id' => $this->room->id, 'viewer' => 'laptop-tab'];
        });
    }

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
