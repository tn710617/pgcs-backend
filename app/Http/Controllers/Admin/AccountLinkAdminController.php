<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\AccountLinkResource;
use App\Models\AccountLink;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * 網址裡的編號刻意不用路由自動綁定、改在這裡查:自動綁定跑在擁有者檢查之前,
 * 受邀者打一個不存在的編號會先得到 404 而不是 403。
 *
 * 擁有者管理連結:產生邀請、產生重新綁定連結、列出未用掉的、改備註、作廢(決策 2vsz-2d、2vsz-2e、2vsz-2f)。
 */
class AccountLinkAdminController extends Controller
{
    public function index()
    {
        return AccountLinkResource::collection(
            AccountLink::pending()->with('user')->latest()->get()
        );
    }

    public function storeInvitation(Request $request)
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:255']]);

        [$link, $token] = AccountLink::issue(AccountLink::TYPE_INVITE, ['note' => $data['note']]);

        return AccountLinkResource::make($link)->withToken($token)->response()->setStatusCode(201);
    }

    public function storeRebind(string $user)
    {
        $user = User::findOrFail($user);
        abort_if($user->isOwner(), 404);

        [$link, $token] = AccountLink::issue(AccountLink::TYPE_REBIND, ['user_id' => $user->id]);

        return AccountLinkResource::make($link->load('user'))->withToken($token)->response()->setStatusCode(201);
    }

    public function update(Request $request, string $link)
    {
        $link = AccountLink::findOrFail($link);
        $data = $request->validate(['note' => ['required', 'string', 'max:255']]);

        abort_unless($link->type === AccountLink::TYPE_INVITE, 422, '只有邀請連結有備註。');

        $link->update(['note' => $data['note']]);

        return AccountLinkResource::make($link);
    }

    public function destroy(string $link)
    {
        $link = AccountLink::findOrFail($link);
        if ($link->revoked_at === null && $link->used_at === null) {
            $link->update(['revoked_at' => now()]);
        }

        return response()->noContent();
    }
}
