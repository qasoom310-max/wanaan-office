<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_owner' => 'boolean',
            'approves_website' => 'boolean',
            'must_change_password' => 'boolean',
            'disabled_at' => 'datetime',
        ];
    }

    public function isOwner(): bool
    {
        return (bool) $this->is_owner;
    }

    /**
     * The boss: an owner who is not the website checker (Qassim, not Mohmd). Only the
     * boss has My desk and reads the managers room. When every owner is marked as a
     * website approver, every owner counts, so the office is never left without one.
     */
    public function isBoss(): bool
    {
        if (! $this->isOwner() || $this->isDisabled()) {
            return false;
        }

        return ! $this->approves_website
            || ! self::where('is_owner', true)->whereNull('disabled_at')->where('approves_website', false)->exists();
    }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }
}
