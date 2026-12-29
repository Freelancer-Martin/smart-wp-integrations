<?php
/**
 * Smartposti saadetiste jälgimine (pakiautomaat, Smartpost kuller EE, Itella kuller EU):
 *  - kliendile: valitud pakiautomaat ja jälgimiskood (kinnitusleht, Minu konto, e-kirjad);
 *  - teavitus kliendile saadetise loomisel (valikuline);
 *  - paki oleku sünkroonimine Smartposti API-st Laraveli kaudu (/api/smartpost/tracking), kord tunnis;
 *  - admin: olek + ajajoon tellimuse juures, „Uuenda olekut“, olekuveerg tellimuste nimekirjas;
 *  - valikuline: kättesaamisel tellimus „Täidetud“.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class SWI_Smartpost_Tracking {

    const EVENTS_META  = '_swi_sp_track_events';
    const STATUS_META  = '_swi_sp_track_status';
    const CHECKED_META = '_swi_sp_track_checked';
    const CRON_HOOK    = 'swi_smartpost_tracking_sync';
    const FINAL        = [ 'delivered', 'returned' ];
    const SYNC_DAYS    = 30;

    public static function init(): void {
        add_action( 'woocommerce_order_details_after_customer_details', [ __CLASS__, 'customer_locker' ], 20 );
        add_action( 'woocommerce_order_details_after_order_table',      [ __CLASS__, 'customer_tracking' ], 20 );
        add_action( 'woocommerce_email_customer_details',               [ __CLASS__, 'email_locker' ], 30, 3 );
        add_action( 'woocommerce_admin_order_data_after_shipping_address', [ __CLASS__, 'admin_status' ], 30 );
        add_action( 'wp_ajax_swi_sp_track_refresh', [ __CLASS__, 'ajax_refresh' ] );
        add_action( self::CRON_HOOK, [ __CLASS__, 'sync' ] );

        add_filter( 'manage_woocommerce_page_wc-orders_columns', [ __CLASS__, 'add_column' ], 30 );
        add_filter( 'manage_edit-shop_order_columns',            [ __CLASS__, 'add_column' ], 30 );
        add_action( 'manage_woocommerce_page_wc-orders_custom_column', [ __CLASS__, 'render_column' ], 10, 2 );
        add_action( 'manage_shop_order_posts_custom_column',           [ __CLASS__, 'render_column' ], 10, 2 );
    }

    /* ── Moodulid ─────────────────────────────────────────────────────────── */

    public static function modules(): array {
        return [
            'smartpost' => [ 'prefix' => 'swi_smartpost', 'meta' => '_swi_smartpost_barcode', 'method' => 'swi_smartpost',         'label' => __( 'Smartpost parcel locker', 'smart-wp-integrations' ), 'locker' => true ],
            'spc'       => [ 'prefix' => 'swi_spc',       'meta' => '_swi_spc_barcode',       'method' => 'swi_smartpost_courier', 'label' => __( 'Smartpost courier', 'smart-wp-integrations' ),       'locker' => false ],
            'iec'       => [ 'prefix' => 'swi_iec',       'meta' => '_swi_iec_barcode',       'method' => 'swi_itella_eu_courier', 'label' => __( 'Itella courier EU', 'smart-wp-integrations' ),       'locker' => false ],
        ];
    }

    /** Tellimuse Smartposti saadetis: mooduli andmed + 'key' + 'barcode' (või null). */
    public static function for_order( $order ): ?array {
        if ( ! $order instanceof WC_Order ) return null;
        foreach ( self::modules() as $key => $m ) {
            $barcode = (string) $order->get_meta( $m['meta'] );
            if ( $barcode !== '' ) return $m + [ 'key' => $key, 'barcode' => $barcode ];
        }
        return null;
    }

    private static function opt( array $m, string $name ): bool {
        return get_option( $m['prefix'] . '_' . $name ) === 'yes';
    }

    /* ── Olekud ───────────────────────────────────────────────────────────── */

    /** API ajatemplitest olek (viimane jõutud etapp). */
    public static function status_of( array $events ): string {
        if ( ! empty( $events['returnout'] ) || ! empty( $events['returntermout'] ) ) return 'returned';
        if ( ! empty( $events['returnin'] ) || ! empty( $events['returntermin'] ) )   return 'returning';
        if ( ! empty( $events['destinationout'] ) ) return 'delivered';
        if ( ! empty( $events['destinationin'] ) )  return 'ready';
        if ( ! empty( $events['termout'] ) )        return 'in_transit';
        if ( ! empty( $events['termin'] ) )         return 'sorting';
        if ( ! empty( $events['sourcein'] ) || ! empty( $events['sourceout'] ) ) return 'accepted';
        return 'created';
    }

    public static function status_label( string $status, bool $locker = true ): string {
        switch ( $status ) {
            case 'accepted':   return __( 'Handed over to Smartpost', 'smart-wp-integrations' );
            case 'sorting':    return __( 'At the sorting centre', 'smart-wp-integrations' );
            case 'in_transit': return __( 'On the way', 'smart-wp-integrations' );
            case 'ready':      return $locker ? __( 'Waiting in the parcel locker', 'smart-wp-integrations' ) : __( 'At the destination', 'smart-wp-integrations' );
            case 'delivered':  return $locker ? __( 'Picked up', 'smart-wp-integrations' ) : __( 'Delivered', 'smart-wp-integrations' );
            case 'returning':  return __( 'Being returned to the sender', 'smart-wp-integrations' );
            case 'returned':   return __( 'Returned to the sender', 'smart-wp-integrations' );
            default:           return __( 'Shipment created', 'smart-wp-integrations' );
        }
    }

    public static function status_color( string $status ): string {
        return [ 'delivered' => '#15803d', 'ready' => '#0369a1', 'returning' => '#b45309', 'returned' => '#b91c1c' ][ $status ] ?? '#4b5563';
    }

    public static function event_labels( bool $locker = true ): array {
        return [
            'generated'      => __( 'Shipment created', 'smart-wp-integrations' ),
            'sourcein'       => __( 'Dropped off in the parcel locker', 'smart-wp-integrations' ),
            'sourceout'      => __( 'Collected from the parcel locker', 'smart-wp-integrations' ),
            'termin'         => __( 'Registered at the sorting centre', 'smart-wp-integrations' ),
            'termout'        => __( 'Sorted, on the way to the destination', 'smart-wp-integrations' ),
            'destinationin'  => $locker ? __( 'Arrived in the destination parcel locker', 'smart-wp-integrations' ) : __( 'Arrived at the destination', 'smart-wp-integrations' ),
            'destinationout' => $locker ? __( 'Picked up by the recipient', 'smart-wp-integrations' ) : __( 'Delivered to the recipient', 'smart-wp-integrations' ),
            'returnin'       => __( 'Return: dropped off', 'smart-wp-integrations' ),
            'returnout'      => __( 'Return: delivered to the sender', 'smart-wp-integrations' ),
            'returntermin'   => __( 'Return: at the sorting centre', 'smart-wp-integrations' ),
            'returntermout'  => __( 'Return: sorted, on the way to the sender', 'smart-wp-integrations' ),
        ];
    }

    private static function fmt_time( string $iso ): string {
        $ts = strtotime( $iso );
        return $ts ? wp_date( 'd.m.Y H:i', $ts ) : $iso;
    }

    /* ── Kliendile ────────────────────────────────────────────────────────── */

    /** Valitud pakiautomaat (kinnitusleht, Minu konto). */
    public static function customer_locker( $order ): void {
        if ( ! $order instanceof WC_Order || ! ( $name = self::locker_name( $order ) ) ) return;
        echo '<section class="woocommerce-swi-pickup" style="margin-top:1em;"><h2 class="woocommerce-column__title">' . esc_html__( 'Parcel locker', 'smart-wp-integrations' ) . '</h2><p>'
            . esc_html( __( 'Smartpost parcel locker', 'smart-wp-integrations' ) . ': ' . $name ) . '</p></section>';
    }

    /** Valitud pakiautomaat kõigis tellimuse e-kirjades (ka poe „Uus tellimus“). */
    public static function email_locker( $order, $sent_to_admin = false, $plain_text = false ): void {
        if ( ! $order instanceof WC_Order || ! ( $name = self::locker_name( $order ) ) ) return;
        $label = __( 'Smartpost parcel locker', 'smart-wp-integrations' );
        if ( $plain_text ) {
            echo "\n" . __( 'Parcel locker', 'smart-wp-integrations' ) . ': ' . $label . ' – ' . $name . "\n";
            return;
        }
        echo '<p style="margin:0 0 16px;"><strong>' . esc_html__( 'Parcel locker', 'smart-wp-integrations' ) . ':</strong> ' . esc_html( $label . ' – ' . $name ) . '</p>';
    }

    private static function locker_name( WC_Order $order ): string {
        if ( ! $order->has_shipping_method( 'swi_smartpost' ) ) return '';
        return trim( (string) ( $order->get_meta( '_swi_smartpost_location_name' ) ?: $order->get_meta( '_swi_smartpost_pup_code' ) ) );
    }

    /** Jälgimiskood + olek (kinnitusleht, Minu konto), kui saadetis on loodud. */
    public static function customer_tracking( $order ): void {
        $s = self::for_order( $order );
        if ( ! $s ) return;
        $status = (string) $order->get_meta( self::STATUS_META );
        $url    = swi_smartpost_tracking_url( $s['barcode'] );
        echo '<section class="woocommerce-swi-tracking" style="margin:1.5em 0;"><h2>' . esc_html__( 'Shipment tracking', 'smart-wp-integrations' ) . '</h2><p>'
            . esc_html( $s['label'] ) . '<br>'
            . esc_html__( 'Tracking code:', 'smart-wp-integrations' ) . ' <strong>' . esc_html( $s['barcode'] ) . '</strong>';
        if ( $status !== '' ) {
            echo '<br>' . esc_html__( 'Status:', 'smart-wp-integrations' ) . ' ' . esc_html( self::status_label( $status, $s['locker'] ) );
        }
        echo '<br><a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Track parcel', 'smart-wp-integrations' ) . ' →</a></p></section>';
    }

    /**
     * Kas jälgimisinfo lisada sellesse e-kirja: kõik kliendi tellimuse kirjad pärast saadetise loomist,
     * v.a „Märkus tellimusele“ (teavituses on kood juba sees) ja konto/parooli kirjad.
     */
    public static function email_wants_tracking( $email, bool $sent_to_admin ): bool {
        if ( $sent_to_admin || ! is_object( $email ) || empty( $email->id ) ) return false;
        $id = (string) $email->id;
        return str_starts_with( $id, 'customer_' ) && ! in_array( $id, [ 'customer_note', 'customer_reset_password', 'customer_new_account' ], true );
    }

    /** Saadetis loodud (kutsub iga mooduli do_send): olek „loodud“ + valikuline teavitus kliendile. */
    public static function shipment_created( WC_Order $order, string $key, string $barcode ): void {
        $m = self::modules()[ $key ] ?? null;
        if ( ! $m ) return;
        $order->update_meta_data( self::STATUS_META, 'created' );
        $order->save();

        if ( self::opt( $m, 'notify_customer' ) ) {
            $note = sprintf(
                /* translators: 1: carrier, 2: tracking code, 3: tracking URL */
                __( 'Your parcel is on its way (%1$s). Tracking code: %2$s. Track your parcel: %3$s', 'smart-wp-integrations' ),
                $m['label'], $barcode, swi_smartpost_tracking_url( $barcode )
            );
            $order->add_order_note( $note, 1, false ); // kliendi märkus → WooCommerce saadab e-kirja
        }
    }

    /* ── Sünkroonimine ────────────────────────────────────────────────────── */

    /** Laravelist olekud: [barcode => ['events' => [...]]] või WP_Error. */
    public static function fetch( string $key, array $barcodes ) {
        $m       = self::modules()[ $key ];
        $license = (string) get_option( $m['prefix'] . '_license_key', '' );
        if ( $license === '' ) return new WP_Error( 'no_license', __( 'License key is missing in settings.', 'smart-wp-integrations' ) );
        $base = rtrim( (string) get_option( 'smart_wp_integration_server_url', '' ), '/' ) ?: 'http://172.168.10.105';

        $resp = wp_remote_get( $base . '/api/smartpost/tracking?barcodes=' . rawurlencode( implode( ',', $barcodes ) ), [
            'timeout' => 30,
            'headers' => [ 'Accept' => 'application/json', 'X-License-Token' => $license ],
        ] );
        if ( is_wp_error( $resp ) ) return $resp;
        $data = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
        if ( wp_remote_retrieve_response_code( $resp ) !== 200 || empty( $data['ok'] ) ) {
            return new WP_Error( 'tracking', (string) ( $data['error'] ?? ( 'HTTP ' . wp_remote_retrieve_response_code( $resp ) ) ) );
        }
        return is_array( $data['items'] ?? null ) ? $data['items'] : [];
    }

    /** Salvesta uued ajatemplid; oleku muutusel märge (admin) ja valikuline „Täidetud“. */
    public static function apply( WC_Order $order, array $s, array $events ): void {
        $old = (string) $order->get_meta( self::STATUS_META );
        $new = self::status_of( $events );
        $order->update_meta_data( self::EVENTS_META, $events );
        $order->update_meta_data( self::STATUS_META, $new );
        $order->update_meta_data( self::CHECKED_META, time() );
        $order->save();

        if ( $new !== $old && $new !== 'created' ) {
            $order->add_order_note( 'Smartpost: ' . self::status_label( $new, $s['locker'] ) . ' (' . $s['barcode'] . ')' );
            if ( $new === 'delivered' && self::opt( $s, 'complete_on_delivery' ) && $order->has_status( [ 'processing', 'on-hold' ] ) ) {
                $order->update_status( 'completed', __( 'The parcel was delivered — order completed automatically.', 'smart-wp-integrations' ) );
            }
        }
    }

    /** Kõigi pooleliolevate saadetiste olekud (WP-Cron kord tunnis). */
    public static function sync(): array {
        $stats = [ 'checked' => 0, 'updated' => 0, 'errors' => 0 ];
        foreach ( self::modules() as $key => $m ) {
            if ( get_option( $m['prefix'] . '_enable' ) !== 'yes' ) continue; // väljas moodul on passiivne
            $orders = wc_get_orders( [
                'limit'        => 300,
                'type'         => 'shop_order',
                'status'       => array_keys( wc_get_order_statuses() ),
                'date_created' => '>' . ( time() - self::SYNC_DAYS * DAY_IN_SECONDS ),
                'meta_query'   => [ [ 'key' => $m['meta'], 'compare' => 'EXISTS' ] ],
            ] );
            $byCode = [];
            foreach ( $orders as $o ) {
                if ( in_array( (string) $o->get_meta( self::STATUS_META ), self::FINAL, true ) ) continue;
                $code = (string) $o->get_meta( $m['meta'] );
                if ( $code !== '' ) $byCode[ $code ] = $o;
            }
            foreach ( array_chunk( array_keys( $byCode ), 50 ) as $chunk ) {
                $items = self::fetch( $key, $chunk );
                if ( is_wp_error( $items ) ) {
                    $stats['errors']++;
                    error_log( 'SWI Smartpost tracking (' . $key . '): ' . $items->get_error_message() );
                    continue;
                }
                foreach ( $chunk as $code ) {
                    $stats['checked']++;
                    if ( ! isset( $items[ $code ] ) ) continue;
                    $before = (string) $byCode[ $code ]->get_meta( self::STATUS_META );
                    self::apply( $byCode[ $code ], $m + [ 'key' => $key, 'barcode' => $code ], (array) ( $items[ $code ]['events'] ?? [] ) );
                    if ( (string) $byCode[ $code ]->get_meta( self::STATUS_META ) !== $before ) $stats['updated']++;
                }
            }
        }
        update_option( 'swi_sp_tracking_last_sync', [ 'time' => time() ] + $stats, false );
        return $stats;
    }

    /* ── Admin ────────────────────────────────────────────────────────────── */

    public static function admin_status( $order ): void {
        $s = self::for_order( $order );
        if ( ! $s ) return;
        echo '<div id="swi-sp-track-' . (int) $order->get_id() . '">' . self::admin_status_html( $order, $s ) . '</div>';
    }

    private static function admin_status_html( WC_Order $order, array $s ): string {
        $status  = (string) $order->get_meta( self::STATUS_META ) ?: 'created';
        $events  = (array) $order->get_meta( self::EVENTS_META );
        $checked = (int) $order->get_meta( self::CHECKED_META );
        $labels  = self::event_labels( $s['locker'] );
        $nonce   = wp_create_nonce( 'swi_sp_track' );
        $id      = (int) $order->get_id();

        $h  = '<div style="margin-top:10px;padding:10px 12px;background:#f9fafb;border:1px solid #e5e7eb;border-radius:6px;">';
        $h .= '<strong style="font-size:12px;">' . esc_html__( 'Shipment status', 'smart-wp-integrations' ) . ':</strong> ';
        $h .= '<span style="font-size:12px;font-weight:600;color:' . esc_attr( self::status_color( $status ) ) . ';">' . esc_html( self::status_label( $status, $s['locker'] ) ) . '</span>';
        if ( $events ) {
            $h .= '<ul style="margin:6px 0 0;padding-left:16px;font-size:12px;color:#374151;">';
            foreach ( $labels as $field => $label ) {
                if ( ! empty( $events[ $field ] ) ) {
                    $h .= '<li>' . esc_html( self::fmt_time( (string) $events[ $field ] ) ) . ' — ' . esc_html( $label ) . '</li>';
                }
            }
            $h .= '</ul>';
        }
        $h .= '<div style="margin-top:6px;font-size:11px;color:#6b7280;">'
            . ( $checked ? esc_html( sprintf( __( 'Checked %s', 'smart-wp-integrations' ), wp_date( 'd.m.Y H:i', $checked ) ) ) : esc_html__( 'Not checked yet', 'smart-wp-integrations' ) )
            . ' &nbsp; <a href="' . esc_url( swi_smartpost_tracking_url( $s['barcode'] ) ) . '" target="_blank" rel="noopener">smartposti.ee →</a>'
            . ' &nbsp; <button type="button" class="button button-small" onclick="swiSpTrackRefresh(this,' . $id . ',\'' . esc_js( $nonce ) . '\')">' . esc_html__( 'Refresh status', 'smart-wp-integrations' ) . '</button></div>';
        $h .= '</div>';
        $h .= '<script>if(!window.swiSpTrackRefresh){window.swiSpTrackRefresh=function(b,id,n){b.disabled=true;var f=new FormData();f.append("action","swi_sp_track_refresh");f.append("order_id",id);f.append("nonce",n);'
            . 'fetch(ajaxurl,{method:"POST",body:f,credentials:"same-origin"}).then(function(r){return r.json();}).then(function(r){var w=document.getElementById("swi-sp-track-"+id);'
            . 'if(r&&r.success&&w){w.innerHTML=r.data.html;}else{b.disabled=false;alert((r&&r.data&&r.data.message)||' . wp_json_encode( __( 'Error', 'smart-wp-integrations' ) ) . ');}}).catch(function(){b.disabled=false;});};}</script>';
        return $h;
    }

    public static function ajax_refresh(): void {
        check_ajax_referer( 'swi_sp_track', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ], 403 );
        $order = wc_get_order( absint( $_POST['order_id'] ?? 0 ) );
        $s     = self::for_order( $order );
        if ( ! $s ) wp_send_json_error( [ 'message' => __( 'Order not found.', 'smart-wp-integrations' ) ] );
        if ( get_option( $s['prefix'] . '_enable' ) !== 'yes' ) {
            wp_send_json_error( [ 'message' => __( 'The module is disabled.', 'smart-wp-integrations' ) ] );
        }
        $items = self::fetch( $s['key'], [ $s['barcode'] ] );
        if ( is_wp_error( $items ) ) wp_send_json_error( [ 'message' => $items->get_error_message() ] );
        if ( isset( $items[ $s['barcode'] ] ) ) {
            self::apply( $order, $s, (array) ( $items[ $s['barcode'] ]['events'] ?? [] ) );
        } else {
            $order->update_meta_data( self::CHECKED_META, time() );
            $order->save();
        }
        wp_send_json_success( [ 'html' => self::admin_status_html( wc_get_order( $order->get_id() ), $s ) ] );
    }

    public static function add_column( array $cols ): array {
        $out = [];
        foreach ( $cols as $k => $v ) {
            $out[ $k ] = $v;
            if ( $k === 'order_status' ) $out['swi_sp_tracking'] = __( 'Shipment', 'smart-wp-integrations' );
        }
        if ( ! isset( $out['swi_sp_tracking'] ) ) $out['swi_sp_tracking'] = __( 'Shipment', 'smart-wp-integrations' );
        return $out;
    }

    public static function render_column( $column, $order ): void {
        if ( $column !== 'swi_sp_tracking' ) return;
        $order = $order instanceof WC_Order ? $order : wc_get_order( $order );
        $s     = self::for_order( $order );
        if ( ! $s ) {
            $html = $order ? (string) apply_filters( 'swi_shipment_column_html', '', $order ) : '';
            echo $html !== '' ? $html : '<span style="color:#9ca3af;">—</span>'; // phpcs:ignore WordPress.Security.EscapeOutput -- filtri HTML on juba escape'itud
            return;
        }
        $status = (string) $order->get_meta( self::STATUS_META ) ?: 'created';
        echo '<span style="font-size:12px;font-weight:600;color:' . esc_attr( self::status_color( $status ) ) . ';" title="' . esc_attr( $s['label'] . ' · ' . $s['barcode'] ) . '">'
            . esc_html( self::status_label( $status, $s['locker'] ) ) . '</span>';
    }
}
