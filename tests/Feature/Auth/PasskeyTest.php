<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AccountHelpers;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;

class PasskeyTest extends TestCase
{
    use AccountHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDatabaseSessions();
    }

    public function test_two_passkeys_on_one_account_both_log_in_and_deleting_one_only_disables_that_one(): void
    {
        $this->actAsOwnerInBrowser();
        $laptop = new FakeAuthenticator;
        $phone = new FakeAuthenticator;

        $this->addPasskey($laptop, '筆電')->assertCreated();
        $this->addPasskey($phone, '手機')->assertCreated();

        $this->browserJson('GET', '/api/passkeys')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonStructure(['data' => [['id', 'name', 'last_used_at', 'created_at']]]);

        foreach ([$laptop, $phone] as $device) {
            $this->newBrowser();
            $this->passkeyLogin($device)->assertOk()->assertJsonPath('data.role', 'owner');
            $this->self()->assertOk();
        }

        $laptopId = $this->browserJson('GET', '/api/passkeys')
            ->collect('data')->firstWhere('name', '筆電')['id'];
        $this->browserJson('DELETE', "/api/passkeys/{$laptopId}")->assertNoContent();

        $this->newBrowser();
        $this->passkeyLogin($laptop)->assertUnprocessable();
        $this->self()->assertUnauthorized();

        $this->newBrowser();
        $this->passkeyLogin($phone)->assertOk();
    }

    public function test_passkey_list_records_last_used_time(): void
    {
        $this->actAsOwnerInBrowser();
        $device = new FakeAuthenticator;
        $this->addPasskey($device)->assertCreated();

        $this->assertNull($this->browserJson('GET', '/api/passkeys')->json('data.0.last_used_at'));

        $this->newBrowser();
        $this->passkeyLogin($device)->assertOk();

        $this->assertNotNull($this->browserJson('GET', '/api/passkeys')->json('data.0.last_used_at'));
    }

    public function test_cannot_delete_someone_elses_passkey(): void
    {
        $this->actAsOwnerInBrowser();
        $this->addPasskey(new FakeAuthenticator)->assertCreated();
        $ownersPasskeyId = $this->browserJson('GET', '/api/passkeys')->json('data.0.id');

        $token = $this->createInvitation();
        $this->newBrowser();
        $this->completeLink($token, new FakeAuthenticator)->assertCreated();

        $this->browserJson('DELETE', "/api/passkeys/{$ownersPasskeyId}")->assertNotFound();
    }

    public function test_a_passkey_whose_signature_does_not_match_is_rejected(): void
    {
        $this->actAsOwnerInBrowser();
        $device = new FakeAuthenticator;
        $this->addPasskey($device)->assertCreated();

        $this->newBrowser();
        $options = $this->browserJson('POST', '/api/auth/passkey/options')->json('publicKey');
        $credential = $device->assert($options);
        $credential['response']['signature'] = FakeAuthenticator::b64url(random_bytes(70));

        $this->browserJson('POST', '/api/auth/passkey/login', ['credential' => $credential])
            ->assertUnprocessable();
        $this->self()->assertUnauthorized();
    }

    public function test_malformed_passkey_responses_are_rejected_not_crashing(): void
    {
        $this->actAsOwnerInBrowser();
        $device = new FakeAuthenticator;
        $this->addPasskey($device)->assertCreated();

        $broken = [
            ['id' => $device->credentialIdBase64Url(), 'response' => 'not-an-object'],
            ['id' => $device->credentialIdBase64Url(), 'response' => [
                'clientDataJSON' => FakeAuthenticator::b64url('{}'),
                'authenticatorData' => FakeAuthenticator::b64url('short'),
                'signature' => FakeAuthenticator::b64url('x'),
            ]],
            ['id' => ['nested'], 'response' => []],
        ];

        foreach ($broken as $credential) {
            $this->newBrowser();
            $this->browserJson('POST', '/api/auth/passkey/options')->assertOk();
            $this->browserJson('POST', '/api/auth/passkey/login', ['credential' => $credential])
                ->assertUnprocessable();
        }

        $this->newBrowser();
        $this->actAsOwnerInBrowser();
        $this->browserJson('POST', '/api/passkeys/options')->assertOk();
        $this->browserJson('POST', '/api/passkeys', ['name' => 'x', 'credential' => ['response' => [
            'clientDataJSON' => FakeAuthenticator::b64url('garbage'),
            'attestationObject' => FakeAuthenticator::b64url("\xff\x00garbage"),
        ]]])->assertUnprocessable();
    }

    public function test_adding_a_passkey_requires_being_logged_in(): void
    {
        $this->browserJson('POST', '/api/passkeys/options')->assertUnauthorized();
        $this->browserJson('GET', '/api/passkeys')->assertUnauthorized();
    }

    public function test_invitee_accounts_have_no_way_to_log_in_with_a_password(): void
    {
        $this->actAsOwnerInBrowser();
        $token = $this->createInvitation();
        $this->newBrowser();
        $this->completeLink($token, new FakeAuthenticator, '阿華')->assertCreated();
        $invitee = User::where('display_name', '阿華')->firstOrFail();

        // 帳號表裡根本沒有密碼欄;受邀者也沒有 email
        $this->assertFalse(Schema::hasColumn('users', 'password'));
        $this->assertNull($invitee->email);

        // 唯一的密碼登入入口只認設定檔裡的擁有者 email
        $this->newBrowser();
        $this->ownerPasswordLogin(email: '阿華', password: 'anything')->assertUnprocessable();
        $this->ownerPasswordLogin(email: (string) $invitee->id, password: 'anything')->assertUnprocessable();
        $this->self()->assertUnauthorized();
    }
}
