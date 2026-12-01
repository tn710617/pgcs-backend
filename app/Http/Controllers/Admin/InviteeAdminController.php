<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\InviteeResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 網址裡的編號在這裡查、不用路由自動綁定,理由同 AccountLinkAdminController。
 *
 * 擁有者管理受邀者:列出、改備註、移除(決策 2vsz-2f)。
 */
class InviteeAdminController extends Controller
{
    public function index()
    {
        return InviteeResource::collection(
            User::where('role', User::ROLE_INVITEE)->orderBy('created_at')->get()
        );
    }

    public function update(Request $request, string $user)
    {
        $user = User::findOrFail($user);
        abort_if($user->isOwner(), 404);

        $data = $request->validate(['note' => ['required', 'string', 'max:255']]);
        $user->update(['note' => $data['note']]);

        return InviteeResource::make($user);
    }

    /**
     * 移除立刻生效:帳號列刪掉,passkey 與重新綁定連結跟著外鍵一起刪(cascade),
     * 所以他手上的 session 再也找不到這個帳號 —— 登入檢查找不到人就是 401。
     * 他在房間裡留下的內容不刪,照一般規則到期清;他加入的每一間房人數各減一:
     * 人數是從已加入的紀錄算的,那些紀錄跟著帳號一起刪(決策 13vsz-2j)。
     */
    public function destroy(string $user)
    {
        $user = User::findOrFail($user);
        abort_if($user->isOwner(), 404);

        DB::transaction(function () use ($user) {
            $user->endAllSessions();
            $user->delete();
        });

        return response()->noContent();
    }
}
