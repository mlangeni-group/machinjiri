<?php

namespace Mlangeni\Machinjiri\Core\Authentication\UserProviders;

use Mlangeni\Machinjiri\Core\Authentication\Authenticatable;

interface CredentialAuthenticator
{
    /**
     * Validate the credentials using the provider's authentication mechanism.
     */
    public function authenticateCredentials(array $credentials): ?Authenticatable;
}
