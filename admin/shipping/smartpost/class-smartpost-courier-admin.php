<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SWI_Smartpost_Courier_Admin {

    public function __construct() {
        add_action( 'woocommerce_admin_order_data_after_shipping_address', [ $this, 'show_order_info' ] );
        add_action( 'wp_ajax_swi_spc_send',  [ $this, 'ajax_send' ] );
        if ( get_option( 'swi_spc_enable' ) === 'yes' ) {
            add_action( 'wp_ajax_swi_spc_connection_test', fn() => swi_ajax_connection_test( 'smartpost/test', 'swi_spc_license_key' ) );
        }
        add_action( 'wp_ajax_swi_spc_label', [ $this, 'ajax_label' ] );

        if ( get_option( 'swi_spc_auto_send' ) === 'yes' ) {
            add_action( 'woocommerce_order_status_processing', [ $this, 'maybe_auto_send' ] );
            add_action( 'woocommerce_order_status_completed',  [ $this, 'maybe_auto_send' ] );
        }

        if ( get_option( 'swi_spc_add_tracking' ) === 'yes' ) {
            add_action( 'woocommerce_email_order_details', [ $this, 'add_tracking_to_email' ], 10, 4 );
        }
    }

    private function order_uses_courier( WC_Order $order ): bool {
        foreach ( $order->get_shipping_methods() as $method ) {
            if ( strpos( $method->get_method_id(), 'swi_smartpost_courier' ) !== false ) {
                return true;
            }
        }
        return false;
    }

    // -------------------------------------------------------------------------
    // Shared send logic (used by AJAX handler + auto-send)
    // Returns barcode string on success, WP_Error on failure.
    // -------------------------------------------------------------------------
    private function do_send( WC_Order $order ) {
        $order_id = $order->get_id();

        if ( $order->get_meta( SWI_Smartpost_Courier_Shipping::BARCODE_META ) ) {
            return new WP_Error( 'already_sent', __( 'Parcel data has already been sent.', 'smart-wp-integrations' ) );
        }

        $license_key = get_option( 'swi_spc_license_key', '' );
        if ( ! $license_key ) {
            return new WP_Error( 'no_license', __( 'Smartpost courier license key is missing in settings.', 'smart-wp-integrations' ) );
        }

        $time      = $order->get_meta( SWI_Smartpost_Courier_Shipping::PICKUP_TIME_META );
        $firstname = $order->get_billing_first_name();
        $lastname  = $order->get_billing_last_name();
        if ( $order->get_shipping_first_name() && $order->get_shipping_last_name() ) {
            $firstname = $order->get_shipping_first_name();
            $lastname  = $order->get_shipping_last_name();
        }

        $payload = [
            'order_id'    => $order_id,
            'pickup_time' => (int) $time,
            'content'     => swi_shipping_content( $order ),
            'sender'      => swi_shipping_sender( 'swi_spc' ),
            'recipient'   => [
                'name'  => trim( $firstname . ' ' . $lastname ),
                'phone' => $order->get_billing_phone(),
                'email' => $order->get_billing_email(),
            ],
            'destination' => [
                'address_1' => $order->get_shipping_address_1(),
                'address_2' => $order->get_shipping_address_2(),
                'city'      => $order->get_shipping_city(),
                'postcode'  => $order->get_shipping_postcode(),
                'country'   => $order->get_shipping_country(),
            ],
        ];

        $base_url = rtrim( get_option( 'smart_wp_integration_server_url', '' ), '/' ) ?: 'http://172.168.10.105';
        $resp = wp_remote_post( $base_url . '/api/smartpost/courier/shipment', [
            'timeout' => 15,
            'headers' => [
                'Content-Type'    => 'application/json',
                'Accept'          => 'application/json',
                'X-License-Token' => $license_key,
            ],
            'body' => wp_json_encode( $payload ),
        ] );

        if ( is_wp_error( $resp ) ) {
            return $resp;
        }

        $code = wp_remote_retrieve_response_code( $resp );
        $body = json_decode( wp_remote_retrieve_body( $resp ), true );

        if ( $code !== 200 || empty( $body['barcode'] ) ) {
            $msg = $body['error'] ?? ( __( 'Smartpost API error (HTTP ', 'smart-wp-integrations' ) . $code . ')' );
            return new WP_Error( 'api_error', $msg );
        }

        $barcode = sanitize_text_field( $body['barcode'] );
        $order->update_meta_data( SWI_Smartpost_Courier_Shipping::BARCODE_META, $barcode );
        $order->add_order_note( __( 'Smartpost courier', 'smart-wp-integrations' ) . __( ': shipment created, tracking code ', 'smart-wp-integrations' ) . $barcode . '.' );
        $order->save();
        SWI_Smartpost_Tracking::shipment_created( $order, 'spc', (string) $barcode );

        // Saada pakisildi koopia e-mailile kui seadistatud
        if ( get_option( 'swi_spc_send_label_copy' ) === 'yes' ) {
            $copy_email = get_option( 'swi_spc_label_email', '' );
            if ( $copy_email ) {
                $this->send_label_email( $order_id, $barcode, $copy_email, $license_key, $base_url );
            }
        }

        return $barcode;
    }

    private function send_label_email( int $order_id, string $barcode, string $to, string $license_key, string $base_url ): void {
        $size = get_option( 'swi_spc_label_size', 'A5' );
        $resp = wp_remote_get(
            $base_url . '/api/smartpost/courier/label?barcode=' . urlencode( $barcode ) . '&order_id=' . $order_id . '&size=' . urlencode( $size ),
            [
                'timeout' => 30,
                'headers' => [
                    'Accept'          => 'application/pdf',
                    'X-License-Token' => $license_key,
                ],
            ]
        );

        if ( is_wp_error( $resp ) || wp_remote_retrieve_response_code( $resp ) !== 200 ) {
            return;
        }

        $pdf  = wp_remote_retrieve_body( $resp );
        $dest = sys_get_temp_dir() . '/pakisilt_' . $order_id . '_' . uniqid() . '.pdf';
        file_put_contents( $dest, $pdf ); // phpcs:ignore WordPress.WP.AlternativeFunctions

        wp_mail(
            $to,
            __( 'Parcel label for order #', 'smart-wp-integrations' ) . $order_id,
            __( 'Attached is the parcel label for order #', 'smart-wp-integrations' ) . $order_id . __( '. Tracking code: ', 'smart-wp-integrations' ) . $barcode,
            [],
            [ $dest ]
        );

        @unlink( $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
    }

    // -------------------------------------------------------------------------
    // Auto-send kui tellimuse olek muutub
    // -------------------------------------------------------------------------
    public function maybe_auto_send( int $order_id ): void {
        $order = wc_get_order( $order_id );
        if ( ! $order || ! $this->order_uses_courier( $order ) ) return;
        if ( $order->get_meta( SWI_Smartpost_Courier_Shipping::BARCODE_META ) ) return;

        $result = $this->do_send( $order );
        if ( is_wp_error( $result ) ) {
            $order->add_order_note( __( 'Smartpost courier — automatic sending failed: ', 'smart-wp-integrations' ) . $result->get_error_message() );
        }
    }

    // -------------------------------------------------------------------------
    // Jälgimisinfo täidetud tellimuse emailis
    // -------------------------------------------------------------------------
    public function add_tracking_to_email( WC_Order $order, bool $sent_to_admin, bool $plain_text, object $email ): void {
        // Kõik kliendi tellimuse kirjad pärast saadetise loomist (mitte ainult „Täidetud“)
        if ( ! SWI_Smartpost_Tracking::email_wants_tracking( $email, $sent_to_admin ) ) return;

        $barcode = $order->get_meta( SWI_Smartpost_Courier_Shipping::BARCODE_META );
        if ( ! $barcode || ! $this->order_uses_courier( $order ) ) return;

        $url = swi_smartpost_tracking_url( (string) $barcode );

        if ( $plain_text ) {
            echo __( '
Your parcel is on its way. Tracking code: ', 'smart-wp-integrations' ) . $barcode . __( '
Track parcel: ', 'smart-wp-integrations' ) . $url . "\n";
        } else {
            echo '<p style="margin:16px 0;">' . esc_html__( 'Your parcel is on its way —', 'smart-wp-integrations' ) . ' <strong>' . esc_html__( 'Smartpost courier', 'smart-wp-integrations' ) . '</strong>.<br>'
                . esc_html__( 'Tracking code:', 'smart-wp-integrations' ) . ' <strong>' . esc_html( $barcode ) . '</strong> &mdash; '
                . '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Track parcel', 'smart-wp-integrations' ) . '</a></p>';
        }
    }

    // -------------------------------------------------------------------------
    // Order admin info boks
    // -------------------------------------------------------------------------
    public function show_order_info( WC_Order $order ): void {
        if ( ! $this->order_uses_courier( $order ) ) return;

        $time     = $order->get_meta( SWI_Smartpost_Courier_Shipping::PICKUP_TIME_META );
        $barcode  = $order->get_meta( SWI_Smartpost_Courier_Shipping::BARCODE_META );
        $times    = SWI_Smartpost_Courier_Shipping::get_pickup_times();
        $nonce    = wp_create_nonce( 'swi_spc_nonce' );
        $order_id = $order->get_id();
        ?>
        <div style="margin-top:12px;padding:12px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:6px;">
            <strong style="font-size:12px;color:#1d4ed8;"><?php esc_html_e( '🚚 Smartpost courier', 'smart-wp-integrations' ); ?></strong><br>
            <?php if ( $time ) : ?>
            <span style="font-size:13px;color:#111827;display:block;margin:4px 0;">
                <?php esc_html_e( 'Delivery time:', 'smart-wp-integrations' ); ?> <?php echo esc_html( $times[ $time ] ?? $time ); ?>
            </span>
            <?php endif; ?>
            <?php if ( $barcode ) : ?>
            <span style="font-size:12px;color:#6b7280;"><?php esc_html_e( 'Barcode:', 'smart-wp-integrations' ); ?> <?php echo esc_html( $barcode ); ?></span>
            <div style="margin-top:8px;">
                <a href="<?php echo esc_url( admin_url( 'admin-ajax.php?action=swi_spc_label&order_id=' . $order_id . '&nonce=' . $nonce ) ); ?>"
                   target="_blank" class="button button-small"><?php esc_html_e( '📄 Print parcel label', 'smart-wp-integrations' ); ?></a>
            </div>
            <?php else : ?>
            <div style="margin-top:8px;">
                <button type="button" class="button button-small"
                        id="swi-spc-send-btn-<?php echo esc_attr( $order_id ); ?>"
                        onclick="swiSpcSend(<?php echo (int) $order_id; ?>, '<?php echo esc_js( $nonce ); ?>')">
                    <?php esc_html_e( '📤 Send to server', 'smart-wp-integrations' ); ?>
                </button>
                <span id="swi-spc-send-result-<?php echo esc_attr( $order_id ); ?>" style="margin-left:8px;font-size:13px;"></span>
            </div>
            <script>
            function swiSpcSend(orderId, nonce) {
                if ( ! confirm(<?php echo wp_json_encode( __( 'Send parcel data to the Smartpost server?', 'smart-wp-integrations' ) ); ?>) ) return;
                var btn = document.getElementById('swi-spc-send-btn-' + orderId);
                var res = document.getElementById('swi-spc-send-result-' + orderId);
                btn.disabled = true;
                res.textContent = <?php echo wp_json_encode( __( 'Sending...', 'smart-wp-integrations' ) ); ?>;
                res.style.color = '#6b7280';
                jQuery.post(ajaxurl, {action: 'swi_spc_send', order_id: orderId, nonce: nonce}, function(r) {
                    btn.disabled = false;
                    if (r.success) {
                        res.style.color = '#16a34a';
                        res.textContent = <?php echo wp_json_encode( __( '✓ Sent. Barcode: ', 'smart-wp-integrations' ) ); ?> + (r.data.barcode || '');
                        setTimeout(function(){ location.reload(); }, 1500);
                    } else {
                        res.style.color = '#dc2626';
                        res.textContent = '✗ ' + (r.data && r.data.error ? r.data.error : <?php echo wp_json_encode( __( 'Error', 'smart-wp-integrations' ) ); ?>);
                    }
                }).fail(function() {
                    btn.disabled = false;
                    res.style.color = '#dc2626';
                    res.textContent = <?php echo wp_json_encode( __( '✗ Server error', 'smart-wp-integrations' ) ); ?>;
                });
            }
            </script>
            <?php endif; ?>
        </div>
        <?php
    }

    // -------------------------------------------------------------------------
    // AJAX: saada serverisse
    // -------------------------------------------------------------------------
    public function ajax_send(): void {
        check_ajax_referer( 'swi_spc_nonce', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }

        $order_id = absint( $_POST['order_id'] ?? 0 );
        $order    = wc_get_order( $order_id );
        if ( ! $order ) {
            wp_send_json_error( [ 'error' => __( 'Order not found.', 'smart-wp-integrations' ) ] );
        }

        $result = $this->do_send( $order );

        if ( is_wp_error( $result ) ) {
            wp_send_json_error( [ 'error' => $result->get_error_message() ] );
        }

        wp_send_json_success( [ 'barcode' => $result ] );
    }

    // -------------------------------------------------------------------------
    // AJAX: prindi pakisilt
    // -------------------------------------------------------------------------
    public function ajax_label(): void {
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['nonce'] ?? '' ) ), 'swi_spc_nonce' ) ) {
            wp_die( __( 'Invalid nonce.', 'smart-wp-integrations' ) );
        }
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( __( 'Insufficient permissions.', 'smart-wp-integrations' ) );
        }

        $order_id = absint( $_GET['order_id'] ?? 0 );
        $order    = wc_get_order( $order_id );
        if ( ! $order ) wp_die( __( 'Order not found.', 'smart-wp-integrations' ) );

        $barcode     = $order->get_meta( SWI_Smartpost_Courier_Shipping::BARCODE_META );
        $license_key = get_option( 'swi_spc_license_key', '' );
        if ( ! $barcode || ! $license_key ) wp_die( __( 'Barcode or license key is missing.', 'smart-wp-integrations' ) );

        $size     = get_option( 'swi_spc_label_size', 'A5' );
        $base_url = rtrim( get_option( 'smart_wp_integration_server_url', '' ), '/' ) ?: 'http://172.168.10.105';
        $resp = wp_remote_get(
            $base_url . '/api/smartpost/courier/label?barcode=' . urlencode( $barcode ) . '&order_id=' . $order_id . '&size=' . urlencode( $size ),
            [
                'timeout' => 30,
                'headers' => [
                    'Accept'          => 'application/pdf',
                    'X-License-Token' => $license_key,
                ],
            ]
        );

        if ( is_wp_error( $resp ) ) {
            wp_die( $resp->get_error_message() );
        }

        $pdf  = wp_remote_retrieve_body( $resp );
        $code = wp_remote_retrieve_response_code( $resp );

        if ( $code !== 200 || empty( $pdf ) ) {
            wp_die( __( 'Failed to load the parcel label (HTTP ', 'smart-wp-integrations' ) . $code . ').' );
        }

        // Muuda tellimuse olek peale printimist kui seadistatud
        $new_status = get_option( 'swi_spc_status_after_label', '' );
        if ( $new_status && ! $order->has_status( $new_status ) ) {
            $order->update_status( $new_status );
        }

        header( 'Content-Type: application/pdf' );
        header( 'Content-Disposition: attachment; filename="pakisilt_' . $order_id . '.pdf"' );
        header( 'Content-Length: ' . strlen( $pdf ) );
        echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput
        exit;
    }
}
