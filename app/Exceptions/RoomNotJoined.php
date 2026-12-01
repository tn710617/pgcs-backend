<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

/**
 * 請求指明的房間,這個帳號沒加入(沒加入過、已離開、房間已刪除都一樣,不分辨)。
 * 回 404 加 `reason`,不用 403:舊畫面收到 403 會自己跳回首頁(決策 13vsz-8b);
 * 新畫面靠 `reason` 認出這一種,停在提示畫面(13vsz-3a、3b)。
 */
class RoomNotJoined extends RuntimeException
{
    public function render(): JsonResponse
    {
        return response()->json(['reason' => 'room_not_joined'], 404);
    }

    public function report(): bool
    {
        return true; // 已處理:這是平常會發生的事,不寫進錯誤紀錄
    }
}
