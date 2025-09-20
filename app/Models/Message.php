<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Message extends Model
{

    use HasFactory, HasUlids, MassPrunable;

    protected $fillable = [
        'message_content',
        'message_room_id',
        'user_id',
        'end_at',
    ];

    protected $casts = [
        'message_room_id' => 'string',
    ];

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
        return static::where('created_at', '<=', now()->subDays(2));
    }}
