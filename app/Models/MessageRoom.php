<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MessageRoom extends Model
{
    use HasFactory, HasUlids, Prunable;

    protected $fillable = [
        'room_name',
        'password',
        'last_message_at',
    ];

    protected $casts = [
        'last_message_at' => 'datetime',
    ];

    /**
     * Relations
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /**
     * 30 天內沒有任何新內容的房間(決策 2vsz-2b);還沒有內容的房間從開房那一刻算。
     * 刪的是整列,密碼在這一列上,一起刪;同名再開由 firstOrCreate 建一間全新的。
     */
    public function prunable(): Builder
    {
        $cutoff = now()->subDays(config('uploads.room_idle_days'));

        return static::query()->where(function (Builder $q) use ($cutoff) {
            $q->where('last_message_at', '<', $cutoff)
                ->orWhere(fn (Builder $q) => $q->whereNull('last_message_at')->where('created_at', '<', $cutoff));
        });
    }

    protected function pruning(): void
    {
        // 一則一則刪,實體檔跟著刪(Message 的 deleted 事件)
        $this->messages()->each(fn (Message $message) => $message->delete());

        User::query()->where('current_room_id', $this->getKey())->update(['current_room_id' => null]);
    }
}
