<?php

namespace Tests\Feature\Auth;

use App\Models\AccountLink;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Support\AccountHelpers;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;

/**
 * 自己加裝置(決策 9vsz-3):已登入的那台先驗本人、產生 10 分鐘的條碼,新裝置用它綁 passkey 登入同一個帳號。
 */
class DeviceLinkTest extends TestCase
{
    use AccountHelpers, RefreshDatabase;

    private User $invitee;

    private array $ownerJar;

    private array $phoneJar;

    private FakeAuthenticator $phone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDatabaseSessions();
        $this->actAsOwnerInBrowser();

        $token = $this->createInvitation('想多一台的人');
        $this->ownerJar = $this->jar;
        $this->newBrowser();
        $this->phone = new FakeAuthenticator;
        $this->completeLink($token, $this->phone, '阿多')->assertCreated();
        $this->phoneJar = $this->jar;
        $this->invitee = User::where('display_name', '阿多')->firstOrFail();
    }

    /** 目前這台瀏覽器用 $device 驗本人、產生加裝置條碼 */
    private function issueDeviceLink(FakeAuthenticator $device, bool $userVerified = true): TestResponse
    {
        $options = $this->browserJson('POST', '/api/device-links/options');

        if (! $options->isOk()) {
            return $options;
        }

        return $this->browserJson('POST', '/api/device-links', [
            'credential' => $device->assert($options->json('publicKey'), '', $userVerified),
        ]);
    }

    private function issueTokenAsInvitee(): string
    {
        $this->jar = $this->phoneJar;

        return $this->issueDeviceLink($this->phone)->assertCreated()->json('data.token');
    }

    public function test_the_verification_step_asks_the_device_to_verify_the_person(): void
    {
        $this->jar = $this->phoneJar;

        $options = $this->browserJson('POST', '/api/device-links/options')->assertOk();

        $this->assertSame('required', $options->json('publicKey.userVerification'));
        $this->assertSame(
            [$this->phone->credentialIdBase64Url()],
            array_column($options->json('publicKey.allowCredentials'), 'id'),
        );
    }

    public function test_an_invitee_who_verifies_gets_a_ten_minute_link(): void
    {
        $this->jar = $this->phoneJar;

        $response = $this->issueDeviceLink($this->phone)->assertCreated();

        $this->assertIsString($response->json('data.token'));
        $this->assertEqualsWithDelta(
            now()->addMinutes(10)->timestamp,
            strtotime($response->json('data.expires_at')),
            5,
        );

        $this->newBrowser();
        $this->browserJson('GET', '/api/account-links/'.$response->json('data.token'))
            ->assertOk()
            ->assertJsonPath('data.type', 'device')
            ->assertJsonPath('data.display_name', '阿多');
    }

    public function test_the_owner_who_verifies_gets_a_link_too(): void
    {
        $this->jar = $this->ownerJar;
        $ownerPhone = new FakeAuthenticator;
        $this->addPasskey($ownerPhone, '擁有者的手機')->assertCreated();

        $this->issueDeviceLink($ownerPhone)->assertCreated();
    }

    public function test_an_assertion_without_user_verification_gets_no_link(): void
    {
        $this->jar = $this->phoneJar;

        $this->issueDeviceLink($this->phone, userVerified: false)->assertUnprocessable();

        $this->assertSame(0, AccountLink::where('type', 'device')->count());
    }

    public function test_someone_elses_passkey_does_not_count_as_verifying_this_person(): void
    {
        $this->jar = $this->ownerJar;
        $ownerPhone = new FakeAuthenticator;
        $this->addPasskey($ownerPhone, '擁有者的手機')->assertCreated();
        $this->jar = $this->phoneJar;

        $options = $this->browserJson('POST', '/api/device-links/options')->assertOk();
        $this->browserJson('POST', '/api/device-links', [
            'credential' => $ownerPhone->assert($options->json('publicKey')),
        ])->assertUnprocessable();

        $this->assertSame(0, AccountLink::where('type', 'device')->count());
    }

    public function test_an_account_without_any_passkey_is_told_to_add_one_first(): void
    {
        $this->jar = $this->ownerJar;

        $this->browserJson('POST', '/api/device-links/options')
            ->assertStatus(409)
            ->assertJsonPath('status', 'no_passkey');
    }

    public function test_guests_cannot_get_a_link(): void
    {
        $this->newBrowser();

        $this->browserJson('POST', '/api/device-links/options')->assertUnauthorized();
        $this->browserJson('POST', '/api/device-links', ['credential' => ['id' => 'x']])->assertUnauthorized();
        $this->assertSame(0, AccountLink::where('type', 'device')->count());
    }

    public function test_the_new_device_joins_the_same_account_and_the_old_device_is_untouched(): void
    {
        $this->jar = $this->phoneJar;
        $this->browserJson('POST', '/api/push-subscriptions', [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/old-phone',
            'keys' => ['p256dh' => 'p256dh-of-old-phone', 'auth' => 'auth-of-old-phone'],
        ])->assertNoContent();
        $token = $this->issueDeviceLink($this->phone)->assertCreated()->json('data.token');

        $this->newBrowser();
        $laptop = new FakeAuthenticator;
        $this->completeLink($token, $laptop, null)
            ->assertCreated()
            ->assertJsonPath('data.id', $this->invitee->id);
        $this->self()->assertOk()->assertJsonPath('data.id', $this->invitee->id);

        // 新裝置之後用自己那把 passkey 也登入同一個帳號
        $this->newBrowser();
        $this->passkeyLogin($laptop)->assertOk()->assertJsonPath('data.id', $this->invitee->id);

        // 原本那台:登入還在、passkey 還在且能登入、推送訂閱還在
        $this->jar = $this->phoneJar;
        $this->self()->assertOk()->assertJsonPath('data.id', $this->invitee->id);
        $this->assertCount(2, $this->browserJson('GET', '/api/passkeys')->json('data'));
        $this->newBrowser();
        $this->passkeyLogin($this->phone)->assertOk()->assertJsonPath('data.id', $this->invitee->id);
        $this->assertSame(
            ['https://fcm.googleapis.com/fcm/send/old-phone'],
            PushSubscription::where('user_id', $this->invitee->id)->pluck('endpoint')->all(),
        );
        $this->assertSame(1, User::where('role', 'invitee')->count());
    }

    /** 加裝置照舊擋該帳號既有的 passkey:同一個存放處不會多出第二把同帳號的(決策 14vsz-2c) */
    public function test_device_link_options_exclude_the_accounts_existing_passkeys(): void
    {
        $token = $this->issueTokenAsInvitee();
        $this->newBrowser();

        $excluded = $this->browserJson('POST', "/api/account-links/{$token}/options")
            ->assertOk()
            ->json('publicKey.excludeCredentials');

        $this->assertSame([$this->phone->credentialIdBase64Url()], array_column($excluded, 'id'));
    }

    public function test_a_link_older_than_ten_minutes_is_rejected(): void
    {
        $token = $this->issueTokenAsInvitee();
        $this->newBrowser();
        $this->travel(10)->minutes();
        $this->travel(1)->seconds();

        $this->browserJson('GET', "/api/account-links/{$token}")
            ->assertStatus(410)
            ->assertJsonPath('status', 'expired')
            ->assertJsonPath('type', 'device');
        $this->completeLink($token, new FakeAuthenticator, null)->assertStatus(410);
    }

    public function test_a_used_link_is_rejected_the_second_time(): void
    {
        $token = $this->issueTokenAsInvitee();
        $this->newBrowser();
        $this->completeLink($token, new FakeAuthenticator, null)->assertCreated();

        $this->newBrowser();
        $this->browserJson('GET', "/api/account-links/{$token}")->assertStatus(410)->assertJsonPath('status', 'used');
        $this->completeLink($token, new FakeAuthenticator, null)->assertStatus(410);
        $this->assertSame(2, $this->invitee->passkeys()->count());
    }

    public function test_a_link_the_person_cancelled_is_rejected(): void
    {
        $this->jar = $this->phoneJar;
        $issued = $this->issueDeviceLink($this->phone)->assertCreated();
        $this->browserJson('DELETE', '/api/device-links/'.$issued->json('data.id'))->assertNoContent();

        $this->newBrowser();
        $token = $issued->json('data.token');
        $this->browserJson('GET', "/api/account-links/{$token}")->assertStatus(410)->assertJsonPath('status', 'revoked');
        $this->completeLink($token, new FakeAuthenticator, null)->assertStatus(410);
    }

    public function test_a_link_cancelled_between_options_and_complete_is_rejected(): void
    {
        $this->jar = $this->phoneJar;
        $issued = $this->issueDeviceLink($this->phone)->assertCreated();
        $token = $issued->json('data.token');

        $this->newBrowser();
        $laptop = new FakeAuthenticator;
        $options = $this->browserJson('POST', "/api/account-links/{$token}/options")->assertOk();
        $laptopJar = $this->jar;

        $this->jar = $this->phoneJar;
        $this->browserJson('DELETE', '/api/device-links/'.$issued->json('data.id'))->assertNoContent();

        $this->jar = $laptopJar;
        $this->browserJson('POST', "/api/account-links/{$token}/complete", [
            'device_name' => '筆電',
            'credential' => $laptop->attest($options->json('publicKey')),
        ])->assertStatus(410);
        $this->assertSame(1, $this->invitee->passkeys()->count());
    }

    public function test_nobody_else_can_cancel_someone_elses_link(): void
    {
        $this->jar = $this->phoneJar;
        $issued = $this->issueDeviceLink($this->phone)->assertCreated();

        $this->jar = $this->ownerJar;
        $this->browserJson('DELETE', '/api/device-links/'.$issued->json('data.id'))->assertNotFound();
        $this->browserJson('DELETE', '/api/admin/links/'.$issued->json('data.id'))->assertNotFound();

        $this->newBrowser();
        $this->browserJson('GET', '/api/account-links/'.$issued->json('data.token'))->assertOk();
    }

    public function test_removing_the_invitee_kills_their_unused_link(): void
    {
        $token = $this->issueTokenAsInvitee();

        $this->jar = $this->ownerJar;
        $this->browserJson('DELETE', "/api/admin/invitees/{$this->invitee->id}")->assertNoContent();

        $this->newBrowser();
        $this->browserJson('GET', "/api/account-links/{$token}")->assertNotFound();
        $this->completeLink($token, new FakeAuthenticator, null)->assertNotFound();
        $this->assertSame(0, User::where('role', 'invitee')->count());
    }

    public function test_the_owners_link_list_does_not_show_device_links(): void
    {
        $this->issueTokenAsInvitee();

        $this->jar = $this->ownerJar;
        $this->createInvitation('另一個朋友');
        $this->browserJson('POST', "/api/admin/invitees/{$this->invitee->id}/rebind-links")->assertCreated();

        $types = collect($this->browserJson('GET', '/api/admin/links')->assertOk()->json('data'))->pluck('type')->sort()->values()->all();
        $this->assertSame(['invite', 'rebind'], $types);
    }
}
