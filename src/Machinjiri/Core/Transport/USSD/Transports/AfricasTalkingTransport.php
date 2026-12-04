<?php

namespace Mlangeni\Machinjiri\Core\Transport\USSD\Transports;

class AfricasTalkingTransport extends AbstractUssdTransport
{
    public function getName(): string
    {
        return 'africastalking';
    }
}
