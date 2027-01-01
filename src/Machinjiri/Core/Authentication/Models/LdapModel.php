<?php

namespace Mlangeni\Machinjiri\Core\Authentication\Models;

use Mlangeni\Machinjiri\Core\Artisans\Base\AbstractModel;
use Mlangeni\Machinjiri\Core\Authentication\Authenticatable;
use Mlangeni\Machinjiri\Core\Components\LDAP\Entry;
use LogicException;

class LdapModel extends AbstractModel implements Authenticatable
{
    private ?Entry $ldapEntry = null;
    private ?string $identifier = null;

    protected array $attributes = [];
    protected array $fillable = ['remember_token'];

    public function getAuthIdentifierName(): string
    {
        return $this->requireIdentifier();
    }

    public function getAuthIdentifier(): mixed
    {
        return $this->requireLdapEntry()->getAttribute($this->getAuthIdentifierName());
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function getLdapDn(): string
    {
        return $this->requireLdapEntry()->getDn();
    }

    public function setSyncedAttributes(array $attributes): void
    {
        $this->forceFill($attributes);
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

    public function hasRole(string $role): bool
    {
        // LDAP groups need an application-specific mapping before they can represent roles.
        return false;
    }

    public function hasPermission(string $permission): bool
    {
        // LDAP groups need an application-specific mapping before they can represent permissions.
        return false;
    }

    public function isLdapUser(): bool
    {
        return true;
    }

    public function setLdapEntry(Entry $entry, string $identifier): void
    {
        if ($identifier === '') {
            throw new LogicException('The LDAP identifier attribute cannot be empty.');
        }

        $this->ldapEntry = $entry;
        $this->identifier = $identifier;
    }

    private function requireLdapEntry(): Entry
    {
        return $this->ldapEntry ?? throw new LogicException('The LDAP entry has not been assigned.');
    }

    private function requireIdentifier(): string
    {
        return $this->identifier ?? throw new LogicException('The LDAP identifier attribute has not been assigned.');
    }
}