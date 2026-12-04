<?php

namespace Mlangeni\Machinjiri\Core\Transport\USSD\Contracts;

use Mlangeni\Machinjiri\Core\Transport\USSD\Request;
use Mlangeni\Machinjiri\Core\Transport\USSD\Response;

interface TransportInterface
{
    public function parseRequest(array $payload, array $context = []): Request;

    public function formatResponse(Response $response): string;

    public function getName(): string;
}
