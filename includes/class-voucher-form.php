<?php
/**
 * LVB_Voucher_Form – public voucher order form.
 *
 * - Registers the [lvb_voucher_form] shortcode.
 * - Renders the Alpine-less, dependency-free order form.
 * - Handles the AJAX submission end-to-end:
 *     verify honeypot + nonce + Turnstile + rate-limit,
 *     create voucher, generate PDF + QR-bill, send mails.
 *
 * @package LakeVision_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LVB_Voucher_Form {

    public static function register() {
        add_shortcode( 'lvb_voucher_form', [ __CLASS__, 'render' ] );
        add_shortcode( 'lvb_voucher_teaser', [ __CLASS__, 'render_teaser' ] );
    }

    /**
     * Render a small "Last-Minute Geschenkidee" teaser that links to /gutscheine/.
     */
    public static function render_teaser( $atts = [] ) {
        $atts = shortcode_atts( [
            'url'       => '/gutscheine/',
            'headline'  => 'Last-Minute Geschenkidee',
            'sub'       => 'Verschenke eine WakeSurf-Session am Untersee — als personalisierten Gutschein.',
            'cta'       => 'Gutschein verschenken',
        ], $atts );

        ob_start();
        ?>
        <section class="lvb-voucher-teaser">
            <style>
                .lvb-voucher-teaser {
                    margin: 40px auto;
                    max-width: 980px;
                    padding: 36px 32px;
                    background: linear-gradient(135deg, #0A1620 0%, #1a4a5c 100%);
                    color: #E6F7FB;
                    border-radius: 14px;
                    display: flex;
                    flex-wrap: wrap;
                    align-items: center;
                    justify-content: space-between;
                    gap: 24px;
                }
                .lvb-voucher-teaser .lvb-teaser-text { flex: 1 1 320px; }
                .lvb-voucher-teaser .lvb-teaser-eyebrow {
                    color: #4FD1E6;
                    font-size: 0.85rem;
                    letter-spacing: 3px;
                    text-transform: uppercase;
                    margin-bottom: 8px;
                    font-weight: 700;
                }
                .lvb-voucher-teaser h3 {
                    color: #fff;
                    margin: 0 0 8px 0;
                    font-size: 1.6rem;
                    font-weight: 700;
                    line-height: 1.2;
                }
                .lvb-voucher-teaser p {
                    margin: 0;
                    color: #B6D7E0;
                    font-size: 1rem;
                    line-height: 1.5;
                }
                .lvb-voucher-teaser a.lvb-teaser-cta {
                    display: inline-block;
                    padding: 14px 28px;
                    background: #4FD1E6;
                    color: #0A1620;
                    text-decoration: none;
                    font-weight: 700;
                    border-radius: 8px;
                    transition: filter 0.15s, transform 0.15s;
                    white-space: nowrap;
                }
                .lvb-voucher-teaser a.lvb-teaser-cta:hover { filter: brightness(1.08); transform: translateY(-1px); }
                @media (max-width: 600px) {
                    .lvb-voucher-teaser { flex-direction: column; text-align: center; padding: 28px 22px; }
                    .lvb-voucher-teaser a.lvb-teaser-cta { width: 100%; }
                }
            </style>
            <div class="lvb-teaser-text">
                <div class="lvb-teaser-eyebrow"><?php echo esc_html( $atts['headline'] ); ?></div>
                <h3>Verschenke das Gefühl auf dem Wasser.</h3>
                <p><?php echo esc_html( $atts['sub'] ); ?></p>
            </div>
            <a class="lvb-teaser-cta" href="<?php echo esc_url( $atts['url'] ); ?>"><?php echo esc_html( $atts['cta'] ); ?> →</a>
        </section>
        <?php
        return ob_get_clean();
    }

    /**
     * Current voucher amount tiers, read live from the theme customizer.
     * Falls back to defaults if theme not active.
     *
     * @return array [ [ 'key' => 'rookie', 'label' => 'Rookie', 'amount' => 199 ], ... ]
     */
    public static function tiers() {
        $defaults = [
            [ 'key' => 'rookie',   'label' => 'Rookie',   'default' => 199 ],
            [ 'key' => 'progress', 'label' => 'Progress', 'default' => 229 ],
            [ 'key' => 'crew',     'label' => 'Crew',     'default' => 299 ],
        ];
        $out = [];
        foreach ( $defaults as $d ) {
            $raw    = get_theme_mod( 'wakesurf_price_' . $d['key'], 'CHF ' . $d['default'] );
            // Parse first integer from strings like "CHF 199" or "ab CHF 299".
            $amount = $d['default'];
            if ( preg_match( '/(\d+)/', (string) $raw, $m ) ) {
                $amount = (int) $m[1];
            }
            $out[] = [ 'key' => $d['key'], 'label' => $d['label'], 'amount' => $amount ];
        }
        return $out;
    }

    /**
     * Render the public form.
     */
    public static function render( $atts = [] ) {
        wp_enqueue_style(
            'lvb-voucher-form',
            LVB_PLUGIN_URL . 'assets/css/voucher-form.css',
            [],
            filemtime( LVB_PLUGIN_DIR . 'assets/css/voucher-form.css' )
        );
        wp_enqueue_script(
            'lvb-voucher-form',
            LVB_PLUGIN_URL . 'assets/js/voucher-form.js',
            [],
            filemtime( LVB_PLUGIN_DIR . 'assets/js/voucher-form.js' ),
            true
        );
        wp_localize_script( 'lvb-voucher-form', 'lvbVoucher', [
            'ajaxUrl'       => admin_url( 'admin-ajax.php' ),
            'nonce'         => wp_create_nonce( 'lvb_voucher_submit' ),
            'tiers'         => self::tiers(),
            'turnstileSite' => (string) get_option( 'lvb_turnstile_site_key', '' ),
            'minAmount'     => 50,
            'maxAmount'     => 5000,
        ] );

        $turnstile_site = (string) get_option( 'lvb_turnstile_site_key', '' );
        if ( $turnstile_site ) {
            wp_enqueue_script(
                'cf-turnstile',
                'https://challenges.cloudflare.com/turnstile/v0/api.js',
                [],
                null,
                true
            );
        }

        $privacy_page      = (int) get_option( 'wp_page_for_privacy_policy', 0 );
        $privacy_url       = $privacy_page ? get_permalink( $privacy_page ) : '/datenschutz/';
        $terms_page_id     = (int) get_option( 'lvb_voucher_terms_page_id', 0 );
        $terms_url         = $terms_page_id ? get_permalink( $terms_page_id ) : '/gutschein-bedingungen/';
        $validity_months   = (int) get_option( 'lvb_voucher_validity_months', 12 );

        ob_start();
        ?>
        <form id="lvb-voucher-form" class="lvb-voucher-form" method="post" novalidate>
            <div class="lvb-vf-step" data-step="amount">
                <h3>1. Betrag wählen</h3>
                <div class="lvb-vf-tiers" role="radiogroup" aria-label="Betrag">
                    <?php foreach ( self::tiers() as $t ) : ?>
                        <label class="lvb-vf-tier">
                            <input type="radio" name="tier" value="<?php echo esc_attr( $t['amount'] ); ?>">
                            <span class="lvb-vf-tier-label"><?php echo esc_html( $t['label'] ); ?></span>
                            <span class="lvb-vf-tier-amount">CHF <?php echo esc_html( $t['amount'] ); ?></span>
                        </label>
                    <?php endforeach; ?>
                    <label class="lvb-vf-tier lvb-vf-tier--custom">
                        <input type="radio" name="tier" value="custom">
                        <span class="lvb-vf-tier-label">Anderer Betrag</span>
                        <span class="lvb-vf-tier-amount">ab CHF 50</span>
                    </label>
                </div>
                <div class="lvb-vf-custom-amount" hidden>
                    <label for="lvb-vf-custom">Betrag in CHF</label>
                    <input type="number" id="lvb-vf-custom" name="custom_amount" min="50" max="5000" step="10" inputmode="numeric">
                </div>
            </div>

            <div class="lvb-vf-step" data-step="names">
                <h3>2. Personalisieren</h3>
                <div class="lvb-vf-grid">
                    <label>
                        <span>Von (Absender)</span>
                        <input type="text" name="from_name" maxlength="100" required placeholder="z.&nbsp;B. Lea &amp; Alain">
                    </label>
                    <label>
                        <span>Für (Empfänger)</span>
                        <input type="text" name="for_name" maxlength="100" required placeholder="z.&nbsp;B. Frankie">
                    </label>
                </div>
            </div>

            <div class="lvb-vf-step" data-step="buyer">
                <h3>3. Deine E-Mail-Adresse</h3>
                <p class="lvb-vf-hint">An diese Adresse schicken wir den Gutschein als PDF sowie die QR-Rechnung.</p>
                <label class="lvb-vf-full">
                    <span>E-Mail</span>
                    <input type="email" name="buyer_email" required autocomplete="email" placeholder="deine@mail.ch">
                </label>

                <!-- honeypot -->
                <div style="position:absolute;left:-9999px;top:-9999px;" aria-hidden="true">
                    <label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label>
                </div>

                <?php if ( $turnstile_site ) : ?>
                    <div class="cf-turnstile" data-sitekey="<?php echo esc_attr( $turnstile_site ); ?>" data-theme="auto"></div>
                <?php endif; ?>

                <div class="lvb-vf-consents">
                    <label class="lvb-vf-check">
                        <input type="checkbox" name="consent_privacy" required>
                        <span>Ich habe die <a href="<?php echo esc_url( $privacy_url ); ?>" target="_blank" rel="noopener">Datenschutzerklärung</a> gelesen.</span>
                    </label>
                    <label class="lvb-vf-check">
                        <input type="checkbox" name="consent_terms" required>
                        <span>Ich akzeptiere die <a href="<?php echo esc_url( $terms_url ); ?>" target="_blank" rel="noopener">Gutschein-Bedingungen</a> (gültig <?php echo (int) $validity_months; ?> Monate, nur einlösbar nach Zahlungseingang).</span>
                    </label>
                </div>
            </div>

            <div class="lvb-vf-actions">
                <button type="submit" class="lvb-vf-submit">Gutschein bestellen</button>
            </div>

            <div class="lvb-vf-status" role="status" aria-live="polite" hidden></div>
        </form>
        <?php
        return ob_get_clean();
    }

    /**
     * AJAX submission handler.
     */
    public static function ajax_submit() {
        if ( ! check_ajax_referer( 'lvb_voucher_submit', 'nonce', false ) ) {
            wp_send_json_error( [ 'message' => __( 'Sicherheits-Token abgelaufen. Bitte Seite neu laden.', 'lakevision-booking' ) ], 400 );
        }

        // Honeypot
        if ( ! empty( $_POST['website'] ) ) {
            // Silent success-ish — don't help bots fingerprint.
            wp_send_json_success( [ 'message' => 'OK' ] );
        }

        // Turnstile
        $site_key   = (string) get_option( 'lvb_turnstile_site_key', '' );
        $secret_key = (string) get_option( 'lvb_turnstile_secret_key', '' );
        if ( $site_key && $secret_key ) {
            $token = isset( $_POST['cf-turnstile-response'] ) ? sanitize_text_field( wp_unslash( $_POST['cf-turnstile-response'] ) ) : '';
            if ( ! self::verify_turnstile( $token, $secret_key ) ) {
                wp_send_json_error( [ 'message' => __( 'Bot-Schutz-Prüfung fehlgeschlagen. Bitte neu versuchen.', 'lakevision-booking' ) ], 400 );
            }
        }

        $ip = self::client_ip();
        if ( LVB_Vouchers::is_rate_limited( $ip ) ) {
            wp_send_json_error( [ 'message' => __( 'Zu viele Bestellungen in kurzer Zeit. Bitte später erneut versuchen.', 'lakevision-booking' ) ], 429 );
        }

        $tier          = isset( $_POST['tier'] ) ? sanitize_text_field( wp_unslash( $_POST['tier'] ) ) : '';
        $custom_amount = isset( $_POST['custom_amount'] ) ? (float) $_POST['custom_amount'] : 0;
        $amount        = ( 'custom' === $tier ) ? $custom_amount : (float) $tier;

        $data = [
            'amount'      => $amount,
            'buyer_email' => isset( $_POST['buyer_email'] ) ? wp_unslash( $_POST['buyer_email'] ) : '',
            'from_name'   => isset( $_POST['from_name'] )  ? wp_unslash( $_POST['from_name'] )  : '',
            'for_name'    => isset( $_POST['for_name'] )   ? wp_unslash( $_POST['for_name'] )   : '',
            'ip'          => $ip,
        ];

        // Consents are strictly client-side enforced but we re-check here.
        if ( empty( $_POST['consent_privacy'] ) || empty( $_POST['consent_terms'] ) ) {
            wp_send_json_error( [ 'message' => __( 'Bitte beide Bestätigungen anhaken.', 'lakevision-booking' ) ], 400 );
        }

        $voucher = LVB_Vouchers::create( $data );
        if ( is_wp_error( $voucher ) ) {
            wp_send_json_error( [ 'message' => $voucher->get_error_message() ], 400 );
        }

        // Fire-and-forget: generate PDFs + send mails. Errors are logged but don't
        // break the HTTP response — the buyer already placed the order.
        try {
            LVB_Voucher_Notifications::send_order_confirmation( $voucher );
            LVB_Voucher_Notifications::send_admin_alert( $voucher );
        } catch ( \Throwable $e ) {
            error_log( '[LVB voucher] mail dispatch failed: ' . $e->getMessage() );
        }

        wp_send_json_success( [
            'message' => __( 'Vielen Dank! Der Gutschein ist unterwegs zu deiner E-Mail-Adresse. In derselben Mail findest du die Schweizer QR-Rechnung zur Zahlung.', 'lakevision-booking' ),
            'code'    => $voucher['code'],
        ] );
    }

    /**
     * Verify a Cloudflare Turnstile token server-side.
     */
    private static function verify_turnstile( $token, $secret ) {
        if ( '' === $token ) return false;
        $resp = wp_remote_post( 'https://challenges.cloudflare.com/turnstile/v0/siteverify', [
            'timeout' => 8,
            'body'    => [
                'secret'   => $secret,
                'response' => $token,
                'remoteip' => self::client_ip(),
            ],
        ] );
        if ( is_wp_error( $resp ) ) return false;
        $json = json_decode( wp_remote_retrieve_body( $resp ), true );
        return ! empty( $json['success'] );
    }

    private static function client_ip() {
        foreach ( [ 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' ] as $key ) {
            if ( ! empty( $_SERVER[ $key ] ) ) {
                $ip = explode( ',', (string) $_SERVER[ $key ] )[0];
                return trim( $ip );
            }
        }
        return '0.0.0.0';
    }
}
