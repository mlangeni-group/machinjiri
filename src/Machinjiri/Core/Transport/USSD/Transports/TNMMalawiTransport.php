<?php

namespace Mlangeni\Machinjiri\Core\Transport\USSD\Transports;

class TNMMalawiTransport extends AbstractUssdTransport
{
    public function getName(): string
    {
        return 'tnm_malawi';
    }
}
