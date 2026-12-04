<?php

namespace Mlangeni\Machinjiri\Core\Transport\USSD\Transports;

use Mlangeni\Machinjiri\Core\Transport\USSD\Contracts\TransportInterface;
use Mlangeni\Machinjiri\Core\Transport\USSD\Request;
use Mlangeni\Machinjiri\Core\Transport\USSD\Response;

abstract class AbstractUssdTransport implements TransportInterface
{
    public function parseRequest(array $payload): Request
    {
        return Request::fromArray($payload);
    }

    public function formatResponse(Response $response): string
    {
        return ($response->shouldContinue() ? 'CON ' : 'END ') . $response->getText();
    }

    abstract public function getName(): string;
}
