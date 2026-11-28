<?php

namespace App\Http\Controllers;

use App\Auth\PasskeyService;
use App\Http\Requests\MessageRoomCreateOrEnterRequest;
use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class MessageRoomController extends Controller
{
    public function __construct(private readonly PasskeyService $passkeys) {}

    /**
     * 進房依房間狀態分流(決策 7vsz-4f),前端照 `reason` 決定下一步:
     * - 房間不存在、沒帶 `create` ⇒ 404 `room_not_found`(只問不開;帶 `create` 再送一次才開,帶 `password` 就是有密碼的房)
     * - 沒密碼的房 ⇒ 直接進
     * - 有密碼、是成員 ⇒ 要 passkey(`credential`)或房間密碼;都沒帶是 403 `passkey_required`
     * - 有密碼、不是成員 ⇒ 要房間密碼,沒帶是 403 `password_required`;打對即入名單(7vsz-4a)
     * 密碼錯是 403 `password_incorrect`,passkey 驗不過或不是這個帳號的是 403 `passkey_failed`。
     *
     * 人已經在這間房裡也照樣驗:閒置上鎖後的解鎖就是這個請求再送一次(7vsz-4a)。
     */
    public function createOrEnter(MessageRoomCreateOrEnterRequest $request)
    {
        $user = Auth::user();
        $currentRoom = $user->currentMessageRoom;
        $name = $request->input('room_name');

        $room = MessageRoom::query()->where('room_name', $name)->first();
        $justCreated = false;

        if ($room === null) {
            if (! $request->boolean('create')) {
                return response()->json(['reason' => 'room_not_found'], 404);
            }

            $room = MessageRoom::query()->firstOrCreate(['room_name' => $name], [
                'password' => $request->filled('password') ? Hash::make($request->input('password')) : null,
            ]);
            $justCreated = $room->wasRecentlyCreated;
        }

        if ($room->hasPassword() && ! $justCreated) {
            $refusal = $this->checkPasswordRoom($room, $user, $request);
            if ($refusal !== null) {
                return response()->json(['reason' => $refusal], 403);
            }
        }

        DB::transaction(function () use ($user, $currentRoom, $room) {
            if ($room->hasPassword()) {
                $room->members()->syncWithoutDetaching([$user->id]);
            }

            if (! $room->is($currentRoom)) {
                $user->update(['current_room_id' => $room->id]);
                $this->updateRoomUserCount($currentRoom, $room);
            }
        });

        return response()->noContent();
    }

    /** 回傳拒絕的理由,放行回 null */
    private function checkPasswordRoom(MessageRoom $room, User $user, MessageRoomCreateOrEnterRequest $request): ?string
    {
        // 密碼是後路:成員與非成員打對都進得去(7vsz-4b)
        if ($request->filled('password')) {
            return Hash::check($request->input('password'), $room->password) ? null : 'password_incorrect';
        }

        $isMember = $room->members()->whereKey($user->id)->exists();

        if (! $isMember) {
            return 'password_required';
        }

        if (! is_array($request->input('credential'))) {
            return 'passkey_required';
        }

        try {
            $passkey = $this->passkeys->verifyAssertion($request->input('credential'));
        } catch (ValidationException) {
            return 'passkey_failed';
        }

        return $passkey->user_id === $user->id ? null : 'passkey_failed';
    }

    /** 進有密碼的房用的 passkey 選項:只列這個帳號自己的 passkey */
    public function passkeyOptions()
    {
        $ids = Auth::user()->passkeys()->pluck('credential_id')->all();

        return response()->json($this->passkeys->requestOptions($ids));
    }

    public function leave()
    {
        $user = Auth::user();

        $currentUserRoomId = $user->currentMessageRoom;

        DB::transaction(function () use ($user, $currentUserRoomId) {
            $user->update([
                'current_room_id' => null,
            ]);

            $this->updateRoomUserCount($currentUserRoomId);
        });


        return response()->noContent();
    }

    private function updateRoomUserCount(?MessageRoom $currentRoom = null, ?MessageRoom $newRoom = null)
    {
        DB::transaction(function () use ($currentRoom, $newRoom) {
            if (!is_null($currentRoom)) {
                MessageRoom::query()
                    ->whereId($currentRoom->id)
                    ->where('user_count', '>', 0)
                    ->decrement('user_count');
            }

            if (!is_null($newRoom)) {
                MessageRoom::query()
                    ->whereId($newRoom->id)
                    ->increment('user_count');
            }
        });
    }
}
