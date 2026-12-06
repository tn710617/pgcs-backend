<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MessageRoom extends Model
{
    use HasFactory, HasUlids, Prunable;

    protected $hidden = ['password'];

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

    /** 有密碼的房的成員名單(決策 7vsz-4a);沒密碼的房不記 */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'message_room_members');
    }

    /** 已加入、還沒離開的帳號;人數就是它的筆數(決策 13vsz-2j) */
    public function joinedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'joined_rooms');
    }

    /** 房名不分大小寫(決策 15vsz-2d);與 message_rooms 那個以 lower(room_name) 建的唯一索引是同一個比法 */
    public function scopeNamed(Builder $query, string $name): void
    {
        $query->whereRaw('lower(room_name) = lower(?)', [$name]);
    }

    public function hasPassword(): bool
    {
        return $this->password !== null;
    }

    /**
     * 30 天內沒有任何新內容的房間(決策 2vsz-2b);還沒有內容的房間從開房那一刻算。
     * 刪的是整列,密碼在這一列上,一起刪;成員名單與每個人的已加入紀錄靠外鍵 cascade 一起刪(7vsz-4c、13vsz-3b);同名再開是一間全新、沒有成員的房。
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
        // 先讓每個人離開:等正在寫入的內容寫完,之後到的一律拒收(13vsz-3b),下面才刪得乾淨
        JoinedRoom::query()->where('message_room_id', $this->getKey())->delete();

        // 一則一則刪,實體檔跟著刪(Message 的 deleted 事件)
        $this->messages()->each(fn (Message $message) => $message->delete());

        User::query()->where('current_room_id', $this->getKey())->update(['current_room_id' => null]);
    }
}
