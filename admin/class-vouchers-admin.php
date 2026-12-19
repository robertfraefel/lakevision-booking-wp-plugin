<?php
/**
 * LVB_Vouchers_Admin – Top-level admin menu "Gutscheine".
 *
 *   • Overview list (filter by status, search, pagination)
 *   • Per-voucher detail view with audit log
 *   • Row actions: mark paid, mark redeemed, cancel, reactivate, resend PDF, delete
 *   • Settings tab: IBAN, creditor, TWINT-Phone, Turnstile keys, from-mail, admin-mail
 *
 * @package LakeVision_Booking
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class LVB_Vouchers_Admin {

    const CAP = 'manage_options';

    public static function register() {
        add_action( 'admin_menu', [ __CLASS__, 'menu' ], 20 );
        add_action( 'admin_init', [ __CLASS__, 'handle_post' ] );
        add_action( 'admin_init', [ __CLASS__, 'register_settings' ] );
        add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
    }

    public static function enqueue( $hook ) {
        if ( strpos( (string) $hook, 'lvb-vouchers' ) === false ) return;
        wp_enqueue_style(
            'lvb-vouchers-admin',
            LVB_PLUGIN_URL . 'admin/css/vouchers-admin.css',
            [],
            filemtime( LVB_PLUGIN_DIR . 'admin/css/vouchers-admin.css' )
        );
    }

    public static function menu() {
        add_menu_page(
            __( 'Gutscheine', 'lakevision-booking' ),
            __( 'Gutscheine', 'lakevision-booking' ),
            self::CAP,
            'lvb-vouchers',
            [ __CLASS__, 'render_page' ],
            'dashicons-tickets-alt',
            27
        );
        add_submenu_page(
            'lvb-vouchers',
            __( 'Alle Gutscheine', 'lakevision-booking' ),
            __( 'Alle Gutscheine', 'lakevision-booking' ),
            self::CAP,
            'lvb-vouchers',
            [ __CLASS__, 'render_page' ]
        );
        add_submenu_page(
            'lvb-vouchers',
            __( 'Neuer Gutschein', 'lakevision-booking' ),
            __( 'Neu erfassen', 'lakevision-booking' ),
            self::CAP,
            'lvb-vouchers-new',
            [ __CLASS__, 'render_new' ]
        );
        add_submenu_page(
            'lvb-vouchers',
            __( 'Einstellungen', 'lakevision-booking' ),
            __( 'Einstellungen', 'lakevision-booking' ),
            self::CAP,
            'lvb-vouchers-settings',
            [ __CLASS__, 'render_settings' ]
        );
    }

    public static function register_settings() {
        $opts = [
            'lvb_voucher_iban'               => 'sanitize_text_field',
            'lvb_voucher_creditor_name'      => 'sanitize_text_field',
            'lvb_voucher_creditor_address'   => 'sanitize_text_field',
            'lvb_voucher_creditor_zip_city'  => 'sanitize_text_field',
            'lvb_voucher_twint_phone'        => 'sanitize_text_field',
            'lvb_voucher_from_name'          => 'sanitize_text_field',
            'lvb_voucher_from_email'         => 'sanitize_email',
            'lvb_voucher_admin_email'        => 'sanitize_email',
            'lvb_voucher_validity_months'    => 'absint',
            'lvb_turnstile_site_key'         => 'sanitize_text_field',
            'lvb_turnstile_secret_key'       => 'sanitize_text_field',
            'lvb_voucher_terms_page_id'      => 'absint',
        ];
        foreach ( $opts as $opt => $cb ) {
            register_setting( 'lvb_vouchers_settings', $opt, [ 'sanitize_callback' => $cb ] );
        }
    }

    /* -------- POST actions (row actions / new voucher) -------- */

    public static function handle_post() {
        if ( empty( $_REQUEST['page'] ) || strpos( $_REQUEST['page'], 'lvb-vouchers' ) !== 0 ) return;
        if ( ! current_user_can( self::CAP ) ) return;

        $action = isset( $_REQUEST['lvb_action'] ) ? sanitize_key( $_REQUEST['lvb_action'] ) : '';
        if ( ! $action ) return;

        $id = isset( $_REQUEST['id'] ) ? (int) $_REQUEST['id'] : 0;

        if ( in_array( $action, [ 'mark_paid', 'mark_redeemed', 'cancel', 'reactivate', 'delete', 'resend_pdf' ], true ) ) {
            check_admin_referer( 'lvb_voucher_action_' . $id );
            switch ( $action ) {
                case 'mark_paid':
                    LVB_Vouchers::mark_paid( $id );
                    self::redirect_notice( $id, 'paid' ); break;
                case 'mark_redeemed':
                    LVB_Vouchers::mark_redeemed( $id );
                    self::redirect_notice( $id, 'redeemed' ); break;
                case 'cancel':
                    LVB_Vouchers::cancel( $id, null, 'Manuell storniert über das Admin' );
                    self::redirect_notice( $id, 'cancelled' ); break;
                case 'reactivate':
                    LVB_Vouchers::reactivate( $id );
                    self::redirect_notice( $id, 'reactivated' ); break;
                case 'delete':
                    LVB_Vouchers::delete( $id );
                    wp_safe_redirect( add_query_arg( [ 'page' => 'lvb-vouchers', 'notice' => 'deleted' ], admin_url( 'admin.php' ) ) );
                    exit;
                case 'resend_pdf':
                    $v = LVB_Vouchers::get( $id );
                    if ( $v ) LVB_Voucher_Notifications::resend_order_confirmation( $v );
                    self::redirect_notice( $id, 'resent' ); break;
            }
        }

        if ( 'create' === $action ) {
            check_admin_referer( 'lvb_voucher_create' );
            $data = [
                'amount'      => (float) ( $_POST['amount'] ?? 0 ),
                'buyer_email' => $_POST['buyer_email'] ?? '',
                'from_name'   => $_POST['from_name'] ?? '',
                'for_name'    => $_POST['for_name'] ?? '',
                'ip'          => '',
            ];
            $force_code   = isset( $_POST['force_code'] )   ? strtoupper( sanitize_text_field( $_POST['force_code'] ) )   : '';
            $force_status = isset( $_POST['force_status'] ) ? sanitize_key( $_POST['force_status'] )                     : 'pending';
            $force_paid_at= isset( $_POST['force_paid_at'] ) ? sanitize_text_field( $_POST['force_paid_at'] )             : '';
            $send_mail    = ! empty( $_POST['send_mail'] );

            $res = LVB_Vouchers::create( $data );
            if ( is_wp_error( $res ) ) {
                wp_safe_redirect( add_query_arg( [ 'page' => 'lvb-vouchers-new', 'notice' => 'error', 'msg' => rawurlencode( $res->get_error_message() ) ], admin_url( 'admin.php' ) ) );
                exit;
            }

            // Apply overrides for manual entry.
            global $wpdb;
            $updates = [];
            if ( $force_code ) {
                $updates['code'] = $force_code;
            }
            if ( in_array( $force_status, [ 'pending', 'paid', 'redeemed', 'cancelled' ], true ) && $force_status !== 'pending' ) {
                $updates['status'] = $force_status;
                if ( $force_status === 'paid' && $force_paid_at ) {
                    $updates['paid_at'] = $force_paid_at;
                } elseif ( $force_status === 'paid' ) {
                    $updates['paid_at'] = current_time( 'mysql' );
                }
            }
            if ( $updates ) {
                $wpdb->update( "{$wpdb->prefix}lvb_vouchers", $updates, [ 'id' => (int) $res['id'] ] );
                LVB_Vouchers::log_event( (int) $res['id'], 'admin_override', null, 'Manuell erfasst: ' . wp_json_encode( $updates ) );
            }

            if ( $send_mail ) {
                $v = LVB_Vouchers::get( (int) $res['id'] );
                try { LVB_Voucher_Notifications::send_order_confirmation( $v ); } catch ( \Throwable $e ) { /* logged */ }
            }

            wp_safe_redirect( add_query_arg( [ 'page' => 'lvb-vouchers', 'action' => 'view', 'id' => (int) $res['id'], 'notice' => 'created' ], admin_url( 'admin.php' ) ) );
            exit;
        }

        if ( 'save_settings' === $action ) {
            check_admin_referer( 'lvb_voucher_settings' );
            $fields = [
                'lvb_voucher_iban'              => sanitize_text_field( $_POST['lvb_voucher_iban'] ?? '' ),
                'lvb_voucher_creditor_name'     => sanitize_text_field( $_POST['lvb_voucher_creditor_name'] ?? '' ),
                'lvb_voucher_creditor_address'  => sanitize_text_field( $_POST['lvb_voucher_creditor_address'] ?? '' ),
                'lvb_voucher_creditor_zip_city' => sanitize_text_field( $_POST['lvb_voucher_creditor_zip_city'] ?? '' ),
                'lvb_voucher_twint_phone'       => sanitize_text_field( $_POST['lvb_voucher_twint_phone'] ?? '' ),
                'lvb_voucher_from_name'         => sanitize_text_field( $_POST['lvb_voucher_from_name'] ?? '' ),
                'lvb_voucher_from_email'        => sanitize_email( $_POST['lvb_voucher_from_email'] ?? '' ),
                'lvb_voucher_admin_email'       => sanitize_email( $_POST['lvb_voucher_admin_email'] ?? '' ),
                'lvb_voucher_validity_months'   => max( 1, (int) ( $_POST['lvb_voucher_validity_months'] ?? 12 ) ),
                'lvb_turnstile_site_key'        => sanitize_text_field( $_POST['lvb_turnstile_site_key'] ?? '' ),
                'lvb_turnstile_secret_key'      => sanitize_text_field( $_POST['lvb_turnstile_secret_key'] ?? '' ),
                'lvb_voucher_terms_page_id'     => (int) ( $_POST['lvb_voucher_terms_page_id'] ?? 0 ),
            ];
            foreach ( $fields as $k => $v ) { update_option( $k, $v ); }
            wp_safe_redirect( add_query_arg( [ 'page' => 'lvb-vouchers-settings', 'notice' => 'saved' ], admin_url( 'admin.php' ) ) );
            exit;
        }
    }

    private static function redirect_notice( $id, $notice ) {
        $target = [ 'page' => 'lvb-vouchers', 'notice' => $notice ];
        if ( $id ) {
            $target['action'] = 'view';
            $target['id']     = $id;
        }
        wp_safe_redirect( add_query_arg( $target, admin_url( 'admin.php' ) ) );
        exit;
    }

    /* -------- Page renderers -------- */

    public static function render_page() {
        if ( isset( $_GET['action'] ) && 'view' === $_GET['action'] && ! empty( $_GET['id'] ) ) {
            self::render_view( (int) $_GET['id'] );
            return;
        }
        self::render_list();
    }

    private static function render_list() {
        $status = isset( $_GET['status'] ) ? sanitize_key( $_GET['status'] ) : '';
        $search = isset( $_GET['s'] )      ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
        $page   = isset( $_GET['paged'] )  ? max( 1, (int) $_GET['paged'] ) : 1;

        $args = [ 'page' => $page, 'per_page' => 25, 'search' => $search ];
        if ( in_array( $status, [ 'pending', 'paid', 'redeemed', 'cancelled' ], true ) ) {
            $args['status'] = $status;
        }
        $result = LVB_Vouchers::query( $args );
        $counts = LVB_Vouchers::status_counts();

        ?>
        <div class="wrap lvb-vouchers">
            <h1 class="wp-heading-inline"><?php esc_html_e( 'Gutscheine', 'lakevision-booking' ); ?></h1>
            <a href="<?php echo esc_url( admin_url( 'admin.php?page=lvb-vouchers-new' ) ); ?>" class="page-title-action">
                <?php esc_html_e( 'Neu erfassen', 'lakevision-booking' ); ?>
            </a>
            <hr class="wp-header-end">

            <?php self::render_notices(); ?>

            <ul class="subsubsub">
                <li><a href="<?php echo esc_url( admin_url( 'admin.php?page=lvb-vouchers' ) ); ?>" <?php echo $status === '' ? 'class="current"' : ''; ?>>
                    <?php esc_html_e( 'Alle', 'lakevision-booking' ); ?> <span class="count">(<?php echo (int) $counts['all']; ?>)</span></a> |</li>
                <li><a href="<?php echo esc_url( add_query_arg( 'status', 'pending', admin_url( 'admin.php?page=lvb-vouchers' ) ) ); ?>" <?php echo $status === 'pending' ? 'class="current"' : ''; ?>>
                    <?php esc_html_e( 'Offen', 'lakevision-booking' ); ?> <span class="count">(<?php echo (int) $counts['pending']; ?>)</span></a> |</li>
                <li><a href="<?php echo esc_url( add_query_arg( 'status', 'paid', admin_url( 'admin.php?page=lvb-vouchers' ) ) ); ?>" <?php echo $status === 'paid' ? 'class="current"' : ''; ?>>
                    <?php esc_html_e( 'Bezahlt', 'lakevision-booking' ); ?> <span class="count">(<?php echo (int) $counts['paid']; ?>)</span></a> |</li>
                <li><a href="<?php echo esc_url( add_query_arg( 'status', 'redeemed', admin_url( 'admin.php?page=lvb-vouchers' ) ) ); ?>" <?php echo $status === 'redeemed' ? 'class="current"' : ''; ?>>
                    <?php esc_html_e( 'Eingelöst', 'lakevision-booking' ); ?> <span class="count">(<?php echo (int) $counts['redeemed']; ?>)</span></a> |</li>
                <li><a href="<?php echo esc_url( add_query_arg( 'status', 'cancelled', admin_url( 'admin.php?page=lvb-vouchers' ) ) ); ?>" <?php echo $status === 'cancelled' ? 'class="current"' : ''; ?>>
                    <?php esc_html_e( 'Storniert', 'lakevision-booking' ); ?> <span class="count">(<?php echo (int) $counts['cancelled']; ?>)</span></a></li>
            </ul>

            <form method="get" style="margin: 14px 0;">
                <input type="hidden" name="page" value="lvb-vouchers">
                <?php if ( $status ) : ?><input type="hidden" name="status" value="<?php echo esc_attr( $status ); ?>"><?php endif; ?>
                <p class="search-box">
                    <label class="screen-reader-text" for="voucher-search"><?php esc_html_e( 'Suchen', 'lakevision-booking' ); ?></label>
                    <input type="search" id="voucher-search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Code, Name, E-Mail…', 'lakevision-booking' ); ?>">
                    <input type="submit" class="button" value="<?php esc_attr_e( 'Suchen', 'lakevision-booking' ); ?>">
                </p>
            </form>

            <table class="wp-list-table widefat fixed striped lvb-vouchers-table">
                <thead>
                    <tr>
                        <th><?php esc_html_e( 'Code', 'lakevision-booking' ); ?></th>
                        <th><?php esc_html_e( 'Bestellt', 'lakevision-booking' ); ?></th>
                        <th><?php esc_html_e( 'Betrag', 'lakevision-booking' ); ?></th>
                        <th><?php esc_html_e( 'Von → Für', 'lakevision-booking' ); ?></th>
                        <th><?php esc_html_e( 'Käufer', 'lakevision-booking' ); ?></th>
                        <th><?php esc_html_e( 'Status', 'lakevision-booking' ); ?></th>
                        <th><?php esc_html_e( 'Aktionen', 'lakevision-booking' ); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php if ( empty( $result['rows'] ) ) : ?>
                    <tr><td colspan="7" style="text-align:center;padding:30px;color:#777;">
                        <?php esc_html_e( 'Keine Gutscheine gefunden.', 'lakevision-booking' ); ?>
                    </td></tr>
                <?php else : foreach ( $result['rows'] as $v ) :
                    $view_url = admin_url( 'admin.php?page=lvb-vouchers&action=view&id=' . (int) $v['id'] );
                ?>
                    <tr>
                        <td>
                            <a href="<?php echo esc_url( $view_url ); ?>" style="font-family:monospace;font-weight:600;">
                                <?php echo esc_html( $v['code'] ); ?>
                            </a>
                        </td>
                        <td><?php echo esc_html( mysql2date( 'd.m.Y H:i', $v['created_at'] ) ); ?></td>
                        <td><strong>CHF <?php echo esc_html( number_format( (float) $v['amount'], 2, '.', "'" ) ); ?></strong></td>
                        <td>
                            <?php echo esc_html( $v['from_name'] ); ?>
                            <span style="color:#999;">→</span>
                            <?php echo esc_html( $v['for_name'] ); ?>
                        </td>
                        <td><a href="mailto:<?php echo esc_attr( $v['buyer_email'] ); ?>"><?php echo esc_html( $v['buyer_email'] ); ?></a></td>
                        <td><?php self::status_badge( $v['status'] ); ?></td>
                        <td class="lvb-row-actions">
                            <?php self::row_actions_inline( $v ); ?>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
                </tbody>
            </table>

            <?php
            $total_pages = max( 1, (int) ceil( $result['total'] / 25 ) );
            if ( $total_pages > 1 ) :
                $base = add_query_arg( [ 'page' => 'lvb-vouchers', 'status' => $status ?: null, 's' => $search ?: null ], admin_url( 'admin.php' ) );
                echo '<div class="tablenav bottom"><div class="tablenav-pages">';
                echo paginate_links( [
                    'base'      => add_query_arg( 'paged', '%#%', $base ),
                    'format'    => '',
                    'current'   => $page,
                    'total'     => $total_pages,
                    'prev_text' => '‹',
                    'next_text' => '›',
                ] );
                echo '</div></div>';
            endif;
            ?>
        </div>
        <?php
    }

    private static function render_view( $id ) {
        $v = LVB_Vouchers::get( $id );
        if ( ! $v ) {
            echo '<div class="wrap"><h1>Gutschein</h1><p>Nicht gefunden.</p></div>';
            return;
        }
        $events = LVB_Vouchers::get_events( $id );
        ?>
        <div class="wrap lvb-vouchers">
            <h1 class="wp-heading-inline">Gutschein <code><?php echo esc_html( $v['code'] ); ?></code></h1>
            <a href="<?php echo esc_url( admin_url( 'admin.php?page=lvb-vouchers' ) ); ?>" class="page-title-action">‹ Zurück</a>
            <hr class="wp-header-end">
            <?php self::render_notices(); ?>

            <div class="lvb-voucher-view">
                <div class="lvb-voucher-main">
                    <table class="form-table">
                        <tr><th>Status</th><td><?php self::status_badge( $v['status'] ); ?></td></tr>
                        <tr><th>Betrag</th><td><strong>CHF <?php echo esc_html( number_format( (float) $v['amount'], 2, '.', "'" ) ); ?></strong></td></tr>
                        <tr><th>Von</th><td><?php echo esc_html( $v['from_name'] ); ?></td></tr>
                        <tr><th>Für</th><td><?php echo esc_html( $v['for_name'] ); ?></td></tr>
                        <tr><th>Käufer-E-Mail</th><td><a href="mailto:<?php echo esc_attr( $v['buyer_email'] ); ?>"><?php echo esc_html( $v['buyer_email'] ); ?></a></td></tr>
                        <tr><th>Bestellt</th><td><?php echo esc_html( mysql2date( 'd.m.Y H:i', $v['created_at'] ) ); ?></td></tr>
                        <tr><th>Bezahlt am</th><td><?php echo $v['paid_at'] ? esc_html( mysql2date( 'd.m.Y H:i', $v['paid_at'] ) ) : '–'; ?></td></tr>
                        <tr><th>Eingelöst am</th><td><?php echo $v['redeemed_at'] ? esc_html( mysql2date( 'd.m.Y H:i', $v['redeemed_at'] ) ) : '–'; ?></td></tr>
                        <tr><th>Gültig bis</th><td><?php echo esc_html( mysql2date( 'd.m.Y', $v['valid_until'] ) ); ?></td></tr>
                    </table>

                    <h2>Aktionen</h2>
                    <div class="lvb-actions-row">
                        <?php self::action_buttons( $v ); ?>
                    </div>
                </div>

                <div class="lvb-voucher-side">
                    <h2>Verlauf</h2>
                    <ul class="lvb-events">
                        <?php foreach ( $events as $e ) : ?>
                            <li>
                                <span class="t"><?php echo esc_html( mysql2date( 'd.m.Y H:i', $e['created_at'] ) ); ?></span>
                                <span class="type"><?php echo esc_html( $e['event_type'] ); ?></span>
                                <?php if ( $e['actor'] ) : ?><span class="actor">· <?php echo esc_html( $e['actor'] ); ?></span><?php endif; ?>
                                <?php if ( $e['notes']  ) : ?><div class="notes"><?php echo esc_html( $e['notes'] ); ?></div><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
        </div>
        <?php
    }

    public static function render_new() {
        $msg = isset( $_GET['msg'] ) ? rawurldecode( $_GET['msg'] ) : '';
        ?>
        <div class="wrap lvb-vouchers">
            <h1><?php esc_html_e( 'Neuer Gutschein erfassen', 'lakevision-booking' ); ?></h1>
            <?php if ( $msg ) : ?><div class="notice notice-error"><p><?php echo esc_html( $msg ); ?></p></div><?php endif; ?>
            <p>Manuelle Erfassung für Gutscheine, die ausserhalb der Website entstanden sind (z.&nbsp;B. per WhatsApp).</p>

            <form method="post">
                <input type="hidden" name="page" value="lvb-vouchers-new">
                <input type="hidden" name="lvb_action" value="create">
                <?php wp_nonce_field( 'lvb_voucher_create' ); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row"><label for="amount">Betrag (CHF)</label></th>
                        <td><input type="number" step="0.05" min="50" max="5000" name="amount" id="amount" required class="small-text"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="from_name">Von</label></th>
                        <td><input type="text" name="from_name" id="from_name" required class="regular-text" maxlength="100"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="for_name">Für</label></th>
                        <td><input type="text" name="for_name" id="for_name" required class="regular-text" maxlength="100"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="buyer_email">Käufer-E-Mail</label></th>
                        <td><input type="email" name="buyer_email" id="buyer_email" required class="regular-text"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="force_code">Code (optional)</label></th>
                        <td><input type="text" name="force_code" id="force_code" class="regular-text" placeholder="z.B. LV-2026-8771AE">
                            <p class="description">Leer lassen für automatische Generierung.</p></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="force_status">Status</label></th>
                        <td>
                            <select name="force_status" id="force_status">
                                <option value="pending">Offen (unbezahlt)</option>
                                <option value="paid" selected>Bezahlt</option>
                                <option value="redeemed">Eingelöst</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="force_paid_at">Bezahlt am (optional)</label></th>
                        <td><input type="datetime-local" name="force_paid_at" id="force_paid_at">
                            <p class="description">Leer = jetzt (bei Status "Bezahlt").</p></td>
                    </tr>
                    <tr>
                        <th scope="row">Bestätigungsmail senden?</th>
                        <td><label><input type="checkbox" name="send_mail" value="1"> Ja, Gutschein-Mail + QR-Rechnung an Käufer senden</label></td>
                    </tr>
                </table>
                <p class="submit">
                    <button type="submit" class="button button-primary">Gutschein erfassen</button>
                </p>
            </form>
        </div>
        <?php
    }

    public static function render_settings() {
        $terms_page_id = (int) get_option( 'lvb_voucher_terms_page_id', 0 );
        ?>
        <div class="wrap lvb-vouchers">
            <h1><?php esc_html_e( 'Gutschein-Einstellungen', 'lakevision-booking' ); ?></h1>
            <?php self::render_notices(); ?>
            <form method="post">
                <input type="hidden" name="page" value="lvb-vouchers-settings">
                <input type="hidden" name="lvb_action" value="save_settings">
                <?php wp_nonce_field( 'lvb_voucher_settings' ); ?>

                <h2>QR-Rechnung</h2>
                <table class="form-table">
                    <tr><th><label for="lvb_voucher_iban">IBAN</label></th>
                        <td><input type="text" class="regular-text" name="lvb_voucher_iban" id="lvb_voucher_iban" value="<?php echo esc_attr( get_option( 'lvb_voucher_iban' ) ); ?>" placeholder="CH62 0690 0052 9451 1040 6"></td></tr>
                    <tr><th><label for="lvb_voucher_creditor_name">Empfänger-Name</label></th>
                        <td><input type="text" class="regular-text" name="lvb_voucher_creditor_name" id="lvb_voucher_creditor_name" value="<?php echo esc_attr( get_option( 'lvb_voucher_creditor_name' ) ); ?>"></td></tr>
                    <tr><th><label for="lvb_voucher_creditor_address">Adresse</label></th>
                        <td><input type="text" class="regular-text" name="lvb_voucher_creditor_address" id="lvb_voucher_creditor_address" value="<?php echo esc_attr( get_option( 'lvb_voucher_creditor_address' ) ); ?>"></td></tr>
                    <tr><th><label for="lvb_voucher_creditor_zip_city">PLZ Ort</label></th>
                        <td><input type="text" class="regular-text" name="lvb_voucher_creditor_zip_city" id="lvb_voucher_creditor_zip_city" value="<?php echo esc_attr( get_option( 'lvb_voucher_creditor_zip_city' ) ); ?>"></td></tr>
                    <tr><th><label for="lvb_voucher_twint_phone">TWINT-Telefonnummer</label></th>
                        <td><input type="text" class="regular-text" name="lvb_voucher_twint_phone" id="lvb_voucher_twint_phone" value="<?php echo esc_attr( get_option( 'lvb_voucher_twint_phone' ) ); ?>" placeholder="+41 79 xxx xx xx">
                            <p class="description">Wird in der Bestätigungsmail als alternative Zahlungsmöglichkeit aufgeführt.</p></td></tr>
                </table>

                <h2>E-Mail</h2>
                <table class="form-table">
                    <tr><th><label for="lvb_voucher_from_name">Absender-Name</label></th>
                        <td><input type="text" class="regular-text" name="lvb_voucher_from_name" id="lvb_voucher_from_name" value="<?php echo esc_attr( get_option( 'lvb_voucher_from_name', get_bloginfo( 'name' ) ) ); ?>"></td></tr>
                    <tr><th><label for="lvb_voucher_from_email">Absender-E-Mail</label></th>
                        <td><input type="email" class="regular-text" name="lvb_voucher_from_email" id="lvb_voucher_from_email" value="<?php echo esc_attr( get_option( 'lvb_voucher_from_email', get_option( 'admin_email' ) ) ); ?>"></td></tr>
                    <tr><th><label for="lvb_voucher_admin_email">Benachrichtigungen an</label></th>
                        <td><input type="email" class="regular-text" name="lvb_voucher_admin_email" id="lvb_voucher_admin_email" value="<?php echo esc_attr( get_option( 'lvb_voucher_admin_email', get_option( 'admin_email' ) ) ); ?>">
                            <p class="description">Interne Mail bei jeder neuen Gutschein-Bestellung.</p></td></tr>
                </table>

                <h2>Gültigkeit &amp; Bedingungen</h2>
                <table class="form-table">
                    <tr><th><label for="lvb_voucher_validity_months">Gültigkeit (Monate)</label></th>
                        <td><input type="number" min="1" max="60" class="small-text" name="lvb_voucher_validity_months" id="lvb_voucher_validity_months" value="<?php echo esc_attr( get_option( 'lvb_voucher_validity_months', 12 ) ); ?>"></td></tr>
                    <tr><th><label for="lvb_voucher_terms_page_id">Seite "Gutschein-Bedingungen"</label></th>
                        <td><?php wp_dropdown_pages( [ 'name' => 'lvb_voucher_terms_page_id', 'show_option_none' => '— Keine —', 'option_none_value' => 0, 'selected' => $terms_page_id ] ); ?></td></tr>
                </table>

                <h2>Bot-Schutz (Cloudflare Turnstile)</h2>
                <table class="form-table">
                    <tr><th><label for="lvb_turnstile_site_key">Site Key</label></th>
                        <td><input type="text" class="regular-text" name="lvb_turnstile_site_key" id="lvb_turnstile_site_key" value="<?php echo esc_attr( get_option( 'lvb_turnstile_site_key' ) ); ?>"></td></tr>
                    <tr><th><label for="lvb_turnstile_secret_key">Secret Key</label></th>
                        <td><input type="text" class="regular-text" name="lvb_turnstile_secret_key" id="lvb_turnstile_secret_key" value="<?php echo esc_attr( get_option( 'lvb_turnstile_secret_key' ) ); ?>">
                            <p class="description">Leer lassen = Turnstile deaktiviert. Keys im Cloudflare-Dashboard unter "Turnstile" generieren.</p></td></tr>
                </table>

                <p class="submit">
                    <button type="submit" class="button button-primary">Speichern</button>
                </p>
            </form>
        </div>
        <?php
    }

    /* -------- helpers -------- */

    private static function action_buttons( array $v ) {
        $id = (int) $v['id'];
        $urls = [
            'mark_paid'     => wp_nonce_url( add_query_arg( [ 'page' => 'lvb-vouchers', 'lvb_action' => 'mark_paid',     'id' => $id ], admin_url( 'admin.php' ) ), 'lvb_voucher_action_' . $id ),
            'mark_redeemed' => wp_nonce_url( add_query_arg( [ 'page' => 'lvb-vouchers', 'lvb_action' => 'mark_redeemed', 'id' => $id ], admin_url( 'admin.php' ) ), 'lvb_voucher_action_' . $id ),
            'resend_pdf'    => wp_nonce_url( add_query_arg( [ 'page' => 'lvb-vouchers', 'lvb_action' => 'resend_pdf',    'id' => $id ], admin_url( 'admin.php' ) ), 'lvb_voucher_action_' . $id ),
            'cancel'        => wp_nonce_url( add_query_arg( [ 'page' => 'lvb-vouchers', 'lvb_action' => 'cancel',        'id' => $id ], admin_url( 'admin.php' ) ), 'lvb_voucher_action_' . $id ),
            'reactivate'    => wp_nonce_url( add_query_arg( [ 'page' => 'lvb-vouchers', 'lvb_action' => 'reactivate',    'id' => $id ], admin_url( 'admin.php' ) ), 'lvb_voucher_action_' . $id ),
            'delete'        => wp_nonce_url( add_query_arg( [ 'page' => 'lvb-vouchers', 'lvb_action' => 'delete',        'id' => $id ], admin_url( 'admin.php' ) ), 'lvb_voucher_action_' . $id ),
        ];

        if ( $v['status'] === 'pending' ) {
            echo '<a class="button button-primary" href="' . esc_url( $urls['mark_paid'] ) . '">✓ Als bezahlt markieren</a> ';
        }
        if ( in_array( $v['status'], [ 'paid', 'pending' ], true ) ) {
            echo '<a class="button" href="' . esc_url( $urls['mark_redeemed'] ) . '" onclick="return confirm(\'Gutschein als eingelöst markieren?\')">Als eingelöst markieren</a> ';
        }
        echo '<a class="button" href="' . esc_url( $urls['resend_pdf'] ) . '">PDF erneut senden</a> ';
        if ( $v['status'] === 'cancelled' ) {
            echo '<a class="button" href="' . esc_url( $urls['reactivate'] ) . '">Reaktivieren</a> ';
        } else {
            echo '<a class="button" href="' . esc_url( $urls['cancel'] ) . '" onclick="return confirm(\'Gutschein stornieren?\')">Stornieren</a> ';
        }
        echo '<a class="button button-link-delete" href="' . esc_url( $urls['delete'] ) . '" onclick="return confirm(\'Gutschein endgültig löschen? Diese Aktion kann nicht rückgängig gemacht werden.\')">Löschen</a>';
    }

    private static function row_actions_inline( array $v ) {
        $id = (int) $v['id'];
        $view = admin_url( 'admin.php?page=lvb-vouchers&action=view&id=' . $id );
        echo '<a href="' . esc_url( $view ) . '">Details</a>';
        if ( $v['status'] === 'pending' ) {
            $u = wp_nonce_url( add_query_arg( [ 'page' => 'lvb-vouchers', 'lvb_action' => 'mark_paid', 'id' => $id ], admin_url( 'admin.php' ) ), 'lvb_voucher_action_' . $id );
            echo ' · <a href="' . esc_url( $u ) . '">als bezahlt</a>';
        } elseif ( $v['status'] === 'paid' ) {
            $u = wp_nonce_url( add_query_arg( [ 'page' => 'lvb-vouchers', 'lvb_action' => 'mark_redeemed', 'id' => $id ], admin_url( 'admin.php' ) ), 'lvb_voucher_action_' . $id );
            echo ' · <a href="' . esc_url( $u ) . '" onclick="return confirm(\'Als eingelöst markieren?\')">eingelöst</a>';
        }
    }

    private static function status_badge( $status ) {
        $color = [
            'pending'   => '#F0B429',
            'paid'      => '#38A169',
            'redeemed'  => '#2B6CB0',
            'cancelled' => '#A0AEC0',
        ];
        $c = $color[ $status ] ?? '#999';
        printf(
            '<span class="lvb-badge" style="background:%s;color:#fff;padding:3px 10px;border-radius:999px;font-size:12px;font-weight:600;">%s</span>',
            esc_attr( $c ),
            esc_html( LVB_Vouchers::status_label( $status ) )
        );
    }

    private static function render_notices() {
        if ( empty( $_GET['notice'] ) ) return;
        $notice = sanitize_key( $_GET['notice'] );
        $map = [
            'created'     => [ 'success', 'Gutschein angelegt.' ],
            'paid'        => [ 'success', 'Als bezahlt markiert.' ],
            'redeemed'    => [ 'success', 'Als eingelöst markiert.' ],
            'cancelled'   => [ 'warning', 'Gutschein storniert.' ],
            'reactivated' => [ 'success', 'Gutschein reaktiviert.' ],
            'deleted'     => [ 'success', 'Gutschein gelöscht.' ],
            'resent'      => [ 'success', 'PDF erneut verschickt.' ],
            'saved'       => [ 'success', 'Einstellungen gespeichert.' ],
            'error'       => [ 'error',   'Fehler beim Speichern.' ],
        ];
        if ( ! isset( $map[ $notice ] ) ) return;
        [ $kind, $msg ] = $map[ $notice ];
        printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $kind ), esc_html( $msg ) );
    }
}
