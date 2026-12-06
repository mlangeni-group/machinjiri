<?php

namespace Mlangeni\Machinjiri\Core\Views;

use Stringable;

final class HtmlString implements Stringable
{
    public function __construct(private string $html)
    {
    }

    public function toHtml(): string
    {
        return $this->html;
    }

    public function __toString(): string
    {
        return $this->html;
    }
}
