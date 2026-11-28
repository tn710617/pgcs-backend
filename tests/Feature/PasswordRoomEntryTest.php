<?php

namespace Tests\Feature;

use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\AccountHelpers;
use Tests\Support\FakeAuthenticator;
use Tests\TestCase;

/**
 * 有密碼的房改記成員名單、進房依房間狀態分流(決策 7vsz-4a、7vsz-4b、7vsz-4f)。
 * 走真正的 API 與真正的 passkey 驗章(FakeAuthenticator 產生真的簽章)。
 */
class PasswordRoomEntryTest extends TestCase
{
    use AccountHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDatabaseSessions();
    }

    /** @param array<string, mixed> $extra */
    private function enter(string $room, array $extra = [])
    {
        return $this->browserJson('POST', '/api/message-rooms/create-or-enter', ['room_name' => $room] + $extra);
    }

    /** 這台瀏覽器已登入的帳號,用 passkey 進房:先要選項、裝置簽章、再送進房 */
    private function enterWithPasskey(string $room, FakeAuthenticator $device)
    {
        $options = $this->browserJson('POST', '/api/message-rooms/passkey-options')->assertOk();

        return $this->enter($room, ['credential' => $device->assert($options->json('publicKey'))]);
    }

    /** 擁有者開一間有密碼的房、受邀者註冊並綁好 passkey;回傳受邀者的裝置。結束時這台瀏覽器是受邀者 */
    private function passwordRoomAndInvitee(string $room = '密室', string $password = 'abcd'): FakeAuthenticator
    {
        $this->actAsOwnerInBrowser();
        $this->enter($room, ['create' => true, 'password' => $password])->assertNoContent();
        $token = $this->createInvitation();

        $this->newBrowser();
        $device = new FakeAuthenticator;
        $this->completeLink($token, $device)->assertCreated();

        return $device;
    }

    private function invitee(): User
    {
        return User::where('role', User::ROLE_INVITEE)->sole();
    }

    public function test_first_entry_with_the_right_password_makes_the_account_a_member_and_later_a_passkey_alone_is_enough(): void
    {
        $device = $this->passwordRoomAndInvitee();
        $room = MessageRoom::sole();
        $this->assertFalse($room->members()->whereKey($this->invitee()->id)->exists());

        $this->enter('密室', ['password' => 'abcd'])->assertNoContent();
        $this->assertTrue($room->members()->whereKey($this->invitee()->id)->exists(), '打對密碼即入名單');

        $this->browserJson('POST', '/api/message-rooms/leave')->assertNoContent();
        $this->enterWithPasskey('密室', $device)->assertNoContent();
        $this->assertSame($room->id, $this->invitee()->fresh()->current_room_id, '不帶密碼、只憑 passkey 進房');
    }

    public function test_a_non_member_is_refused_without_a_password_or_with_a_wrong_one(): void
    {
        $this->passwordRoomAndInvitee();

        $this->enter('密室')->assertForbidden()->assertJsonPath('reason', 'password_required');
        $this->enter('密室', ['password' => 'zzzz'])->assertForbidden()->assertJsonPath('reason', 'password_incorrect');

        $this->assertNull($this->invitee()->fresh()->current_room_id);
        $this->assertSame(0, MessageRoom::sole()->members()->whereKey($this->invitee()->id)->count());
    }

    public function test_a_non_member_cannot_get_in_with_a_passkey(): void
    {
        $device = $this->passwordRoomAndInvitee();

        $this->enterWithPasskey('密室', $device)->assertForbidden()->assertJsonPath('reason', 'password_required');
        $this->assertNull($this->invitee()->fresh()->current_room_id);
    }

    public function test_members_and_non_members_both_get_in_with_the_right_password(): void
    {
        $this->passwordRoomAndInvitee();

        // 非成員
        $this->enter('密室', ['password' => 'abcd'])->assertNoContent();
        $this->browserJson('POST', '/api/message-rooms/leave')->assertNoContent();

        // 已是成員,改打房間密碼當後路(7vsz-4b)
        $this->enter('密室', ['password' => 'abcd'])->assertNoContent();
        $this->assertSame(MessageRoom::sole()->id, $this->invitee()->fresh()->current_room_id);
        $this->assertSame(1, MessageRoom::sole()->members()->whereKey($this->invitee()->id)->count(), '名單裡只記一次');
    }

    public function test_a_member_without_password_or_passkey_is_asked_for_the_passkey(): void
    {
        $this->passwordRoomAndInvitee();
        $this->enter('密室', ['password' => 'abcd'])->assertNoContent();
        $this->browserJson('POST', '/api/message-rooms/leave')->assertNoContent();

        $this->enter('密室')->assertForbidden()->assertJsonPath('reason', 'passkey_required');
        $this->enter('密室', ['password' => 'zzzz'])->assertForbidden()->assertJsonPath('reason', 'password_incorrect');
        $this->assertNull($this->invitee()->fresh()->current_room_id);
    }

    public function test_someone_elses_passkey_does_not_get_a_member_in(): void
    {
        $this->passwordRoomAndInvitee();
        $this->enter('密室', ['password' => 'abcd'])->assertNoContent();
        $this->browserJson('POST', '/api/message-rooms/leave')->assertNoContent();
        $inviteeJar = $this->jar;

        // 擁有者在另一台綁一把 passkey;拿它的簽章在受邀者這台送:簽章本身是對的,但不是這個帳號的
        $ownersDevice = new FakeAuthenticator;
        $this->newBrowser();
        $this->ownerPasswordLogin()->assertOk();
        $this->addPasskey($ownersDevice)->assertCreated();

        $this->jar = $inviteeJar;
        $options = $this->browserJson('POST', '/api/message-rooms/passkey-options')->assertOk()->json('publicKey');
        $options['allowCredentials'] = [];
        $this->enter('密室', ['credential' => $ownersDevice->assert($options)])
            ->assertForbidden()->assertJsonPath('reason', 'passkey_failed');
        $this->assertNull($this->invitee()->fresh()->current_room_id);
    }

    public function test_unlocking_while_already_in_the_room_still_checks_the_passkey_or_password(): void
    {
        $device = $this->passwordRoomAndInvitee();
        $this->enter('密室', ['password' => 'abcd'])->assertNoContent();

        // 人已經在房裡:解鎖就是同一個進房請求再走一次(7vsz-4a),同樣要驗
        $this->enter('密室')->assertForbidden()->assertJsonPath('reason', 'passkey_required');
        $this->enter('密室', ['password' => 'zzzz'])->assertForbidden();
        $this->enterWithPasskey('密室', $device)->assertNoContent();
        $this->enter('密室', ['password' => 'abcd'])->assertNoContent();

        $this->assertSame(2, MessageRoom::sole()->fresh()->user_count, '在房裡解鎖不重複算人數');
    }

    public function test_the_four_cases_get_four_different_answers(): void
    {
        $this->actAsOwnerInBrowser();
        MessageRoom::factory()->create(['room_name' => '大廳', 'password' => null]);
        MessageRoom::factory()->create(['room_name' => '密室', 'password' => Hash::make('abcd')]);
        $member = MessageRoom::factory()->create(['room_name' => '老地方', 'password' => Hash::make('abcd')]);
        $member->members()->attach(User::sole()->id);

        $this->enter('沒人開過')->assertNotFound()->assertJsonPath('reason', 'room_not_found');
        $this->assertSame(0, MessageRoom::where('room_name', '沒人開過')->count(), '只問不開');

        $this->enter('密室')->assertForbidden()->assertJsonPath('reason', 'password_required');
        $this->enter('老地方')->assertForbidden()->assertJsonPath('reason', 'passkey_required');
        $this->enter('大廳')->assertNoContent();
    }

    public function test_a_new_room_is_opened_with_or_without_a_password_as_the_user_chose(): void
    {
        $this->actAsOwnerInBrowser();

        $this->enter('開放', ['create' => true])->assertNoContent();
        $this->assertNull(MessageRoom::where('room_name', '開放')->sole()->password);

        $this->enter('上鎖', ['create' => true, 'password' => 'abcd'])->assertNoContent();
        $locked = MessageRoom::where('room_name', '上鎖')->sole();
        $this->assertTrue(Hash::check('abcd', $locked->password));
        $this->assertTrue($locked->members()->whereKey(User::sole()->id)->exists(), '開房的人知道密碼,直接是成員');
    }

    public function test_create_on_a_room_that_already_exists_goes_through_the_normal_checks(): void
    {
        MessageRoom::factory()->create(['room_name' => '密室', 'password' => Hash::make('abcd')]);
        $this->actAsOwnerInBrowser();

        // 兩人同時按「直接開房」,後到的那個不能因此跳過密碼
        $this->enter('密室', ['create' => true])->assertForbidden()->assertJsonPath('reason', 'password_required');
        $this->assertTrue(Hash::check('abcd', MessageRoom::sole()->password), '既有房間的密碼不被蓋掉');
    }

    public function test_current_room_tells_whether_it_has_a_password(): void
    {
        $this->actAsOwnerInBrowser();
        $this->enter('開放', ['create' => true])->assertNoContent();
        $this->self()->assertOk()->assertJsonPath('data.current_room.has_password', false);

        $this->enter('上鎖', ['create' => true, 'password' => 'abcd'])->assertNoContent();
        $this->self()->assertOk()
            ->assertJsonPath('data.current_room.has_password', true)
            ->assertJsonMissingPath('data.current_room.password');
    }

    public function test_the_passkey_options_only_offer_this_accounts_own_passkeys(): void
    {
        $this->actAsOwnerInBrowser();
        $mine = new FakeAuthenticator;
        $this->addPasskey($mine)->assertCreated();

        $allowed = $this->browserJson('POST', '/api/message-rooms/passkey-options')->assertOk()
            ->json('publicKey.allowCredentials');

        $this->assertCount(1, $allowed);
        $this->assertSame($mine->credentialIdBase64Url(), rtrim(strtr($allowed[0]['id'], '+/', '-_'), '='));
    }

    public function test_go_live_migration_makes_everyone_currently_in_a_password_room_a_member(): void
    {
        $locked = MessageRoom::factory()->create(['password' => Hash::make('abcd')]);
        $open = MessageRoom::factory()->create(['password' => null]);
        $inLocked = User::factory()->count(2)->create(['current_room_id' => $locked->id]);
        $inOpen = User::factory()->create(['current_room_id' => $open->id]);
        $nowhere = User::factory()->create();
        DB::table('message_room_members')->delete();

        $migration = require database_path('migrations/2026_11_28_000002_backfill_password_room_members.php');
        $migration->up();
        $migration->up(); // 重跑不重複、不報錯

        $this->assertEqualsCanonicalizing($inLocked->pluck('id')->all(), $locked->members()->pluck('users.id')->all());
        $this->assertSame(0, $open->members()->count(), '沒密碼的房不記名單');
        $this->assertSame(2, DB::table('message_room_members')->count());
        $this->assertNotNull($inOpen->id);
        $this->assertNotNull($nowhere->id);
    }
}
