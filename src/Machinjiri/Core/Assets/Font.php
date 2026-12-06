<?php

declare(strict_types=1);

namespace Mlangeni\Machinjiri\Core\Assets;

final class Font
{
    private static ?string $css = null;

    public static function css(): string
    {
        if (self::$css !== null) {
            return self::$css;
        }

        $fontDirectory = dirname(__DIR__, 3) . '/fonts';
        $regular = self::encodeFont($fontDirectory . '/Machinjiri-R.ttf');
        $bold = self::encodeFont($fontDirectory . '/Machinjiri-B.ttf');

        return self::$css = <<<CSS
@font-face {
    font-family: "Machinjiri";
    src: url("data:font/ttf;base64,{$regular}") format("truetype");
    font-style: normal;
    font-weight: 400;
    font-display: swap;
}
@font-face {
    font-family: "Machinjiri";
    src: url("data:font/ttf;base64,{$bold}") format("truetype");
    font-style: normal;
    font-weight: 700;
    font-display: swap;
}
CSS;
    }

    private static function encodeFont(string $path): string
    {
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new \RuntimeException("Unable to load Machinjiri font: {$path}");
        }

        return base64_encode($contents);
    }
}
