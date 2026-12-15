<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Logi Simplebooks saatmiskatse ajalukku.
 *
 * Täiesti eraldi `swi_send_history`-st (Merit Aktiva ajalugu), et mõlemad
 * süsteemid ei segaks teineteist. Hoiab max 50 viimast kirjet WP options tabelis.
 *
 * @param int    $order_id WC tellimuse ID.
 * @param string $status   'ok' | 'error'
 * @param string $message  Lühike selgitav tekst.
 */
function swi_sb_log_send_history( int $order_id, string $status, string $message ): void {
    $history = get_option( 'swi_sb_send_history', [] );
    if ( ! is_array( $history ) ) {
        $history = [];
    }
    array_unshift( $history, [
        'time'     => current_time( 'Y-m-d H:i:s' ),
        'order_id' => $order_id,
        'status'   => $status,
        'message'  => $message,
    ] );
    update_option( 'swi_sb_send_history', array_slice( $history, 0, 50 ) );
}

/**
 * Simplebooks arve loomine ja haldus WooCommerce orderist.
 *
 * Registreerib WC staatusepõhise hooki automaatseks saatmiseks ning AJAX handlerid
 * seadete lehe sünkroniseerimise kontrolli, käsitsi saatmise ja ajaloo halduse jaoks.
 *
 * @package Smart_Wp_Integrations
 */
class SWI_Simplebooks_Create_Invoices {

    /**
     * Registreerib WC hooki ja kõik AJAX endpointid.
     *
     * AJAX handlerid registreeritakse ainult admin-kontekstis (wp_ajax_ prefix).
     * WC hook konstrueeritakse staatusest dünaamiliselt (nt 'wc-completed' → hook suffix 'completed').
     */
    public function __construct() {
        $status = get_option( 'swi_simplebooks_order_status', 'wc-completed' );
        $hook   = 'woocommerce_order_status_' . ( str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status );
        add_action( $hook, [ $this, 'auto_send_order' ], 20, 1 );
        add_action( 'wp_ajax_swi_sb_connection_test', fn() => swi_ajax_connection_test( 'simplebooks/test', 'swi_simplebooks_license_key' ) );

        // AJAX
        add_action( 'wp_ajax_swi_sb_sync_check',    [ $this, 'handle_sync_check' ] );
        add_action( 'wp_ajax_swi_sb_sync_resend',   [ $this, 'handle_sync_resend' ] );
        add_action( 'wp_ajax_swi_sb_manual_send',   [ $this, 'handle_manual_send' ] );
        add_action( 'wp_ajax_swi_sb_clear_history', [ $this, 'handle_clear_history' ] );
        add_action( 'wp_ajax_swi_sb_order_send',    [ $this, 'handle_order_send' ] );
        add_action( 'wp_ajax_swi_sb_load_accounts', [ $this, 'handle_load_accounts' ] );
        add_action( 'wp_ajax_swi_sb_mark_paid',     [ $this, 'handle_mark_paid' ] );
        add_action( 'wp_ajax_swi_sb_create_credit', [ $this, 'handle_create_credit' ] );
        add_action( 'wp_ajax_swi_sb_get_pdf',       [ $this, 'handle_get_pdf' ] );
        add_action( 'wp_ajax_swi_sb_load_warehouses', [ $this, 'handle_load_warehouses' ] );
        add_action( 'wp_ajax_swi_sb_load_vat_types', [ $this, 'handle_load_vat_types' ] );
        add_action( 'wp_ajax_swi_sb_invoice_status', [ $this, 'handle_invoice_status' ] );
        add_action( 'wp_ajax_swi_sb_delete_invoice', [ $this, 'handle_delete_invoice' ] );
        // Toote SimplBooksi ladu (Product data → Inventory)
        add_action( 'woocommerce_product_options_inventory_product_data', [ $this, 'render_product_warehouse_field' ] );
        add_action( 'woocommerce_admin_process_product_object', [ $this, 'save_product_warehouse_field' ] );

        // Massiline saatmine tellimuste nimekirjast (vana + HPOS), nagu Meritil
        add_filter( 'bulk_actions-edit-shop_order', [ $this, 'add_bulk_action' ] );
        add_filter( 'bulk_actions-woocommerce_page_wc-orders', [ $this, 'add_bulk_action' ] );
        add_filter( 'handle_bulk_actions-edit-shop_order', [ $this, 'handle_list_bulk_action' ], 10, 3 );
        add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', [ $this, 'handle_list_bulk_action' ], 10, 3 );
        add_action( 'admin_notices', [ $this, 'show_list_bulk_notice' ] );
        add_action( 'wp_ajax_swi_sb_sync_stock',    [ $this, 'handle_sync_stock' ] );
        // Laoseisu sünk iga tund (ajastus: swi_ensure_background_jobs() põhifailis)
        add_action( 'swi_sb_stock_cron', [ $this, 'sync_stock' ] );
        // Arve PDF täidetud tellimuse e-kirjale (seade: Simplebooks → Üldseaded)
        add_filter( 'woocommerce_email_attachments', [ $this, 'attach_pdf' ], 10, 4 );
        add_filter( 'swi_sb_metabox_buttons',       [ $this, 'metabox_buttons' ], 10, 2 );

        // Kolumn on kombineeritud — vt class-swi-order-column.php

        // Orderi lehel meta-box
        // meta-box on kombineeritud — vt class-swi-order-metabox.php

        // Admin notice kinni jäänud orderite kohta
        add_action( 'admin_notices', [ $this, 'show_stuck_notice' ] );

        // Välja/sisse: väljas olles tehtud tellimusi sisse lülitamisel automaatselt ei saadeta (nagu Merit)
        add_action( 'admin_notices', [ $this, 'show_paused_notice' ] );
        add_action( 'admin_init', [ $this, 'dismiss_paused_notice' ] );

        // Cron: registreeri 10-minutiline intervall ja ajakava
        add_filter( 'cron_schedules', [ $this, 'add_cron_interval' ] );
        add_action( 'swi_sb_cron_send', [ $this, 'cron_send_orders' ] );
        if ( ! wp_next_scheduled( 'swi_sb_cron_send' ) ) {
            wp_schedule_event( time(), 'swi_10min', 'swi_sb_cron_send' );
        }
    }

    public function add_cron_interval( array $schedules ): array {
        if ( ! isset( $schedules['swi_10min'] ) ) {
            $schedules['swi_10min'] = [ 'interval' => 600, 'display' => __( 'Every 10 minutes', 'smart-wp-integrations' ) ];
        }
        return $schedules;
    }

    public function cron_send_orders(): void {
        if ( get_option( 'swi_simplebooks_enable' ) !== 'yes' ) return;

        $status = get_option( 'swi_simplebooks_order_status', 'wc-completed' );

        // Ainult tellimused pärast kontrolli esimest käivitust (vanu ei saadeta massiliselt) ja ilma
        // korduskatse/loobumise märgita — varem võttis kontroll loobutud tellimuse iga 10 min uuesti
        // ette ja korduskatse ring algas otsast (#44: 170 märget).
        $since = (int) get_option( 'swi_sb_sweep_since', 0 );
        if ( ! $since ) {
            $since = time();
            update_option( 'swi_sb_sweep_since', $since, false );
        }
        $orders = wc_get_orders( [
            'type'         => 'shop_order',
            'limit'        => 20,
            'status'       => $status,
            'orderby'      => 'id',
            'order'        => 'ASC',
            'date_created' => $since . '...' . ( time() - 120 ),
            'meta_query'   => [
                'relation' => 'AND',
                [ 'key' => '_swi_sent_simplebooks', 'compare' => 'NOT EXISTS' ],
                [ 'key' => '_swi_simplebooks_retry', 'compare' => 'NOT EXISTS' ],
                [ 'key' => '_swi_simplebooks_send_error', 'compare' => 'NOT EXISTS' ],
                [ 'key' => '_swi_simplebooks_build_error', 'compare' => 'NOT EXISTS' ], // andmeviga — admin-teade
                [ 'key' => '_swi_simplebooks_deleted', 'compare' => 'NOT EXISTS' ],     // arve kustutati teadlikult
            ],
        ] );

        foreach ( $orders as $order ) {
            if ( $order->get_meta( '_swi_sent_simplebooks' ) ) continue;

            $payload = $this->build_payload( $order );
            if ( ! $payload ) continue;

            $res = LocalApiClient::sendEncryptedOrder( $payload, 'simplebooks' );
            if ( isset( $res['status'] ) && in_array( $res['status'], [ 'ok', 'queued' ], true ) ) {
                self::record_success( $order, $res, $payload, 'cron' );
            } else {
                self::record_failure( $order, $res, 'cron' );
            }

            usleep( 300000 );
        }
    }

    /* ─── WC orders kolumn ─── */

    public function add_order_column( array $cols ): array {
        $new  = [];
        $added = false;
        foreach ( $cols as $key => $label ) {
            $new[ $key ] = $label;
            if ( $key === 'order_status' ) {
                $new['swi_simplebooks'] = 'Simplebooks';
                $added = true;
            }
        }
        if ( ! $added ) {
            $new['swi_simplebooks'] = 'Simplebooks';
        }
        return $new;
    }

    public function render_order_column( string $column, $order_or_id ): void {
        if ( $column !== 'swi_simplebooks' ) return;
        $order = is_a( $order_or_id, 'WC_Order' ) ? $order_or_id : wc_get_order( (int) $order_or_id );
        if ( ! $order ) return;
        $sent  = $order->get_meta( '_swi_sent_simplebooks' );
        $retry = (int) $order->get_meta( '_swi_simplebooks_retry_count' );
        $nonce = wp_create_nonce( 'swi_sb_order_send' );
        if ( $sent ) {
            $label = esc_attr( date( 'd.m.Y H:i', strtotime( $sent ) ) );
            echo '<span title="' . esc_attr__( 'Sent:', 'smart-wp-integrations' ) . ' ' . $label . '" style="color:#16a34a;font-size:13px;cursor:default;">✓ ' . date( 'd.m.y', strtotime( $sent ) ) . '</span>';
        } elseif ( $retry >= 3 ) {
            echo '<button class="button button-small swi-sb-col-send" data-id="' . esc_attr( $order->get_id() ) . '" data-nonce="' . $nonce . '" style="color:#dc2626;" title="' . esc_attr__( 'Failed — try again', 'smart-wp-integrations' ) . '">' . esc_html__( '↺ Send', 'smart-wp-integrations' ) . '</button>';
        } else {
            echo '<button class="button button-small swi-sb-col-send" data-id="' . esc_attr( $order->get_id() ) . '" data-nonce="' . $nonce . '">' . esc_html__( 'Send', 'smart-wp-integrations' ) . '</button>';
        }
    }

    public function render_col_send_script(): void {
        $screen = get_current_screen();
        if ( ! $screen || ! str_contains( $screen->id, 'order' ) ) return;
        ?>
        <script>
        jQuery(function($){
            $(document).on('click', '.swi-sb-col-send', function(){
                var btn = $(this), id = btn.data('id'), nonce = btn.data('nonce');
                btn.prop('disabled', true).text('...');
                $.post(ajaxurl, {action:'swi_sb_order_send', order_id:id, nonce:nonce}, function(r){
                    if (r.success) {
                        btn.replaceWith('<span style="color:#16a34a;font-size:13px;">✓ ' + (new Date().toLocaleDateString('et-EE',{day:'2-digit',month:'2-digit',year:'2-digit'})) + '</span>');
                    } else {
                        btn.prop('disabled', false).text(<?php echo wp_json_encode( __( '↺ Error', 'smart-wp-integrations' ) ); ?>).css('color','#dc2626');
                        alert(r.data && r.data.message ? r.data.message : <?php echo wp_json_encode( __( 'Error', 'smart-wp-integrations' ) ); ?>);
                    }
                });
            });
        });
        </script>
        <?php
    }

    /* ─── Meta-box orderi lehel ─── */

    public function register_meta_box(): void {
        foreach ( [ 'shop_order', 'wc-order' ] as $screen ) {
            add_meta_box(
                'swi-sb-metabox',
                'Simplebooks',
                [ $this, 'render_meta_box' ],
                $screen,
                'side',
                'default'
            );
        }
    }

    public function render_meta_box( $post_or_order ): void {
        $order_id = is_a( $post_or_order, 'WC_Order' ) ? $post_or_order->get_id() : $post_or_order->ID;
        $order    = wc_get_order( $order_id );
        if ( ! $order ) return;

        $sent      = $order->get_meta( '_swi_sent_simplebooks' );
        $retry     = (int) $order->get_meta( '_swi_simplebooks_retry_count' );
        $retry_on  = $order->get_meta( '_swi_simplebooks_retry' );
        $nonce     = wp_create_nonce( 'my_nonce' );
        $prefix    = get_option( 'swi_simplebooks_prefix', 'SB' );
        $inv_no    = $prefix . $order_id;
        ?>
        <div id="swi-sb-metabox-<?php echo $order_id; ?>" style="font-size:12.5px;line-height:1.6;">
        <?php if ( $sent ) : ?>
            <p style="margin:0 0 6px;color:#16a34a;">✓ <strong><?php esc_html_e( 'Sent', 'smart-wp-integrations' ); ?></strong></p>
            <p style="margin:0 0 8px;color:#6b7280;"><?php esc_html_e( 'Invoice:', 'smart-wp-integrations' ); ?> <?php echo esc_html( $inv_no ); ?><br>
               <?php esc_html_e( 'Time:', 'smart-wp-integrations' ); ?> <?php echo esc_html( date( 'd.m.Y H:i', strtotime( $sent ) ) ); ?></p>
        <?php elseif ( $retry >= 3 ) : ?>
            <p style="margin:0 0 6px;color:#dc2626;">✗ <strong><?php esc_html_e( 'Sending failed', 'smart-wp-integrations' ); ?></strong></p>
            <p style="margin:0 0 8px;color:#6b7280;"><?php echo $retry; ?><?php esc_html_e( '/3 attempts made', 'smart-wp-integrations' ); ?></p>
        <?php elseif ( $retry_on ) : ?>
            <p style="margin:0 0 6px;color:#d97706;">⟳ <strong><?php esc_html_e( 'Queued', 'smart-wp-integrations' ); ?></strong></p>
            <p style="margin:0 0 8px;color:#6b7280;"><?php esc_html_e( 'Attempt', 'smart-wp-integrations' ); ?> <?php echo $retry; ?><?php esc_html_e( '/3 — will retry', 'smart-wp-integrations' ); ?></p>
        <?php else : ?>
            <p style="margin:0 0 8px;color:#6b7280;"><?php esc_html_e( 'Not sent', 'smart-wp-integrations' ); ?></p>
        <?php endif; ?>
        <?php if ( get_option( 'swi_simplebooks_enable' ) === 'yes' ) : ?>
            <button type="button"
                    class="button button-small swi-sb-order-send-btn"
                    data-id="<?php echo $order_id; ?>"
                    data-nonce="<?php echo $nonce; ?>"
                    style="width:100%;">
                <?php echo $sent ? __( 'Send again', 'smart-wp-integrations' ) : __( 'Send to Simplebooks', 'smart-wp-integrations' ); ?>
            </button>
            <span id="swi-sb-order-result-<?php echo $order_id; ?>" style="display:block;margin-top:6px;font-size:11.5px;"></span>
        <?php endif; ?>
        </div>
        <script>
        (function(){
            var btn = document.querySelector('.swi-sb-order-send-btn[data-id="<?php echo $order_id; ?>"]');
            if (!btn) return;
            btn.addEventListener('click', function(){
                btn.disabled = true; btn.textContent = <?php echo wp_json_encode( __( 'Sending...', 'smart-wp-integrations' ) ); ?>;
                var res = document.getElementById('swi-sb-order-result-<?php echo $order_id; ?>');
                jQuery.post(ajaxurl, {
                    action: 'swi_sb_order_send',
                    security: btn.dataset.nonce,
                    order_id: btn.dataset.id
                }, function(r){
                    btn.disabled = false;
                    if (r.success) {
                        btn.textContent = <?php echo wp_json_encode( __( 'Send again', 'smart-wp-integrations' ) ); ?>;
                        res.innerHTML = '<span style="color:#16a34a">✓ ' + (r.data.message||<?php echo wp_json_encode( __( 'Sent', 'smart-wp-integrations' ) ); ?>) + '</span>';
                    } else {
                        btn.textContent = <?php echo wp_json_encode( __( 'Try again', 'smart-wp-integrations' ) ); ?>;
                        res.innerHTML = '<span style="color:#dc2626">⚠ ' + ((r.data&&r.data.error)||<?php echo wp_json_encode( __( 'Error', 'smart-wp-integrations' ) ); ?>) + '</span>';
                    }
                }).fail(function(){ btn.disabled=false; btn.textContent=<?php echo wp_json_encode( __( 'Try again', 'smart-wp-integrations' ) ); ?>; res.textContent=<?php echo wp_json_encode( __( 'Connection lost.', 'smart-wp-integrations' ) ); ?>; });
            });
        })();
        </script>
        <?php
    }

    /* ─── Admin notice: kinni jäänud orderid ─── */

    public function show_stuck_notice(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) ) return;
        if ( get_option( 'swi_simplebooks_enable' ) !== 'yes' ) return;

        $stuck = wc_get_orders( [
            'type'       => 'shop_order',
            'limit'      => 5,
            // Tühistatud, ebaõnnestunud ja tagastatud tellimusi pole vaja saata
            'status'     => array_diff( array_keys( wc_get_order_statuses() ), [ 'wc-cancelled', 'wc-failed', 'wc-refunded', 'wc-checkout-draft' ] ),
            'meta_query' => [
                'relation' => 'AND',
                [ 'key' => '_swi_sent_simplebooks', 'compare' => 'NOT EXISTS' ],
                [
                    'relation' => 'OR',
                    [ 'key' => '_swi_simplebooks_retry_count', 'value' => 3, 'compare' => '>=', 'type' => 'NUMERIC' ],
                    [ 'key' => '_swi_simplebooks_send_error', 'compare' => 'EXISTS' ],
                    [ 'key' => '_swi_simplebooks_build_error', 'compare' => 'EXISTS' ],
                ],
            ],
        ] );

        if ( empty( $stuck ) ) return;

        $items = [];
        foreach ( $stuck as $o ) {
            $why = (string) ( $o->get_meta( '_swi_simplebooks_build_error' ) ?: $o->get_meta( '_swi_simplebooks_send_error' ) ?: __( 'Automatic retry failed 3 times.', 'smart-wp-integrations' ) );
            // Vanemad versioonid salvestasid vastuse toore JSON-ina
            if ( str_starts_with( $why, '{' ) && is_array( $raw = json_decode( $why, true ) ) ) {
                $why = self::humanize_error( $raw );
            }
            if ( mb_strlen( $why ) > 110 ) $why = mb_substr( $why, 0, 107 ) . '…';
            $items[] = '<li><a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . (int) $o->get_id() . '</a> — ' . esc_html( $why ) . '</li>';
        }
        $url = admin_url( 'admin.php?page=wc-settings&tab=smart_wp_integration' );
        echo '<div class="notice notice-error"><p><strong>Simplebooks:</strong> '
            . count( $stuck ) . __( ' orders could not be sent. Fix the cause and send again (from the order box or ', 'smart-wp-integrations' )
            . '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Simplebooks → Tools', 'smart-wp-integrations' ) . '</a>).</p>'
            . '<ul style="margin:0 0 8px 18px;list-style:disc;">' . implode( '', $items ) . '</ul></div>';
    }

    /** Simplebooks lülitati välja/sisse: sisse lülitamisel algab saatmata tellimuste kontroll nüüdsest. */
    public static function on_enable_toggled( $old, $new ): void {
        $now = time();
        if ( $old === 'yes' && $new !== 'yes' ) {
            update_option( 'swi_sb_disabled_at', $now, false );
            return;
        }
        if ( $old !== 'yes' && $new === 'yes' ) {
            $from = (int) get_option( 'swi_sb_disabled_at', 0 );
            update_option( 'swi_sb_sweep_since', $now, false );
            delete_option( 'swi_sb_disabled_at' );
            if ( $from ) {
                $prev = get_option( 'swi_sb_paused_range' );
                if ( is_array( $prev ) && ! empty( $prev[0] ) ) {
                    $from = min( $from, (int) $prev[0] );
                }
                update_option( 'swi_sb_paused_range', [ $from, $now ], false );
            }
        }
    }

    public function show_paused_notice(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) || get_option( 'swi_simplebooks_enable' ) !== 'yes' ) return;
        $range = get_option( 'swi_sb_paused_range' );
        if ( ! is_array( $range ) || empty( $range[0] ) || empty( $range[1] ) ) return;

        $ids = wc_get_orders( [ 'type' => 'shop_order',
            'limit'        => 100,
            'return'       => 'ids',
            'status'       => array_diff( array_keys( wc_get_order_statuses() ), [ 'wc-cancelled', 'wc-failed', 'wc-refunded', 'wc-checkout-draft' ] ),
            'date_created' => (int) $range[0] . '...' . (int) $range[1],
            'meta_query'   => [ [ 'key' => '_swi_sent_simplebooks', 'compare' => 'NOT EXISTS' ] ],
        ] );
        if ( empty( $ids ) ) {
            delete_option( 'swi_sb_paused_range' );
            return;
        }
        $links = [];
        foreach ( array_slice( $ids, 0, 10 ) as $id ) {
            $o = wc_get_order( $id );
            if ( $o ) $links[] = '<a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . (int) $id . '</a>';
        }
        $more    = count( $ids ) > 10 ? __( ' … and more ', 'smart-wp-integrations' ) . ( count( $ids ) - 10 ) : '';
        $dismiss = wp_nonce_url( add_query_arg( 'swi_sb_paused_dismiss', '1' ), 'swi_sb_paused_dismiss' );
        echo '<div class="notice notice-warning"><p><strong>Simplebooks:</strong> '
            . count( $ids ) . __( ' orders were placed while Simplebooks was disabled and will not be sent automatically: ', 'smart-wp-integrations' )
            . implode( ', ', $links ) . $more . '.</p><p>' . esc_html__( 'If the invoices have not been entered into SimplBooks manually, send them from the order box or Simplebooks → Tools.', 'smart-wp-integrations' ) . ' '
            . '<a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Hide notice', 'smart-wp-integrations' ) . '</a></p></div>';
    }

    public function dismiss_paused_notice(): void {
        if ( empty( $_GET['swi_sb_paused_dismiss'] ) || ! current_user_can( 'manage_woocommerce' ) ) return;
        check_admin_referer( 'swi_sb_paused_dismiss' );
        delete_option( 'swi_sb_paused_range' );
        wp_safe_redirect( remove_query_arg( [ 'swi_sb_paused_dismiss', '_wpnonce' ] ) );
        exit;
    }

    /* ─── AJAX: meta-box order send ─── */

    public function handle_order_send(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }

        $order_id = (int) ( $_POST['order_id'] ?? 0 );
        $order    = $order_id ? wc_get_order( $order_id ) : null;
        if ( ! $order ) wp_send_json_error( [ 'error' => __( 'Order not found.', 'smart-wp-integrations' ) ] );

        $order->delete_meta_data( '_swi_sent_simplebooks' );
        $order->save();

        $payload = $this->build_payload( $order );
        if ( ! $payload ) wp_send_json_error( [ 'error' => $this->last_build_error ?: __( 'Failed to build the payload.', 'smart-wp-integrations' ) ] );

        $res = LocalApiClient::sendEncryptedOrder( $payload, 'simplebooks' );

        if ( isset( $res['status'] ) && in_array( $res['status'], [ 'ok', 'queued' ], true ) ) {
            self::record_success( $order, $res, $payload, __( 'from the order page', 'smart-wp-integrations' ) );
            wp_send_json_success( [ 'message' => $payload['number'] . __( ' sent.', 'smart-wp-integrations' ) ] );
        } else {
            wp_send_json_error( [ 'error' => self::record_failure( $order, $res, __( 'from the order page', 'smart-wp-integrations' ) ) ] );
        }
    }

    /**
     * Automaatne saatmine kui WC tellimus jõuab konfigureeritud staatusesse.
     *
     * '_swi_sent_simplebooks' meta-flag väldib topeltsaatmist.
     * Ebaõnnestumisel märgitakse order retry jaoks '_swi_simplebooks_retry' lipuga.
     *
     * @param int $order_id WooCommerce tellimuse ID.
     */
    public function auto_send_order( int $order_id ): void {
        if ( get_option( 'swi_simplebooks_enable' ) !== 'yes' ) {
            return;
        }

        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            return;
        }

        if ( $order->get_meta( '_swi_sent_simplebooks' ) ) {
            return;
        }
        if ( $order->get_meta( '_swi_simplebooks_deleted' ) ) {
            return; // arve kustutati teadlikult SimplBooksist — ainult käsitsi uuesti
        }

        $payload = $this->build_payload( $order );
        if ( ! $payload ) {
            return;
        }

        $res = LocalApiClient::sendEncryptedOrder( $payload, 'simplebooks' );

        if ( isset( $res['status'] ) && in_array( $res['status'], [ 'ok', 'queued' ], true ) ) {
            self::record_success( $order, $res, $payload, __( 'automatic', 'smart-wp-integrations' ) );
        } else {
            error_log( 'SWI Simplebooks auto-send failed order ' . $order_id . ': ' . wp_json_encode( $res ) );
            self::record_failure( $order, $res, __( 'automatic', 'smart-wp-integrations' ) );
        }
    }

    /* ─── AJAX: Sünkroniseerimise kontroll ─── */

    /**
     * AJAX handler: võrdleb WC ordereid Simplebooks arvetega.
     *
     * Küsib vaheserveri kaudu Simplebooks arvete nimekirja ja võrdleb neid WC
     * tellimusõega konfigureeritud staatuses. Vastab puuduvate arvete nimekirjaga.
     */
    public function handle_sync_check(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }

        $sb_nos = [];
        $base   = LocalApiClient::get_base_url_public();
        $token  = get_option( 'swi_simplebooks_license_key', '' );

        $resp = wp_remote_get( rtrim( $base, '/' ) . '/api/simplebooks/invoices?per_page=500', [
            'timeout' => 25,
            'headers' => [
                'X-License-Token' => $token,
                'Accept'          => 'application/json',
            ],
        ] );

        if ( is_wp_error( $resp ) ) {
            wp_send_json_error( [ 'error' => __( 'Proxy server connection failed: ', 'smart-wp-integrations' ) . $resp->get_error_message() ] );
        }

        $code = wp_remote_retrieve_response_code( $resp );
        if ( $code >= 400 ) {
            $body = json_decode( wp_remote_retrieve_body( $resp ), true );
            wp_send_json_error( [ 'error' => $body['error'] ?? __( 'Proxy server error HTTP ', 'smart-wp-integrations' ) . $code ] );
        }

        $body     = json_decode( wp_remote_retrieve_body( $resp ), true );
        $invoices = $body['data'] ?? $body ?? [];
        foreach ( (array) $invoices as $inv ) {
            // Simplebooks list tagastab 'invoices' (väike, mitmus), mitte 'Invoice'
            $no = $inv['invoices']['number'] ?? $inv['Invoice']['number'] ?? $inv['number'] ?? null;
            if ( $no ) {
                $sb_nos[] = (string) $no;
            }
        }

        $status = preg_replace( '/^wc-/', '', (string) get_option( 'swi_simplebooks_order_status', 'wc-completed' ) );
        $prefix = get_option( 'swi_simplebooks_prefix', 'SB' );
        $orders = wc_get_orders( [ 'type' => 'shop_order', 'status' => $status, 'limit' => -1, 'orderby' => 'date', 'order' => 'DESC' ] );

        $rows = [];
        foreach ( $orders as $order ) {
            $inv_no = (string) ( $order->get_meta( '_swi_simplebooks_invoice_no' ) ?: $prefix . $order->get_id() );
            $rows[] = [
                'order_id'   => $order->get_id(),
                'edit_url'   => $order->get_edit_order_url(),
                'invoice_no' => $inv_no,
                'date'       => $order->get_date_created() ? $order->get_date_created()->date( 'd.m.Y' ) : '-',
                'total'      => wc_price( $order->get_total() ),
                'in_sb'      => in_array( $inv_no, $sb_nos, true ),
                'meta_sent'  => $order->get_meta( '_swi_sent_simplebooks' )
                                    ? date( 'd.m.Y H:i', strtotime( $order->get_meta( '_swi_sent_simplebooks' ) ) )
                                    : '',
            ];
        }

        wp_send_json_success( [ 'rows' => $rows, 'sb_count' => count( $sb_nos ) ] );
    }

    /**
     * AJAX handler: saadab puuduva arve uuesti Simplebooks'i sünkroniseerimise tabelist.
     */
    public function handle_sync_resend(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }

        $order_id = (int) ( $_POST['order_id'] ?? 0 );
        $order    = $order_id ? wc_get_order( $order_id ) : null;
        if ( ! $order ) {
            wp_send_json_error( [ 'error' => __( 'Order not found.', 'smart-wp-integrations' ) ] );
        }

        $order->delete_meta_data( '_swi_sent_simplebooks' );
        $order->save();

        $payload = $this->build_payload( $order );
        if ( ! $payload ) {
            wp_send_json_error( [ 'error' => $this->last_build_error ?: __( 'Failed to build the payload.', 'smart-wp-integrations' ) ] );
        }

        $res = LocalApiClient::sendEncryptedOrder( $payload, 'simplebooks' );

        if ( isset( $res['status'] ) && in_array( $res['status'], [ 'ok', 'queued' ], true ) ) {
            self::record_success( $order, $res, $payload, __( 'from sync', 'smart-wp-integrations' ) );
            wp_send_json_success( [ 'message' => __( 'Invoice ', 'smart-wp-integrations' ) . esc_html( $payload['number'] ) . __( ' sent.', 'smart-wp-integrations' ) ] );
        } else {
            wp_send_json_error( [ 'error' => self::record_failure( $order, $res, __( 'from sync', 'smart-wp-integrations' ) ) ] );
        }
    }

    /**
     * AJAX handler: käsitsi saatmine tellimuse ID järgi (Tööriistad paneelist).
     */
    public function handle_manual_send(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }

        $order_id    = (int) ( $_POST['order_id'] ?? 0 );
        $preview_only = ! empty( $_POST['preview_only'] );
        $order       = $order_id ? wc_get_order( $order_id ) : null;
        if ( ! $order ) {
            wp_send_json_error( [ 'error' => __( 'Order not found.', 'smart-wp-integrations' ) ] );
        }

        $payload = $this->build_payload( $order, $preview_only );
        if ( ! $payload ) {
            wp_send_json_error( [ 'error' => $this->last_build_error ?: __( 'Failed to build the payload.', 'smart-wp-integrations' ) ] );
        }

        // Eelvaate režiimis tagasta payload ilma saatmata
        if ( $preview_only ) {
            wp_send_json_success( [ 'payload' => $payload ] );
        }

        $order->delete_meta_data( '_swi_sent_simplebooks' );
        $order->save();

        $res = LocalApiClient::sendEncryptedOrder( $payload, 'simplebooks' );

        if ( isset( $res['status'] ) && in_array( $res['status'], [ 'ok', 'queued' ], true ) ) {
            self::record_success( $order, $res, $payload, __( 'Tools', 'smart-wp-integrations' ) );
            wp_send_json_success( [ 'message' => __( 'Invoice ', 'smart-wp-integrations' ) . esc_html( $payload['number'] ) . __( ' sent successfully.', 'smart-wp-integrations' ) ] );
        } else {
            wp_send_json_error( [ 'error' => self::record_failure( $order, $res, __( 'Tools', 'smart-wp-integrations' ) ) ] );
        }
    }

    /**
     * AJAX handler: kustutab Simplebooks saatmise ajaloo.
     */
    public function handle_clear_history(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }
        delete_option( 'swi_sb_send_history' );
        wp_send_json_success( [ 'message' => __( 'History cleared.', 'smart-wp-integrations' ) ] );
    }

    /* ─── Payload builder ─── */

    /**
     * Ehitab Simplebooks API formaadis payload WooCommerce orderist.
     *
     * Käibemaks esitatakse protsendina iga rea juures (mitte UUID-na nagu Merit Aktivas).
     * Arve number = konfigureeritav eesliide + WC order ID (nt 'SB1234').
     *
     * @param \WC_Order $order WooCommerce tellimuse objekt.
     * @return array|null Payload või null kui orderil pole ridasi.
     */
    /** Suurim lubatud sendi-ümardus tellimuse ja arveridade vahel (€). */
    const MAX_ROUNDING = 0.05;

    /** Viimane payloadi koostamise viga (näidatakse AJAX vastuses). */
    public string $last_build_error = '';

    private static ?SWI_Simplebooks_Create_Invoices $instance = null;

    /** Ühine objekt: hookid registreeritakse konstruktoris, teist objekti luua ei tohi (hookid topelt). */
    public static function instance(): self {
        if ( self::$instance === null ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private static function clean_name( string $name ): string {
        return trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
    }

    private static function order_field( \WC_Order $order, string $key ): string {
        // Ühine ettevõtte väljade lugeja (kassa linnuke „Olen ettevõte“, vanad pluginad)
        if ( class_exists( 'SWI_Company_Fields' ) && in_array( $key, [ 'reg_no', 'vat_no' ], true ) ) {
            return SWI_Company_Fields::get( $order, $key );
        }
        $v = $order->get_meta( '_billing_' . $key );
        if ( $v === '' || $v === null ) {
            $v = $order->get_meta( 'billing_' . $key );
        }
        return trim( (string) $v );
    }

    /**
     * Rea KM määr WooCommerce'i maksumäärast (nt 24 / 25.5). Kui real maksumäära pole,
     * arvutatakse summadest ja ümardatakse 1 komakohani.
     */
    private static function line_vat_rate( \WC_Order_Item $item, float $net, float $tax ): float {
        $taxes = $item->get_taxes();
        foreach ( (array) ( $taxes['total'] ?? [] ) as $rate_id => $amount ) {
            if ( $amount === '' || $amount === null ) continue;
            $pct = \WC_Tax::get_rate_percent_value( (int) $rate_id );
            if ( $pct > 0 || (float) $amount == 0.0 ) {
                return round( (float) $pct, 2 );
            }
        }
        return abs( $net ) > 0.00001 ? round( $tax / $net * 100, 1 ) : 0.0;
    }

    /** Toote kood SimplBooksis: SKU või SKU puudumisel WC-<id> (variatsioonil WC-<põhitoode>-<id>). */
    private static function article_code( $product, \WC_Order_Item_Product $item ): string {
        $sku = $product ? trim( (string) $product->get_sku() ) : '';
        if ( $sku !== '' ) {
            return $sku;
        }
        $pid = (int) $item->get_product_id();
        $vid = (int) $item->get_variation_id();
        if ( ! $pid && $product ) {
            $pid = (int) ( $product->get_parent_id() ?: $product->get_id() );
        }
        if ( ! $pid ) {
            // Toode kustutatud ja ID-d pole — kood nime järgi, et eri tooted ei satuks ühele artiklile
            return 'WC-ITEM-' . substr( md5( (string) $item->get_name() ), 0, 8 );
        }
        return 'WC-' . $pid . ( $vid ? '-' . $vid : '' );
    }

    /** Toote kategooriad koos ülemkategooriatega (lähim enne). */
    private static function product_category_chain( $product ): array {
        if ( ! $product ) return [];
        $pid  = $product->get_parent_id() ?: $product->get_id();
        $ids  = [];
        foreach ( (array) wc_get_product_term_ids( $pid, 'product_cat' ) as $tid ) {
            $ids[] = (int) $tid;
            foreach ( get_ancestors( (int) $tid, 'product_cat', 'taxonomy' ) as $anc ) {
                $ids[] = (int) $anc;
            }
        }
        return array_values( array_unique( $ids ) );
    }

    /** SimplBooksi ladu tootele: toode → põhitoode → kategooria (ka ülem) → vaikeladu. */
    public static function resolve_warehouse( $product ): int {
        $default = (int) get_option( 'swi_sb_warehouse_id', 0 );
        if ( ! $product ) return $default;
        $own = (int) $product->get_meta( '_swi_sb_warehouse_id' );
        if ( $own ) return $own;
        if ( $product->get_parent_id() ) {
            $parent = wc_get_product( $product->get_parent_id() );
            if ( $parent && ( $p = (int) $parent->get_meta( '_swi_sb_warehouse_id' ) ) ) return $p;
        }
        $map = (array) get_option( 'swi_sb_category_warehouse_map', [] );
        foreach ( self::product_category_chain( $product ) as $tid ) {
            if ( ! empty( $map[ $tid ] ) ) return (int) $map[ $tid ];
        }
        return $default;
    }

    /** Projekti kood tootele: kategooria (ka ülem) → vaikimisi projekt; transport/tasud vaikimisi. */
    private static function resolve_project( $product ): string {
        $map = (array) get_option( 'swi_sb_category_project_map', [] );
        foreach ( self::product_category_chain( $product ) as $tid ) {
            if ( ! empty( $map[ $tid ] ) ) return (string) $map[ $tid ];
        }
        return trim( (string) get_option( 'swi_sb_project_default', '' ) );
    }

    /** E-mail adminile (seade „E-mail teavitus ebaõnnestumisel“) — sama põhjuse kohta ainult üks kord. */
    private static function notify_failure( \WC_Order $order, string $message ): void {
        if ( get_option( 'swi_sb_email_notify' ) !== 'yes' ) return;
        $hash = md5( $message );
        if ( $order->get_meta( '_swi_simplebooks_notified' ) === $hash ) return;
        $order->update_meta_data( '_swi_simplebooks_notified', $hash );
        $order->save();
        wp_mail(
            get_option( 'admin_email' ),
            __( 'Simplebooks: invoice sending failed #', 'smart-wp-integrations' ) . $order->get_id(),
            __( 'For order #', 'smart-wp-integrations' ) . $order->get_id() . __( ' the invoice was not sent to SimplBooks.', 'smart-wp-integrations' ) . "\n\n"
            . __( 'Reason: ', 'smart-wp-integrations' ) . $message . "\n\n"
            . __( 'Order: ', 'smart-wp-integrations' ) . $order->get_edit_order_url() . "\n"
            . __( 'Settings: ', 'smart-wp-integrations' ) . admin_url( 'admin.php?page=wc-settings&tab=smart_wp_integration' )
        );
    }

    /**
     * Salvestab payloadi koostamise vea: tellimuse märkus + ajalugu (sama teadet ei korrata) ja tagastab null.
     */
    private function fail_build( \WC_Order $order, string $message, bool $dry ): ?array {
        $this->last_build_error = $message;
        if ( $dry ) {
            return null;
        }
        if ( $order->get_meta( '_swi_simplebooks_build_error' ) !== $message ) {
            $order->update_meta_data( '_swi_simplebooks_build_error', $message );
            $order->save();
            $order->add_order_note( __( 'Simplebooks: invoice not sent — ', 'smart-wp-integrations' ) . $message );
            swi_sb_log_send_history( $order->get_id(), 'error', $message );
            self::notify_failure( $order, $message );
        }
        return null;
    }

    /**
     * Koostab Simplebooks payloadi.
     *
     * Read: tooted (kaup), transport ja tasud (teenus). Iga rea KM määr tuleb WooCommerce'i maksumäärast;
     * KM tüübi (vat_type_id) valib vaheserver SimplBooksi KM tüüpidest määra, rea liigi ja kliendi järgi.
     * Kaitsed: ridade summa ja KM peavad klappima tellimusega (±0,05 €), KM 0% Eesti/EL eraisikule ei saadeta.
     *
     * @param bool $dry Eelvaade: vigu tellimusele ei salvestata.
     * @return array|null Payload või null (põhjus $this->last_build_error ja tellimuse märkuses).
     */
    public function build_payload( \WC_Order $order, bool $dry = false ): ?array {
        $this->last_build_error = '';
        $prefix = get_option( 'swi_simplebooks_prefix', 'SB' );

        $company = self::clean_name( (string) $order->get_billing_company() );
        $reg_no  = self::order_field( $order, 'reg_no' );
        $vat_no  = self::order_field( $order, 'vat_no' );
        $country = $order->get_billing_country() ?: ( $order->get_shipping_country() ?: 'EE' );

        $billing = [
            'first_name' => self::clean_name( (string) $order->get_billing_first_name() ),
            'last_name'  => self::clean_name( (string) $order->get_billing_last_name() ),
            'company'    => $company,
            'email'      => trim( (string) $order->get_billing_email() ),
            'phone'      => $order->get_billing_phone(),
            'address'    => $order->get_billing_address_1(),
            'city'       => $order->get_billing_city(),
            'postcode'   => $order->get_billing_postcode(),
            'country'    => $country,
            'reg_no'     => $reg_no,
            'vat_no'     => $vat_no,
        ];
        $is_company = $company !== '' || $reg_no !== '';
        $name       = $company !== '' ? $company : self::clean_name( $billing['first_name'] . ' ' . $billing['last_name'] );
        if ( $name === '' ) {
            return $this->fail_build( $order, __( 'Customer name is missing — add the billing name or company name to the order.', 'smart-wp-integrations' ), $dry );
        }
        // SimplBooks ei loo kliendikaarti ilma tänavaaadressita ("street address is mandatory")
        if ( trim( (string) $billing['address'] ) === '' ) {
            return $this->fail_build( $order, __( 'Billing address (street) is missing — SimplBooks requires an address on the customer card. Add a billing address to the order.', 'smart-wp-integrations' ), $dry );
        }

        $new_as_inventory = get_option( 'swi_sb_new_inventory' ) === 'yes' && (int) get_option( 'swi_sb_warehouse_id', 0 ) > 0;
        $items = [];
        foreach ( $order->get_items() as $item ) {
            /** @var \WC_Order_Item_Product $item */
            $product = $item->get_product();
            $net     = (float) $item->get_total();
            $tax     = (float) $item->get_total_tax();
            $qty     = (float) $item->get_quantity();
            if ( $qty == 0.0 ) continue;

            $items[] = [
                'article_id'     => self::article_code( $product, $item ),
                'name'           => $item->get_name(),
                'unit'           => 'tk',
                'amount'         => $qty,
                'price_per_unit' => round( $net / $qty, 4 ),
                'vat'            => self::line_vat_rate( $item, $net, $tax ),
                'kind'           => 'goods',
                // Uus artikkel luuakse laoartiklina, kui seade sees, ladu valitud ja tootel laoarvestus
                'inventory'      => $new_as_inventory && $product && $product->managing_stock(),
                'warehouse_id'   => self::resolve_warehouse( $product ) ?: null,
                'projects'       => array_filter( [ self::resolve_project( $product ) ] ),
                '_net'           => $net,
                '_tax'           => $tax,
            ];
        }

        foreach ( $order->get_items( 'shipping' ) as $ship ) {
            $net = (float) $ship->get_total();
            if ( $net == 0.0 ) continue;
            $tax     = (float) $ship->get_total_tax();
            // Tarneviisi artikkel (Simplebooks → Tarne): "meetod:instants" või meetod, muidu TRANSPORT
            $ship_map  = (array) get_option( 'swi_sb_shipping_map', [] );
            $ship_code = (string) ( $ship_map[ $ship->get_method_id() . ':' . $ship->get_instance_id() ] ?? $ship_map[ $ship->get_method_id() ] ?? '' );
            $items[] = [
                'projects'       => array_filter( [ self::resolve_project( null ) ] ),
                'article_id'     => $ship_code !== '' ? $ship_code : 'TRANSPORT',
                'name'           => $ship->get_name() ?: 'Transport',
                'unit'           => 'tk',
                'amount'         => 1,
                'price_per_unit' => round( $net, 4 ),
                'vat'            => self::line_vat_rate( $ship, $net, $tax ),
                'kind'           => 'service',
                '_net'           => $net,
                '_tax'           => $tax,
            ];
        }

        // Tasud (nt toote lisad, käitlustasu; negatiivne tasu = allahindlus)
        foreach ( $order->get_items( 'fee' ) as $fee ) {
            $net = (float) $fee->get_total();
            if ( $net == 0.0 ) continue;
            $tax     = (float) $fee->get_total_tax();
            $items[] = [
                'projects'       => array_filter( [ self::resolve_project( null ) ] ),
                'article_id'     => 'FEE',
                'name'           => $fee->get_name() ?: 'Tasu',
                'unit'           => 'tk',
                'amount'         => 1,
                'price_per_unit' => round( $net, 4 ),
                'vat'            => self::line_vat_rate( $fee, $net, $tax ),
                'kind'           => 'service',
                '_net'           => $net,
                '_tax'           => $tax,
            ];
        }

        if ( empty( $items ) ) {
            return $this->fail_build( $order, __( 'The order has no invoice lines.', 'smart-wp-integrations' ), $dry );
        }

        // Kaitse 1: ridade netosumma = tellimuse summa ilma KM-ita (vahe läheb SimplBooksi ümardusse)
        $order_tax = round( (float) $order->get_total_tax(), 2 );
        $order_net = round( (float) $order->get_total() - $order_tax, 2 );
        $rows_net  = 0.0;
        $rows_tax  = 0.0;
        foreach ( $items as $it ) {
            $rows_net += round( $it['amount'] * $it['price_per_unit'], 2 );
            $rows_tax += $it['_net'] * $it['vat'] / 100;
        }
        $rounding = round( $order_net - $rows_net, 2 );
        if ( abs( $rounding ) > self::MAX_ROUNDING ) {
            return $this->fail_build( $order, sprintf(
                __( 'The invoice line total (%s) does not equal the order total excl. VAT (%s), difference %s. Part of the order did not make it onto the invoice lines.', 'smart-wp-integrations' ),
                number_format( $rows_net, 2, ',', '' ), number_format( $order_net, 2, ',', '' ), number_format( $rounding, 2, ',', '' )
            ), $dry );
        }

        // Kaitse 2: SimplBooks arvutab KM-i rea määra järgi — see peab klappima tellimuse KM-iga
        if ( abs( round( $rows_tax, 2 ) - $order_tax ) > self::MAX_ROUNDING ) {
            return $this->fail_build( $order, sprintf(
                __( 'The order has VAT %s €, but the line VAT rates would give VAT %s € on the invoice — the invoice total would not match the order. Check the WooCommerce tax settings.', 'smart-wp-integrations' ),
                number_format( $order_tax, 2, ',', '' ), number_format( $rows_tax, 2, ',', '' )
            ), $dry );
        }

        // Kaitse 3: KM 0% Eesti või EL-i eraisikule (ilma KMKR-ita) on peaaegu alati vale maksuseadistus
        $eu = WC()->countries ? WC()->countries->get_european_union_countries() : [];
        if ( ! ( $is_company && $vat_no !== '' ) && in_array( $country, $eu, true ) ) {
            foreach ( $items as $it ) {
                if ( (float) $it['vat'] == 0.0 ) {
                    return $this->fail_build( $order, sprintf(
                        __( '0%% VAT for a private customer in %s (line “%s”) — check the WooCommerce tax settings (store location and that country\'s tax rate).', 'smart-wp-integrations' ),
                        $country, $it['name']
                    ), $dry );
                }
            }
        }

        // Riigi KM tüüp (Simplebooks → Riigid, nt OSS) — kõigile ridadele
        $country_vat = (int) ( ( (array) get_option( 'swi_sb_country_vat_map', [] ) )[ $country ] ?? 0 );
        foreach ( $items as &$it ) {
            unset( $it['_net'], $it['_tax'] );
            if ( $country_vat ) {
                $it['vat_type_id'] = $country_vat;
            }
        }
        unset( $it );

        if ( ! $dry && $order->get_meta( '_swi_simplebooks_build_error' ) ) {
            $order->delete_meta_data( '_swi_simplebooks_build_error' );
            $order->save();
        }

        $created_at = $order->get_date_created();
        $date       = $created_at ? $created_at->format( 'Y-m-d' ) : current_time( 'Y-m-d' );
        $deadline   = (int) get_option( 'swi_simplebooks_payment_days', 14 );
        $due        = date( 'Y-m-d', strtotime( '+' . $deadline . ' days', strtotime( $date ) ) );

        // Makstud tellimus + makseviis seotud SimplBooksi kontoga → vaheserver registreerib arvele kohe laekumise
        $payment    = null;
        $pay_map    = (array) get_option( 'swi_sb_payment_map', [] );
        $account_id = (int) ( $pay_map[ $order->get_payment_method() ] ?? 0 );
        $paid       = swi_order_paid_date( $order );
        if ( $account_id > 0 && $paid ) {
            $payment = [
                'account_id' => $account_id,
                'date'       => $paid->date( 'Y-m-d' ),
                'sum'        => (float) $order->get_total(),
            ];
        }

        return [
            'additional_info' => (string) get_option( 'swi_sb_additional_info', '' ),
            'warehouse_id' => (int) get_option( 'swi_sb_warehouse_id', 0 ) ?: null,
            'payment'    => $payment,
            'order_id'   => $order->get_id(),
            // Kord saadetud tellimus hoiab oma arve numbrit ka siis, kui eesliidet hiljem muudetakse
            'number'     => (string) ( $order->get_meta( '_swi_simplebooks_invoice_no' ) ?: $prefix . $order->get_id() ),
            'date'       => $date,
            'due'        => $due,
            'currency'   => $order->get_currency() ?: 'EUR',
            'total'      => (float) $order->get_total(),
            'total_tax'  => $order_tax,
            'rounding'   => $rounding,
            'is_company' => $is_company,
            'eu_member'  => in_array( $country, $eu, true ),
            'billing'    => $billing,
            'items'      => $items,
        ];
    }

    /* ─── Private helpers ─── */

    /**
     * Päring vaheserveri Simplebooksi endpointile (litsentsi tokeniga).
     * @return array ['ok' => bool, 'code' => int, 'data' => array, 'error' => string]
     */
    public static function proxy( string $method, string $path, array $body = [], int $timeout = 30 ): array {
        $url  = rtrim( LocalApiClient::get_base_url_public(), '/' ) . '/api/simplebooks/' . ltrim( $path, '/' );
        $args = [
            'method'  => $method,
            'timeout' => $timeout,
            'headers' => [
                'X-License-Token' => (string) get_option( 'swi_simplebooks_license_key', '' ),
                'Accept'          => 'application/json',
                'Content-Type'    => 'application/json',
            ],
        ];
        if ( $method === 'GET' ) {
            $url = add_query_arg( $body, $url );
        } else {
            $args['body'] = wp_json_encode( $body );
        }
        $resp = wp_remote_request( $url, $args );
        if ( is_wp_error( $resp ) ) {
            return [ 'ok' => false, 'code' => 0, 'data' => [], 'error' => __( 'Cannot connect to the proxy server: ', 'smart-wp-integrations' ) . $resp->get_error_message() ];
        }
        $code = (int) wp_remote_retrieve_response_code( $resp );
        $data = json_decode( wp_remote_retrieve_body( $resp ), true );
        if ( ! is_array( $data ) ) {
            return [ 'ok' => false, 'code' => $code, 'data' => [], 'error' => __( 'The proxy server is not responding (HTTP ', 'smart-wp-integrations' ) . $code . ').' ];
        }
        $ok = $code >= 200 && $code < 300 && ( $data['ok'] ?? true );
        return [ 'ok' => (bool) $ok, 'code' => $code, 'data' => $data, 'error' => $ok ? '' : (string) ( $data['error'] ?? $data['message'] ?? 'HTTP ' . $code ) ];
    }

    /** AJAX: laadib SimplBooksi pangakontod/kassad vahemällu (Maksed paneel). */
    public function handle_load_accounts(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }
        $r = self::proxy( 'GET', 'bank-accounts' );
        if ( ! $r['ok'] ) {
            wp_send_json_error( [ 'error' => $r['error'] ] );
        }
        $accounts = [];
        foreach ( (array) ( $r['data']['accounts'] ?? [] ) as $a ) {
            if ( ! empty( $a['id'] ) ) {
                $accounts[ (int) $a['id'] ] = (string) $a['name'];
            }
        }
        update_option( 'swi_sb_accounts_cache', $accounts, false );
        wp_send_json_success( [ 'count' => count( $accounts ) ] );
    }

    /** AJAX: "Märgi makstuks SimplBooksis" — laekumine arvele (konto: makseviisi kaardistus või vaikimisi konto). */
    public function handle_mark_paid(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }
        $order = wc_get_order( (int) ( $_POST['order_id'] ?? 0 ) );
        if ( ! $order ) wp_send_json_error( [ 'error' => __( 'Order not found.', 'smart-wp-integrations' ) ] );
        if ( ! $order->get_meta( '_swi_sent_simplebooks' ) ) {
            wp_send_json_error( [ 'error' => __( 'The invoice has not been sent to SimplBooks yet.', 'smart-wp-integrations' ) ] );
        }
        $map        = (array) get_option( 'swi_sb_payment_map', [] );
        $account_id = (int) ( $map[ $order->get_payment_method() ] ?? 0 ) ?: (int) get_option( 'swi_sb_payment_account', 0 );
        if ( ! $account_id ) {
            wp_send_json_error( [ 'error' => __( 'Choose the account under Simplebooks → Payments → “Mark as paid”.', 'smart-wp-integrations' ) ] );
        }
        $prefix = get_option( 'swi_simplebooks_prefix', 'SB' );
        $r = self::proxy( 'POST', 'payment', [
            'invoice_id' => (int) $order->get_meta( '_swi_simplebooks_invoice_id' ),
            'number'     => (string) ( $order->get_meta( '_swi_simplebooks_invoice_no' ) ?: $prefix . $order->get_id() ),
            'account_id' => $account_id,
            'date'       => $order->get_date_paid() ? $order->get_date_paid()->date( 'Y-m-d' ) : current_time( 'Y-m-d' ),
        ] );
        if ( ! $r['ok'] ) {
            wp_send_json_error( [ 'error' => $r['error'] ] );
        }
        $msg = (string) ( $r['data']['message'] ?? __( 'Payment registered.', 'smart-wp-integrations' ) );
        if ( empty( $r['data']['already_paid'] ) ) {
            $order->update_meta_data( '_swi_simplebooks_payment_sent', current_time( 'mysql' ) );
            $order->save();
            $order->add_order_note( 'Simplebooks: ' . $msg );
        }
        wp_send_json_success( [ 'message' => $msg ] );
    }

    /** Tellimuse kasti lisanupud: arve PDF, kreeditarve (kui on krediteerimata refund). */
    public function metabox_buttons( array $buttons, \WC_Order $order ): array {
        array_unshift( $buttons, [ 'swi_sb_invoice_status', __( 'Check SimplBooks status', 'smart-wp-integrations' ), '' ] );
        $buttons[] = [ 'swi_sb_get_pdf', __( 'Download invoice PDF', 'smart-wp-integrations' ), 'pdf' ];
        foreach ( $order->get_refunds() as $refund ) {
            if ( ! $refund->get_meta( '_swi_simplebooks_credit_sent' ) ) {
                $buttons[] = [ 'swi_sb_create_credit', __( 'Create credit invoice (refund #', 'smart-wp-integrations' ) . $refund->get_id() . ')', 'confirm' ];
                break;
            }
        }
        $buttons[] = [ 'swi_sb_delete_invoice', __( 'Delete SimplBooks invoice', 'smart-wp-integrations' ), 'danger' ];
        return $buttons;
    }

    /**
     * Kreeditarve payload WooCommerce'i refundist: refundi read negatiivse kogusega (hind positiivne),
     * ainult summaga refund → read algse tellimuse KM määrade kaupa proportsionaalselt.
     * Arve number: <algne arve>-C<refundi ID>, credit_for = algse arve number.
     */
    public function build_credit_payload( \WC_Order $order, \WC_Order_Refund $refund ): ?array {
        $base = $this->build_payload( $order, true );
        if ( ! $base ) {
            return null;
        }
        $reason = trim( (string) $refund->get_reason() );
        $items  = [];
        $add    = function ( string $code, string $name, float $qty, float $net, float $tax, float $rate, string $kind ) use ( &$items ) {
            if ( $net == 0.0 ) return;
            // Kogus alati negatiivne, hind positiivne (summaga rida: -1 × summa)
            $qty     = $qty == 0.0 ? -1.0 : -abs( $qty );
            $items[] = [
                'article_id'     => $code,
                'name'           => $name,
                'unit'           => 'tk',
                'amount'         => $qty,
                'price_per_unit' => round( abs( $net ) / abs( $qty ), 4 ),
                'vat'            => $rate,
                'kind'           => $kind,
            ];
        };

        // Refundi rea KM: kui refundi real KM 0, aga algsel tellimuse real oli KM (refundivormis täideti ainult
        // summa lahter), on refundi summa koos KM-iga → jagame algse rea määra järgi neto + KM
        $line = function ( \WC_Order_Item $item ) use ( $order ): array {
            $net  = (float) $item->get_total();
            $tax  = (float) $item->get_total_tax();
            $rate = self::line_vat_rate( $item, $net, $tax );
            if ( abs( $tax ) < 0.005 && $rate == 0.0 ) {
                $orig = $order->get_item( (int) $item->get_meta( '_refunded_item_id' ) );
                if ( $orig ) {
                    $orig_rate = self::line_vat_rate( $orig, (float) $orig->get_total(), (float) $orig->get_total_tax() );
                    if ( $orig_rate > 0 ) {
                        $net  = round( $net / ( 1 + $orig_rate / 100 ), 4 );
                        $rate = $orig_rate;
                    }
                }
            }
            return [ $net, $rate == 0.0 ? 0.0 : $rate ]; // -0 → 0
        };
        foreach ( $refund->get_items() as $item ) {
            /** @var \WC_Order_Item_Product $item */
            [ $net, $rate ] = $line( $item );
            $add( self::article_code( $item->get_product(), $item ), $item->get_name(), (float) $item->get_quantity(), $net, 0, $rate, 'goods' );
        }
        foreach ( $refund->get_items( 'shipping' ) as $ship ) {
            [ $net, $rate ] = $line( $ship );
            $add( 'TRANSPORT', $ship->get_name() ?: 'Transport', 0, $net, 0, $rate, 'service' );
        }
        foreach ( $refund->get_items( 'fee' ) as $fee ) {
            [ $net, $rate ] = $line( $fee );
            $add( 'FEE', $fee->get_name() ?: 'Tasu', 0, $net, 0, $rate, 'service' );
        }

        $gross = round( abs( (float) $refund->get_amount() ), 2 );
        if ( empty( $items ) ) {
            // Ainult summaga refund: jaga algse arve ridade KM määrade kaupa (neto osakaal)
            if ( $gross <= 0 ) {
                $this->last_build_error = __( 'The refund amount is 0.', 'smart-wp-integrations' );
                return null;
            }
            $by_rate = [];
            foreach ( $base['items'] as $it ) {
                $r = (string) $it['vat'];
                $by_rate[ $r ] = ( $by_rate[ $r ] ?? 0 ) + $it['amount'] * $it['price_per_unit'];
            }
            $order_gross = (float) $order->get_total();
            $share       = $order_gross > 0 ? $gross / $order_gross : 0;
            foreach ( $by_rate as $r => $net ) {
                $add( 'REFUND', 'Tagastus' . ( $reason !== '' ? ': ' . $reason : '' ), -1, -round( $net * $share, 2 ), 0, (float) $r, 'service' );
            }
        }
        if ( empty( $items ) ) {
            $this->last_build_error = __( 'The refund has no lines to credit.', 'smart-wp-integrations' );
            return null;
        }

        // Sendi-ümardus, et kreeditarve kogusumma = refundi summa
        $calc = 0.0;
        foreach ( $items as $it ) {
            $line  = round( $it['amount'] * $it['price_per_unit'], 2 );
            $calc += $line + round( $line * $it['vat'] / 100, 2 );
        }
        $rounding = round( -$gross - $calc, 2 );
        if ( abs( $rounding ) > self::MAX_ROUNDING ) {
            $this->last_build_error = sprintf( __( 'The credit invoice line total (%s) does not match the refund amount (%s).', 'smart-wp-integrations' ), number_format( -$calc, 2, ',', '' ), number_format( $gross, 2, ',', '' ) );
            return null;
        }

        $date = $refund->get_date_created() ? $refund->get_date_created()->date( 'Y-m-d' ) : current_time( 'Y-m-d' );
        return array_merge( $base, [
            'number'     => $base['number'] . '-C' . $refund->get_id(),
            'credit_for' => $base['number'],
            'date'       => $date,
            'due'        => $date,
            'total'      => -$gross,
            'total_tax'  => -abs( (float) $refund->get_total_tax() ),
            'rounding'   => $rounding,
            'items'      => $items,
            'payment'    => null,
        ] );
    }

    /** Arve PDF vaheserverist: ['content' => binaar, 'filename' => ...] või ['error' => ...]. */
    private function fetch_pdf( \WC_Order $order ): array {
        $prefix = get_option( 'swi_simplebooks_prefix', 'SB' );
        $number = (string) ( $order->get_meta( '_swi_simplebooks_invoice_no' ) ?: $prefix . $order->get_id() );
        $r = self::proxy( 'GET', 'invoice/pdf', array_filter( [
            'invoice_id' => (int) $order->get_meta( '_swi_simplebooks_invoice_id' ) ?: null,
            'number'     => $number,
        ] ), 45 );
        if ( ! $r['ok'] ) {
            return [ 'error' => $r['error'] ];
        }
        $content = base64_decode( (string) ( $r['data']['pdf_base64'] ?? '' ), true );
        if ( ! $content ) {
            return [ 'error' => __( 'SimplBooks did not return a PDF.', 'smart-wp-integrations' ) ];
        }
        return [ 'content' => $content, 'filename' => sanitize_file_name( (string) ( $r['data']['filename'] ?? '' ) ) ?: sanitize_file_name( __( 'invoice', 'smart-wp-integrations' ) ) . '-' . $number . '.pdf' ];
    }

    /** AJAX: "Laadi arve PDF" tellimuse kastis. */
    public function handle_get_pdf(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }
        $order = wc_get_order( (int) ( $_POST['order_id'] ?? 0 ) );
        if ( ! $order || ! $order->get_meta( '_swi_sent_simplebooks' ) ) {
            wp_send_json_error( [ 'error' => __( 'The invoice has not been sent to SimplBooks.', 'smart-wp-integrations' ) ] );
        }
        $pdf = $this->fetch_pdf( $order );
        if ( isset( $pdf['error'] ) ) {
            wp_send_json_error( [ 'error' => $pdf['error'] ] );
        }
        wp_send_json_success( [ 'pdf_base64' => base64_encode( $pdf['content'] ), 'filename' => $pdf['filename'] ] );
    }

    /**
     * Lisab SimplBooksi arve PDF-i kliendi "tellimus täidetud" e-kirjale (kui seade sees).
     * Kui arvet pole veel saadetud, saadetakse see enne e-kirja.
     */
    public function attach_pdf( $attachments, $email_id, $order, $email = null ) {
        if ( $email_id !== 'customer_completed_order' || ! ( $order instanceof \WC_Order ) ) {
            return $attachments;
        }
        if ( get_option( 'swi_sb_pdf_email' ) !== 'yes' || get_option( 'swi_simplebooks_enable' ) !== 'yes' ) {
            return $attachments;
        }
        if ( ! $order->get_meta( '_swi_sent_simplebooks' ) ) {
            $this->auto_send_order( $order->get_id() );
            $order = wc_get_order( $order->get_id() );
            if ( ! $order || ! $order->get_meta( '_swi_sent_simplebooks' ) ) {
                return $attachments;
            }
        }
        $pdf = $this->fetch_pdf( $order );
        if ( isset( $pdf['error'] ) ) {
            $order->add_order_note( __( 'Simplebooks: could not attach the invoice PDF to the email — ', 'smart-wp-integrations' ) . $pdf['error'] );
            return $attachments;
        }
        $dir = trailingslashit( get_temp_dir() ) . 'swi-sb-' . wp_generate_password( 12, false );
        $path = $dir . '/' . $pdf['filename'];
        if ( ! wp_mkdir_p( $dir ) || file_put_contents( $path, $pdf['content'] ) === false ) {
            return $attachments;
        }
        register_shutdown_function( static function () use ( $path, $dir ) {
            @unlink( $path );
            @rmdir( $dir );
        } );
        $attachments   = (array) $attachments;
        $attachments[] = $path;
        return $attachments;
    }

    public function add_bulk_action( $actions ) {
        if ( get_option( 'swi_simplebooks_enable' ) === 'yes' ) {
            $actions['swi_sb_send'] = __( 'Send to Simplebooks', 'smart-wp-integrations' );
        }
        return $actions;
    }

    /**
     * Massiline saatmine tellimuste nimekirjast: juba saadetud jäetakse vahele (topeltkaitse),
     * põhjused tellimuse märkustesse ja admin-teatesse (record_failure / fail_build).
     */
    public function handle_list_bulk_action( $redirect_url, $action, $ids ) {
        if ( $action !== 'swi_sb_send' || ! current_user_can( 'manage_woocommerce' ) ) {
            return $redirect_url;
        }
        $ok = $fail = $skip = 0;
        foreach ( array_map( 'absint', (array) $ids ) as $order_id ) {
            $order = wc_get_order( $order_id );
            if ( ! $order ) continue;
            if ( $order->get_meta( '_swi_sent_simplebooks' ) ) { $skip++; continue; }

            $payload = $this->build_payload( $order );
            if ( ! $payload ) { $fail++; continue; } // põhjus tellimuse märkuses (fail_build)

            $res = LocalApiClient::sendEncryptedOrder( $payload, 'simplebooks' );
            if ( in_array( $res['status'] ?? '', [ 'ok', 'queued' ], true ) ) {
                self::record_success( $order, $res, $payload, __( 'bulk send', 'smart-wp-integrations' ) );
                $ok++;
            } else {
                self::record_failure( $order, $res, __( 'bulk send', 'smart-wp-integrations' ) );
                $fail++;
            }
            usleep( 300000 ); // SimplBooksi limiit 60 päringut minutis
        }
        return add_query_arg( [ 'swi_sb_bulk' => $ok . '-' . $fail . '-' . $skip ], $redirect_url );
    }

    public function show_list_bulk_notice(): void {
        if ( empty( $_GET['swi_sb_bulk'] ) ) {
            return;
        }
        $parts = array_map( 'absint', explode( '-', sanitize_text_field( wp_unslash( $_GET['swi_sb_bulk'] ) ) ) );
        [ $ok, $fail, $skip ] = array_pad( $parts, 3, 0 );
        printf(
            '<div class="notice %s is-dismissible"><p>' . esc_html__( 'Simplebooks: sent %d, failed %d, already sent %d.%s', 'smart-wp-integrations' ) . '</p></div>',
            esc_attr( $fail ? 'notice-warning' : 'notice-success' ), $ok, $fail, $skip,
            $fail ? __( ' You\'ll find the reasons in the order notes.', 'smart-wp-integrations' ) : ''
        );
    }

    /** Arve number/ID päringuteks. */
    private static function invoice_ref( \WC_Order $order ): array {
        $prefix = get_option( 'swi_simplebooks_prefix', 'SB' );
        return array_filter( [
            'invoice_id' => (int) $order->get_meta( '_swi_simplebooks_invoice_id' ) ?: null,
            'number'     => (string) ( $order->get_meta( '_swi_simplebooks_invoice_no' ) ?: $prefix . $order->get_id() ),
        ] );
    }

    /** AJAX: "Vaata SimplBooksi staatust" — ainult lugemine. */
    public function handle_invoice_status(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        $order = wc_get_order( (int) ( $_POST['order_id'] ?? 0 ) );
        if ( ! $order ) wp_send_json_error( [ 'error' => __( 'Order not found.', 'smart-wp-integrations' ) ] );
        $r = self::proxy( 'GET', 'invoice/status', self::invoice_ref( $order ) );
        if ( ! $r['ok'] ) wp_send_json_error( [ 'error' => $r['error'] ] );
        $d     = $r['data'];
        $money = fn( $v ) => number_format( (float) $v, 2, ',', ' ' ) . ' €';
        $state = $d['paid_date'] ? __( '✓ Paid ', 'smart-wp-integrations' ) . date_i18n( 'd.m.Y', strtotime( $d['paid_date'] ) )
            : ( (float) $d['remnant'] < 0 ? __( 'Credit invoice, not refunded ', 'smart-wp-integrations' ) . $money( abs( $d['remnant'] ) ) : __( 'Unpaid, balance ', 'smart-wp-integrations' ) . $money( $d['remnant'] ) );
        wp_send_json_success( [ 'message' => __( 'Invoice ', 'smart-wp-integrations' ) . $d['number'] . ' · ' . $money( $d['total'] ) . ' · ' . $state ] );
    }

    /** AJAX: "Kustuta SimplBooksi arve" — tellimus märgitakse, et seda automaatselt uuesti ei saadetaks. */
    public function handle_delete_invoice(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        $order = wc_get_order( (int) ( $_POST['order_id'] ?? 0 ) );
        if ( ! $order || ! $order->get_meta( '_swi_sent_simplebooks' ) ) wp_send_json_error( [ 'error' => __( 'The invoice has not been sent to SimplBooks.', 'smart-wp-integrations' ) ] );
        $ref = self::invoice_ref( $order );
        $r   = self::proxy( 'POST', 'invoice/delete', $ref );
        if ( ! $r['ok'] ) wp_send_json_error( [ 'error' => $r['error'] ] );
        foreach ( [ '_swi_sent_simplebooks', '_swi_simplebooks_invoice_id', '_swi_simplebooks_payment_sent', '_swi_simplebooks_retry', '_swi_simplebooks_retry_count' ] as $k ) {
            $order->delete_meta_data( $k );
        }
        $order->update_meta_data( '_swi_simplebooks_deleted', current_time( 'mysql' ) );
        $order->save();
        $msg = __( 'Invoice ', 'smart-wp-integrations' ) . $ref['number'] . __( ' deleted from SimplBooks. It will not be resent automatically — if needed, “Send” creates a new one with the same number.', 'smart-wp-integrations' );
        $order->add_order_note( 'Simplebooks: ' . $msg );
        swi_sb_log_send_history( $order->get_id(), 'ok', __( 'Deleted: ', 'smart-wp-integrations' ) . $ref['number'] );
        wp_send_json_success( [ 'message' => $msg ] );
    }

    /** AJAX: laadib SimplBooksi müügi KM tüübid vahemällu (Riigid paneel). */
    public function handle_load_vat_types(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        $r = self::proxy( 'GET', 'vat-types' );
        if ( ! $r['ok'] ) wp_send_json_error( [ 'error' => $r['error'] ] );
        $list = [];
        foreach ( (array) ( $r['data']['vat_types'] ?? [] ) as $t ) {
            if ( ! empty( $t['id'] ) ) $list[ (int) $t['id'] ] = (string) $t['name'];
        }
        update_option( 'swi_sb_vat_types_cache', $list, false );
        wp_send_json_success( [ 'count' => count( $list ) ] );
    }

    /** Tootelehe väli "SimplBooksi ladu" (Inventory). */
    public function render_product_warehouse_field(): void {
        global $product_object;
        $wh = (array) get_option( 'swi_sb_warehouses_cache', [] );
        if ( ! $wh ) return;
        $options = [ '' => __( '— category / default warehouse —', 'smart-wp-integrations' ) ] + array_map( 'strval', $wh );
        $value   = $product_object ? (string) $product_object->get_meta( '_swi_sb_warehouse_id' ) : '';
        woocommerce_wp_select( [
            'id'          => '_swi_sb_warehouse_id',
            'label'       => __( 'SimplBooks warehouse', 'smart-wp-integrations' ),
            'options'     => $options,
            'value'       => $value,
            'desc_tip'    => true,
            'description' => __( 'Warehouse for stock item invoice lines and stock sync. Empty = category or default warehouse (Simplebooks → Warehouses).', 'smart-wp-integrations' ),
        ] );
    }

    public function save_product_warehouse_field( $product ): void {
        if ( ! isset( $_POST['_swi_sb_warehouse_id'] ) ) return;
        $wid = absint( $_POST['_swi_sb_warehouse_id'] );
        if ( $wid ) {
            $product->update_meta_data( '_swi_sb_warehouse_id', $wid );
        } else {
            $product->delete_meta_data( '_swi_sb_warehouse_id' );
        }
    }

    /** AJAX: laadib SimplBooksi laod vahemällu (Laod paneel). */
    public function handle_load_warehouses(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }
        $r = self::proxy( 'GET', 'warehouses' );
        if ( ! $r['ok'] ) {
            wp_send_json_error( [ 'error' => $r['error'] ] );
        }
        $list = [];
        foreach ( (array) ( $r['data']['warehouses'] ?? [] ) as $w ) {
            if ( ! empty( $w['id'] ) ) $list[ (int) $w['id'] ] = (string) $w['name'];
        }
        update_option( 'swi_sb_warehouses_cache', $list, false );
        wp_send_json_success( [ 'count' => count( $list ) ] );
    }

    /** AJAX: "Sünkroniseeri laoseis kohe". */
    public function handle_sync_stock(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }
        $res = $this->sync_stock();
        if ( ! empty( $res['error'] ) ) {
            wp_send_json_error( [ 'error' => $res['error'] ] );
        }
        wp_send_json_success( $res );
    }

    /**
     * Uuendab WooCommerce'i laoseisu SimplBooksi valitud lao järgi: toote SKU = SimplBooksi artikli kood,
     * ainult laoarvestusega ("Manage stock") tooted. Negatiivne laoseis → 0. Koodi, mida laos pole, ei puutu.
     */
    public function sync_stock(): array {
        $updated = $checked = 0;
        $stocks  = [];   // ladu => [kood => kogus]
        $products = wc_get_products( [ 'limit' => -1, 'type' => [ 'simple', 'variation' ], 'return' => 'objects' ] );
        foreach ( $products as $product ) {
            $sku = trim( (string) $product->get_sku() );
            if ( ! $product->managing_stock() || $sku === '' ) continue;
            // Iga toode oma laost (toode → kategooria → vaikeladu)
            $wid = self::resolve_warehouse( $product );
            if ( ! $wid ) continue;
            if ( ! isset( $stocks[ $wid ] ) ) {
                $r = self::proxy( 'GET', 'stock', [ 'warehouse_id' => $wid ], 60 );
                if ( ! $r['ok'] ) {
                    update_option( 'swi_sb_stock_last_sync', current_time( 'mysql' ) . __( ' — error: ', 'smart-wp-integrations' ) . $r['error'], false );
                    return [ 'updated' => $updated, 'checked' => $checked, 'error' => $r['error'] ];
                }
                $stocks[ $wid ] = (array) ( $r['data']['stock'] ?? [] );
            }
            $stock = $stocks[ $wid ];
            if ( ! array_key_exists( $sku, $stock ) ) continue;
            $checked++;
            $qty = max( 0, (int) floor( (float) $stock[ $sku ] ) );
            if ( (int) $product->get_stock_quantity() !== $qty ) {
                wc_update_product_stock( $product, $qty, 'set' );
                $updated++;
            }
        }
        if ( ! $stocks && ! (int) get_option( 'swi_sb_warehouse_id', 0 ) ) {
            return [ 'updated' => 0, 'checked' => 0, 'error' => __( 'No warehouse selected — Simplebooks → Warehouses.', 'smart-wp-integrations' ) ];
        }
        $in_wh = array_sum( array_map( 'count', $stocks ) );
        update_option( 'swi_sb_stock_last_sync', current_time( 'mysql' ) . ' — ' . sprintf( __( '%1$d warehouses, %2$d items in stock, checked %3$d, updated %4$d', 'smart-wp-integrations' ), count( $stocks ), $in_wh, $checked, $updated ), false );
        return [ 'updated' => $updated, 'checked' => $checked, 'in_warehouse' => $in_wh, 'error' => null ];
    }

    /** AJAX: "Loo kreeditarve" — viimasest krediteerimata refundist. */
    public function handle_create_credit(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }
        $order = wc_get_order( (int) ( $_POST['order_id'] ?? 0 ) );
        if ( ! $order ) wp_send_json_error( [ 'error' => __( 'Order not found.', 'smart-wp-integrations' ) ] );
        if ( ! $order->get_meta( '_swi_sent_simplebooks' ) ) {
            wp_send_json_error( [ 'error' => __( 'The original invoice has not been sent to SimplBooks yet.', 'smart-wp-integrations' ) ] );
        }
        $refund = null;
        foreach ( array_reverse( $order->get_refunds() ) as $candidate ) {
            if ( ! $candidate->get_meta( '_swi_simplebooks_credit_sent' ) ) { $refund = $candidate; break; }
        }
        if ( ! $refund ) wp_send_json_error( [ 'error' => __( 'No uncredited refunds found.', 'smart-wp-integrations' ) ] );

        $payload = $this->build_credit_payload( $order, $refund );
        if ( ! $payload ) wp_send_json_error( [ 'error' => $this->last_build_error ?: __( 'Failed to build the credit invoice.', 'smart-wp-integrations' ) ] );

        $res = LocalApiClient::sendEncryptedOrder( $payload, 'simplebooks' );
        if ( in_array( $res['status'] ?? '', [ 'ok', 'queued' ], true ) ) {
            $refund->update_meta_data( '_swi_simplebooks_credit_sent', current_time( 'mysql' ) );
            $refund->update_meta_data( '_swi_simplebooks_credit_no', $payload['number'] );
            $refund->save();
            $existed_msg = (string) ( $res['response']['result']['message'] ?? '' );
            $existed     = str_contains( $existed_msg, 'juba olemas' ) || str_contains( $existed_msg, 'already exists' );
            $order->add_order_note( __( 'Simplebooks: credit invoice ', 'smart-wp-integrations' ) . $payload['number'] . ( $existed ? __( ' already existed in SimplBooks.', 'smart-wp-integrations' ) : __( ' created.', 'smart-wp-integrations' ) ) );
            swi_sb_log_send_history( $order->get_id(), 'ok', __( 'Credit invoice ', 'smart-wp-integrations' ) . $payload['number'] );
            wp_send_json_success( [ 'message' => __( 'Credit invoice ', 'smart-wp-integrations' ) . $payload['number'] . ( $existed ? __( ' already existed.', 'smart-wp-integrations' ) : __( ' created.', 'smart-wp-integrations' ) ) ] );
        }
        $msg = self::humanize_error( $res );
        $order->add_order_note( __( 'Simplebooks: credit invoice ', 'smart-wp-integrations' ) . $payload['number'] . __( ' creation failed — ', 'smart-wp-integrations' ) . $msg );
        swi_sb_log_send_history( $order->get_id(), 'error', __( 'Credit invoice ', 'smart-wp-integrations' ) . $payload['number'] . ': ' . $msg );
        wp_send_json_error( [ 'error' => $msg ] );
    }

    /**
     * Teisendab vaheserveri/SimplBooksi vastuse loetavaks veateateks. Vaheserver saadab juba
     * eestikeelse teate (result.message); võrguvead ja ngroki HTML-vastused lühendatakse.
     */
    public static function humanize_error( array $res ): string {
        $msg = (string) ( $res['response']['result']['message'] ?? '' );
        if ( $msg === '' ) {
            $msg = (string) ( $res['response']['message'] ?? $res['message'] ?? '' );
        }
        if ( $msg === 'Handler returned failure' ) {
            $msg = '';
        }
        $transient = self::transient_summary( $res );
        if ( $transient !== null && empty( $res['response']['result'] ) ) {
            return $transient . __( ' — will be retried automatically.', 'smart-wp-integrations' );
        }
        if ( $msg === '' ) {
            // Vanema vaheserveri vastus: ainult SimplBooksi HTTP staatus
            $sb = (int) ( $res['response']['result']['status'] ?? 0 );
            if ( $sb === 401 || $sb === 403 ) $msg = __( 'The SimplBooks API token is wrong or expired, or the API user lacks permissions.', 'smart-wp-integrations' );
            elseif ( $sb === 404 )            $msg = __( 'The SimplBooks account ID (URL hash) is wrong or the account/API user has been deleted.', 'smart-wp-integrations' );
        }
        return $msg !== '' ? $msg : __( 'Unknown error sending to SimplBooks (HTTP ', 'smart-wp-integrations' ) . ( $res['http_code'] ?? '?' ) . ').';
    }

    /** Ajutise vea lühikirjeldus (vaheserver maas, timeout, SimplBooksi 5xx/429) või null püsiva vea korral. */
    public static function transient_summary( array $res ): ?string {
        $result = $res['response']['result'] ?? null;
        if ( is_array( $result ) ) {
            return ! empty( $result['transient'] ) ? __( 'SimplBooks temporarily unavailable', 'smart-wp-integrations' ) : null;
        }
        $code = (int) ( $res['http_code'] ?? 0 );
        $text = (string) ( $res['message'] ?? '' ) . ' ' . (string) ( $res['raw'] ?? '' );
        if ( $code >= 500 && empty( $res['response'] ) ) {
            return __( 'The proxy server is not responding (HTTP ', 'smart-wp-integrations' ) . $code . ')';
        }
        foreach ( [ 'cURL error', 'timed out', 'Connection refused', 'Could not resolve', 'Failed to connect', 'ERR_NGROK', 'vigane JSON', 'invalid JSON' ] as $needle ) {
            if ( stripos( $text, $needle ) !== false ) {
                return __( 'Cannot connect to the proxy server', 'smart-wp-integrations' );
            }
        }
        return null;
    }

    /** Saatmine õnnestus: märgid, arve number ja SimplBooksi arve ID tellimusele + märkus ja ajalugu. */
    public static function record_success( \WC_Order $order, array $res, array $payload, string $how ): void {
        $result = $res['response']['result'] ?? [];
        $order->update_meta_data( '_swi_sent_simplebooks', current_time( 'mysql' ) );
        $order->update_meta_data( '_swi_simplebooks_invoice_no', (string) ( $result['number'] ?? $payload['number'] ?? '' ) );
        if ( ! empty( $result['invoice_id'] ) ) {
            $order->update_meta_data( '_swi_simplebooks_invoice_id', (int) $result['invoice_id'] );
        }
        foreach ( [ '_swi_simplebooks_send_error', '_swi_simplebooks_build_error', '_swi_simplebooks_retry', '_swi_simplebooks_retry_count', '_swi_simplebooks_deleted', '_swi_simplebooks_notified' ] as $k ) {
            $order->delete_meta_data( $k );
        }
        $order->save();
        $note = (string) ( $result['message'] ?? '' );
        $order->add_order_note( __( 'Simplebooks: invoice ', 'smart-wp-integrations' ) . ( $payload['number'] ?? '' ) . __( ' sent (', 'smart-wp-integrations' ) . $how . ')' . ( str_contains( $note, 'juba olemas' ) ? __( ' — already existed in SimplBooks', 'smart-wp-integrations' ) : '' ) . '.' );
        swi_sb_log_send_history( $order->get_id(), 'ok', $how . ': ' . ( $payload['number'] ?? '' ) );

        // Laekumine (makstud tellimus) — arve on igal juhul loodud, makse viga ainult märkusesse
        if ( ! empty( $result['payment'] ) ) {
            if ( ! empty( $result['payment']['success'] ) ) {
                $order->update_meta_data( '_swi_simplebooks_payment_sent', current_time( 'mysql' ) );
                $order->save();
                $order->add_order_note( 'Simplebooks: ' . ( $result['payment']['message'] ?? __( 'payment registered.', 'smart-wp-integrations' ) ) );
            } else {
                $order->add_order_note( __( 'Simplebooks: invoice created, but the payment could not be registered — ', 'smart-wp-integrations' ) . ( $result['payment']['message'] ?? '' ) . __( ' Use “Mark as paid in SimplBooks” in the order box.', 'smart-wp-integrations' ) );
            }
        }
    }

    /**
     * Saatmine ebaõnnestus: ajutine viga → korduskatse (kuni 3), püsiv viga → kohe veateade (admin-teade),
     * sest sama andmetega uuesti proovimine ei aita. Tagastab loetava teate.
     */
    public static function record_failure( \WC_Order $order, array $res, string $how ): string {
        $msg       = self::humanize_error( $res );
        $transient = self::transient_summary( $res ) !== null;
        $count     = (int) $order->get_meta( '_swi_simplebooks_retry_count' );
        if ( $transient && $count < 3 ) {
            $order->update_meta_data( '_swi_simplebooks_retry', '1' );
            $order->update_meta_data( '_swi_simplebooks_retry_count', $count + 1 );
            $order->delete_meta_data( '_swi_simplebooks_send_error' );
        } else {
            $order->delete_meta_data( '_swi_simplebooks_retry' );
            $order->delete_meta_data( '_swi_simplebooks_retry_count' );
            $order->update_meta_data( '_swi_simplebooks_send_error', mb_substr( $msg, 0, 300 ) );
            $notify = true;
        }
        $order->save();
        if ( ! empty( $notify ) ) {
            self::notify_failure( $order, $msg );
        }
        $order->add_order_note( __( 'Simplebooks: sending failed (', 'smart-wp-integrations' ) . $how . ( $transient ? __( ', attempt ', 'smart-wp-integrations' ) . ( $count + 1 ) : '' ) . ') — ' . $msg );
        swi_sb_log_send_history( $order->get_id(), 'error', $how . ': ' . $msg );
        return $msg;
    }
}

// Välja/sisse lülitamise jälgija registreeritakse alati: klassi objekt luuakse ainult siis, kui Simplebooks
// on lehe laadimisel sees — sisse lülitamise salvestusel poleks konstruktori hook'i veel olemas.
add_action( 'update_option_swi_simplebooks_enable', [ 'SWI_Simplebooks_Create_Invoices', 'on_enable_toggled' ], 10, 2 );
