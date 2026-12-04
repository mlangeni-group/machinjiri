<?php

namespace Mlangeni\Machinjiri\Core\Transport\USSD\Transports;

class AirtelMalawiTransport extends AbstractUssdTransport
{
    public function getName(): string
    {
        return 'airtel_malawi';
    }
}
