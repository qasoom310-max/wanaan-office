<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The key a connected Claude uses to work in the office as one person. The access key
 * lasts an hour and is renewed with the refresh key (each renewal gives a new pair).
 */
#[Fillable(['mcp_client_id', 'user_id', 'access_hash', 'refresh_hash', 'access_expires_at', 'refresh_expires_at', 'last_used_at', 'revoked_at'])]
class McpToken extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_expires_at' => 'datetime',
            'refresh_expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<McpClient, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(McpClient::class, 'mcp_client_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    public function isLive(): bool
    {
        return $this->revoked_at === null && $this->refresh_expires_at->isFuture();
    }
}
