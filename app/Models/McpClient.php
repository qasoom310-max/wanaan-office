<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An app (Claude) that registered itself to connect to the office's /mcp. */
#[Fillable(['client_id', 'name', 'redirect_uris'])]
class McpClient extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['redirect_uris' => 'array'];
    }

    /**
     * @return HasMany<McpToken, $this>
     */
    public function tokens(): HasMany
    {
        return $this->hasMany(McpToken::class);
    }

    public function allowsRedirect(string $uri): bool
    {
        return in_array($uri, (array) $this->redirect_uris, true);
    }
}
