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
        add_action( 'wp_ajax_swi_sa_bulk_send',     [ $this, 'handle_bulk_send' ] );
        add_action( 'wp_ajax_swi_sa_order_send',    [ $this, 'handle_order_send' ] );
        add_action( 'wp_ajax_swi_sa_get_pdf',       [ $this, 'handle_get_pdf' ] );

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
            echo '<span title="Saadetud: ' . $label . '" style="color:#16a34a;font-size:13px;cursor:default;">✓ ' . date( 'd.m.y', strtotime( $sent ) ) . '</span>';
        } elseif ( $retry >= 3 ) {
            echo '<button class="button button-small swi-sa-col-send" data-id="' . esc_attr( $order->get_id() ) . '" data-nonce="' . $nonce . '" style="color:#dc2626;" title="Ebaõnnestus — proovi uuesti">↺ Saada</button>';
        } else {
            echo '<button class="button button-small swi-sa-col-send" data-id="' . esc_attr( $order->get_id() ) . '" data-nonce="' . $nonce . '">Saada</button>';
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
                        btn.prop('disabled', false).text('↺ Viga').css('color','#dc2626');
                        alert(r.data && r.data.message ? r.data.message : 'Viga');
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
            <p style="margin:0 0 6px;color:#16a34a;">✓ <strong>Saadetud</strong></p>
            <p style="margin:0 0 8px;color:#6b7280;">Arve: <?php echo esc_html( $inv_no ); ?><br>
               Aeg: <?php echo esc_html( date( 'd.m.Y H:i', strtotime( $sent ) ) ); ?></p>
        <?php elseif ( $retry >= 3 ) : ?>
            <p style="margin:0 0 6px;color:#dc2626;">✗ <strong>Saatmine ebaõnnestus</strong></p>
            <p style="margin:0 0 8px;color:#6b7280;"><?php echo $retry; ?>/3 katset tehtud</p>
        <?php elseif ( $retry_on ) : ?>
            <p style="margin:0 0 6px;color:#d97706;">⟳ <strong>Järjekorras</strong></p>
            <p style="margin:0 0 8px;color:#6b7280;">Katse <?php echo $retry; ?>/3 — proovitakse uuesti</p>
        <?php else : ?>
            <p style="margin:0 0 8px;color:#6b7280;">Pole saadetud</p>
        <?php endif; ?>
        <?php if ( get_option( 'swi_smartaccounts_enable' ) === 'yes' ) : ?>
            <button type="button"
                    class="button button-small swi-sa-order-send-btn"
                    data-id="<?php echo $order_id; ?>"
                    data-nonce="<?php echo $nonce; ?>"
                    style="width:100%;margin-bottom:4px;">
                <?php echo $sent ? 'Saada uuesti' : 'Saada Smart Accountsi'; ?>
            </button>
            <?php if ( $sent ) : ?>
            <button type="button"
                    class="button button-small swi-sa-pdf-btn"
                    data-id="<?php echo $order_id; ?>"
                    data-nonce="<?php echo $nonce; ?>"
                    style="width:100%;margin-bottom:4px;">
                Laadi arve PDF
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
                    btn.disabled = true; btn.textContent = 'Saadan...';
                    var res = document.getElementById('swi-sa-order-result-<?php echo $order_id; ?>');
                    jQuery.post(ajaxurl, {
                        action: 'swi_sa_order_send',
                        security: btn.dataset.nonce,
                        order_id: btn.dataset.id
                    }, function(r){
                        btn.disabled = false;
                        if (r.success) {
                            btn.textContent = 'Saada uuesti';
                            res.innerHTML = '<span style="color:#16a34a">✓ ' + (r.data.message||'Saadetud') + '</span>';
                        } else {
                            btn.textContent = 'Proovi uuesti';
                            res.innerHTML = '<span style="color:#dc2626">⚠ ' + ((r.data&&r.data.error)||'Viga') + '</span>';
                        }
                    }).fail(function(){ btn.disabled=false; btn.textContent='Proovi uuesti'; res.textContent='Ühendus katkes.'; });
                });
            }
            var pdfBtn = document.querySelector('.swi-sa-pdf-btn[data-id="<?php echo $order_id; ?>"]');
            if (pdfBtn) {
                pdfBtn.addEventListener('click', function(){
                    pdfBtn.disabled = true; pdfBtn.textContent = 'Laen...';
                    var res = document.getElementById('swi-sa-order-result-<?php echo $order_id; ?>');
                    jQuery.post(ajaxurl, {
                        action: 'swi_sa_get_pdf',
                        security: pdfBtn.dataset.nonce,
                        order_id: pdfBtn.dataset.id
                    }, function(r){
                        pdfBtn.disabled = false; pdfBtn.textContent = 'Laadi arve PDF';
                        if (r.success && r.data.pdf_base64) {
                            var byteStr = atob(r.data.pdf_base64);
                            var arr = new Uint8Array(byteStr.length);
                            for (var i = 0; i < byteStr.length; i++) arr[i] = byteStr.charCodeAt(i);
                            var blob = new Blob([arr], {type:'application/pdf'});
                            var url = URL.createObjectURL(blob);
                            var a = document.createElement('a');
                            a.href = url; a.download = r.data.filename || 'arve.pdf';
                            document.body.appendChild(a); a.click();
                            document.body.removeChild(a); URL.revokeObjectURL(url);
                            res.innerHTML = '<span style="color:#16a34a">✓ PDF allalaaditud</span>';
                        } else {
                            res.innerHTML = '<span style="color:#dc2626">⚠ ' + ((r.data&&r.data.error)||'PDF viga') + '</span>';
                        }
                    }).fail(function(){ pdfBtn.disabled=false; pdfBtn.textContent='Laadi arve PDF'; res.textContent='Ühendus katkes.'; });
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
            $why = (string) ( $o->get_meta( '_swi_smartaccounts_build_error' ) ?: $o->get_meta( '_swi_smartaccounts_send_error' ) ?: 'Automaatne uuesti saatmine ebaõnnestus 3 korda.' );
            if ( mb_strlen( $why ) > 110 ) $why = mb_substr( $why, 0, 107 ) . '…';
            $items[] = '<li><a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . (int) $o->get_id() . '</a> — ' . esc_html( $why ) . '</li>';
        }
        $url = admin_url( 'admin.php?page=wc-settings&tab=smart_wp_integration' );
        echo '<div class="notice notice-error"><p><strong>Smart Accounts:</strong> ' . count( $stuck )
            . ' tellimust ei saanud saata. Paranda põhjus ja saada uuesti (tellimuse kastist või '
            . '<a href="' . esc_url( $url ) . '">Smart Accounts → Tööriistad</a>).</p>'
            . '<ul style="margin:0 0 8px 18px;list-style:disc;">' . implode( '', $items ) . '</ul></div>';
    }

    /* ─── Automaatne saatmine ─── */

    public function auto_send_order( int $order_id ): void {
        if ( get_option( 'swi_smartaccounts_enable' ) !== 'yes' ) return;

        $order = wc_get_order( $order_id );
        if ( ! $order ) return;

        if ( $order->get_meta( '_swi_sent_smartaccounts' ) ) return;

        $payload = $this->build_payload( $order );
        if ( ! $payload ) return;

        $res = LocalApiClient::sendEncryptedOrder( $payload, 'smartaccounts' );

        if ( isset( $res['status'] ) && in_array( $res['status'], [ 'ok', 'queued' ], true ) ) {
            self::record_success( $order, $res, $payload, 'automaatne' );
        } else {
            self::record_failure( $order, $res, 'automaatne' );
        }
    }

    /* ─── AJAX: meta-box "Saada" nupp ─── */

    public function handle_order_send(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => 'Puuduvad õigused.' ] );
        }

        $order_id = (int) ( $_POST['order_id'] ?? 0 );
        $order    = $order_id ? wc_get_order( $order_id ) : null;
        if ( ! $order ) {
            wp_send_json_error( [ 'error' => 'Orderit ei leitud.' ] );
        }

        $order->delete_meta_data( '_swi_sent_smartaccounts' );
        $order->delete_meta_data( '_swi_smartaccounts_retry' );
        $order->delete_meta_data( '_swi_smartaccounts_retry_count' );
        $order->save();

        $payload = $this->build_payload( $order );
        if ( ! $payload ) {
            wp_send_json_error( [ 'error' => $this->last_build_error ?: 'Payload ehitamine ebaõnnestus.' ] );
        }

        $res = LocalApiClient::sendEncryptedOrder( $payload, 'smartaccounts' );

        if ( isset( $res['status'] ) && in_array( $res['status'], [ 'ok', 'queued' ], true ) ) {
            self::record_success( $order, $res, $payload, 'tellimuse lehelt' );
            wp_send_json_success( [ 'message' => 'Arve ' . esc_html( $payload['number'] ) . ' edastatud.' ] );
        } else {
            wp_send_json_error( [ 'error' => self::record_failure( $order, $res, 'tellimuse lehelt' ) ] );
        }
    }

    /* ─── AJAX: arve PDF allalaadimine ─── */

    public function handle_get_pdf(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => 'Puuduvad õigused.' ] );
        }

        $order_id = absint( $_POST['order_id'] ?? 0 );
        $order    = $order_id ? wc_get_order( $order_id ) : null;
        if ( ! $order ) {
            wp_send_json_error( [ 'error' => 'Orderit ei leitud.' ] );
        }

        $inv_no = $order->get_meta( '_swi_sa_invoice_number' );
        if ( ! $inv_no ) {
            $prefix = get_option( 'swi_smartaccounts_prefix', 'SA' );
            $inv_no = $prefix . $order_id;
        }

        $api_url = trailingslashit( LocalApiClient::get_base_url_public() );
        $lic_key = get_option( 'swi_smartaccounts_license_key', '' );

        if ( ! $api_url || ! filter_var( $api_url, FILTER_VALIDATE_URL ) || ! $lic_key ) {
            wp_send_json_error( [ 'error' => 'API URL või SA litsents puudub seadetest.' ] );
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
            wp_send_json_error( [ 'error' => 'SA PDF päring tagastas HTTP ' . $code . '.' ] );
        }

        $body = wp_remote_retrieve_body( $resp );
        wp_send_json_success( [
            'pdf_base64' => base64_encode( $body ),
            'filename'   => 'arve-' . sanitize_file_name( $inv_no ) . '.pdf',
        ] );
    }

    /* ─── AJAX: sünkroniseerimise kontroll ─── */

    public function handle_sync_check(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => 'Puuduvad õigused.' ] );
        }

        $prefix  = get_option( 'swi_smartaccounts_prefix', 'SA' );
        $status  = get_option( 'swi_smartaccounts_order_status', 'wc-completed' );
        $api_url = get_option( 'swi_api_url', '' );
        $lic_key = get_option( 'swi_smartaccounts_license_key', get_option( 'swi_license_key', '' ) );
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
                'inv_no'      => $prefix . $order->get_id(),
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
            wp_send_json_error( [ 'error' => 'Puuduvad õigused.' ] );
        }

        $order_id = (int) ( $_POST['order_id'] ?? 0 );
        $order    = $order_id ? wc_get_order( $order_id ) : null;
        if ( ! $order ) {
            wp_send_json_error( [ 'error' => 'Orderit ei leitud.' ] );
        }

        $order->delete_meta_data( '_swi_sent_smartaccounts' );
        $order->save();

        $payload = $this->build_payload( $order );
        if ( ! $payload ) {
            wp_send_json_error( [ 'error' => $this->last_build_error ?: 'Payload ehitamine ebaõnnestus.' ] );
        }

        $res = LocalApiClient::sendEncryptedOrder( $payload, 'smartaccounts' );

        if ( isset( $res['status'] ) && in_array( $res['status'], [ 'ok', 'queued' ], true ) ) {
            self::record_success( $order, $res, $payload, 'sünkroniseerimisest' );
            wp_send_json_success( [ 'message' => 'Arve ' . esc_html( $payload['number'] ) . ' edastatud.' ] );
        } else {
            wp_send_json_error( [ 'error' => self::record_failure( $order, $res, 'sünkroniseerimisest' ) ] );
        }
    }

    /* ─── AJAX: käsitsi saatmine (Tööriistad paneelist) ─── */

    public function handle_manual_send(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => 'Puuduvad õigused.' ] );
        }

        $order_id     = (int) ( $_POST['order_id'] ?? 0 );
        $preview_only = ! empty( $_POST['preview_only'] );
        $order        = $order_id ? wc_get_order( $order_id ) : null;
        if ( ! $order ) {
            wp_send_json_error( [ 'error' => 'Orderit ei leitud.' ] );
        }

        $payload = $this->build_payload( $order, $preview_only );
        if ( ! $payload ) {
            wp_send_json_error( [ 'error' => $this->last_build_error ?: 'Payload ehitamine ebaõnnestus.' ] );
        }

        if ( $preview_only ) {
            wp_send_json_success( [ 'payload' => $payload ] );
        }

        $order->delete_meta_data( '_swi_sent_smartaccounts' );
        $order->save();

        $res = LocalApiClient::sendEncryptedOrder( $payload, 'smartaccounts' );

        if ( isset( $res['status'] ) && in_array( $res['status'], [ 'ok', 'queued' ], true ) ) {
            self::record_success( $order, $res, $payload, 'Tööriistad' );
            wp_send_json_success( [ 'message' => 'Arve ' . esc_html( $payload['number'] ) . ' edastatud edukalt.' ] );
        } else {
            wp_send_json_error( [ 'error' => self::record_failure( $order, $res, 'Tööriistad' ) ] );
        }
    }

    /* ─── AJAX: sünkroniseeri kõik puuduvad ─── */

    public function handle_bulk_send(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => 'Puuduvad õigused.' ] );
        }

        $status   = get_option( 'swi_smartaccounts_order_status', 'wc-completed' );
        $all      = wc_get_orders( [ 'type' => 'shop_order', 'limit' => 200, 'status' => $status, 'orderby' => 'id', 'order' => 'ASC' ] );
        $orders   = array_slice( array_filter( $all, fn( $o ) => ! $o->get_meta( '_swi_sent_smartaccounts' ) ), 0, 50 );

        // Debug: kui 0 orderit, tagasta info miks
        if ( empty( $orders ) ) {
            $sent_count = count( array_filter( $all, fn( $o ) => (bool) $o->get_meta( '_swi_sent_smartaccounts' ) ) );
            $statuses   = array_unique( array_map( fn( $o ) => $o->get_status(), $all ) );
            wp_send_json_success( [
                'sent'    => 0, 'failed' => 0, 'total' => 0,
                'message' => 'Kõik arved on juba saadetud.',
                '_debug'  => [
                    'queried_status' => $status,
                    'all_found'      => count( $all ),
                    'order_statuses' => $statuses,
                    'meta_set_count' => $sent_count,
                ],
            ] );
        }

        $sent = 0; $failed = 0; $errors = [];

        foreach ( $orders as $order ) {
            $payload = $this->build_payload( $order );
            if ( ! $payload ) { $errors[] = '#' . $order->get_id() . ': ' . $this->last_build_error; $failed++; continue; }

            $res = LocalApiClient::sendEncryptedOrder( $payload, 'smartaccounts' );

            if ( isset( $res['status'] ) && in_array( $res['status'], [ 'ok', 'queued' ], true ) ) {
                self::record_success( $order, $res, $payload, 'hulga saatmine' );
                $sent++;
            } else {
                $errors[] = '#' . $order->get_id() . ': ' . self::record_failure( $order, $res, 'hulga saatmine' );
                $failed++;
            }
        }

        $total = count( $orders );
        wp_send_json_success( [
            'sent'    => $sent,
            'failed'  => $failed,
            'total'   => $total,
            'errors'  => $errors,
            'message' => "Saadetud: {$sent}/{$total}. Ebaõnnestunud: {$failed}.",
        ] );
    }

    /* ─── AJAX: kustuta ajalugu ─── */

    public function handle_clear_history(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => 'Puuduvad õigused.' ] );
        }
        delete_option( 'swi_sa_send_history' );
        wp_send_json_success( [ 'message' => 'Ajalugu kustutatud.' ] );
    }

    public function handle_reset_sent(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => 'Puuduvad õigused.' ] );
        }
        global $wpdb;
        $d1 = (int) $wpdb->delete( $wpdb->prefix . 'wc_orders_meta', [ 'meta_key' => '_swi_sent_smartaccounts' ] );
        $d2 = (int) $wpdb->delete( $wpdb->prefix . 'wc_orders_meta', [ 'meta_key' => '_swi_sa_invoice_number' ] );
        wp_send_json_success( [ 'message' => ( $d1 + $d2 ) . ' kirjet eemaldatud.' ] );
    }

    public function handle_reset_single(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => 'Puuduvad õigused.' ] );
        }
        $order_id = (int) ( $_POST['order_id'] ?? 0 );
        if ( ! $order_id ) {
            wp_send_json_error( [ 'error' => 'order_id puudub.' ] );
        }
        $order = wc_get_order( $order_id );
        if ( ! $order ) {
            wp_send_json_error( [ 'error' => 'Tellimust ei leitud.' ] );
        }
        $order->delete_meta_data( '_swi_sent_smartaccounts' );
        $order->delete_meta_data( '_swi_sa_invoice_number' );
        $order->save();

        // Kustuta ka Laravel duplikaadi tabelist
        $prefix   = get_option( 'swi_smartaccounts_prefix', 'SA' );
        $ref      = $prefix . $order_id;
        $api_url  = get_option( 'swi_api_url', '' );
        $lic_key  = get_option( 'swi_smartaccounts_license_key', get_option( 'swi_license_key', '' ) );
        if ( $api_url && $lic_key ) {
            wp_remote_post( trailingslashit( $api_url ) . 'api/sa/reset-reference', [
                'headers' => [ 'X-License-Token' => $lic_key, 'Content-Type' => 'application/json' ],
                'body'    => wp_json_encode( [ 'reference_no' => $ref ] ),
                'timeout' => 10,
            ] );
        }

        wp_send_json_success( [ 'message' => 'Tellimus #' . $order_id . ' märgitud puuduvaks.' ] );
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
            $order->add_order_note( 'Smart Accounts: arvet ei saadetud — ' . $message );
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
            return $this->fail_build( $order, 'Kliendi nimi puudub — lisa tellimusele arve saaja nimi või ettevõtte nimi.', $dry );
        }

        $items = [];
        $add = function ( string $sku, string $name, float $qty, float $net, float $tax, float $rate, string $kind ) use ( &$items ) {
            $items[] = [ 'sku' => $sku, 'name' => $name, 'quantity' => $qty, 'price' => round( $net / $qty, 4 ),
                         'vat' => $rate, 'kind' => $kind, '_net' => $net ];
        };
        foreach ( $order->get_items() as $item ) {
            /** @var \WC_Order_Item_Product $item */
            $qty = (float) $item->get_quantity();
            if ( $qty == 0.0 ) continue;
            $net = (float) $item->get_total(); $tax = (float) $item->get_total_tax();
            $add( self::article_code( $item->get_product(), $item ), $item->get_name(), $qty, $net, $tax, self::line_vat_rate( $item, $net, $tax ), 'goods' );
        }
        foreach ( $order->get_items( 'shipping' ) as $ship ) {
            $net = (float) $ship->get_total(); if ( $net == 0.0 ) continue;
            $tax = (float) $ship->get_total_tax();
            $add( 'TRANSPORT', $ship->get_name() ?: 'Transport', 1, $net, $tax, self::line_vat_rate( $ship, $net, $tax ), 'service' );
        }
        foreach ( $order->get_items( 'fee' ) as $fee ) {
            $net = (float) $fee->get_total(); if ( $net == 0.0 ) continue;
            $tax = (float) $fee->get_total_tax();
            $add( 'FEE', $fee->get_name() ?: 'Tasu', 1, $net, $tax, self::line_vat_rate( $fee, $net, $tax ), 'service' );
        }
        if ( empty( $items ) ) {
            return $this->fail_build( $order, 'Tellimusel pole ühtegi arverida.', $dry );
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
            return $this->fail_build( $order, sprintf( 'Arveridade summa (%s) ei võrdu tellimuse summaga ilma KM-ita (%s). Mõni tellimuse osa ei jõudnud arveridadele.',
                number_format( $rows_net, 2, ',', '' ), number_format( $order_net, 2, ',', '' ) ), $dry );
        }
        if ( abs( round( $rows_tax, 2 ) - $order_tax ) > self::MAX_ROUNDING ) {
            return $this->fail_build( $order, sprintf( 'Tellimusel on KM %s €, aga ridade KM määrade järgi tuleks arvele KM %s € — kontrolli WooCommerce\'i maksuseadeid.',
                number_format( $order_tax, 2, ',', '' ), number_format( $rows_tax, 2, ',', '' ) ), $dry );
        }
        $eu = WC()->countries ? WC()->countries->get_european_union_countries() : [];
        if ( ! ( $is_company && $vat_no !== '' ) && in_array( $country, $eu, true ) ) {
            foreach ( $items as $it ) {
                if ( (float) $it['vat'] == 0.0 ) {
                    return $this->fail_build( $order, sprintf( 'KM 0%% eraisikule riigis %s (rida „%s“) — kontrolli WooCommerce\'i maksuseadeid (poe asukoht ja selle riigi maksumäär).', $country, $it['name'] ), $dry );
                }
            }
        }
        foreach ( $items as &$it ) unset( $it['_net'] );
        unset( $it );

        if ( ! $dry && $order->get_meta( '_swi_smartaccounts_build_error' ) ) {
            $order->delete_meta_data( '_swi_smartaccounts_build_error' );
            $order->save();
        }

        $created_at = $order->get_date_created();
        $date       = $created_at ? $created_at->format( 'Y-m-d' ) : current_time( 'Y-m-d' );
        $deadline   = (int) get_option( 'swi_smartaccounts_payment_days', 14 );

        return [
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

    /* ─── Tulemuse käsitlemine ─── */

    /** Ajutise vea lühikirjeldus (vaheserver maas, Smart Accounts 5xx/limiit) või null püsiva vea korral. */
    public static function transient_summary( array $res ): ?string {
        $result = $res['response']['result'] ?? null;
        if ( is_array( $result ) ) {
            return ! empty( $result['transient'] ) ? 'Smart Accounts ajutiselt kättesaamatu' : null;
        }
        $code = (int) ( $res['http_code'] ?? 0 );
        $text = (string) ( $res['message'] ?? '' ) . ' ' . (string) ( $res['raw'] ?? '' );
        if ( $code >= 500 && empty( $res['response'] ) ) return 'Vaheserver ei vasta (HTTP ' . $code . ')';
        foreach ( [ 'cURL error', 'timed out', 'Connection refused', 'Could not resolve', 'Failed to connect', 'ERR_NGROK', 'vigane JSON' ] as $n ) {
            if ( stripos( $text, $n ) !== false ) return 'Vaheserveriga ei saa ühendust';
        }
        return null;
    }

    public static function humanize_error( array $res ): string {
        $msg = (string) ( $res['response']['result']['message'] ?? '' );
        if ( $msg === '' ) $msg = (string) ( $res['response']['message'] ?? $res['message'] ?? '' );
        if ( $msg === 'Handler returned failure' ) $msg = '';
        $t = self::transient_summary( $res );
        if ( $t !== null && empty( $res['response']['result'] ) ) return $t . ' — proovitakse automaatselt uuesti.';
        return $msg !== '' ? $msg : 'Tundmatu viga Smart Accountsi saatmisel (HTTP ' . ( $res['http_code'] ?? '?' ) . ').';
    }

    public static function record_success( \WC_Order $order, array $res, array $payload, string $how ): void {
        $result = $res['response']['result'] ?? [];
        $order->update_meta_data( '_swi_sent_smartaccounts', current_time( 'mysql' ) );
        $order->update_meta_data( '_swi_sa_invoice_number', (string) ( $result['number'] ?? $payload['number'] ?? '' ) );
        if ( ! empty( $result['invoice_id'] ) ) $order->update_meta_data( '_swi_sa_invoice_id', (string) $result['invoice_id'] );
        foreach ( [ '_swi_smartaccounts_send_error', '_swi_smartaccounts_build_error', '_swi_smartaccounts_retry', '_swi_smartaccounts_retry_count' ] as $k ) {
            $order->delete_meta_data( $k );
        }
        $order->save();
        $existed = str_contains( (string) ( $result['message'] ?? '' ), 'juba olemas' );
        $order->add_order_note( 'Smart Accounts: arve ' . ( $payload['number'] ?? '' ) . ' edastatud (' . $how . ')' . ( $existed ? ' — oli Smart Accountsis juba olemas' : '' ) . '.' );
        swi_sa_log_send_history( $order->get_id(), 'ok', $how . ': ' . ( $payload['number'] ?? '' ) );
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
        $order->add_order_note( 'Smart Accounts: edastamine ebaõnnestus (' . $how . ( $transient ? ', katse ' . ( $count + 1 ) : '' ) . ') — ' . $msg );
        swi_sa_log_send_history( $order->get_id(), 'error', $how . ': ' . $msg );
        return $msg;
    }
}
