<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Logi Smart Accounts saatmiskatse ajalukku.
 */
function swi_sa_log_send_history( int $order_id, string $status, string $message ): void {
    $history = get_option( 'swi_sa_send_history', [] );
    if ( ! is_array( $history ) ) {
        $history = [];
    }
    array_unshift( $history, [
        'time'     => current_time( 'Y-m-d H:i:s' ),
        'order_id' => $order_id,
        'status'   => $status,
        'message'  => $message,
    ] );
    update_option( 'swi_sa_send_history', array_slice( $history, 0, 50 ) );
}

/**
 * Smart Accounts arve loomine ja haldus WooCommerce orderist.
 */
class SWI_SmartAccounts_Create_Invoices {

    private static ?SWI_SmartAccounts_Create_Invoices $instance = null;

    /** Ühine objekt: hookid konstruktoris, teist objekti luua ei tohi (hookid topelt). */
    public static function instance(): self {
        if ( self::$instance === null ) self::$instance = new self();
        return self::$instance;
    }

    public function __construct() {
        $status = get_option( 'swi_smartaccounts_order_status', 'wc-completed' );
        $hook   = 'woocommerce_order_status_' . ( str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status );
        add_action( $hook, [ $this, 'auto_send_order' ], 20, 1 );

        add_action( 'wp_ajax_swi_sa_sync_check',    [ $this, 'handle_sync_check' ] );
        add_action( 'wp_ajax_swi_sa_sync_resend',   [ $this, 'handle_sync_resend' ] );
        add_action( 'wp_ajax_swi_sa_manual_send',   [ $this, 'handle_manual_send' ] );
        add_action( 'wp_ajax_swi_sa_clear_history',  [ $this, 'handle_clear_history' ] );
        add_action( 'wp_ajax_swi_sa_reset_sent',     [ $this, 'handle_reset_sent' ] );
        add_action( 'wp_ajax_swi_sa_reset_single',   [ $this, 'handle_reset_single' ] );
        add_action( 'wp_ajax_swi_sa_order_send',    [ $this, 'handle_order_send' ] );
        add_action( 'wp_ajax_swi_sa_get_pdf',       [ $this, 'handle_get_pdf' ] );
        add_action( 'wp_ajax_swi_sa_load_list',     [ $this, 'handle_load_list' ] );
        add_action( 'wp_ajax_swi_sa_connection_test', fn() => swi_ajax_connection_test( 'smartaccounts/test', 'swi_smartaccounts_license_key' ) );
        add_action( 'wp_ajax_swi_sa_mark_paid',     [ $this, 'handle_mark_paid' ] );
        add_action( 'wp_ajax_swi_sa_invoice_status', [ $this, 'handle_invoice_status' ] );
        add_action( 'wp_ajax_swi_sa_create_credit', [ $this, 'handle_create_credit' ] );
        add_action( 'wp_ajax_swi_sa_delete_invoice', [ $this, 'handle_delete_invoice' ] );
        add_action( 'wp_ajax_swi_sa_sync_stock',    [ $this, 'handle_sync_stock' ] );
        add_filter( 'swi_sa_metabox_buttons',       [ $this, 'metabox_buttons' ], 10, 2 );

        // Massiline toiming tellimuste nimekirjas
        add_filter( 'bulk_actions-edit-shop_order', [ $this, 'add_bulk_action' ] );
        add_filter( 'bulk_actions-woocommerce_page_wc-orders', [ $this, 'add_bulk_action' ] );
        add_filter( 'handle_bulk_actions-edit-shop_order', [ $this, 'handle_list_bulk_action' ], 10, 3 );
        add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', [ $this, 'handle_list_bulk_action' ], 10, 3 );
        add_action( 'admin_notices', [ $this, 'show_list_bulk_notice' ] );

        // Saatmata tellimuste kontroll ja laoseisu sünk (ajastus: swi_ensure_background_jobs())
        add_action( 'swi_sa_cron_send', [ $this, 'cron_send_orders' ] );
        add_action( 'swi_sa_stock_cron', [ $this, 'sync_stock' ] );
        add_action( 'admin_notices', [ $this, 'show_paused_notice' ] );
        add_action( 'admin_init', [ $this, 'dismiss_paused_notice' ] );

        // Registrikood/KMKR kassas: ühine SWI_Company_Fields („Olen ettevõte“)

        // Kolumn on kombineeritud — vt class-swi-order-column.php

        // meta-box on kombineeritud — vt class-swi-order-metabox.php
        add_action( 'admin_notices',  [ $this, 'show_stuck_notice' ] );
    }

    /* ─── WC orders kolumn ─── */

    public function add_order_column( array $cols ): array {
        $new   = [];
        $added = false;
        foreach ( $cols as $key => $label ) {
            $new[ $key ] = $label;
            if ( $key === 'order_status' ) {
                $new['swi_smartaccounts'] = 'Smart Accounts';
                $added = true;
            }
        }
        if ( ! $added ) {
            $new['swi_smartaccounts'] = 'Smart Accounts';
        }
        return $new;
    }

    public function render_order_column( string $column, $order_or_id ): void {
        if ( $column !== 'swi_smartaccounts' ) return;
        $order = is_a( $order_or_id, 'WC_Order' ) ? $order_or_id : wc_get_order( (int) $order_or_id );
        if ( ! $order ) return;
        $sent  = $order->get_meta( '_swi_sent_smartaccounts' );
        $retry = (int) $order->get_meta( '_swi_smartaccounts_retry_count' );
        $nonce = wp_create_nonce( 'swi_sa_order_send' );
        if ( $sent ) {
            $label = esc_attr( date( 'd.m.Y H:i', strtotime( $sent ) ) );
            echo '<span title="' . esc_attr__( 'Sent:', 'smart-wp-integrations' ) . ' ' . $label . '" style="color:#16a34a;font-size:13px;cursor:default;">✓ ' . date( 'd.m.y', strtotime( $sent ) ) . '</span>';
        } elseif ( $retry >= 3 ) {
            echo '<button class="button button-small swi-sa-col-send" data-id="' . esc_attr( $order->get_id() ) . '" data-nonce="' . $nonce . '" style="color:#dc2626;" title="' . esc_attr__( 'Failed — try again', 'smart-wp-integrations' ) . '">' . esc_html__( '↺ Send', 'smart-wp-integrations' ) . '</button>';
        } else {
            echo '<button class="button button-small swi-sa-col-send" data-id="' . esc_attr( $order->get_id() ) . '" data-nonce="' . $nonce . '">' . esc_html__( 'Send', 'smart-wp-integrations' ) . '</button>';
        }
    }

    public function render_col_send_script(): void {
        $screen = get_current_screen();
        if ( ! $screen || ! str_contains( $screen->id, 'order' ) ) return;
        ?>
        <script>
        jQuery(function($){
            $(document).on('click', '.swi-sa-col-send', function(){
                var btn = $(this), id = btn.data('id'), nonce = btn.data('nonce');
                btn.prop('disabled', true).text('...');
                $.post(ajaxurl, {action:'swi_sa_order_send', order_id:id, nonce:nonce}, function(r){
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
                'swi-sa-metabox',
                'Smart Accounts',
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

        $sent       = $order->get_meta( '_swi_sent_smartaccounts' );
        $retry      = (int) $order->get_meta( '_swi_smartaccounts_retry_count' );
        $retry_on   = $order->get_meta( '_swi_smartaccounts_retry' );
        $nonce      = wp_create_nonce( 'my_nonce' );
        $prefix     = get_option( 'swi_smartaccounts_prefix', 'SA' );
        $inv_no     = $order->get_meta( '_swi_sa_invoice_number' ) ?: $prefix . $order_id;
        ?>
        <div id="swi-sa-metabox-<?php echo $order_id; ?>" style="font-size:12.5px;line-height:1.6;">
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
        <?php if ( get_option( 'swi_smartaccounts_enable' ) === 'yes' ) : ?>
            <button type="button"
                    class="button button-small swi-sa-order-send-btn"
                    data-id="<?php echo $order_id; ?>"
                    data-nonce="<?php echo $nonce; ?>"
                    style="width:100%;margin-bottom:4px;">
                <?php echo $sent ? __( 'Send again', 'smart-wp-integrations' ) : __( 'Send to Smart Accounts', 'smart-wp-integrations' ); ?>
            </button>
            <?php if ( $sent ) : ?>
            <button type="button"
                    class="button button-small swi-sa-pdf-btn"
                    data-id="<?php echo $order_id; ?>"
                    data-nonce="<?php echo $nonce; ?>"
                    style="width:100%;margin-bottom:4px;">
                <?php esc_html_e( 'Download invoice PDF', 'smart-wp-integrations' ); ?>
            </button>
            <?php endif; ?>
            <span id="swi-sa-order-result-<?php echo $order_id; ?>" style="display:block;margin-top:4px;font-size:11.5px;"></span>
        <?php endif; ?>
        </div>
        <script>
        (function(){
            var btn = document.querySelector('.swi-sa-order-send-btn[data-id="<?php echo $order_id; ?>"]');
            if (btn) {
                btn.addEventListener('click', function(){
                    btn.disabled = true; btn.textContent = <?php echo wp_json_encode( __( 'Sending...', 'smart-wp-integrations' ) ); ?>;
                    var res = document.getElementById('swi-sa-order-result-<?php echo $order_id; ?>');
                    jQuery.post(ajaxurl, {
                        action: 'swi_sa_order_send',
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
            }
            var pdfBtn = document.querySelector('.swi-sa-pdf-btn[data-id="<?php echo $order_id; ?>"]');
            if (pdfBtn) {
                pdfBtn.addEventListener('click', function(){
                    pdfBtn.disabled = true; pdfBtn.textContent = <?php echo wp_json_encode( __( 'Loading...', 'smart-wp-integrations' ) ); ?>;
                    var res = document.getElementById('swi-sa-order-result-<?php echo $order_id; ?>');
                    jQuery.post(ajaxurl, {
                        action: 'swi_sa_get_pdf',
                        security: pdfBtn.dataset.nonce,
                        order_id: pdfBtn.dataset.id
                    }, function(r){
                        pdfBtn.disabled = false; pdfBtn.textContent = <?php echo wp_json_encode( __( 'Download invoice PDF', 'smart-wp-integrations' ) ); ?>;
                        if (r.success && r.data.pdf_base64) {
                            var byteStr = atob(r.data.pdf_base64);
                            var arr = new Uint8Array(byteStr.length);
                            for (var i = 0; i < byteStr.length; i++) arr[i] = byteStr.charCodeAt(i);
                            var blob = new Blob([arr], {type:'application/pdf'});
                            var url = URL.createObjectURL(blob);
                            var a = document.createElement('a');
                            a.href = url; a.download = r.data.filename || <?php echo wp_json_encode( sanitize_file_name( __( 'invoice', 'smart-wp-integrations' ) ) . '.pdf' ); ?>;
                            document.body.appendChild(a); a.click();
                            document.body.removeChild(a); URL.revokeObjectURL(url);
                            res.innerHTML = '<span style="color:#16a34a">' + <?php echo wp_json_encode( __( '✓ PDF downloaded', 'smart-wp-integrations' ) ); ?> + '</span>';
                        } else {
                            res.innerHTML = '<span style="color:#dc2626">⚠ ' + ((r.data&&r.data.error)||<?php echo wp_json_encode( __( 'PDF error', 'smart-wp-integrations' ) ); ?>) + '</span>';
                        }
                    }).fail(function(){ pdfBtn.disabled=false; pdfBtn.textContent=<?php echo wp_json_encode( __( 'Download invoice PDF', 'smart-wp-integrations' ) ); ?>; res.textContent=<?php echo wp_json_encode( __( 'Connection lost.', 'smart-wp-integrations' ) ); ?>; });
                });
            }
        })();
        </script>
        <?php
    }

    /* ─── Admin notice: kinni jäänud orderid ─── */

    public function show_stuck_notice(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) ) return;
        if ( get_option( 'swi_smartaccounts_enable' ) !== 'yes' ) return;

        $stuck = wc_get_orders( [
            'type'       => 'shop_order',
            'limit'      => 5,
            'status'     => array_diff( array_keys( wc_get_order_statuses() ), [ 'wc-cancelled', 'wc-failed', 'wc-refunded', 'wc-checkout-draft' ] ),
            'meta_query' => [
                'relation' => 'AND',
                [ 'key' => '_swi_sent_smartaccounts', 'compare' => 'NOT EXISTS' ],
                [
                    'relation' => 'OR',
                    [ 'key' => '_swi_smartaccounts_send_error', 'compare' => 'EXISTS' ],
                    [ 'key' => '_swi_smartaccounts_build_error', 'compare' => 'EXISTS' ],
                    [ 'key' => '_swi_smartaccounts_retry_count', 'value' => 3, 'compare' => '>=', 'type' => 'NUMERIC' ],
                ],
            ],
        ] );
        if ( empty( $stuck ) ) return;

        $items = [];
        foreach ( $stuck as $o ) {
            $why = (string) ( $o->get_meta( '_swi_smartaccounts_build_error' ) ?: $o->get_meta( '_swi_smartaccounts_send_error' ) ?: __( 'Automatic retry failed 3 times.', 'smart-wp-integrations' ) );
            if ( mb_strlen( $why ) > 110 ) $why = mb_substr( $why, 0, 107 ) . '…';
            $items[] = '<li><a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . (int) $o->get_id() . '</a> — ' . esc_html( $why ) . '</li>';
        }
        $url = admin_url( 'admin.php?page=wc-settings&tab=smart_wp_integration' );
        echo '<div class="notice notice-error"><p><strong>Smart Accounts:</strong> ' . count( $stuck )
            . __( ' orders could not be sent. Fix the cause and send again (from the order box or ', 'smart-wp-integrations' )
            . '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Smart Accounts → Tools', 'smart-wp-integrations' ) . '</a>).</p>'
            . '<ul style="margin:0 0 8px 18px;list-style:disc;">' . implode( '', $items ) . '</ul></div>';
    }

    /* ─── Automaatne saatmine ─── */

    public function auto_send_order( int $order_id ): void {
        if ( get_option( 'swi_smartaccounts_enable' ) !== 'yes' ) return;

        $order = wc_get_order( $order_id );
        if ( ! $order ) return;

        if ( $order->get_meta( '_swi_sent_smartaccounts' ) ) return;
        if ( $order->get_meta( '_swi_smartaccounts_deleted' ) ) return; // kustutati teadlikult — ainult käsitsi

        $payload = $this->build_payload( $order );
        if ( ! $payload ) return;

        $res = LocalApiClient::sendEncryptedOrder( $payload, 'smartaccounts' );

        if ( isset( $res['status'] ) && in_array( $res['status'], [ 'ok', 'queued' ], true ) ) {
            self::record_success( $order, $res, $payload, __( 'automatic', 'smart-wp-integrations' ) );
        } else {
            self::record_failure( $order, $res, __( 'automatic', 'smart-wp-integrations' ) );
        }
    }

    /* ─── AJAX: meta-box "Saada" nupp ─── */

    public function handle_order_send(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }

        $order_id = (int) ( $_POST['order_id'] ?? 0 );
        $order    = $order_id ? wc_get_order( $order_id ) : null;
        if ( ! $order ) {
            wp_send_json_error( [ 'error' => __( 'Order not found.', 'smart-wp-integrations' ) ] );
        }

        $order->delete_meta_data( '_swi_sent_smartaccounts' );
        $order->delete_meta_data( '_swi_smartaccounts_retry' );
        $order->delete_meta_data( '_swi_smartaccounts_retry_count' );
        $order->save();

        $payload = $this->build_payload( $order );
        if ( ! $payload ) {
            wp_send_json_error( [ 'error' => $this->last_build_error ?: __( 'Failed to build the payload.', 'smart-wp-integrations' ) ] );
        }

        $res = LocalApiClient::sendEncryptedOrder( $payload, 'smartaccounts' );

        if ( isset( $res['status'] ) && in_array( $res['status'], [ 'ok', 'queued' ], true ) ) {
            self::record_success( $order, $res, $payload, __( 'from the order page', 'smart-wp-integrations' ) );
            wp_send_json_success( [ 'message' => __( 'Invoice ', 'smart-wp-integrations' ) . esc_html( $payload['number'] ) . __( ' sent.', 'smart-wp-integrations' ) ] );
        } else {
            wp_send_json_error( [ 'error' => self::record_failure( $order, $res, __( 'from the order page', 'smart-wp-integrations' ) ) ] );
        }
    }

    /* ─── AJAX: arve PDF allalaadimine ─── */

    public function handle_get_pdf(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }

        $order_id = absint( $_POST['order_id'] ?? 0 );
        $order    = $order_id ? wc_get_order( $order_id ) : null;
        if ( ! $order ) {
            wp_send_json_error( [ 'error' => __( 'Order not found.', 'smart-wp-integrations' ) ] );
        }

        $inv_no = $order->get_meta( '_swi_sa_invoice_number' );
        if ( ! $inv_no ) {
            $prefix = get_option( 'swi_smartaccounts_prefix', 'SA' );
            $inv_no = $prefix . $order_id;
        }

        $api_url = trailingslashit( LocalApiClient::get_base_url_public() );
        $lic_key = get_option( 'swi_smartaccounts_license_key', '' );

        if ( ! $api_url || ! filter_var( $api_url, FILTER_VALIDATE_URL ) || ! $lic_key ) {
            wp_send_json_error( [ 'error' => __( 'API URL or SA license is missing in settings.', 'smart-wp-integrations' ) ] );
        }

        $resp = wp_remote_get( $api_url . 'api/smartaccounts/invoice-pdf?invoiceNumber=' . rawurlencode( $inv_no ), [
            'headers' => [ 'X-License-Token' => $lic_key ],
            'timeout' => 20,
        ] );

        if ( is_wp_error( $resp ) ) {
            wp_send_json_error( [ 'error' => $resp->get_error_message() ] );
        }

        $code = wp_remote_retrieve_response_code( $resp );
        if ( $code !== 200 ) {
            wp_send_json_error( [ 'error' => __( 'SA PDF request returned HTTP ', 'smart-wp-integrations' ) . $code . '.' ] );
        }

        $body = wp_remote_retrieve_body( $resp );
        wp_send_json_success( [
            'pdf_base64' => base64_encode( $body ),
            'filename'   => sanitize_file_name( __( 'invoice', 'smart-wp-integrations' ) ) . '-' . sanitize_file_name( $inv_no ) . '.pdf',
        ] );
    }

    /* ─── AJAX: sünkroniseerimise kontroll ─── */

    public function handle_sync_check(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }

        $prefix  = get_option( 'swi_smartaccounts_prefix', 'SA' );
        $status  = get_option( 'swi_smartaccounts_order_status', 'wc-completed' );
        $api_url = LocalApiClient::get_base_url_public();
        $lic_key = (string) get_option( 'swi_smartaccounts_license_key', '' );
        $orders  = wc_get_orders( [ 'type' => 'shop_order', 'limit' => 100, 'status' => $status ] );

        // Küsi SA-st kõik tegelikult olemasolevad arvenumbrid
        $sa_numbers = [];
        $sa_check_ok = false;
        if ( $api_url && $lic_key ) {
            $resp = wp_remote_get( trailingslashit( $api_url ) . 'api/smartaccounts/invoice-numbers', [
                'headers' => [ 'X-License-Token' => $lic_key ],
                'timeout' => 20,
            ] );
            if ( ! is_wp_error( $resp ) && wp_remote_retrieve_response_code( $resp ) === 200 ) {
                $body = json_decode( wp_remote_retrieve_body( $resp ), true );
                if ( isset( $body['invoice_numbers'] ) ) {
                    $sa_numbers  = array_flip( $body['invoice_numbers'] );
                    $sa_check_ok = true;
                }
            }
        }

        $rows = [];
        foreach ( $orders as $order ) {
            $sent_at   = $order->get_meta( '_swi_sent_smartaccounts' );
            $sa_inv_no = $order->get_meta( '_swi_sa_invoice_number' );

            // Kui SA kontroll õnnestus, kasuta tegelikku seisu; muidu langeta meta järgi
            if ( $sa_check_ok && $sa_inv_no ) {
                $in_sa = isset( $sa_numbers[ $sa_inv_no ] );
            } else {
                $in_sa = ! empty( $sent_at ) || ! empty( $sa_inv_no );
            }

            $rows[] = [
                'order_id'    => $order->get_id(),
                'inv_no'      => (string) ( $order->get_meta( '_swi_sa_invoice_number' ) ?: $prefix . $order->get_id() ),
                'edit_url'    => $order->get_edit_order_url(),
                'sa_inv_no'   => $sa_inv_no ?: null,
                'total'       => $order->get_total(),
                'total_html'  => wc_price( $order->get_total() ),
                'in_sa'       => $in_sa,
                'meta_sent'   => $sent_at ? date( 'd.m.Y H:i', strtotime( $sent_at ) ) : null,
                'sa_verified' => $sa_check_ok,
            ];
        }

        $missing = array_filter( $rows, fn( $r ) => ! $r['in_sa'] );
        wp_send_json_success( [
            'rows'          => $rows,
            'missing_count' => count( $missing ),
            'sa_check_ok'   => $sa_check_ok,
        ] );
    }

    /* ─── AJAX: saadetamata arve uuesti saatmine (sync paneelist) ─── */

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

        $order->delete_meta_data( '_swi_sent_smartaccounts' );
        $order->save();

        $payload = $this->build_payload( $order );
        if ( ! $payload ) {
            wp_send_json_error( [ 'error' => $this->last_build_error ?: __( 'Failed to build the payload.', 'smart-wp-integrations' ) ] );
        }

        $res = LocalApiClient::sendEncryptedOrder( $payload, 'smartaccounts' );

        if ( isset( $res['status'] ) && in_array( $res['status'], [ 'ok', 'queued' ], true ) ) {
            self::record_success( $order, $res, $payload, __( 'from sync', 'smart-wp-integrations' ) );
            wp_send_json_success( [ 'message' => __( 'Invoice ', 'smart-wp-integrations' ) . esc_html( $payload['number'] ) . __( ' sent.', 'smart-wp-integrations' ) ] );
        } else {
            wp_send_json_error( [ 'error' => self::record_failure( $order, $res, __( 'from sync', 'smart-wp-integrations' ) ) ] );
        }
    }

    /* ─── AJAX: käsitsi saatmine (Tööriistad paneelist) ─── */

    public function handle_manual_send(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }

        $order_id     = (int) ( $_POST['order_id'] ?? 0 );
        $preview_only = ! empty( $_POST['preview_only'] );
        $order        = $order_id ? wc_get_order( $order_id ) : null;
        if ( ! $order ) {
            wp_send_json_error( [ 'error' => __( 'Order not found.', 'smart-wp-integrations' ) ] );
        }

        $payload = $this->build_payload( $order, $preview_only );
        if ( ! $payload ) {
            wp_send_json_error( [ 'error' => $this->last_build_error ?: __( 'Failed to build the payload.', 'smart-wp-integrations' ) ] );
        }

        if ( $preview_only ) {
            wp_send_json_success( [ 'payload' => $payload ] );
        }

        $order->delete_meta_data( '_swi_sent_smartaccounts' );
        $order->save();

        $res = LocalApiClient::sendEncryptedOrder( $payload, 'smartaccounts' );

        if ( isset( $res['status'] ) && in_array( $res['status'], [ 'ok', 'queued' ], true ) ) {
            self::record_success( $order, $res, $payload, __( 'Tools', 'smart-wp-integrations' ) );
            wp_send_json_success( [ 'message' => __( 'Invoice ', 'smart-wp-integrations' ) . esc_html( $payload['number'] ) . __( ' sent successfully.', 'smart-wp-integrations' ) ] );
        } else {
            wp_send_json_error( [ 'error' => self::record_failure( $order, $res, __( 'Tools', 'smart-wp-integrations' ) ) ] );
        }
    }

    /* ─── AJAX: kustuta ajalugu ─── */

    public function handle_clear_history(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }
        delete_option( 'swi_sa_send_history' );
        wp_send_json_success( [ 'message' => __( 'History cleared.', 'smart-wp-integrations' ) ] );
    }

    public function handle_reset_sent(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }
        global $wpdb;
        $d1 = (int) $wpdb->delete( $wpdb->prefix . 'wc_orders_meta', [ 'meta_key' => '_swi_sent_smartaccounts' ] );
        $d2 = (int) $wpdb->delete( $wpdb->prefix . 'wc_orders_meta', [ 'meta_key' => '_swi_sa_invoice_number' ] );
        wp_send_json_success( [ 'message' => ( $d1 + $d2 ) . __( ' entries removed.', 'smart-wp-integrations' ) ] );
    }

    public function handle_reset_single(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }
        $order_id = (int) ( $_POST['order_id'] ?? 0 );
        if ( ! $order_id ) {
            wp_send_json_error( [ 'error' => __( 'order_id is missing.', 'smart-wp-integrations' ) ] );
        }
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wp_send_json_error( [ 'error' => __( 'Order not found.', 'smart-wp-integrations' ) ] );
        }
        $order->delete_meta_data( '_swi_sent_smartaccounts' );
        $order->delete_meta_data( '_swi_sa_invoice_number' );
        $order->save();

        // Kustuta ka Laravel duplikaadi tabelist
        $prefix   = get_option( 'swi_smartaccounts_prefix', 'SA' );
        $ref      = $prefix . $order_id;
        $api_url  = LocalApiClient::get_base_url_public();
        $lic_key  = (string) get_option( 'swi_smartaccounts_license_key', '' );
        if ( $api_url && $lic_key ) {
            wp_remote_post( trailingslashit( $api_url ) . 'api/sa/reset-reference', [
                'headers' => [ 'X-License-Token' => $lic_key, 'Content-Type' => 'application/json' ],
                'body'    => wp_json_encode( [ 'reference_no' => $ref ] ),
                'timeout' => 10,
            ] );
        }

        wp_send_json_success( [ 'message' => __( 'Order #', 'smart-wp-integrations' ) . $order_id . __( ' marked as missing.', 'smart-wp-integrations' ) ] );
    }

    /* ─── Payload builder ─── */

    const MAX_ROUNDING = 0.05;

    /** Viimane payloadi koostamise viga (AJAX vastuses). */
    public string $last_build_error = '';

    private static function clean_name( string $name ): string {
        return trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
    }

    /** Rea KM määr WooCommerce'i maksumäärast (24 / 25.5); maksumäärata arvutatud summadest (1 komakoht). */
    private static function line_vat_rate( \WC_Order_Item $item, float $net, float $tax ): float {
        foreach ( (array) ( $item->get_taxes()['total'] ?? [] ) as $rate_id => $amount ) {
            if ( $amount === '' || $amount === null ) continue;
            $pct = \WC_Tax::get_rate_percent_value( (int) $rate_id );
            if ( $pct > 0 || (float) $amount == 0.0 ) return round( (float) $pct, 2 );
        }
        $r = abs( $net ) > 0.00001 ? round( $tax / $net * 100, 1 ) : 0.0;
        return $r == 0.0 ? 0.0 : $r;
    }

    /** Artikli kood: SKU või WC-<id> (variatsioon WC-<põhitoode>-<id>); kustutatud toode → nime järgi. */
    private static function article_code( $product, \WC_Order_Item_Product $item ): string {
        $sku = $product ? trim( (string) $product->get_sku() ) : '';
        if ( $sku !== '' ) return $sku;
        $pid = (int) $item->get_product_id();
        $vid = (int) $item->get_variation_id();
        if ( ! $pid ) return 'WC-ITEM-' . substr( md5( (string) $item->get_name() ), 0, 8 );
        return 'WC-' . $pid . ( $vid ? '-' . $vid : '' );
    }

    private function fail_build( \WC_Order $order, string $message, bool $dry ): ?array {
        $this->last_build_error = $message;
        if ( $dry ) return null;
        if ( $order->get_meta( '_swi_smartaccounts_build_error' ) !== $message ) {
            $order->update_meta_data( '_swi_smartaccounts_build_error', $message );
            $order->save();
            $order->add_order_note( __( 'Smart Accounts: invoice not sent — ', 'smart-wp-integrations' ) . $message );
            swi_sa_log_send_history( $order->get_id(), 'error', $message );
        }
        return null;
    }

    /**
     * Smart Accountsi payload: read (KM määr WooCommerce'ist, kaup/teenus), tasud, kaitsed (summa, KM,
     * KM 0% Eesti/EL eraisikule, nimi). Arve number püsib tellimusel (_swi_sa_invoice_number).
     */
    public function build_payload( \WC_Order $order, bool $dry = false ): ?array {
        $this->last_build_error = '';
        $prefix  = get_option( 'swi_smartaccounts_prefix', 'SA' );
        $company = self::clean_name( (string) $order->get_billing_company() );
        $reg_no  = class_exists( 'SWI_Company_Fields' ) ? SWI_Company_Fields::get( $order, 'reg_no' ) : (string) $order->get_meta( '_billing_reg_no' );
        $vat_no  = class_exists( 'SWI_Company_Fields' ) ? SWI_Company_Fields::get( $order, 'vat_no' ) : (string) $order->get_meta( '_billing_vat_no' );
        $country = $order->get_billing_country() ?: ( $order->get_shipping_country() ?: 'EE' );
        $first   = self::clean_name( (string) $order->get_billing_first_name() );
        $last    = self::clean_name( (string) $order->get_billing_last_name() );
        $is_company = $company !== '' || $reg_no !== '';
        if ( ( $company !== '' ? $company : trim( $first . ' ' . $last ) ) === '' ) {
            return $this->fail_build( $order, __( 'Customer name is missing — add the billing name or company name to the order.', 'smart-wp-integrations' ), $dry );
        }

        $items = [];
        $add = function ( string $sku, string $name, float $qty, float $net, float $tax, float $rate, string $kind, $product = null ) use ( &$items ) {
            $items[] = [ 'sku' => $sku, 'name' => $name, 'quantity' => $qty, 'price' => round( $net / $qty, 4 ),
                         'vat' => $rate, 'kind' => $kind, 'object_id' => self::resolve_object( $product ) ?: null, '_net' => $net ];
        };
        foreach ( $order->get_items() as $item ) {
            /** @var \WC_Order_Item_Product $item */
            $qty = (float) $item->get_quantity();
            if ( $qty == 0.0 ) continue;
            $net = (float) $item->get_total(); $tax = (float) $item->get_total_tax();
            $add( self::article_code( $item->get_product(), $item ), $item->get_name(), $qty, $net, $tax, self::line_vat_rate( $item, $net, $tax ), 'goods', $item->get_product() );
        }
        foreach ( $order->get_items( 'shipping' ) as $ship ) {
            $net = (float) $ship->get_total(); if ( $net == 0.0 ) continue;
            $tax = (float) $ship->get_total_tax();
            // Tarneviisi artikkel (Smart Accounts → Tarne), muidu TRANSPORT
            $map  = (array) get_option( 'swi_sa_shipping_map', [] );
            $code = (string) ( $map[ $ship->get_method_id() . ':' . $ship->get_instance_id() ] ?? $map[ $ship->get_method_id() ] ?? '' );
            $add( $code !== '' ? $code : 'TRANSPORT', $ship->get_name() ?: 'Transport', 1, $net, $tax, self::line_vat_rate( $ship, $net, $tax ), 'service' );
        }
        foreach ( $order->get_items( 'fee' ) as $fee ) {
            $net = (float) $fee->get_total(); if ( $net == 0.0 ) continue;
            $tax = (float) $fee->get_total_tax();
            $add( 'FEE', $fee->get_name() ?: 'Tasu', 1, $net, $tax, self::line_vat_rate( $fee, $net, $tax ), 'service' );
        }
        if ( empty( $items ) ) {
            return $this->fail_build( $order, __( 'The order has no invoice lines.', 'smart-wp-integrations' ), $dry );
        }

        // Kaitsed: ridade summa ja KM = tellimuse omad (±0,05 €)
        $order_tax = round( (float) $order->get_total_tax(), 2 );
        $order_net = round( (float) $order->get_total() - $order_tax, 2 );
        $rows_net = 0.0; $rows_tax = 0.0;
        foreach ( $items as $it ) {
            $rows_net += round( $it['quantity'] * $it['price'], 2 );
            $rows_tax += $it['_net'] * $it['vat'] / 100;
        }
        if ( abs( $order_net - $rows_net ) > self::MAX_ROUNDING ) {
            return $this->fail_build( $order, sprintf( __( 'The invoice line total (%s) does not equal the order total excl. VAT (%s). Part of the order did not make it onto the invoice lines.', 'smart-wp-integrations' ),
                number_format( $rows_net, 2, ',', '' ), number_format( $order_net, 2, ',', '' ) ), $dry );
        }
        if ( abs( round( $rows_tax, 2 ) - $order_tax ) > self::MAX_ROUNDING ) {
            return $this->fail_build( $order, sprintf( __( 'The order has VAT %s €, but the line VAT rates would give VAT %s € on the invoice — check the WooCommerce tax settings.', 'smart-wp-integrations' ),
                number_format( $order_tax, 2, ',', '' ), number_format( $rows_tax, 2, ',', '' ) ), $dry );
        }
        $eu = WC()->countries ? WC()->countries->get_european_union_countries() : [];
        if ( ! ( $is_company && $vat_no !== '' ) && in_array( $country, $eu, true ) ) {
            foreach ( $items as $it ) {
                if ( (float) $it['vat'] == 0.0 ) {
                    return $this->fail_build( $order, sprintf( __( '0%% VAT for a private customer in %s (line “%s”) — check the WooCommerce tax settings (store location and that country\'s tax rate).', 'smart-wp-integrations' ), $country, $it['name'] ), $dry );
                }
            }
        }
        // Riigi KM kood (Smart Accounts → Riigid, nt OSS)
        $country_vat = (string) ( ( (array) get_option( 'swi_sa_country_vat_map', [] ) )[ $country ] ?? '' );
        foreach ( $items as &$it ) {
            unset( $it['_net'] );
            if ( $country_vat !== '' ) $it['vat_pc'] = $country_vat;
        }
        unset( $it );

        if ( ! $dry && $order->get_meta( '_swi_smartaccounts_build_error' ) ) {
            $order->delete_meta_data( '_swi_smartaccounts_build_error' );
            $order->save();
        }

        $created_at = $order->get_date_created();
        $date       = $created_at ? $created_at->format( 'Y-m-d' ) : current_time( 'Y-m-d' );
        $deadline   = (int) get_option( 'swi_smartaccounts_payment_days', 14 );

        // Makstud tellimus + makseviis seotud kontoga → laekumine kohe arvele
        $payment = null;
        $acc     = (string) ( ( (array) get_option( 'swi_sa_payment_map', [] ) )[ $order->get_payment_method() ] ?? '' );
        $paid    = swi_order_paid_date( $order );
        if ( $acc !== '' && $paid ) {
            [ $type, $name ] = array_pad( explode( '|', $acc, 2 ), 2, '' );
            $payment = [ 'account_type' => $type, 'account_name' => $name, 'date' => $paid->date( 'Y-m-d' ) ];
        }

        return [
            'payment'    => $payment,
            'object_id'  => (string) get_option( 'swi_sa_object_default', '' ) ?: null,
            'id'         => $order->get_id(),
            'number'     => (string) ( $order->get_meta( '_swi_sa_invoice_number' ) ?: $prefix . $order->get_id() ),
            'date'       => $date,
            'due'        => date( 'Y-m-d', strtotime( '+' . max( 0, $deadline ) . ' days', strtotime( $date ) ) ),
            'currency'   => $order->get_currency() ?: 'EUR',
            'total'      => round( (float) $order->get_total(), 2 ),
            'total_tax'  => $order_tax,
            'first_name' => $first,
            'last_name'  => $last,
            'company'    => $company,
            'email'      => trim( (string) $order->get_billing_email() ),
            'phone'      => $order->get_billing_phone(),
            'is_company' => $is_company,
            'eu_member'  => in_array( $country, $eu, true ),
            'billing'    => [
                'address_1' => $order->get_billing_address_1(),
                'address_2' => $order->get_billing_address_2(),
                'city'      => $order->get_billing_city(),
                'postcode'  => $order->get_billing_postcode(),
                'country'   => $country,
            ],
            'meta_data'  => [ 'company_reg_no' => $reg_no, 'company_vat_no' => $vat_no ],
            'items'      => $items,
        ];
    }

    /* ─── Objektid, proxy, lisavõimalused ─── */

    /** Objekt (kulukoht) tootele: kategooria (ka ülem) → vaikimisi objekt. */
    private static function resolve_object( $product ): string {
        $map = (array) get_option( 'swi_sa_category_object_map', [] );
        if ( $product && $map ) {
            $pid = $product->get_parent_id() ?: $product->get_id();
            foreach ( (array) wc_get_product_term_ids( $pid, 'product_cat' ) as $tid ) {
                foreach ( array_merge( [ (int) $tid ], get_ancestors( (int) $tid, 'product_cat', 'taxonomy' ) ) as $t ) {
                    if ( ! empty( $map[ $t ] ) ) return (string) $map[ $t ];
                }
            }
        }
        return '';
    }

    /** Päring vaheserveri Smart Accountsi endpointile. */
    public static function proxy( string $method, string $path, array $body = [], int $timeout = 30 ): array {
        $url  = rtrim( LocalApiClient::get_base_url_public(), '/' ) . '/api/smartaccounts/' . ltrim( $path, '/' );
        $args = [ 'method' => $method, 'timeout' => $timeout, 'headers' => [
            'X-License-Token' => (string) get_option( 'swi_smartaccounts_license_key', '' ), 'Accept' => 'application/json', 'Content-Type' => 'application/json' ] ];
        if ( $method === 'GET' ) $url = add_query_arg( $body, $url ); else $args['body'] = wp_json_encode( $body );
        $resp = wp_remote_request( $url, $args );
        if ( is_wp_error( $resp ) ) return [ 'ok' => false, 'code' => 0, 'data' => [], 'error' => __( 'Cannot connect to the proxy server: ', 'smart-wp-integrations' ) . $resp->get_error_message() ];
        $code = (int) wp_remote_retrieve_response_code( $resp );
        $data = json_decode( wp_remote_retrieve_body( $resp ), true );
        if ( ! is_array( $data ) ) return [ 'ok' => false, 'code' => $code, 'data' => [], 'error' => __( 'The proxy server is not responding (HTTP ', 'smart-wp-integrations' ) . $code . ').' ];
        $ok = $code >= 200 && $code < 300 && ( $data['ok'] ?? true );
        return [ 'ok' => (bool) $ok, 'code' => $code, 'data' => $data, 'error' => $ok ? '' : (string) ( $data['error'] ?? $data['message'] ?? 'HTTP ' . $code ) ];
    }

    private static function invoice_ref( \WC_Order $order ): array {
        $prefix = get_option( 'swi_smartaccounts_prefix', 'SA' );
        return array_filter( [
            'invoice_id' => (string) $order->get_meta( '_swi_sa_invoice_id' ) ?: null,
            'number'     => (string) ( $order->get_meta( '_swi_sa_invoice_number' ) ?: $prefix . $order->get_id() ),
        ] );
    }

    private static function ajax_guard(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
    }

    /** AJAX: laadib nimekirja vahemällu — accounts | objects | vatpcs. */
    public function handle_load_list(): void {
        self::ajax_guard();
        $what = sanitize_key( $_POST['what'] ?? '' );
        $conf = [ 'accounts' => [ 'accounts', 'swi_sa_accounts_cache' ], 'objects' => [ 'objects', 'swi_sa_objects_cache' ], 'vatpcs' => [ 'vatpcs', 'swi_sa_vatpcs_cache' ] ];
        if ( ! isset( $conf[ $what ] ) ) wp_send_json_error( [ 'error' => __( 'Unknown list.', 'smart-wp-integrations' ) ] );
        $r = self::proxy( 'GET', $conf[ $what ][0] );
        if ( ! $r['ok'] ) wp_send_json_error( [ 'error' => $r['error'] ] );
        $list = [];
        foreach ( (array) ( $r['data'][ $conf[ $what ][0] ] ?? [] ) as $row ) {
            if ( $what === 'accounts' ) $list[ $row['type'] . '|' . $row['name'] ] = ( $row['type'] === 'CASH' ? __( 'Cash desk: ', 'smart-wp-integrations' ) : __( 'Bank: ', 'smart-wp-integrations' ) ) . $row['name'] . ( ! empty( $row['iban'] ) ? ' (' . $row['iban'] . ')' : '' );
            if ( $what === 'objects' )  $list[ $row['id'] ] = trim( $row['code'] . ' ' . $row['name'] );
            if ( $what === 'vatpcs' )   $list[ $row['vatPc'] ] = $row['name'];
        }
        update_option( $conf[ $what ][1], $list, false );
        wp_send_json_success( [ 'count' => count( $list ) ] );
    }

    public function metabox_buttons( array $buttons, \WC_Order $order ): array {
        $paid = $order->get_meta( '_swi_sa_payment_sent' );
        $buttons = [
            [ 'swi_sa_invoice_status', __( 'Check Smart Accounts status', 'smart-wp-integrations' ), '' ],
            [ 'swi_sa_mark_paid', $paid ? __( '✓ Payment registered (', 'smart-wp-integrations' ) . date( 'd.m.y', strtotime( $paid ) ) . __( ') — check again', 'smart-wp-integrations' ) : __( 'Mark as paid in Smart Accounts', 'smart-wp-integrations' ), '' ],
            [ 'swi_sa_get_pdf', __( 'Download invoice PDF', 'smart-wp-integrations' ), 'pdf' ],
        ];
        foreach ( $order->get_refunds() as $refund ) {
            if ( ! $refund->get_meta( '_swi_smartaccounts_credit_sent' ) ) {
                $buttons[] = [ 'swi_sa_create_credit', __( 'Create credit invoice (refund #', 'smart-wp-integrations' ) . $refund->get_id() . ')', 'confirm' ];
                break;
            }
        }
        $buttons[] = [ 'swi_sa_delete_invoice', __( 'Delete Smart Accounts invoice', 'smart-wp-integrations' ), 'danger' ];
        return $buttons;
    }

    public function handle_invoice_status(): void {
        self::ajax_guard();
        $order = wc_get_order( (int) ( $_POST['order_id'] ?? 0 ) );
        if ( ! $order ) wp_send_json_error( [ 'error' => __( 'Order not found.', 'smart-wp-integrations' ) ] );
        $r = self::proxy( 'GET', 'invoice/status', self::invoice_ref( $order ) );
        if ( ! $r['ok'] ) wp_send_json_error( [ 'error' => $r['error'] ] );
        $d = $r['data']; $money = fn( $v ) => number_format( (float) $v, 2, ',', ' ' ) . ' €';
        $state = (float) $d['outstanding'] <= 0.004 ? __( '✓ Paid', 'smart-wp-integrations' ) : __( 'Unpaid, balance ', 'smart-wp-integrations' ) . $money( $d['outstanding'] );
        wp_send_json_success( [ 'message' => __( 'Invoice ', 'smart-wp-integrations' ) . $d['number'] . ' · ' . $money( $d['total'] ) . ' · ' . $state ] );
    }

    public function handle_mark_paid(): void {
        self::ajax_guard();
        $order = wc_get_order( (int) ( $_POST['order_id'] ?? 0 ) );
        if ( ! $order || ! $order->get_meta( '_swi_sent_smartaccounts' ) ) wp_send_json_error( [ 'error' => __( 'The invoice has not been sent to Smart Accounts.', 'smart-wp-integrations' ) ] );
        $acc = (string) ( ( (array) get_option( 'swi_sa_payment_map', [] ) )[ $order->get_payment_method() ] ?? '' ) ?: (string) get_option( 'swi_sa_payment_account', '' );
        if ( $acc === '' ) wp_send_json_error( [ 'error' => __( 'Choose the account under Smart Accounts → Payments → “Mark as paid”.', 'smart-wp-integrations' ) ] );
        [ $type, $name ] = array_pad( explode( '|', $acc, 2 ), 2, '' );
        $r = self::proxy( 'POST', 'payment', self::invoice_ref( $order ) + [ 'account_type' => $type, 'account_name' => $name,
            'date' => $order->get_date_paid() ? $order->get_date_paid()->date( 'Y-m-d' ) : current_time( 'Y-m-d' ) ] );
        if ( ! $r['ok'] ) wp_send_json_error( [ 'error' => $r['error'] ] );
        $msg = (string) ( $r['data']['message'] ?? __( 'Payment registered.', 'smart-wp-integrations' ) );
        if ( empty( $r['data']['already_paid'] ) ) {
            $order->update_meta_data( '_swi_sa_payment_sent', current_time( 'mysql' ) );
            $order->save();
            $order->add_order_note( 'Smart Accounts: ' . $msg );
        }
        wp_send_json_success( [ 'message' => $msg ] );
    }

    public function handle_delete_invoice(): void {
        self::ajax_guard();
        $order = wc_get_order( (int) ( $_POST['order_id'] ?? 0 ) );
        if ( ! $order || ! $order->get_meta( '_swi_sent_smartaccounts' ) ) wp_send_json_error( [ 'error' => __( 'The invoice has not been sent to Smart Accounts.', 'smart-wp-integrations' ) ] );
        $ref = self::invoice_ref( $order );
        $r   = self::proxy( 'POST', 'invoice/delete', $ref );
        if ( ! $r['ok'] ) wp_send_json_error( [ 'error' => $r['error'] ] );
        foreach ( [ '_swi_sent_smartaccounts', '_swi_sa_invoice_id', '_swi_sa_payment_sent', '_swi_smartaccounts_retry', '_swi_smartaccounts_retry_count' ] as $k ) $order->delete_meta_data( $k );
        $order->update_meta_data( '_swi_smartaccounts_deleted', current_time( 'mysql' ) );
        $order->save();
        $msg = __( 'Invoice ', 'smart-wp-integrations' ) . $ref['number'] . __( ' deleted from Smart Accounts. It will not be resent automatically — if needed, “Send” creates a new one with the same number.', 'smart-wp-integrations' );
        $order->add_order_note( 'Smart Accounts: ' . $msg );
        swi_sa_log_send_history( $order->get_id(), 'ok', __( 'Deleted: ', 'smart-wp-integrations' ) . $ref['number'] );
        wp_send_json_success( [ 'message' => $msg ] );
    }

    /** Kreeditarve refundist: read negatiivse kogusega; refundi rida ilma KM-ita → algse rea määraga. */
    public function build_credit_payload( \WC_Order $order, \WC_Order_Refund $refund ): ?array {
        $base = $this->build_payload( $order, true );
        if ( ! $base ) return null;
        $reason = trim( (string) $refund->get_reason() );
        $items  = [];
        $line = function ( \WC_Order_Item $item ) use ( $order ): array {
            $net = (float) $item->get_total(); $tax = (float) $item->get_total_tax();
            $rate = self::line_vat_rate( $item, $net, $tax );
            if ( abs( $tax ) < 0.005 && $rate == 0.0 && ( $orig = $order->get_item( (int) $item->get_meta( '_refunded_item_id' ) ) ) ) {
                $or = self::line_vat_rate( $orig, (float) $orig->get_total(), (float) $orig->get_total_tax() );
                if ( $or > 0 ) { $net = round( $net / ( 1 + $or / 100 ), 4 ); $rate = $or; }
            }
            return [ $net, $rate ];
        };
        $add = function ( string $sku, string $name, float $qty, float $net, float $rate, string $kind ) use ( &$items ) {
            if ( $net == 0.0 ) return;
            $qty = $qty == 0.0 ? -1.0 : -abs( $qty );
            $items[] = [ 'sku' => $sku, 'name' => $name, 'quantity' => $qty, 'price' => round( abs( $net ) / abs( $qty ), 4 ), 'vat' => $rate, 'kind' => $kind ];
        };
        foreach ( $refund->get_items() as $it ) { [ $n, $r ] = $line( $it ); $add( self::article_code( $it->get_product(), $it ), $it->get_name(), (float) $it->get_quantity(), $n, $r, 'goods' ); }
        foreach ( $refund->get_items( 'shipping' ) as $it ) { [ $n, $r ] = $line( $it ); $add( 'TRANSPORT', $it->get_name() ?: 'Transport', 0, $n, $r, 'service' ); }
        foreach ( $refund->get_items( 'fee' ) as $it ) { [ $n, $r ] = $line( $it ); $add( 'FEE', $it->get_name() ?: 'Tasu', 0, $n, $r, 'service' ); }
        $gross = round( abs( (float) $refund->get_amount() ), 2 );
        if ( ! $items ) {
            if ( $gross <= 0 ) { $this->last_build_error = __( 'The refund amount is 0.', 'smart-wp-integrations' ); return null; }
            $by = [];
            foreach ( $base['items'] as $it ) $by[ (string) $it['vat'] ] = ( $by[ (string) $it['vat'] ] ?? 0 ) + $it['quantity'] * $it['price'];
            $share = (float) $order->get_total() > 0 ? $gross / (float) $order->get_total() : 0;
            foreach ( $by as $r => $net ) $add( 'REFUND', 'Tagastus' . ( $reason !== '' ? ': ' . $reason : '' ), -1, -round( $net * $share, 2 ), (float) $r, 'service' );
        }
        if ( ! $items ) { $this->last_build_error = __( 'The refund has no lines to credit.', 'smart-wp-integrations' ); return null; }
        $date = $refund->get_date_created() ? $refund->get_date_created()->date( 'Y-m-d' ) : current_time( 'Y-m-d' );
        return array_merge( $base, [ 'number' => $base['number'] . '-C' . $refund->get_id(), 'credit_for' => $base['number'], 'date' => $date, 'due' => $date,
            'total' => -$gross, 'items' => $items, 'payment' => null ] );
    }

    public function handle_create_credit(): void {
        self::ajax_guard();
        $order = wc_get_order( (int) ( $_POST['order_id'] ?? 0 ) );
        if ( ! $order || ! $order->get_meta( '_swi_sent_smartaccounts' ) ) wp_send_json_error( [ 'error' => __( 'The original invoice has not been sent to Smart Accounts yet.', 'smart-wp-integrations' ) ] );
        $refund = null;
        foreach ( array_reverse( $order->get_refunds() ) as $c ) { if ( ! $c->get_meta( '_swi_smartaccounts_credit_sent' ) ) { $refund = $c; break; } }
        if ( ! $refund ) wp_send_json_error( [ 'error' => __( 'No uncredited refunds found.', 'smart-wp-integrations' ) ] );
        $payload = $this->build_credit_payload( $order, $refund );
        if ( ! $payload ) wp_send_json_error( [ 'error' => $this->last_build_error ?: __( 'Failed to build the credit invoice.', 'smart-wp-integrations' ) ] );
        $res = LocalApiClient::sendEncryptedOrder( $payload, 'smartaccounts' );
        if ( in_array( $res['status'] ?? '', [ 'ok', 'queued' ], true ) ) {
            $refund->update_meta_data( '_swi_smartaccounts_credit_sent', current_time( 'mysql' ) );
            $refund->update_meta_data( '_swi_smartaccounts_credit_no', $payload['number'] );
            $refund->save();
            $order->add_order_note( __( 'Smart Accounts: credit invoice ', 'smart-wp-integrations' ) . $payload['number'] . __( ' created.', 'smart-wp-integrations' ) );
            swi_sa_log_send_history( $order->get_id(), 'ok', __( 'Credit invoice ', 'smart-wp-integrations' ) . $payload['number'] );
            wp_send_json_success( [ 'message' => __( 'Credit invoice ', 'smart-wp-integrations' ) . $payload['number'] . __( ' created.', 'smart-wp-integrations' ) ] );
        }
        $msg = self::humanize_error( $res );
        $order->add_order_note( __( 'Smart Accounts: credit invoice ', 'smart-wp-integrations' ) . $payload['number'] . __( ' creation failed — ', 'smart-wp-integrations' ) . $msg );
        wp_send_json_error( [ 'error' => $msg ] );
    }

    /** Laoseis vaikimisi laost: toote SKU = artikli kood, ainult laoarvestusega tooted; negatiivne → 0. */
    public function sync_stock(): array {
        $products = array_filter( wc_get_products( [ 'limit' => -1, 'type' => [ 'simple', 'variation' ], 'return' => 'objects' ] ),
            fn( $p ) => $p->managing_stock() && trim( (string) $p->get_sku() ) !== '' );
        if ( ! $products ) return [ 'updated' => 0, 'checked' => 0, 'in_warehouse' => 0, 'error' => null ];
        $r = self::proxy( 'POST', 'stock', [ 'codes' => array_values( array_map( fn( $p ) => trim( $p->get_sku() ), $products ) ) ], 60 );
        if ( ! $r['ok'] ) {
            update_option( 'swi_sa_stock_last_sync', current_time( 'mysql' ) . __( ' — error: ', 'smart-wp-integrations' ) . $r['error'], false );
            return [ 'updated' => 0, 'checked' => 0, 'error' => $r['error'] ];
        }
        $stock = (array) ( $r['data']['stock'] ?? [] ); $updated = $checked = 0;
        foreach ( $products as $p ) {
            $sku = trim( $p->get_sku() );
            if ( ! array_key_exists( $sku, $stock ) ) continue;
            $checked++;
            $qty = max( 0, (int) floor( (float) $stock[ $sku ] ) );
            if ( (int) $p->get_stock_quantity() !== $qty ) { wc_update_product_stock( $p, $qty, 'set' ); $updated++; }
        }
        update_option( 'swi_sa_stock_last_sync', current_time( 'mysql' ) . ' — ' . sprintf( __( 'in stock %1$d items, checked %2$d, updated %3$d', 'smart-wp-integrations' ), count( $stock ), $checked, $updated ), false );
        return [ 'updated' => $updated, 'checked' => $checked, 'in_warehouse' => count( $stock ), 'error' => null ];
    }

    public function handle_sync_stock(): void {
        self::ajax_guard();
        $res = $this->sync_stock();
        if ( ! empty( $res['error'] ) ) wp_send_json_error( [ 'error' => $res['error'] ] );
        wp_send_json_success( $res );
    }

    /* ─── Massiline toiming, saatmata tellimuste kontroll, välja/sisse ─── */

    public function add_bulk_action( $actions ) {
        if ( get_option( 'swi_smartaccounts_enable' ) === 'yes' ) $actions['swi_sa_send'] = __( 'Send to Smart Accounts', 'smart-wp-integrations' );
        return $actions;
    }

    public function handle_list_bulk_action( $redirect_url, $action, $ids ) {
        if ( $action !== 'swi_sa_send' || ! current_user_can( 'manage_woocommerce' ) ) return $redirect_url;
        $ok = $fail = $skip = 0;
        foreach ( array_map( 'absint', (array) $ids ) as $id ) {
            $order = wc_get_order( $id );
            if ( ! $order ) continue;
            if ( $order->get_meta( '_swi_sent_smartaccounts' ) ) { $skip++; continue; }
            $payload = $this->build_payload( $order );
            if ( ! $payload ) { $fail++; continue; }
            $res = LocalApiClient::sendEncryptedOrder( $payload, 'smartaccounts' );
            if ( in_array( $res['status'] ?? '', [ 'ok', 'queued' ], true ) ) { self::record_success( $order, $res, $payload, __( 'bulk send', 'smart-wp-integrations' ) ); $ok++; }
            else { self::record_failure( $order, $res, __( 'bulk send', 'smart-wp-integrations' ) ); $fail++; }
            usleep( 1100000 ); // Smart Accountsi limiit 60 päringut minutis
        }
        return add_query_arg( [ 'swi_sa_bulk' => $ok . '-' . $fail . '-' . $skip ], $redirect_url );
    }

    public function show_list_bulk_notice(): void {
        if ( empty( $_GET['swi_sa_bulk'] ) ) return;
        [ $ok, $fail, $skip ] = array_pad( array_map( 'absint', explode( '-', sanitize_text_field( wp_unslash( $_GET['swi_sa_bulk'] ) ) ) ), 3, 0 );
        printf( '<div class="notice %s is-dismissible"><p>' . esc_html__( 'Smart Accounts: sent %d, failed %d, already sent %d.%s', 'smart-wp-integrations' ) . '</p></div>',
            esc_attr( $fail ? 'notice-warning' : 'notice-success' ), $ok, $fail, $skip, $fail ? __( ' You\'ll find the reasons in the order notes.', 'smart-wp-integrations' ) : '' );
    }

    /** Saatmata tellimuste kontroll (iga 10 min): pärast kontrolli algust loodud, mitte kustutatud/vigased. */
    public function cron_send_orders(): void {
        if ( get_option( 'swi_smartaccounts_enable' ) !== 'yes' ) return;
        $since = (int) get_option( 'swi_sa_sweep_since', 0 );
        if ( ! $since ) { $since = time(); update_option( 'swi_sa_sweep_since', $since, false ); }
        $orders = wc_get_orders( [ 'type' => 'shop_order', 'limit' => 10, 'status' => get_option( 'swi_smartaccounts_order_status', 'wc-completed' ),
            'orderby' => 'id', 'order' => 'ASC', 'date_created' => $since . '...' . ( time() - 120 ),
            'meta_query' => [ 'relation' => 'AND',
                [ 'key' => '_swi_sent_smartaccounts', 'compare' => 'NOT EXISTS' ],
                [ 'key' => '_swi_smartaccounts_retry', 'compare' => 'NOT EXISTS' ],
                [ 'key' => '_swi_smartaccounts_send_error', 'compare' => 'NOT EXISTS' ],
                [ 'key' => '_swi_smartaccounts_build_error', 'compare' => 'NOT EXISTS' ],
                [ 'key' => '_swi_smartaccounts_deleted', 'compare' => 'NOT EXISTS' ] ] ] );
        foreach ( $orders as $order ) {
            $payload = $this->build_payload( $order );
            if ( ! $payload ) continue;
            $res = LocalApiClient::sendEncryptedOrder( $payload, 'smartaccounts' );
            if ( in_array( $res['status'] ?? '', [ 'ok', 'queued' ], true ) ) self::record_success( $order, $res, $payload, 'cron' );
            else self::record_failure( $order, $res, 'cron' );
            usleep( 1100000 );
        }
    }

    public static function on_enable_toggled( $old, $new ): void {
        $now = time();
        if ( $old === 'yes' && $new !== 'yes' ) { update_option( 'swi_sa_disabled_at', $now, false ); return; }
        if ( $old !== 'yes' && $new === 'yes' ) {
            $from = (int) get_option( 'swi_sa_disabled_at', 0 );
            update_option( 'swi_sa_sweep_since', $now, false );
            delete_option( 'swi_sa_disabled_at' );
            if ( $from ) {
                $prev = get_option( 'swi_sa_paused_range' );
                if ( is_array( $prev ) && ! empty( $prev[0] ) ) $from = min( $from, (int) $prev[0] );
                update_option( 'swi_sa_paused_range', [ $from, $now ], false );
            }
        }
    }

    public function show_paused_notice(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) || get_option( 'swi_smartaccounts_enable' ) !== 'yes' ) return;
        $range = get_option( 'swi_sa_paused_range' );
        if ( ! is_array( $range ) || empty( $range[0] ) ) return;
        $ids = wc_get_orders( [ 'type' => 'shop_order', 'limit' => 100, 'return' => 'ids',
            'status' => array_diff( array_keys( wc_get_order_statuses() ), [ 'wc-cancelled', 'wc-failed', 'wc-refunded', 'wc-checkout-draft' ] ),
            'date_created' => (int) $range[0] . '...' . (int) $range[1], 'meta_query' => [ [ 'key' => '_swi_sent_smartaccounts', 'compare' => 'NOT EXISTS' ] ] ] );
        if ( ! $ids ) { delete_option( 'swi_sa_paused_range' ); return; }
        $links = [];
        foreach ( array_slice( $ids, 0, 10 ) as $id ) { $o = wc_get_order( $id ); if ( $o ) $links[] = '<a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . (int) $id . '</a>'; }
        $dismiss = wp_nonce_url( add_query_arg( 'swi_sa_paused_dismiss', '1' ), 'swi_sa_paused_dismiss' );
        echo '<div class="notice notice-warning"><p><strong>Smart Accounts:</strong> ' . count( $ids ) . __( ' orders were placed while Smart Accounts was disabled and will not be sent automatically: ', 'smart-wp-integrations' )
            . implode( ', ', $links ) . ( count( $ids ) > 10 ? ' …' : '' ) . '.</p><p>' . esc_html__( 'If the invoices have not been entered manually, send them from the order box or from Tools.', 'smart-wp-integrations' ) . ' <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Hide notice', 'smart-wp-integrations' ) . '</a></p></div>';
    }

    public function dismiss_paused_notice(): void {
        if ( empty( $_GET['swi_sa_paused_dismiss'] ) || ! current_user_can( 'manage_woocommerce' ) ) return;
        check_admin_referer( 'swi_sa_paused_dismiss' );
        delete_option( 'swi_sa_paused_range' );
        wp_safe_redirect( remove_query_arg( [ 'swi_sa_paused_dismiss', '_wpnonce' ] ) );
        exit;
    }

    /* ─── Tulemuse käsitlemine ─── */

    /** Ajutise vea lühikirjeldus (vaheserver maas, Smart Accounts 5xx/limiit) või null püsiva vea korral. */
    public static function transient_summary( array $res ): ?string {
        $result = $res['response']['result'] ?? null;
        if ( is_array( $result ) ) {
            return ! empty( $result['transient'] ) ? __( 'Smart Accounts temporarily unavailable', 'smart-wp-integrations' ) : null;
        }
        $code = (int) ( $res['http_code'] ?? 0 );
        $text = (string) ( $res['message'] ?? '' ) . ' ' . (string) ( $res['raw'] ?? '' );
        if ( $code >= 500 && empty( $res['response'] ) ) return __( 'The proxy server is not responding (HTTP ', 'smart-wp-integrations' ) . $code . ')';
        foreach ( [ 'cURL error', 'timed out', 'Connection refused', 'Could not resolve', 'Failed to connect', 'ERR_NGROK', 'vigane JSON', 'invalid JSON' ] as $n ) {
            if ( stripos( $text, $n ) !== false ) return __( 'Cannot connect to the proxy server', 'smart-wp-integrations' );
        }
        return null;
    }

    public static function humanize_error( array $res ): string {
        $msg = (string) ( $res['response']['result']['message'] ?? '' );
        if ( $msg === '' ) $msg = (string) ( $res['response']['message'] ?? $res['message'] ?? '' );
        if ( $msg === 'Handler returned failure' ) $msg = '';
        $t = self::transient_summary( $res );
        if ( $t !== null && empty( $res['response']['result'] ) ) return $t . __( ' — will be retried automatically.', 'smart-wp-integrations' );
        return $msg !== '' ? $msg : __( 'Unknown error sending to Smart Accounts (HTTP ', 'smart-wp-integrations' ) . ( $res['http_code'] ?? '?' ) . ').';
    }

    public static function record_success( \WC_Order $order, array $res, array $payload, string $how ): void {
        $result = $res['response']['result'] ?? [];
        $order->update_meta_data( '_swi_sent_smartaccounts', current_time( 'mysql' ) );
        $order->update_meta_data( '_swi_sa_invoice_number', (string) ( $result['number'] ?? $payload['number'] ?? '' ) );
        if ( ! empty( $result['invoice_id'] ) ) $order->update_meta_data( '_swi_sa_invoice_id', (string) $result['invoice_id'] );
        foreach ( [ '_swi_smartaccounts_send_error', '_swi_smartaccounts_build_error', '_swi_smartaccounts_retry', '_swi_smartaccounts_retry_count', '_swi_smartaccounts_deleted' ] as $k ) {
            $order->delete_meta_data( $k );
        }
        $order->save();
        $existed_msg = (string) ( $result['message'] ?? '' );
        $existed     = str_contains( $existed_msg, 'juba olemas' ) || str_contains( $existed_msg, 'already exists' );
        $order->add_order_note( __( 'Smart Accounts: invoice ', 'smart-wp-integrations' ) . ( $payload['number'] ?? '' ) . __( ' sent (', 'smart-wp-integrations' ) . $how . ')' . ( $existed ? __( ' — already existed in Smart Accounts', 'smart-wp-integrations' ) : '' ) . '.' );
        swi_sa_log_send_history( $order->get_id(), 'ok', $how . ': ' . ( $payload['number'] ?? '' ) );
        if ( ! empty( $result['payment'] ) ) {
            if ( ! empty( $result['payment']['success'] ) ) {
                $order->update_meta_data( '_swi_sa_payment_sent', current_time( 'mysql' ) );
                $order->save();
                $order->add_order_note( 'Smart Accounts: ' . ( $result['payment']['message'] ?? __( 'payment registered.', 'smart-wp-integrations' ) ) );
            } else {
                $order->add_order_note( __( 'Smart Accounts: invoice created, but the payment could not be registered — ', 'smart-wp-integrations' ) . ( $result['payment']['message'] ?? '' ) . __( ' Use “Mark as paid in Smart Accounts” in the order box.', 'smart-wp-integrations' ) );
            }
        }
    }

    /** Ajutine viga → korduskatse (kuni 3), püsiv → kohe veateade. Tagastab loetava teate. */
    public static function record_failure( \WC_Order $order, array $res, string $how ): string {
        $msg       = self::humanize_error( $res );
        $transient = self::transient_summary( $res ) !== null;
        $count     = (int) $order->get_meta( '_swi_smartaccounts_retry_count' );
        if ( $transient && $count < 3 ) {
            $order->update_meta_data( '_swi_smartaccounts_retry', '1' );
            $order->update_meta_data( '_swi_smartaccounts_retry_count', $count + 1 );
            $order->delete_meta_data( '_swi_smartaccounts_send_error' );
        } else {
            $order->delete_meta_data( '_swi_smartaccounts_retry' );
            $order->delete_meta_data( '_swi_smartaccounts_retry_count' );
            $order->update_meta_data( '_swi_smartaccounts_send_error', mb_substr( $msg, 0, 300 ) );
        }
        $order->save();
        $order->add_order_note( __( 'Smart Accounts: sending failed (', 'smart-wp-integrations' ) . $how . ( $transient ? __( ', attempt ', 'smart-wp-integrations' ) . ( $count + 1 ) : '' ) . ') — ' . $msg );
        swi_sa_log_send_history( $order->get_id(), 'error', $how . ': ' . $msg );
        return $msg;
    }
}

// Välja/sisse lülitamise jälgija alati (klassi objekt luuakse ainult, kui Smart Accounts on sees)
add_action( 'update_option_swi_smartaccounts_enable', [ 'SWI_SmartAccounts_Create_Invoices', 'on_enable_toggled' ], 10, 2 );
