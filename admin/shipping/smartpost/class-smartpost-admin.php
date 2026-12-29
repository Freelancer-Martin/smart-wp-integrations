<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SWI_Smartpost_Admin {

    const BARCODE_META = '_swi_smartpost_barcode';

    public function __construct() {
        add_action( 'woocommerce_admin_order_data_after_shipping_address', [ $this, 'show_parcel_info' ] );
        add_action( 'wp_ajax_swi_smartpost_flush_cache',                   [ $this, 'handle_flush_cache' ] );
        if ( get_option( 'swi_smartpost_enable' ) === 'yes' ) {
            add_action( 'wp_ajax_swi_sp_connection_test', fn() => swi_ajax_connection_test( 'smartpost/test', 'swi_smartpost_license_key' ) );
        }
        add_action( 'wp_ajax_swi_sp_manual_send',                          [ $this, 'ajax_send' ] );
        add_action( 'wp_ajax_swi_sp_get_label',                            [ $this, 'ajax_label' ] );

        if ( get_option( 'swi_smartpost_auto_send' ) === 'yes' ) {
            add_action( 'woocommerce_order_status_processing', [ $this, 'maybe_auto_send' ] );
            add_action( 'woocommerce_order_status_completed',  [ $this, 'maybe_auto_send' ] );
        }

        if ( get_option( 'swi_smartpost_add_tracking' ) === 'yes' ) {
            add_action( 'woocommerce_email_order_details', [ $this, 'add_tracking_to_email' ], 10, 4 );
        }
    }

    private function order_uses_smartpost( WC_Order $order ): bool {
        foreach ( $order->get_shipping_methods() as $method ) {
            if ( $method->get_method_id() === 'swi_smartpost' ) {
                return true;
            }
        }
        return false;
    }

    private function do_send( WC_Order $order ) {
        $order_id = $order->get_id();

        if ( $order->get_meta( self::BARCODE_META ) ) {
            return new WP_Error( 'already_sent', __( 'Parcel data has already been sent.', 'smart-wp-integrations' ) );
        }

        $pup_code = $order->get_meta( '_swi_smartpost_pup_code' );
        if ( ! $pup_code ) {
            return new WP_Error( 'no_pup', __( 'No parcel locker selected.', 'smart-wp-integrations' ) );
        }

        $license_key = get_option( 'swi_smartpost_license_key', '' );
        if ( ! $license_key ) {
            return new WP_Error( 'no_license', __( 'Smartpost license key is missing in settings.', 'smart-wp-integrations' ) );
        }

        $firstname = $order->get_billing_first_name();
        $lastname  = $order->get_billing_last_name();
        if ( $order->get_shipping_first_name() && $order->get_shipping_last_name() ) {
            $firstname = $order->get_shipping_first_name();
            $lastname  = $order->get_shipping_last_name();
        }

        $payload = [
            'order_id' => $order_id,
            'pup_code' => $pup_code,
            'pup_name' => (string) $order->get_meta( '_swi_smartpost_location_name' ),
            'country'  => strtoupper( $order->get_shipping_country() ?: $order->get_billing_country() ?: 'EE' ),
            'content'  => swi_shipping_content( $order ),
            'sender'   => swi_shipping_sender( 'swi_smartpost' ),
            'recipient' => [
                'name'  => trim( $firstname . ' ' . $lastname ),
                'phone' => $order->get_billing_phone(),
                'email' => $order->get_billing_email(),
            ],
        ];

        $base_url = rtrim( get_option( 'smart_wp_integration_server_url', '' ), '/' ) ?: 'http://172.168.10.105';
        $resp = wp_remote_post( $base_url . '/api/smartpost/parcel/shipment', [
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
        $order->update_meta_data( self::BARCODE_META, $barcode );
        $order->add_order_note( __( 'Smartpost parcel locker', 'smart-wp-integrations' ) . __( ': shipment created, tracking code ', 'smart-wp-integrations' ) . $barcode . '.' );
        $order->save();
        SWI_Smartpost_Tracking::shipment_created( $order, 'smartpost', (string) $barcode );

        if ( get_option( 'swi_smartpost_send_label_copy' ) === 'yes' ) {
            $copy_email = get_option( 'swi_smartpost_label_email', '' );
            if ( $copy_email ) {
                $this->send_label_email( $order_id, $barcode, $copy_email, $license_key, $base_url );
            }
        }

        return $barcode;
    }

    private function send_label_email( int $order_id, string $barcode, string $to, string $license_key, string $base_url ): void {
        $size = get_option( 'swi_smartpost_label_size', 'A5' );
        $resp = wp_remote_get(
            $base_url . '/api/smartpost/parcel/label?barcode=' . urlencode( $barcode ) . '&order_id=' . $order_id . '&size=' . urlencode( $size ),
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
        $dest = sys_get_temp_dir() . '/pakisilt_sp_' . $order_id . '_' . uniqid() . '.pdf';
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

    public function maybe_auto_send( int $order_id ): void {
        $order = wc_get_order( $order_id );
        if ( ! $order || ! $this->order_uses_smartpost( $order ) ) return;
        if ( $order->get_meta( self::BARCODE_META ) ) return;

        $result = $this->do_send( $order );
        if ( is_wp_error( $result ) ) {
            $order->add_order_note( __( 'Smartpost parcel locker — automatic sending failed: ', 'smart-wp-integrations' ) . $result->get_error_message() );
        }
    }

    public function add_tracking_to_email( WC_Order $order, bool $sent_to_admin, bool $plain_text, object $email ): void {
        // Kõik kliendi tellimuse kirjad pärast saadetise loomist (mitte ainult „Täidetud“)
        if ( ! SWI_Smartpost_Tracking::email_wants_tracking( $email, $sent_to_admin ) ) return;

        $barcode = $order->get_meta( self::BARCODE_META );
        if ( ! $barcode || ! $this->order_uses_smartpost( $order ) ) return;

        $url = swi_smartpost_tracking_url( (string) $barcode );

        if ( $plain_text ) {
            echo __( '
Your parcel is on its way. Tracking code: ', 'smart-wp-integrations' ) . $barcode . __( '
Track parcel: ', 'smart-wp-integrations' ) . $url . "\n";
        } else {
            echo '<p style="margin:16px 0;">' . esc_html__( 'Your parcel is on its way —', 'smart-wp-integrations' ) . ' <strong>' . esc_html__( 'Smartpost parcel locker', 'smart-wp-integrations' ) . '</strong>.<br>'
                . esc_html__( 'Tracking code:', 'smart-wp-integrations' ) . ' <strong>' . esc_html( $barcode ) . '</strong> &mdash; '
                . '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Track parcel', 'smart-wp-integrations' ) . '</a></p>';
        }
    }

    public function show_parcel_info( WC_Order $order ): void {
        $pup_code = $order->get_meta( '_swi_smartpost_pup_code' );
        $loc_name = $order->get_meta( '_swi_smartpost_location_name' );
        if ( ! $pup_code ) return;

        $barcode  = $order->get_meta( self::BARCODE_META );
        $order_id = $order->get_id();
        $nonce    = wp_create_nonce( 'swi_sp_admin_nonce' );
        ?>
        <div style="margin-top:12px;padding:10px 12px;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:6px;">
            <strong style="font-size:12px;color:#15803d;"><?php esc_html_e( '📦 Smartpost parcel locker', 'smart-wp-integrations' ); ?></strong><br>
            <span style="font-size:13px;color:#111827;"><?php echo esc_html( $loc_name ?: $pup_code ); ?></span>
            <span style="font-size:11px;color:#6b7280;margin-left:6px;">(<?php echo esc_html( $pup_code ); ?>)</span>
            <?php if ( $barcode ) : ?>
            <div style="margin-top:6px;">
                <span style="font-size:12px;color:#6b7280;"><?php esc_html_e( 'Barcode:', 'smart-wp-integrations' ); ?> <?php echo esc_html( $barcode ); ?></span>
                &nbsp;
                <a href="<?php echo esc_url( admin_url( 'admin-ajax.php?action=swi_sp_get_label&order_id=' . $order_id . '&nonce=' . $nonce ) ); ?>"
                   target="_blank" class="button button-small"><?php esc_html_e( '📄 Print parcel label', 'smart-wp-integrations' ); ?></a>
            </div>
            <?php else : ?>
            <div style="margin-top:6px;">
                <button type="button" class="button button-small"
                        id="swi-sp-send-btn-<?php echo esc_attr( $order_id ); ?>"
                        onclick="swiSpSend(<?php echo (int) $order_id; ?>, '<?php echo esc_js( $nonce ); ?>')">
                    <?php esc_html_e( '📤 Send to server', 'smart-wp-integrations' ); ?>
                </button>
                <span id="swi-sp-send-result-<?php echo esc_attr( $order_id ); ?>" style="margin-left:8px;font-size:13px;"></span>
            </div>
            <script>
            function swiSpSend(orderId, nonce) {
                if ( ! confirm(<?php echo wp_json_encode( __( 'Send parcel data to the Smartpost server?', 'smart-wp-integrations' ) ); ?>) ) return;
                var btn = document.getElementById('swi-sp-send-btn-' + orderId);
                var res = document.getElementById('swi-sp-send-result-' + orderId);
                btn.disabled = true;
                res.textContent = <?php echo wp_json_encode( __( 'Sending...', 'smart-wp-integrations' ) ); ?>;
                res.style.color = '#6b7280';
                jQuery.post(ajaxurl, {action: 'swi_sp_manual_send', order_id: orderId, nonce: nonce}, function(r) {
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

    public function ajax_send(): void {
        check_ajax_referer( 'swi_sp_admin_nonce', 'nonce' );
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

    public function ajax_label(): void {
        if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['nonce'] ?? '' ) ), 'swi_sp_admin_nonce' ) ) {
            wp_die( __( 'Invalid nonce.', 'smart-wp-integrations' ) );
        }
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_die( __( 'Insufficient permissions.', 'smart-wp-integrations' ) );
        }

        $order_id = absint( $_GET['order_id'] ?? 0 );
        $order    = wc_get_order( $order_id );
        if ( ! $order ) wp_die( __( 'Order not found.', 'smart-wp-integrations' ) );

        $barcode     = $order->get_meta( self::BARCODE_META );
        $license_key = get_option( 'swi_smartpost_license_key', '' );
        if ( ! $barcode || ! $license_key ) wp_die( __( 'Barcode or license key is missing.', 'smart-wp-integrations' ) );

        $size     = get_option( 'swi_smartpost_label_size', 'A5' );
        $base_url = rtrim( get_option( 'smart_wp_integration_server_url', '' ), '/' ) ?: 'http://172.168.10.105';
        $resp = wp_remote_get(
            $base_url . '/api/smartpost/parcel/label?barcode=' . urlencode( $barcode ) . '&order_id=' . $order_id . '&size=' . urlencode( $size ),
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

        $new_status = get_option( 'swi_smartpost_status_after_label', '' );
        if ( $new_status && ! $order->has_status( $new_status ) ) {
            $order->update_status( $new_status );
        }

        header( 'Content-Type: application/pdf' );
        header( 'Content-Disposition: attachment; filename="pakisilt_sp_' . $order_id . '.pdf"' );
        header( 'Content-Length: ' . strlen( $pdf ) );
        echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput
        exit;
    }

    public function handle_flush_cache(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
        }
        SWI_Smartpost_Shipping::flush_cache();
        wp_send_json_success( [ 'message' => __( 'Parcel locker cache cleared.', 'smart-wp-integrations' ) ] );
    }
}
