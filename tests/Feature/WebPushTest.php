<?php

namespace Tests\Feature;

use App\Models\MessageRoom;
use App\Models\PushSubscription;
use App\Models\User;
use App\Push\PushGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\AccountHelpers;
use Tests\Support\FakeAuthenticator;
use Tests\Support\FakePushGateway;
use Tests\TestCase;

/**
 * 網頁推送:每台裝置登記 / 取消、有新內容時送給誰、什麼時候停收(票 07vsz,決策 6vsz)。
 */
class WebPushTest extends TestCase
{
    use AccountHelpers, RefreshDatabase;

    private FakePushGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('uploads');
        $this->gateway = new FakePushGateway;
        $this->app->instance(PushGateway::class, $this->gateway);
    }

    /** @return array{endpoint: string, keys: array{p256dh: string, auth: string}} */
    private function subscription(string $device): array
    {
        return [
            'endpoint' => "https://fcm.googleapis.com/fcm/send/{$device}",
            'keys' => ['p256dh' => "p256dh-of-{$device}", 'auth' => "auth-of-{$device}"],
        ];
    }

    private function giveDevice(User $user, string $device): PushSubscription
    {
        $data = $this->subscription($device);

        return $user->pushSubscriptions()->create([
            'endpoint' => $data['endpoint'],
            'endpoint_hash' => PushSubscription::hashEndpoint($data['endpoint']),
            'p256dh' => $data['keys']['p256dh'],
            'auth' => $data['keys']['auth'],
        ]);
    }

    // ── 登記與取消(6vsz-2c)──────────────────────────────

    public function test_a_logged_in_account_registers_and_unregisters_this_device_only(): void
    {
        $this->useDatabaseSessions();
        $this->actAsOwnerInBrowser();

        $this->browserJson('POST', '/api/push-subscriptions', $this->subscription('laptop'))->assertNoContent();
        $this->browserJson('POST', '/api/push-subscriptions', $this->subscription('phone'))->assertNoContent();
        $this->assertSame(2, PushSubscription::count());

        $this->browserJson('DELETE', '/api/push-subscriptions', ['endpoint' => $this->subscription('laptop')['endpoint']])
            ->assertNoContent();

        $this->assertSame([$this->subscription('phone')['endpoint']], PushSubscription::pluck('endpoint')->all());
    }

    public function test_registering_the_same_device_twice_keeps_one_row_with_the_latest_keys(): void
    {
        $this->useDatabaseSessions();
        $this->actAsOwnerInBrowser();

        $this->browserJson('POST', '/api/push-subscriptions', $this->subscription('laptop'))->assertNoContent();
        $again = $this->subscription('laptop');
        $again['keys']['auth'] = 'rotated-auth';
        $this->browserJson('POST', '/api/push-subscriptions', $again)->assertNoContent();

        $this->assertSame(1, PushSubscription::count());
        $this->assertSame('rotated-auth', PushSubscription::sole()->auth);
    }

    public function test_a_device_that_switches_account_is_registered_to_the_new_account_only(): void
    {
        $other = User::factory()->create();
        $this->giveDevice($other, 'shared-laptop');

        $this->useDatabaseSessions();
        $this->actAsOwnerInBrowser();
        $this->browserJson('POST', '/api/push-subscriptions', $this->subscription('shared-laptop'))->assertNoContent();

        $this->assertSame(1, PushSubscription::count());
        $this->assertTrue(PushSubscription::sole()->user->isOwner());
    }

    public function test_guests_cannot_register_or_unregister(): void
    {
        $this->useDatabaseSessions();
        $this->browserJson('POST', '/api/push-subscriptions', $this->subscription('laptop'))->assertUnauthorized();
        $this->browserJson('DELETE', '/api/push-subscriptions', ['endpoint' => $this->subscription('laptop')['endpoint']])
            ->assertUnauthorized();

        $this->assertSame(0, PushSubscription::count());
    }

    public function test_unregistering_cannot_delete_another_accounts_device(): void
    {
        $other = User::factory()->create();
        $this->giveDevice($other, 'their-phone');

        $this->useDatabaseSessions();
        $this->actAsOwnerInBrowser();
        $this->browserJson('DELETE', '/api/push-subscriptions', ['endpoint' => $this->subscription('their-phone')['endpoint']])
            ->assertNoContent();

        $this->assertSame(1, PushSubscription::count());
    }

    /**
     * 後端會對登記進來的網址發請求;只收瀏覽器推送服務的 https 網址,
     * 免得登記一個內網位址就能讓伺服器去打它。
     */
    public function test_only_https_endpoints_of_known_push_services_are_accepted(): void
    {
        $this->useDatabaseSessions();
        $this->actAsOwnerInBrowser();

        foreach ([
            'http://fcm.googleapis.com/fcm/send/x',
            'https://mysql:3306/x',
            'https://evil.example.com/fcm.googleapis.com/x',
            'https://fcm.googleapis.com.evil.example.com/x',
        ] as $endpoint) {
            $this->browserJson('POST', '/api/push-subscriptions', [
                'endpoint' => $endpoint,
                'keys' => ['p256dh' => 'k', 'auth' => 'a'],
            ])->assertUnprocessable();
        }

        foreach ([
            'https://fcm.googleapis.com/fcm/send/x',
            'https://updates.push.services.mozilla.com/wpush/v2/x',
            'https://web.push.apple.com/x',
            'https://wns2-db5p.notify.windows.com/w/?token=x',
        ] as $endpoint) {
            $this->browserJson('POST', '/api/push-subscriptions', [
                'endpoint' => $endpoint,
                'keys' => ['p256dh' => 'k', 'auth' => 'a'],
            ])->assertNoContent();
        }

        $this->assertSame(4, PushSubscription::count());
    }

    public function test_the_public_key_for_subscribing_is_served(): void
    {
        config(['webpush.vapid.public_key' => 'the-public-key']);
        $this->useDatabaseSessions();
        $this->actAsOwnerInBrowser();

        $this->browserJson('GET', '/api/push-subscriptions/key')
            ->assertOk()
            ->assertExactJson(['data' => ['public_key' => 'the-public-key']]);
    }

    // ── 送給誰、送什麼(6vsz-2b、2d)─────────────────────────

    /** @return array{sender: User, mate: User} */
    private function roomWithPeople(): array
    {
        $room = MessageRoom::factory()->create();
        $elsewhere = MessageRoom::factory()->create();

        $sender = User::factory()->create(['current_room_id' => $room->id]);
        $mate = User::factory()->create(['current_room_id' => $room->id]);
        $quietMate = User::factory()->create(['current_room_id' => $room->id]);
        $away = User::factory()->create(['current_room_id' => $elsewhere->id]);
        $roomless = User::factory()->create(['current_room_id' => null]);

        $this->giveDevice($sender, 'sender-laptop');
        $this->giveDevice($sender, 'sender-phone');
        $this->giveDevice($mate, 'mate-laptop');
        $this->giveDevice($mate, 'mate-phone');
        $this->giveDevice($away, 'away-phone');
        $this->giveDevice($roomless, 'roomless-phone');
        // $quietMate 在同一間房,但沒有一台開過通知

        return ['sender' => $sender, 'mate' => $mate];
    }

    public function test_new_text_is_pushed_to_every_device_of_every_other_account_in_the_room_and_nowhere_else(): void
    {
        ['sender' => $sender] = $this->roomWithPeople();

        $this->actingAs($sender)->postJson(route('messages.store'), ['message_content' => '秘密的內容'])->assertCreated();

        $this->assertEqualsCanonicalizing(
            [$this->subscription('mate-laptop')['endpoint'], $this->subscription('mate-phone')['endpoint']],
            $this->gateway->endpoints()
        );
    }

    public function test_a_new_file_is_pushed_the_same_way(): void
    {
        ['sender' => $sender] = $this->roomWithPeople();

        $this->actingAs($sender)
            ->post(route('messages.store'), ['file' => UploadedFile::fake()->create('機密報告.pdf', 1)], ['Accept' => 'application/json'])
            ->assertCreated();

        $this->assertEqualsCanonicalizing(
            [$this->subscription('mate-laptop')['endpoint'], $this->subscription('mate-phone')['endpoint']],
            $this->gateway->endpoints()
        );
    }

    public function test_the_push_carries_only_the_room_not_the_text_or_the_file_name(): void
    {
        ['sender' => $sender] = $this->roomWithPeople();

        $this->actingAs($sender)->postJson(route('messages.store'), ['message_content' => '秘密的內容'])->assertCreated();
        $this->actingAs($sender)
            ->post(route('messages.store'), ['file' => UploadedFile::fake()->create('機密報告.pdf', 1)], ['Accept' => 'application/json'])
            ->assertCreated();

        $this->assertNotEmpty($this->gateway->sent);
        foreach ($this->gateway->sent as $push) {
            $this->assertSame(['room_id' => $sender->current_room_id], json_decode($push['payload'], true));
            $this->assertStringNotContainsString('秘密', $push['payload']);
            $this->assertStringNotContainsString('機密報告', $push['payload']);
        }
    }

    // ── 停收(6vsz-2k)────────────────────────────────

    public function test_logging_out_on_one_device_stops_only_that_device(): void
    {
        $this->useDatabaseSessions();
        $this->actAsOwnerInBrowser();
        $this->browserJson('POST', '/api/push-subscriptions', $this->subscription('laptop'))->assertNoContent();
        $laptopJar = $this->jar;

        $this->newBrowser();
        $this->ownerPasswordLogin()->assertOk();
        $this->browserJson('POST', '/api/push-subscriptions', $this->subscription('phone'))->assertNoContent();

        $this->jar = $laptopJar;
        $this->browserJson('POST', '/api/auth/logout')->assertNoContent();

        $this->assertSame([$this->subscription('phone')['endpoint']], PushSubscription::pluck('endpoint')->all());
    }

    public function test_removing_an_invitee_stops_every_device_of_theirs(): void
    {
        $this->useDatabaseSessions();
        $this->actAsOwnerInBrowser();
        $ownerDevice = $this->giveDevice(User::where('role', User::ROLE_OWNER)->sole(), 'owner-laptop');
        $invitee = User::factory()->create();
        $this->giveDevice($invitee, 'invitee-phone');
        $this->giveDevice($invitee, 'invitee-tablet');

        $this->browserJson('DELETE', "/api/admin/invitees/{$invitee->id}")->assertNoContent();

        $this->assertSame([$ownerDevice->id], PushSubscription::pluck('id')->all());
    }

    public function test_completing_a_rebind_stops_every_old_device_of_that_invitee(): void
    {
        $this->useDatabaseSessions();
        $this->actAsOwnerInBrowser();
        $ownerJar = $this->jar;
        $ownerDevice = $this->giveDevice(User::where('role', User::ROLE_OWNER)->sole(), 'owner-laptop');

        $invite = $this->createInvitation('會弄丟手機的人');
        $this->newBrowser();
        $this->completeLink($invite, new FakeAuthenticator, '阿忘')->assertCreated();
        $this->browserJson('POST', '/api/push-subscriptions', $this->subscription('old-phone'))->assertNoContent();
        $invitee = User::where('display_name', '阿忘')->sole();
        $this->giveDevice($invitee, 'old-tablet');

        $this->jar = $ownerJar;
        $rebind = $this->browserJson('POST', "/api/admin/invitees/{$invitee->id}/rebind-links")->assertCreated()->json('data.token');
        $this->newBrowser();
        $this->completeLink($rebind, new FakeAuthenticator, null)->assertCreated();

        $this->assertSame([$ownerDevice->id], PushSubscription::pluck('id')->all());
    }

    public function test_a_device_the_push_service_reports_gone_is_deleted_and_the_others_stay(): void
    {
        ['sender' => $sender, 'mate' => $mate] = $this->roomWithPeople();
        $this->gateway->gone = [$this->subscription('mate-phone')['endpoint']];

        $this->actingAs($sender)->postJson(route('messages.store'), ['message_content' => 'hi'])->assertCreated();

        $this->assertSame(
            [$this->subscription('mate-laptop')['endpoint']],
            $mate->pushSubscriptions()->pluck('endpoint')->all()
        );
        $this->assertSame(5, PushSubscription::count());
    }
}
