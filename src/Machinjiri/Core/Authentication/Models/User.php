<?php

namespace Mlangeni\Machinjiri\Core\Authentication\Models;

use Mlangeni\Machinjiri\Core\Artisans\Base\AbstractModel;
use Mlangeni\Machinjiri\Core\Authentication\Authenticatable;

class User extends AbstractModel implements Authenticatable
{
    protected string $table = 'users';
    protected string $primaryKey = 'id';
    protected array $fillable = ['name', 'email', 'avatar_url'];
    protected array $hidden = ['password', 'remember_token'];
    protected array $casts = [
        'password' => 'string',
        'permissions' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    // --- Authenticatable methods ---

    public function getAuthIdentifier(): mixed
    {
        return $this->getAttribute($this->getAuthIdentifierName());
    }
    
    public function getAuthPassword(): string
    {
        return $this->getAttribute('password') ?? '';
    }

    public function setAuthPassword(string $passwordHash): void
    {
        $this->setAttribute('password', $passwordHash);
    }

    public function setRole(string $role): void
    {
        $this->setAttribute('role', $role);
    }

    public function setPermissions(array $permissions): void
    {
        $this->setAttribute('permissions', $permissions);
    }

    public function getAuthEmail(): string
    {
        return $this->getAttribute('email') ?? '';
    }

    public function getRememberToken(): string
    {
        return $this->getAttribute('remember_token') ?? '';
    }

    public function setRememberToken(string $token): void
    {
        $this->setAttribute('remember_token', $token);
    }

    public function getRememberTokenName(): string
    {
        return 'remember_token';
    }

    public function getAuthIdentifierName(): string
    {
        return $this->primaryKey;
    }

    // --- Role & Permission helpers ---

    public function hasRole(string $role): bool
    {
        return $this->getAttribute('role') === $role;
    }

    public function hasPermission(string $permission): bool
    {
        $permissions = $this->getAttribute('permissions') ?? [];
        return is_array($permissions) && in_array($permission, $permissions, true);
    }

    // Magic accessors to support legacy code
    public function __get(string $name): mixed
    {
        return $this->getAttribute($name);
    }
}