<?php

namespace App\Http\Controllers;

use App\Auth\PasskeyService;
use App\Events\RoomLeft;
use App\Http\Requests\EnterRoomRequest;
use App\Http\Requests\UnlockRoomRequest;
use App\Http\Resources\JoinedRoomResource;
use App\Models\JoinedRoom;
use App\Models\MessageRoom;
use App\Models\RoomView;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * 這個帳號已加入的房間(決策 13vsz-2):列出、進房、解鎖、離開。現在看哪一間由每個畫面自己記,網站不記(13vsz-2b)。
 */
class JoinedRoomController extends Controller
{
    public function __construct(private readonly PasskeyService $passkeys) {}

    /** 照加入順序(13vsz-2d),各帶人數與未讀數 */
    public function index()
    {
        return JoinedRoomResource::collection($this->joinedRooms(Auth::user()));
    }

    /**
     * 輸入房號進房。已經加入的房直接回那一間、`already_joined` 是 true:不再驗證、不重複加入、不改順序,
     * 要不要先解鎖由畫面照自己的紀錄決定(13vsz-2f)。其餘依房間狀態分流(7vsz-4f),前端照 `reason` 決定下一步:
     * - 房間不存在、沒帶 `create` ⇒ 404 `room_not_found`(只問不開;帶 `create` 再送一次才開,帶 `password` 就是有密碼的房)
     * - 沒密碼的房 ⇒ 直接進
     * - 有密碼:見 checkPassword()。離開過的人仍在成員名單上,可用 passkey 或房間密碼再進(13vsz-2k)
     */
    public function store(EnterRoomRequest $request)
    {
        $user = Auth::user();
        $name = $request->input('room_name');

        $room = MessageRoom::query()->named($name)->first();
        $justCreated = false;

        if ($room !== null && JoinedRoom::query()->of($user->id, $room->id)->exists()) {
            return $this->entered($user, $room, alreadyJoined: true);
        }

        if ($room === null) {
            if (! $request->boolean('create')) {
                return response()->json(['reason' => 'room_not_found'], 404);
            }

            try {
                $room = DB::transaction(fn () => MessageRoom::query()->create([
                    'room_name' => $name,
                    'password' => $request->filled('password') ? Hash::make($request->input('password')) : null,
                ]));
                $justCreated = true;
            } catch (UniqueConstraintViolationException) {
                // 同時有人開了同名或只差大小寫的房,資料庫擋下這一間:進那一間(決策 15vsz-2d)
                $room = MessageRoom::query()->named($name)->firstOrFail();
            }
        }

        if ($room->hasPassword() && ! $justCreated) {
            $refusal = $this->checkPassword($room, $user, $request);
            if ($refusal !== null) {
                return response()->json(['reason' => $refusal], 403);
            }
        }

        DB::transaction(function () use ($user, $room) {
            if ($room->hasPassword()) {
                $room->members()->syncWithoutDetaching([$user->id]);
            }
            JoinedRoom::join($user->id, $room->id);
        });

        return $this->entered($user, $room, alreadyJoined: false);
    }

    /** 閒置上鎖後的解鎖:已加入也照樣驗本人,passkey 或房間密碼(7vsz-4a、13vsz-2f) */
    public function unlock(UnlockRoomRequest $request, string $room)
    {
        $user = Auth::user();
        JoinedRoom::mustInclude($user->id, $room);
        $room = MessageRoom::query()->findOrFail($room);

        if ($room->hasPassword()) {
            $refusal = $this->checkPassword($room, $user, $request);
            if ($refusal !== null) {
                return response()->json(['reason' => $refusal], 403);
            }
            $room->members()->syncWithoutDetaching([$user->id]);
        }

        return response()->noContent();
    }

    /**
     * 整個帳號離開這一間(13vsz-3a);別間與密碼成員名單不動(13vsz-2a、2k)。
     * 刪那一列會等正在寫入同一間的內容寫完(MessageController::store 鎖著它),之後才到的就拒收。
     * `viewer` 是按離開的那個分頁:其他畫面收到 RoomLeft 停在提示,它自己不用。
     */
    public function destroy(Request $request, string $room)
    {
        $data = $request->validate(['viewer' => ['nullable', 'string', 'max:64']]);
        $user = Auth::user();

        $left = DB::transaction(function () use ($user, $room) {
            $left = JoinedRoom::query()->of($user->id, $room)->delete() > 0;
            // 舊版留下的「目前的房」只剩上線核對與退版在用:離開了就不能再指著它(13vsz-8a)
            User::query()->whereKey($user->id)->where('current_room_id', $room)->update(['current_room_id' => null]);
            // 一定在改 users 之後:「還在看」的寫入也是先鎖 users(外鍵)再鎖 room_views,順序相反會死結
            RoomView::query()->where('user_id', $user->id)->where('message_room_id', $room)->delete();

            return $left;
        });

        if ($left) {
            broadcast(new RoomLeft($user->id, $room, $data['viewer'] ?? null));
        }

        return response()->noContent();
    }

    /** 進有密碼的房與解鎖用的 passkey 選項:只列這個帳號自己的 passkey */
    public function passkeyOptions()
    {
        $ids = Auth::user()->passkeys()->pluck('credential_id')->all();

        return response()->json($this->passkeys->requestOptions($ids));
    }

    private function entered(User $user, MessageRoom $room, bool $alreadyJoined)
    {
        $joined = $this->joinedRooms($user)->firstWhere('id', $room->id);

        // 這一瞬間房間剛好被到期清除刪掉:等於還沒有人開過這個房號
        if ($joined === null) {
            return response()->json(['reason' => 'room_not_found'], 404);
        }

        return JoinedRoomResource::make($joined)
            ->additional(['meta' => ['already_joined' => $alreadyJoined]])
            ->response()
            ->setStatusCode(200);
    }

    /** @return Collection<int, MessageRoom> 照加入順序,每一間帶 joined_users_count 與 unread_count */
    private function joinedRooms(User $user): Collection
    {
        $rooms = $user->joinedRooms()->withCount('joinedUsers')->orderBy('joined_rooms.id')->get();
        $unread = JoinedRoom::unreadByRoom($user->id);

        return $rooms->each(fn (MessageRoom $room) => $room->setAttribute('unread_count', $unread[$room->id] ?? 0));
    }

    /**
     * 有密碼的房驗本人;放行回 null,否則回拒絕的理由:
     * - 帶房間密碼:打對就放行(成員與非成員都是,7vsz-4b),打錯是 `password_incorrect`
     * - 不是成員又沒帶密碼:`password_required`
     * - 是成員:要 passkey,沒帶是 `passkey_required`,驗不過或不是這個帳號的是 `passkey_failed`
     */
    private function checkPassword(MessageRoom $room, User $user, Request $request): ?string
    {
        if ($request->filled('password')) {
            return Hash::check($request->input('password'), $room->password) ? null : 'password_incorrect';
        }

        if (! $room->members()->whereKey($user->id)->exists()) {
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
}
