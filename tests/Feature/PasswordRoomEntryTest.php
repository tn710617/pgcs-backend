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
        return $this->browserJson('POST', '/api/joined-rooms', ['room_name' => $room] + $extra);
    }

    /** 這台瀏覽器已登入的帳號,用 passkey 進房:先要選項、裝置簽章、再送進房 */
    private function enterWithPasskey(string $room, FakeAuthenticator $device)
    {
        $options = $this->browserJson('POST', '/api/joined-rooms/passkey-options')->assertOk();

        return $this->enter($room, ['credential' => $device->assert($options->json('publicKey'))]);
    }

    /** 擁有者開一間有密碼的房、受邀者註冊並綁好 passkey;回傳受邀者的裝置。結束時這台瀏覽器是受邀者 */
    private function passwordRoomAndInvitee(string $room = '密室', string $password = 'abcd'): FakeAuthenticator
    {
        $this->actAsOwnerInBrowser();
        $this->enter($room, ['create' => true, 'password' => $password])->assertOk();
        $token = $this->createInvitation();

        $this->newBrowser();
        $device = new FakeAuthenticator;
        $this->completeLink($token, $device)->assertCreated();

        return $device;
    }

    /** @return list<string> */
    private function joinedNames(): array
    {
        return $this->browserJson('GET', '/api/joined-rooms')->assertOk()->collect('data')->pluck('room_name')->all();
    }

    private function leave(string $name): void
    {
        $id = MessageRoom::where('room_name', $name)->sole()->id;
        $this->browserJson('DELETE', "/api/joined-rooms/{$id}")->assertNoContent();
    }

    /** @param array<string, mixed> $proof */
    private function unlock(string $name, array $proof = [])
    {
        $id = MessageRoom::where('room_name', $name)->sole()->id;

        return $this->browserJson('POST', "/api/joined-rooms/{$id}/unlock", $proof);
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

        $this->enter('密室', ['password' => 'abcd'])->assertOk();
        $this->assertTrue($room->members()->whereKey($this->invitee()->id)->exists(), '打對密碼即入名單');

        $this->leave('密室');
        $this->enterWithPasskey('密室', $device)->assertOk();
        $this->assertSame(['密室'], $this->joinedNames(), '不帶密碼、只憑 passkey 進房');
    }

    public function test_a_non_member_is_refused_without_a_password_or_with_a_wrong_one(): void
    {
        $this->passwordRoomAndInvitee();

        $this->enter('密室')->assertForbidden()->assertJsonPath('reason', 'password_required');
        $this->enter('密室', ['password' => 'zzzz'])->assertForbidden()->assertJsonPath('reason', 'password_incorrect');

        $this->assertSame([], $this->joinedNames());
        $this->assertSame(0, MessageRoom::sole()->members()->whereKey($this->invitee()->id)->count());
    }

    public function test_a_non_member_cannot_get_in_with_a_passkey(): void
    {
        $device = $this->passwordRoomAndInvitee();

        $this->enterWithPasskey('密室', $device)->assertForbidden()->assertJsonPath('reason', 'password_required');
        $this->assertSame([], $this->joinedNames());
    }

    public function test_members_and_non_members_both_get_in_with_the_right_password(): void
    {
        $this->passwordRoomAndInvitee();

        // 非成員
        $this->enter('密室', ['password' => 'abcd'])->assertOk();
        $this->leave('密室');

        // 已是成員,改打房間密碼當後路(7vsz-4b)
        $this->enter('密室', ['password' => 'abcd'])->assertOk();
        $this->assertSame(['密室'], $this->joinedNames());
        $this->assertSame(1, MessageRoom::sole()->members()->whereKey($this->invitee()->id)->count(), '名單裡只記一次');
    }

    public function test_a_member_without_password_or_passkey_is_asked_for_the_passkey(): void
    {
        $this->passwordRoomAndInvitee();
        $this->enter('密室', ['password' => 'abcd'])->assertOk();
        $this->leave('密室');

        $this->enter('密室')->assertForbidden()->assertJsonPath('reason', 'passkey_required');
        $this->enter('密室', ['password' => 'zzzz'])->assertForbidden()->assertJsonPath('reason', 'password_incorrect');
        $this->assertSame([], $this->joinedNames());
    }

    public function test_someone_elses_passkey_does_not_get_a_member_in(): void
    {
        $this->passwordRoomAndInvitee();
        $this->enter('密室', ['password' => 'abcd'])->assertOk();
        $this->leave('密室');
        $inviteeJar = $this->jar;

        // 擁有者在另一台綁一把 passkey;拿它的簽章在受邀者這台送:簽章本身是對的,但不是這個帳號的
        $ownersDevice = new FakeAuthenticator;
        $this->newBrowser();
        $this->ownerPasswordLogin()->assertOk();
        $this->addPasskey($ownersDevice)->assertCreated();

        $this->jar = $inviteeJar;
        $options = $this->browserJson('POST', '/api/joined-rooms/passkey-options')->assertOk()->json('publicKey');
        $options['allowCredentials'] = [];
        $this->enter('密室', ['credential' => $ownersDevice->assert($options)])
            ->assertForbidden()->assertJsonPath('reason', 'passkey_failed');
        $this->assertSame([], $this->joinedNames());
    }

    /** 輸入已加入的房號等於點那顆按鈕:不再驗、不重複加入、不改順序(決策 13vsz-2f) */
    public function test_typing_the_name_of_a_joined_room_returns_that_room_without_checking_again(): void
    {
        $this->passwordRoomAndInvitee();
        $this->enter('密室', ['password' => 'abcd'])->assertOk();
        $this->enter('大廳', ['create' => true])->assertOk();

        foreach (['密室', '大廳'] as $name) {
            $this->enter($name)->assertOk()
                ->assertJsonPath('data.id', MessageRoom::where('room_name', $name)->sole()->id)
                ->assertJsonPath('meta.already_joined', true);
        }

        $this->assertSame(['密室', '大廳'], $this->joinedNames());
        $this->enter('密室')->assertJsonPath('data.user_count', 2);
    }

    public function test_unlocking_a_joined_room_still_checks_the_passkey_or_password(): void
    {
        $device = $this->passwordRoomAndInvitee();
        $this->enter('密室', ['password' => 'abcd'])->assertOk();

        $this->unlock('密室')->assertForbidden()->assertJsonPath('reason', 'passkey_required');
        $this->unlock('密室', ['password' => 'zzzz'])->assertForbidden()->assertJsonPath('reason', 'password_incorrect');
        $options = $this->browserJson('POST', '/api/joined-rooms/passkey-options')->assertOk();
        $this->unlock('密室', ['credential' => $device->assert($options->json('publicKey'))])->assertNoContent();
        $this->unlock('密室', ['password' => 'abcd'])->assertNoContent();
    }

    /** 解鎖不是進房:離開了就不能靠它回來,就算密碼是對的 */
    public function test_a_room_that_was_left_cannot_be_unlocked(): void
    {
        $this->passwordRoomAndInvitee();
        $this->enter('密室', ['password' => 'abcd'])->assertOk();
        $this->leave('密室');

        $this->unlock('密室', ['password' => 'abcd'])->assertNotFound()->assertJsonPath('reason', 'room_not_joined');

        $this->assertSame([], $this->joinedNames());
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
        $this->enter('大廳')->assertOk();
    }

    public function test_a_new_room_is_opened_with_or_without_a_password_as_the_user_chose(): void
    {
        $this->actAsOwnerInBrowser();

        $this->enter('開放', ['create' => true])->assertOk();
        $this->assertNull(MessageRoom::where('room_name', '開放')->sole()->password);

        $this->enter('上鎖', ['create' => true, 'password' => 'abcd'])->assertOk();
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

    public function test_joined_rooms_tell_whether_they_have_a_password(): void
    {
        $this->actAsOwnerInBrowser();
        $this->enter('開放', ['create' => true])->assertOk();
        $this->enter('上鎖', ['create' => true, 'password' => 'abcd'])->assertOk();

        $this->browserJson('GET', '/api/joined-rooms')->assertOk()
            ->assertJsonPath('data.0.has_password', false)
            ->assertJsonPath('data.1.has_password', true)
            ->assertJsonMissingPath('data.1.password');
    }

    public function test_the_passkey_options_only_offer_this_accounts_own_passkeys(): void
    {
        $this->actAsOwnerInBrowser();
        $mine = new FakeAuthenticator;
        $this->addPasskey($mine)->assertCreated();

        $allowed = $this->browserJson('POST', '/api/joined-rooms/passkey-options')->assertOk()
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
