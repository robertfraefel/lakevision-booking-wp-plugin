<?php
/**
 * LVB_Voucher_PDF – render a gift voucher as a PDF via Dompdf.
 *
 * Dompdf-friendly port of the Lea-70 hand-crafted layout.
 *
 * @package LakeVision_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LVB_Voucher_PDF {

    public static function render( array $voucher ) {
        $autoload = LVB_PLUGIN_DIR . 'vendor/autoload.php';
        if ( ! is_readable( $autoload ) ) {
            throw new \RuntimeException( 'Dompdf not installed. Run composer install in the plugin directory.' );
        }
        require_once $autoload;

        $image_path = LVB_PLUGIN_DIR . 'assets/images/voucher-hero.jpg';
        $image_uri  = '';
        if ( is_readable( $image_path ) ) {
            $image_uri = 'data:image/jpeg;base64,' . base64_encode( file_get_contents( $image_path ) );
        }

        $qr_uri = self::qr_data_uri( home_url( '/' ) );

        // Dompdf paints SVG gradients black, so use the PNG exported from voucher-logo.svg.
        $logo_path = LVB_PLUGIN_DIR . 'assets/images/voucher-logo.png';
        $logo_uri  = '';
        if ( is_readable( $logo_path ) ) {
            $logo_uri = 'data:image/png;base64,' . base64_encode( file_get_contents( $logo_path ) );
        }

        // Render the photo fade as a GD-generated vertical alpha gradient PNG.
        // Dompdf does not resolve SVG gradient opacity when SVGs are consumed
        // as <img>, so a raster PNG with real alpha is the robust path.
        $fade_uri = self::fade_png_data_uri();

        $html = self::render_html( $voucher, $image_uri, $qr_uri, $logo_uri, $fade_uri );

        $options = new \Dompdf\Options();
        $options->set( 'isRemoteEnabled', false );
        $options->set( 'defaultFont', 'helvetica' );
        $options->set( 'isHtml5ParserEnabled', true );
        $options->set( 'chroot', LVB_PLUGIN_DIR );

        $dompdf = new \Dompdf\Dompdf( $options );
        $dompdf->loadHtml( $html, 'UTF-8' );
        $dompdf->setPaper( 'A5', 'landscape' );
        $dompdf->render();

        return $dompdf->output();
    }

    private static function qr_data_uri( $text ) {
        if ( ! class_exists( '\\Endroid\\QrCode\\Builder\\Builder' ) ) {
            return '';
        }
        $builder = new \Endroid\QrCode\Builder\Builder();
        $result  = $builder->build(
            writer: new \Endroid\QrCode\Writer\PngWriter(),
            data: (string) $text,
            encoding: new \Endroid\QrCode\Encoding\Encoding( 'UTF-8' ),
            size: 600,
            margin: 0
        );
        return $result->getDataUri();
    }

    /**
     * Build a 1×256 PNG with a vertical alpha gradient of the panel dark colour.
     * Returns a data URI usable in <img src="...">. Falls back to empty string
     * if GD is not available.
     */
    private static function fade_png_data_uri() {
        if ( ! function_exists( 'imagecreatetruecolor' ) ) {
            return '';
        }
        $w = 2;
        $h = 256;
        $im = imagecreatetruecolor( $w, $h );
        imagesavealpha( $im, true );
        imagealphablending( $im, false );
        // Transparent base.
        $trans = imagecolorallocatealpha( $im, 10, 22, 32, 127 );
        imagefilledrectangle( $im, 0, 0, $w - 1, $h - 1, $trans );
        // Draw the gradient row by row. Alpha 0 = opaque, 127 = transparent in GD.
        for ( $y = 0; $y < $h; $y++ ) {
            $t = $y / ( $h - 1 ); // 0..1
            // Cubic easing for a smooth painterly fade.
            $opacity = $t * $t * ( 3 - 2 * $t ); // smoothstep
            $alpha   = (int) round( 127 * ( 1 - $opacity ) );
            $alpha   = max( 0, min( 127, $alpha ) );
            $c       = imagecolorallocatealpha( $im, 10, 22, 32, $alpha );
            imagefilledrectangle( $im, 0, $y, $w - 1, $y, $c );
        }
        ob_start();
        imagepng( $im );
        $png = ob_get_clean();
        imagedestroy( $im );
        return 'data:image/png;base64,' . base64_encode( $png );
    }

    private static function render_html( array $voucher, $image_uri, $qr_uri, $logo_uri = '', $fade_uri = '' ) {
        $amount_int   = (int) $voucher['amount'];
        $amount_disp  = ( fmod( (float) $voucher['amount'], 1 ) === 0.0 )
            ? $amount_int
            : number_format( (float) $voucher['amount'], 2, '.', "'" );
        $code         = esc_html( $voucher['code'] );
        $from_name    = esc_html( $voucher['from_name'] );
        $for_name     = esc_html( $voucher['for_name'] );
        $valid_until  = '';
        if ( ! empty( $voucher['valid_until'] ) ) {
            $ts = strtotime( $voucher['valid_until'] );
            $valid_until = $ts ? date_i18n( 'd. m. Y', $ts ) : esc_html( $voucher['valid_until'] );
        }

        ob_start(); ?>
<!DOCTYPE html>
<html lang="de-CH">
<head>
<meta charset="UTF-8">
<style>
    @page { size: A5 landscape; margin: 0; }
    * { box-sizing: border-box; }
    body { margin: 0; font-family: Helvetica, Arial, sans-serif; color: #FFFFFF; }
    .page {
        width: 210mm; height: 148mm;
        background: #0A1620;
        position: relative;
    }

    /* photo band */
    .photo {
        position: absolute;
        left: 0; top: 0;
        width: 130mm; height: 70mm;
        <?php if ( $image_uri ) : ?>
        background: url('<?php echo $image_uri; ?>') center 40% no-repeat;
        background-size: cover;
        <?php else: ?>
        background: linear-gradient(135deg, #1a4a5c 0%, #0f2838 100%);
        <?php endif; ?>
    }
    .photo-fade {
        position: absolute;
        left: 0; top: 35mm;
        width: 130mm; height: 40mm;
    }
    .photo-fade img {
        width: 100%;
        height: 100%;
        display: block;
    }

    /* left text panel */
    .text-panel {
        position: absolute;
        left: 0; top: 68mm;
        width: 130mm; height: 68mm;
        padding: 5mm 10mm 5mm 12mm;
    }
    .logo-img {
        display: block;
        width: 68mm;
        height: auto;
        margin-bottom: 2mm;
    }
    .eyebrow {
        margin-top: 3mm;
        color: #00F5C4;
        letter-spacing: 4pt;
        font-size: 8pt;
        text-transform: uppercase;
        font-weight: bold;
    }
    .headline {
        margin-top: 2mm;
        font-size: 19pt;
        line-height: 1.05;
        font-weight: bold;
        color: #FFFFFF;
    }
    .headline .accent { color: #00F5C4; display: block; }
    .sub {
        margin-top: 3mm;
        color: #B6D7E0;
        font-size: 8.5pt;
        line-height: 1.35;
        width: 108mm;
    }
    .forline {
        position: absolute;
        top: 135mm;
        left: 12mm;
        color: #8FB1BD;
        font-size: 8.5pt;
        line-height: 1.45;
    }
    .forline b { color: #FFFFFF; font-weight: bold; font-size: 10.5pt; }

    /* dashed vertical tear-line */
    .tear {
        position: absolute;
        left: 130mm;
        top: 8mm;
        width: 0;
        height: 132mm;
        border-left: 0.6pt dashed #00F5C4;
        opacity: 0.4;
    }

    /* right stub – dark, teal accents */
    .stub {
        position: absolute;
        right: 0; top: 0;
        width: 80mm; height: 148mm;
        background: #0A1620;
    }
    .stub-inner {
        padding: 12mm 8mm 10mm 8mm;
        text-align: center;
        position: relative;
        height: 100%;
    }
    /* corner frame ornaments – top-right & bottom-right */
    .corner-tr {
        position: absolute;
        top: 4mm; right: 4mm;
        width: 12mm; height: 12mm;
        border-top: 0.5pt solid #00F5C4;
        border-right: 0.5pt solid #00F5C4;
    }
    .corner-br {
        position: absolute;
        bottom: 4mm; right: 4mm;
        width: 12mm; height: 12mm;
        border-bottom: 0.5pt solid #00F5C4;
        border-right: 0.5pt solid #00F5C4;
    }

    .wert-label {
        color: #00F5C4;
        font-size: 8pt;
        letter-spacing: 4pt;
        text-transform: uppercase;
        font-weight: bold;
    }
    .amount {
        margin-top: 3mm;
        line-height: 1;
    }
    .amount .chf {
        font-size: 18pt;
        font-weight: bold;
        color: #00F5C4;
        letter-spacing: 1pt;
    }
    .amount .num {
        font-size: 56pt;
        font-weight: bold;
        color: #FFFFFF;
        letter-spacing: -2pt;
    }
    .amount .suffix {
        font-size: 18pt;
        color: #00F5C4;
        font-weight: bold;
    }
    .divider {
        margin: 6mm auto 7mm auto;
        width: 30mm;
        height: 0;
        border-top: 0.5pt solid #00F5C4;
        opacity: 0.5;
    }
    .code-label {
        color: #00F5C4;
        font-size: 7.5pt;
        letter-spacing: 2.5pt;
        text-transform: uppercase;
        font-weight: bold;
    }
    .code-box {
        margin: 3mm auto 0 auto;
        width: 60mm;
        padding: 4mm 3mm;
        border: 0.6pt solid #00F5C4;
        border-radius: 2mm;
        background: #0E1E2B;
    }
    .code-box b {
        font-family: Courier, monospace;
        font-size: 13pt;
        letter-spacing: 1.5pt;
        color: #FFFFFF;
        font-weight: bold;
    }
    .valid {
        position: absolute;
        top: 108mm;
        left: 130mm;
        width: 80mm;
        text-align: center;
        font-size: 8pt;
        color: #8FB1BD;
    }
    .valid b { color: #FFFFFF; font-weight: bold; }

    .qr-block {
        position: absolute;
        top: 118mm;
        left: 143mm;
        width: 54mm;
    }
    .qr-img-wrap {
        display: inline-block;
        vertical-align: middle;
    }
    .qr-img-wrap img {
        width: 20mm;
        height: 20mm;
        display: block;
        border: 2mm solid #FFFFFF;
        background: #FFFFFF;
        border-radius: 1mm;
    }
    .qr-caption {
        display: inline-block;
        vertical-align: middle;
        margin-left: 4mm;
        text-align: left;
        font-size: 8pt;
        color: #8FB1BD;
        line-height: 1.3;
    }
    .qr-caption b {
        display: block;
        color: #00F5C4;
        font-size: 9pt;
        font-weight: bold;
        margin-bottom: 1mm;
    }
</style>
</head>
<body>
<div class="page">

    <div class="photo"></div>
    <?php if ( $fade_uri ) : ?>
        <div class="photo-fade">
            <img src="<?php echo $fade_uri; ?>" alt="">
        </div>
    <?php endif; ?>

    <div class="text-panel">
        <?php if ( $logo_uri ) : ?>
            <img class="logo-img" src="<?php echo $logo_uri; ?>" alt="LakeVision">
        <?php else : ?>
            <div style="font-size:22pt;font-weight:bold;letter-spacing:3pt;color:#00F5C4;">LAKEVISION</div>
        <?php endif; ?>
        <div class="eyebrow">Geschenkgutschein</div>
        <div class="headline">
            Ride the Wave.
            <span class="accent">Feel the Freedom.</span>
        </div>
        <div class="sub">
            Einlösbar für eine <b style="color:#E6F7FB;">WakeSurf&nbsp;/ WakeBoard Session</b>
            am Untersee · Mammern · Bodensee. Equipment &amp; Coaching inklusive.
        </div>
    </div>

    <div class="forline">
        Von <b><?php echo $from_name; ?></b><br>
        für <b><?php echo $for_name; ?></b>
    </div>

    <div class="tear"></div>

    <div class="stub">
        <div class="stub-inner">
            <span class="corner-tr"></span>
            <span class="corner-br"></span>

            <div class="wert-label">Wert</div>
            <div class="amount">
                <span class="chf">CHF</span><span class="num"><?php echo $amount_disp; ?></span><span class="suffix">.&ndash;</span>
            </div>

            <div class="divider"></div>

            <div class="code-label">Gutschein-Code</div>
            <div class="code-box">
                <b><?php echo $code; ?></b>
            </div>

        </div>
    </div>

    <?php if ( $valid_until ) : ?>
        <div class="valid">Gültig bis <b><?php echo esc_html( $valid_until ); ?></b></div>
    <?php endif; ?>

    <div class="qr-block">
        <?php if ( $qr_uri ) : ?>
            <div class="qr-img-wrap"><img src="<?php echo $qr_uri; ?>" alt="QR"></div>
        <?php endif; ?>
        <div class="qr-caption">
            <b>lakevision.ch</b>
            Buchung &amp; Infos
        </div>
    </div>

</div>
</body>
</html>
<?php
        return ob_get_clean();
    }
}
