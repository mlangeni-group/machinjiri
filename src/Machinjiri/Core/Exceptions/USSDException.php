<?php

namespace Mlangeni\Machinjiri\Core\Exceptions;

class USSDException extends MachinjiriException
{
    public static function configError(string $message): self
    {
        return new self('USSD configuration error: ' . $message, 0, null, [], 'ussd_config');
    }

    public static function validationError(string $message): self
    {
        return new self('USSD request error: ' . $message, 422, null, [], 'ussd_validation');
    }

    public static function unauthorized(string $message = 'USSD callback verification failed.'): self
    {
        return new self($message, 401, null, [], 'ussd_unauthorized');
    }

    public static function storageError(string $message, ?\Throwable $previous = null): self
    {
        return new self('USSD session storage error: ' . $message, 500, $previous, [], 'ussd_storage');
    }
}
