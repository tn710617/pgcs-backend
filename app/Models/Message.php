<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * 房間裡的一則內容:文字(message_content)或一個檔案(file_*),兩者擇一。
 */
class Message extends Model
{
    use HasFactory, HasUlids, Prunable;

    public const TYPE_TEXT = 'text';

    public const TYPE_FILE = 'file';

    protected $fillable = [
        'message_content',
        'message_room_id',
        'user_id',
        'file_path',
        'file_name',
        'file_size',
        'file_mime',
    ];

    protected $casts = [
        'message_room_id' => 'string',
        'file_size' => 'integer',
    ];

    protected static function booted(): void
    {
        // 不論是本人刪、到期清除、還是刪房連帶刪,實體檔都跟著紀錄一起刪(決策 2vsz-2j)。
        // 所以清除用 Prunable(一筆一筆刪、會觸發這個事件),不用不觸發事件的 MassPrunable。
        static::deleted(function (Message $message) {
            if ($message->isFile()) {
                Storage::disk(config('uploads.disk'))->delete($message->file_path);
            }
        });
    }

    public function isFile(): bool
    {
        return $this->file_path !== null;
    }

    public function type(): string
    {
        return $this->isFile() ? self::TYPE_FILE : self::TYPE_TEXT;
    }

    public function isImage(): bool
    {
        return $this->isFile() && Str::startsWith((string) $this->file_mime, 'image/');
    }

    /** 給通知與即時推送用的短摘要:文字取前 100 字,檔案用檔名 */
    public function preview(): string
    {
        return $this->isFile() ? (string) $this->file_name : Str::limit((string) $this->message_content, 100);
    }

    /** 全站目前佔用的上傳空間(位元組) */
    public static function storedFileBytes(): int
    {
        return (int) static::query()->whereNotNull('file_path')->sum('file_size');
    }

    /**
     * Relations
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function messageRoom(): BelongsTo
    {
        return $this->belongsTo(MessageRoom::class, 'message_room_id');
    }

    public function prunable(): Builder
    {
        return static::where('created_at', '<', now()->subDays(config('uploads.content_retention_days')));
    }
}
