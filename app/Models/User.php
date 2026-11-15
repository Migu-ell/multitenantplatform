<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'username', 'email', 'password', 'role', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    public const STAFF_ROLES = ['cashier', 'technician', 'inventory_clerk'];

    protected $attributes = [
        'can_create_products' => false,
        'can_manage_pricing' => false,
    ];

    private ?string $originDatabase = null;

    protected static function booted(): void
    {
        $remember = static function (User $user): void {
            $user->originDatabase = $user->getConnection()->getDatabaseName();
        };
        static::retrieved($remember);
        static::created($remember);
    }

    public function originDatabaseName(): ?string
    {
        return $this->originDatabase;
    }

    public function belongsToCurrentTenant(): bool
    {
        return tenancy()->initialized && $this->originDatabase !== null
            && $this->originDatabase === $this->getConnection()->getDatabaseName();
    }

    public function permitsProductCreation(): bool
    {
        return $this->belongsToCurrentTenant() && $this->is_active
            && ($this->role === 'shop_admin' || ($this->role === 'inventory_clerk' && $this->can_create_products));
    }

    public function permitsProductPricing(): bool
    {
        return $this->belongsToCurrentTenant() && $this->is_active
            && ($this->role === 'shop_admin' || ($this->role === 'inventory_clerk' && $this->can_manage_pricing));
    }

    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * This connection is created dynamically by Stancl after tenant
     * identification. Tenant users must never fall back to the central DB.
     */
    protected $connection = 'tenant';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'is_active' => 'boolean',
            'password_change_required' => 'boolean',
            'can_create_products' => 'boolean',
            'can_manage_pricing' => 'boolean',
            'password' => 'hashed',
        ];
    }
}
