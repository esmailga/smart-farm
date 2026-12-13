<?php

namespace App\Domains\Farms\Services;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRMarkupSVG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;

/**
 * QR codes for plant tags as SVG, so labels print sharply at any size.
 * Error correction level Q (25%) survives dirt and sun damage on field labels.
 */
class QrCodes
{
    public function svg(string $data): string
    {
        $options = new QROptions([
            'outputInterface' => QRMarkupSVG::class,
            'outputBase64' => false,
            'eccLevel' => EccLevel::Q,
            'addQuietzone' => true,
            'quietzoneSize' => 2,
            'svgAddXmlHeader' => false,
            'connectPaths' => true,
            'drawLightModules' => false,
        ]);

        return (new QRCode($options))->render($data);
    }
}
