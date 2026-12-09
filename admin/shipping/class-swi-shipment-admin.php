<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Punktikullerite saadetised (ühine): tellimuse lehe kast, saadetise loomine, pakisilt, jälgimine e-kirjas,
 * automaatne saatmine. Vaheserver: POST /api/<api>/shipment, GET /api/<api>/label, GET /api/<api>/test.
 * Meta: _swi_ship_barcode, _swi_ship_carrier, _swi_ship_error.
 */
class SWI_Shipment_Admin {

    public static function init(): void {
        add_action( 'woocommerce_admin_order_data_after_shipping_address', [ __CLASS__, 'order_box' ] );
        add_action( 'wp_ajax_swi_ship_create', [ __CLASS__, 'ajax_create' ] );
        add_action( 'wp_ajax_swi_ship_label', [ __CLASS__, 'ajax_label' ] );
        add_action( 'woocommerce_order_status_processing', [ __CLASS__, 'maybe_auto_send' ], 30 );
        add_action( 'woocommerce_order_status_completed', [ __CLASS__, 'maybe_auto_send' ], 30 );
        add_action( 'woocommerce_email_order_details', [ __CLASS__, 'email_tracking' ], 5, 4 );
        foreach ( SWI_Carriers::all() as $key => $c ) {
            if ( ! SWI_Carriers::enabled( $c ) ) continue;   // välja lülitatud kuller ei vasta
            add_action( 'wp_ajax_swi_' . $key . '_connection_test', fn() => swi_ajax_connection_test( $c['api'] . '/test', $c['prefix'] . '_license_key' ) );
        }
    }

    private static function api( array $c, string $method, string $path, array $body = [] ): array {
        $key = trim( (string) SWI_Carriers::opt( $c, 'license_key' ) );
        if ( $key === '' ) return [ 'ok' => false, 'error' => $c['label'] . ': litsentsi võti puudub seadetest.' ];
        $url  = rtrim( LocalApiClient::get_base_url_public(), '/' ) . '/api/' . $c['api'] . '/' . $path;
        $args = [ 'method' => $method, 'timeout' => 30, 'headers' => [ 'X-License-Token' => $key, 'Accept' => 'application/json', 'Content-Type' => 'application/json' ] ];
        if ( $method === 'GET' ) $url = add_query_arg( $body, $url ); else $args['body'] = wp_json_encode( $body );
        $resp = wp_remote_request( $url, $args );
        if ( is_wp_error( $resp ) ) return [ 'ok' => false, 'error' => 'Vaheserveriga ei saa ühendust: ' . $resp->get_error_message() ];
        $type = (string) wp_remote_retrieve_header( $resp, 'content-type' );
        $code = (int) wp_remote_retrieve_response_code( $resp );
        if ( $code === 200 && str_contains( $type, 'pdf' ) ) return [ 'ok' => true, 'pdf' => wp_remote_retrieve_body( $resp ) ];
        $data = json_decode( wp_remote_retrieve_body( $resp ), true );
        if ( ! is_array( $data ) ) return [ 'ok' => false, 'error' => 'Vaheserver ei vasta (HTTP ' . $code . ').' ];
        return ! empty( $data['ok'] ) ? [ 'ok' => true ] + $data : [ 'ok' => false, 'error' => (string) ( $data['error'] ?? 'HTTP ' . $code ) ];
    }

    /** Saadetise loomine. Tagastab vöötkoodi või WP_Error. */
    public static function create( WC_Order $order ) {
        $c = SWI_Carriers::for_order( $order );
        if ( ! $c ) return new WP_Error( 'no_carrier', 'Tellimusel pole punktikulleri tarneviisi.' );
        if ( ! SWI_Carriers::enabled( $c ) ) return new WP_Error( 'disabled', $c['label'] . ' on välja lülitatud.' );
        if ( $b = $order->get_meta( '_swi_ship_barcode' ) ) return $b;
        $point = (string) $order->get_meta( '_swi_pickup_code' );
        $info  = null;
        if ( SWI_Carriers::is_pickup( $c ) ) {
            if ( $point === '' ) return new WP_Error( 'no_point', 'Tellimusel pole valitud ' . $c['point'] . 'i.' );
            if ( class_exists( $c['class'] ) ) $info = call_user_func( [ $c['class'], 'find_point' ], $order->get_shipping_country() ?: $order->get_billing_country() ?: 'EE', $point );
        }

        $weight = 0.0;
        foreach ( $order->get_items() as $it ) {
            $p = $it->get_product();
            if ( $p && $p->get_weight() ) $weight += (float) wc_get_weight( $p->get_weight(), 'kg' ) * (float) $it->get_quantity();
        }
        $name = trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ) ?: trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
        $r = self::api( $c, 'POST', 'shipment', [
            'order_id'  => $order->get_order_number(),
            'channel'   => $c['channel'],
            'point'     => $point,
            'point_info'=> $info,
            'weight'    => round( max( 0.1, $weight ?: 1.0 ), 3 ),
            'cod'       => null,
            'recipient' => [
                'name'     => $name,
                'company'  => $order->get_shipping_company() ?: $order->get_billing_company(),
                'phone'    => $order->get_billing_phone() ?: $order->get_shipping_phone(),
                'email'    => $order->get_billing_email(),
                'country'  => $order->get_shipping_country() ?: $order->get_billing_country(),
                'postcode' => $order->get_shipping_postcode() ?: $order->get_billing_postcode(),
                'city'     => $order->get_shipping_city() ?: $order->get_billing_city(),
                'address'  => trim( ( $order->get_shipping_address_1() ?: $order->get_billing_address_1() ) . ' ' . $order->get_shipping_address_2() ),
            ],
            'sender'    => [
                'name'     => SWI_Carriers::opt( $c, 'sender_name', get_bloginfo( 'name' ) ) ?: get_bloginfo( 'name' ),
                'phone'    => SWI_Carriers::opt( $c, 'sender_phone' ),
                'email'    => SWI_Carriers::opt( $c, 'sender_email', get_option( 'admin_email' ) ) ?: get_option( 'admin_email' ),
                'country'  => explode( ':', (string) get_option( 'woocommerce_default_country', 'EE' ) )[0],
                'postcode' => get_option( 'woocommerce_store_postcode', '' ),
                'city'     => get_option( 'woocommerce_store_city', '' ),
                'address'  => trim( get_option( 'woocommerce_store_address', '' ) . ' ' . get_option( 'woocommerce_store_address_2', '' ) ),
            ],
        ] );
        if ( ! $r['ok'] || empty( $r['barcode'] ) ) {
            $msg = $r['error'] ?? 'Kuller ei tagastanud vöötkoodi.';
            $order->update_meta_data( '_swi_ship_error', $msg );
            $order->save();
            $order->add_order_note( $c['label'] . ': saadetise loomine ebaõnnestus — ' . $msg );
            return new WP_Error( 'api', $msg );
        }
        $barcode = sanitize_text_field( (string) $r['barcode'] );
        $order->update_meta_data( '_swi_ship_barcode', $barcode );
        $order->update_meta_data( '_swi_ship_carrier', $c['key'] );
        $order->delete_meta_data( '_swi_ship_error' );
        $order->save();
        $order->add_order_note( $c['label'] . ': saadetis loodud, jälgimiskood ' . $barcode . '.' );
        return $barcode;
    }

    public static function maybe_auto_send( $order_id ): void {
        $order = wc_get_order( $order_id );
        if ( ! $order || ! ( $c = SWI_Carriers::for_order( $order ) ) || SWI_Carriers::opt( $c, 'auto_send' ) !== 'yes' ) return;
        if ( $order->get_meta( '_swi_ship_barcode' ) || $order->get_meta( '_swi_ship_error' ) ) return;
        self::create( $order );
    }

    private static function guard(): WC_Order {
        check_ajax_referer( 'swi_ship', 'nonce' );
        if ( ! current_user_can( 'edit_shop_orders' ) ) wp_send_json_error( [ 'error' => 'Puuduvad õigused.' ] );
        $order = wc_get_order( absint( $_REQUEST['order_id'] ?? 0 ) );
        if ( ! $order ) wp_send_json_error( [ 'error' => 'Tellimust ei leitud.' ] );
        return $order;
    }

    public static function ajax_create(): void {
        $order = self::guard();
        $order->delete_meta_data( '_swi_ship_error' );
        $order->save();
        $r = self::create( $order );
        is_wp_error( $r ) ? wp_send_json_error( [ 'error' => $r->get_error_message() ] ) : wp_send_json_success( [ 'barcode' => $r ] );
    }

    public static function ajax_label(): void {
        $order   = self::guard();
        $c       = SWI_Carriers::for_order( $order );
        $barcode = (string) $order->get_meta( '_swi_ship_barcode' );
        if ( ! $c || $barcode === '' ) wp_die( 'Saadetist pole loodud.' );
        $r = self::api( $c, 'GET', 'label', [ 'barcode' => $barcode ] );
        if ( empty( $r['pdf'] ) ) wp_die( esc_html( $r['error'] ?? 'Pakisilti ei saadud.' ) );
        if ( ( $st = SWI_Carriers::opt( $c, 'status_after_label' ) ) && 'wc-' . $order->get_status() !== $st ) {
            $order->update_status( substr( $st, 3 ), $c['label'] . ': pakisilt prinditud.' );
        }
        nocache_headers();
        header( 'Content-Type: application/pdf' );
        header( 'Content-Disposition: inline; filename="pakisilt-' . sanitize_file_name( $barcode ) . '.pdf"' );
        echo $r['pdf']; // phpcs:ignore WordPress.Security.EscapeOutput
        exit;
    }

    public static function order_box( $order ): void {
        if ( ! ( $order instanceof WC_Order ) || ! ( $c = SWI_Carriers::for_order( $order ) ) ) return;
        $barcode = (string) $order->get_meta( '_swi_ship_barcode' );
        $error   = (string) $order->get_meta( '_swi_ship_error' );
        $nonce   = wp_create_nonce( 'swi_ship' );
        $on      = SWI_Carriers::enabled( $c );
        ?>
        <div class="swi-ship-box" style="margin-top:12px;padding:12px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;">
            <strong style="font-size:12px;"><?php echo esc_html( $c['icon'] . ' ' . $c['label'] ); ?></strong>
            <?php if ( SWI_Carriers::is_pickup( $c ) ) : ?><div style="font-size:13px;margin:4px 0;"><?php echo esc_html( ucfirst( $c['point'] ) ); ?>: <?php echo esc_html( $order->get_meta( '_swi_pickup_name' ) ?: '— valimata —' ); ?></div><?php endif; ?>
            <?php if ( $barcode ) : ?>
                <div style="font-size:12px;color:#374151;">Jälgimiskood: <a href="<?php echo esc_url( $c['tracking'] . rawurlencode( $barcode ) ); ?>" target="_blank"><?php echo esc_html( $barcode ); ?></a></div>
                <a class="button button-small" style="margin-top:6px;" target="_blank" href="<?php echo esc_url( admin_url( 'admin-ajax.php?action=swi_ship_label&order_id=' . $order->get_id() . '&nonce=' . $nonce ) ); ?>">Prindi pakisilt</a>
            <?php else : ?>
                <?php if ( $error ) : ?><div style="font-size:12px;color:#dc2626;margin:4px 0;">✗ <?php echo esc_html( $error ); ?></div><?php endif; ?>
                <button type="button" class="button button-small swi-ship-create" data-order="<?php echo (int) $order->get_id(); ?>" data-nonce="<?php echo esc_attr( $nonce ); ?>"<?php disabled( ! $on ); ?>>Loo saadetis</button>
                <span class="swi-ship-msg" style="font-size:12px;margin-left:6px;"></span>
                <script>
                jQuery(function($){ $('.swi-ship-create').off('click.swi').on('click.swi', function(){
                    var b = $(this), m = b.next('.swi-ship-msg'); b.prop('disabled', true); m.css('color','#6b7280').text('Loon saadetist…');
                    $.post(ajaxurl, {action:'swi_ship_create', order_id:b.data('order'), nonce:b.data('nonce')}, function(r){
                        if (r.success) { m.css('color','#16a34a').text('✓ ' + r.data.barcode); setTimeout(function(){ location.reload(); }, 900); }
                        else { b.prop('disabled', false); m.css('color','#dc2626').text('✗ ' + ((r.data && r.data.error) || 'Viga')); }
                    }).fail(function(){ b.prop('disabled', false); m.css('color','#dc2626').text('✗ Serveri viga'); });
                }); });
                </script>
            <?php endif; ?>
        </div>
        <?php
    }

    public static function email_tracking( $order, $sent_to_admin, $plain_text, $email ): void {
        if ( ! ( $order instanceof WC_Order ) || ! ( $c = SWI_Carriers::for_order( $order ) ) || SWI_Carriers::opt( $c, 'add_tracking', 'yes' ) !== 'yes' ) return;
        if ( ! ( $barcode = (string) $order->get_meta( '_swi_ship_barcode' ) ) ) return;
        $url = $c['tracking'] . rawurlencode( $barcode );
        if ( $plain_text ) { echo "\nSinu pakk on teel (" . $c['label'] . "). Jälgimiskood: " . $barcode . "\n" . $url . "\n"; return; }
        echo '<p style="margin:16px 0;">Sinu pakk on teel — <strong>' . esc_html( $c['label'] ) . '</strong>.<br>Jälgimiskood: <strong>' . esc_html( $barcode ) . '</strong> — <a href="' . esc_url( $url ) . '">Jälgi pakki</a></p>';
    }
}
