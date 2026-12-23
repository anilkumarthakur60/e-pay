<?php

namespace Anil\EPay\Support;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

final class QrImage
{
    /** Inline SVG for a page. Providers such as Fonepay return only the text to encode. */
    public static function svg(string $content, int $size = 280): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle($size), new SvgImageBackEnd)))->writeString($content);

        return trim((string) preg_replace('/^<\?xml.*?\?>/', '', $svg));
    }
}
