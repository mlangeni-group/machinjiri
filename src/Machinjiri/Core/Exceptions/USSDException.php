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
}
