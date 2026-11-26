<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Passkey extends Model
{
    use HasUlids;

    protected $fillable = [
        'user_id',
        'name',
        'credential_id',
        'credential_hash',
        'public_key',
        'sign_count',
        'last_used_at',
    ];

    protected $hidden = [
        'public_key',
        'credential_hash',
    ];

    protected function casts(): array
    {
        return [
            'sign_count' => 'integer',
            'last_used_at' => 'datetime',
        ];
    }

    public static function hashCredentialId(string $credentialIdBase64Url): string
    {
        return hash('sha256', $credentialIdBase64Url);
    }

    public static function findByCredentialId(string $credentialIdBase64Url): ?self
    {
        return static::where('credential_hash', static::hashCredentialId($credentialIdBase64Url))->first();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
