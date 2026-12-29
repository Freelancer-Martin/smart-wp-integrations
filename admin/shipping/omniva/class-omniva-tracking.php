<?php
/**
 * Omniva saadetiste jälgimine (pakiautomaat, postkontor — SWI_Carriers; kuller — SWI_Omniva_Admin):
 *  - kliendile jälgimiskood + olek (kinnitusleht, Minu konto);
 *  - olekute sünkroon Omniva OMX sündmuste voost Laraveli kaudu (/api/omniva/tracking/changes, kord tunnis,
 *    üks päring kõigi saadetiste kohta — OMX limiit 5 päringut / 5 min);
 *  - admin: ajajoon (Omniva enda kirjeldus + asukoht), „Uuenda olekut“ (üks saadetis), olekuveerg;
 *  - valikuline: kättesaamisel tellimus „Täidetud“.
 *
 * NB: Omniva ei avalda sündmuskoodide täielikku loetelu (developer.omniva.ee näidetes ainult
 * TRT_SHIPMENT_REGISTERED ja TRT_SHIPMENT_HANDOVER_TO_PM). Olek tuletatakse koodi nimest (status_of);
 * admin näeb alati Omniva enda sündmuse kirjeldust. Täpsusta mustreid päris Omniva kontoga.
 */

if ( ! defined( 'ABSPATH' ) ) exit;

class SWI_Omniva_Tracking {

    const EVENTS_META  = '_swi_om_track_events';
    const STATUS_META  = '_swi_om_track_status';
    const CHECKED_META = '_swi_om_track_checked';
    const CURSOR_OPT   = 'swi_omniva_track_cursor';
    const CRON_HOOK    = 'swi_omniva_tracking_sync';
    const FINAL        = [ 'delivered', 'returned' ];
    const SYNC_DAYS    = 30;

    public static function init(): void {
        add_action( 'woocommerce_order_details_after_order_table',         [ __CLASS__, 'customer_tracking' ], 20 );
        add_action( 'woocommerce_admin_order_data_after_shipping_address', [ __CLASS__, 'admin_status' ], 30 );
        add_action( 'wp_ajax_swi_om_track_refresh', [ __CLASS__, 'ajax_refresh' ] );
        add_action( self::CRON_HOOK, [ __CLASS__, 'sync' ] );
        add_action( 'swi_shipment_created', [ __CLASS__, 'on_carrier_shipment' ], 10, 3 );
        add_filter( 'swi_shipment_column_html', [ __CLASS__, 'column_html' ], 10, 2 );
    }

    /* ── Moodulid ─────────────────────────────────────────────────────────── */

    public static function modules(): array {
        return [
            'omniva_pm' => [ 'prefix' => 'swi_ompm',   'meta' => '_swi_ship_barcode',   'label' => __( 'Omniva parcel locker', 'smart-wp-integrations' ), 'point' => 'locker' ],
            'omniva_po' => [ 'prefix' => 'swi_ompo',   'meta' => '_swi_ship_barcode',   'label' => __( 'Omniva post office', 'smart-wp-integrations' ),   'point' => 'office' ],
            'omniva'    => [ 'prefix' => 'swi_omniva', 'meta' => '_swi_omniva_barcode', 'label' => __( 'Omniva courier', 'smart-wp-integrations' ),       'point' => '' ],
        ];
    }

    public static function enabled( string $key ): bool {
        $m = self::modules()[ $key ] ?? null;
        return $m && get_option( $m['prefix'] . '_enable' ) === 'yes';
    }

    /** Tellimuse Omniva saadetis: mooduli andmed + 'key' + 'barcode' (või null). */
    public static function for_order( $order ): ?array {
        if ( ! $order instanceof WC_Order ) return null;
        $mods = self::modules();
        $c    = class_exists( 'SWI_Carriers' ) ? SWI_Carriers::for_order( $order ) : null;
        if ( $c && isset( $mods[ $c['key'] ] ) && ( $b = (string) $order->get_meta( '_swi_ship_barcode' ) ) !== '' ) {
            return $mods[ $c['key'] ] + [ 'key' => $c['key'], 'barcode' => $b ];
        }
        if ( ( $b = (string) $order->get_meta( '_swi_omniva_barcode' ) ) !== '' ) {
            return $mods['omniva'] + [ 'key' => 'omniva', 'barcode' => $b ];
        }
        return null;
    }

    /* ── Olekud ───────────────────────────────────────────────────────────── */

    /** Ühe sündmuskoodi olek (koodinime järgi; tundmatu kood = teel). */
    public static function code_status( string $code ): string {
        $c = strtoupper( $code );
        if ( $c === '' ) return 'created';
        if ( str_contains( $c, 'RETURN' ) ) {
            return preg_match( '/(DELIVERED|HANDED_OVER|HANDOVER|RECEIVED|ISSUED).*SENDER|SENDER.*(DELIVERED|RECEIVED)|RETURNED_TO_SENDER/', $c ) ? 'returned' : 'returning';
        }
        // Jõudis sihtpunkti (pakiautomaat/postkontor) — enne „kätte saadud“ kontrolli (DELIVERED_TO_PM ≠ kätte saadud)
        if ( preg_match( '/(ARRIVED|PLACED|DELIVERED|DELIVERY)_?(TO|IN|AT|INTO)?_?(PM|PO|PARCEL_?MACHINE|POST_?OFFICE|PUDO|PICKUP_?POINT|LOCKER)\b|IN_(PM|PO)\b|READY_FOR|AVAILABLE_FOR|NOTIF|WAITING_FOR/', $c ) ) return 'ready';
        if ( preg_match( '/DELIVERED|TO_RECEIVER|BY_RECEIVER|RECIPIENT|ISSUED|COLLECTED/', $c ) ) return 'delivered';
        if ( str_contains( $c, 'REGISTERED' ) || str_contains( $c, 'CREATED' ) )                   return 'created';
        if ( preg_match( '/HANDOVER|HANDED_OVER|ACCEPTED|PICKED_UP|PICKUP|FROM_SENDER/', $c ) )      return 'accepted';
        return 'in_transit';
    }

    /** Olek viimase sündmuse järgi. */
    public static function status_of( array $events ): string {
        if ( ! $events ) return 'created';
        $last = end( $events );
        return self::code_status( (string) ( $last['code'] ?? '' ) );
    }

    public static function status_label( string $status, string $point = '' ): string {
        switch ( $status ) {
            case 'accepted':   return __( 'Handed over to Omniva', 'smart-wp-integrations' );
            case 'in_transit': return __( 'On the way', 'smart-wp-integrations' );
            case 'ready':      return $point === 'locker' ? __( 'Waiting in the parcel locker', 'smart-wp-integrations' )
                                   : ( $point === 'office' ? __( 'Waiting at the post office', 'smart-wp-integrations' ) : __( 'At the destination', 'smart-wp-integrations' ) );
            case 'delivered':  return $point ? __( 'Picked up', 'smart-wp-integrations' ) : __( 'Delivered', 'smart-wp-integrations' );
            case 'returning':  return __( 'Being returned to the sender', 'smart-wp-integrations' );
            case 'returned':   return __( 'Returned to the sender', 'smart-wp-integrations' );
            default:           return __( 'Shipment created', 'smart-wp-integrations' );
        }
    }

    /** Sündmused kokku (unikaalsed event_id järgi), ajaliselt järjestatud. */
    public static function merge_events( array $old, array $new ): array {
        $by = [];
        foreach ( array_merge( $old, $new ) as $e ) {
            if ( ! is_array( $e ) ) continue;
            $id = isset( $e['event_id'] ) ? (string) $e['event_id'] : md5( ( $e['code'] ?? '' ) . ( $e['date'] ?? '' ) );
            $by[ $id ] = [
                'event_id' => $e['event_id'] ?? null,
                'code'     => (string) ( $e['code'] ?? '' ),
                'name'     => (string) ( $e['name'] ?? '' ),
                'date'     => (string) ( $e['date'] ?? '' ),
                'location' => is_array( $e['location'] ?? null ) ? (string) ( $e['location']['name'] ?? '' ) : (string) ( $e['location'] ?? '' ),
            ];
        }
        $list = array_values( $by );
        usort( $list, fn ( $a, $b ) => [ strtotime( $a['date'] ) ?: 0, (int) $a['event_id'] ] <=> [ strtotime( $b['date'] ) ?: 0, (int) $b['event_id'] ] );
        return $list;
    }

    /* ── Saadetise loomine ────────────────────────────────────────────────── */

    /** SWI_Carriers saadetis loodud (Omniva pakiautomaat / postkontor). */
    public static function on_carrier_shipment( WC_Order $order, string $carrier_key, string $barcode ): void {
        if ( isset( self::modules()[ $carrier_key ] ) ) {
            $order->update_meta_data( self::STATUS_META, 'created' );
            $order->save();
        }
    }

    /** Omniva kulleri saadetis loodud: olek + valikuline teavitus kliendile. */
    public static function courier_created( WC_Order $order, string $barcode ): void {
        $order->update_meta_data( self::STATUS_META, 'created' );
        $order->save();
        if ( get_option( 'swi_omniva_notify_customer' ) === 'yes' ) {
            $order->add_order_note( sprintf(
                /* translators: 1: carrier, 2: tracking code, 3: tracking URL */
                __( 'Your parcel is on its way (%1$s). Tracking code: %2$s. Track your parcel: %3$s', 'smart-wp-integrations' ),
                __( 'Omniva courier', 'smart-wp-integrations' ), $barcode, swi_omniva_tracking_url( $barcode )
            ), 1, false );
        }
    }

    /* ── Laraveli päringud ────────────────────────────────────────────────── */

    /** Esimese sisselülitatud Omniva mooduli litsents (Omniva konto on kasutajal üks). */
    private static function license( ?string $prefer = null ): string {
        $mods = self::modules();
        $keys = $prefer ? array_merge( [ $prefer ], array_diff( array_keys( $mods ), [ $prefer ] ) ) : array_keys( $mods );
        foreach ( $keys as $k ) {
            if ( self::enabled( $k ) && ( $l = (string) get_option( $mods[ $k ]['prefix'] . '_license_key', '' ) ) !== '' ) return $l;
        }
        return '';
    }

    private static function get( string $path, array $query, string $license ) {
        if ( $license === '' ) return new WP_Error( 'no_license', __( 'License key is missing in settings.', 'smart-wp-integrations' ) );
        $base = rtrim( (string) get_option( 'smart_wp_integration_server_url', '' ), '/' ) ?: 'http://172.168.10.105';
        $resp = wp_remote_get( add_query_arg( array_map( 'rawurlencode', $query ), $base . $path ), [
            'timeout' => 45,
            'headers' => [ 'Accept' => 'application/json', 'X-License-Token' => $license ],
        ] );
        if ( is_wp_error( $resp ) ) return $resp;
        $data = json_decode( (string) wp_remote_retrieve_body( $resp ), true );
        if ( wp_remote_retrieve_response_code( $resp ) !== 200 || empty( $data['ok'] ) ) {
            return new WP_Error( 'tracking', (string) ( $data['error'] ?? ( 'HTTP ' . wp_remote_retrieve_response_code( $resp ) ) ) );
        }
        return $data;
    }

    /* ── Sünkroonimine ────────────────────────────────────────────────────── */

    /** Uued sündmused + oleku muutusel märge (admin) ja valikuline „Täidetud“. */
    public static function apply( WC_Order $order, array $s, array $events, bool $replace = false ): void {
        $merged = $replace ? self::merge_events( [], $events ) : self::merge_events( (array) $order->get_meta( self::EVENTS_META ), $events );
        $old    = (string) $order->get_meta( self::STATUS_META );
        $new    = self::status_of( $merged );
        $order->update_meta_data( self::EVENTS_META, $merged );
        $order->update_meta_data( self::STATUS_META, $new );
        $order->update_meta_data( self::CHECKED_META, time() );
        $order->save();

        if ( $new !== $old && $new !== 'created' ) {
            $last = end( $merged );
            $order->add_order_note( 'Omniva: ' . self::status_label( $new, $s['point'] ) . ( ! empty( $last['name'] ) ? ' — ' . $last['name'] : '' ) . ' (' . $s['barcode'] . ')' );
            if ( $new === 'delivered' && get_option( $s['prefix'] . '_complete_on_delivery' ) === 'yes' && $order->has_status( [ 'processing', 'on-hold' ] ) ) {
                $order->update_status( 'completed', __( 'The parcel was delivered — order completed automatically.', 'smart-wp-integrations' ) );
            }
        }
    }

    /** Pooleliolevad saadetised [barcode => [order, s]] (viimased 30 päeva, sisselülitatud moodulid). */
    private static function pending(): array {
        $map = [];
        foreach ( [ '_swi_ship_barcode', '_swi_omniva_barcode' ] as $meta ) {
            $orders = wc_get_orders( [
                'limit'        => 500,
                'type'         => 'shop_order',
                'status'       => array_keys( wc_get_order_statuses() ),
                'date_created' => '>' . ( time() - self::SYNC_DAYS * DAY_IN_SECONDS ),
                'meta_query'   => [ [ 'key' => $meta, 'compare' => 'EXISTS' ] ],
            ] );
            foreach ( $orders as $o ) {
                $s = self::for_order( $o );
                if ( ! $s || ! self::enabled( $s['key'] ) ) continue;
                if ( in_array( (string) $o->get_meta( self::STATUS_META ), self::FINAL, true ) ) continue;
                $map[ $s['barcode'] ] = [ $o, $s ];
            }
        }
        return $map;
    }

    /** Kord tunnis: konto uued sündmused (üks päring), jaotatakse tellimustele vöötkoodi järgi. */
    public static function sync(): array {
        $stats   = [ 'events' => 0, 'updated' => 0, 'error' => null ];
        $pending = self::pending();
        if ( ! $pending ) {
            update_option( 'swi_om_tracking_last_sync', [ 'time' => time() ] + $stats, false );
            return $stats; // pole midagi jälgida — ära kuluta OMX päringulimiiti
        }

        $cursor = (int) get_option( self::CURSOR_OPT, 0 );
        $query  = $cursor > 0 ? [ 'from_event_id' => $cursor ] : [ 'from_timestamp' => gmdate( 'Y-m-d\TH:i:s\Z', time() - self::SYNC_DAYS * DAY_IN_SECONDS + 300 ) ];
        $data   = self::get( '/api/omniva/tracking/changes', $query, self::license() );
        if ( is_wp_error( $data ) ) {
            $stats['error'] = $data->get_error_message();
            error_log( 'SWI Omniva tracking: ' . $stats['error'] );
            update_option( 'swi_om_tracking_last_sync', [ 'time' => time() ] + $stats, false );
            return $stats;
        }

        $byCode = [];
        foreach ( (array) ( $data['events'] ?? [] ) as $e ) {
            $code = (string) ( $e['barcode'] ?? '' );
            if ( $code !== '' && isset( $pending[ $code ] ) ) $byCode[ $code ][] = $e;
        }
        foreach ( $byCode as $code => $events ) {
            [ $order, $s ] = $pending[ $code ];
            $before = (string) $order->get_meta( self::STATUS_META );
            self::apply( $order, $s, $events );
            $stats['events'] += count( $events );
            if ( (string) $order->get_meta( self::STATUS_META ) !== $before ) $stats['updated']++;
        }
        if ( ! empty( $data['last_event_id'] ) ) update_option( self::CURSOR_OPT, (int) $data['last_event_id'], false );

        update_option( 'swi_om_tracking_last_sync', [ 'time' => time(), 'has_more' => ! empty( $data['has_more'] ) ] + $stats, false );
        return $stats;
    }

    /* ── Kliendile ────────────────────────────────────────────────────────── */

    public static function customer_tracking( $order ): void {
        $s = self::for_order( $order );
        if ( ! $s ) return;
        $status = (string) $order->get_meta( self::STATUS_META );
        echo '<section class="woocommerce-swi-tracking" style="margin:1.5em 0;"><h2>' . esc_html__( 'Shipment tracking', 'smart-wp-integrations' ) . '</h2><p>'
            . esc_html( $s['label'] ) . '<br>'
            . esc_html__( 'Tracking code:', 'smart-wp-integrations' ) . ' <strong>' . esc_html( $s['barcode'] ) . '</strong>';
        if ( $status !== '' ) echo '<br>' . esc_html__( 'Status:', 'smart-wp-integrations' ) . ' ' . esc_html( self::status_label( $status, $s['point'] ) );
        echo '<br><a href="' . esc_url( swi_omniva_tracking_url( $s['barcode'] ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Track parcel', 'smart-wp-integrations' ) . ' →</a></p></section>';
    }

    /* ── Admin ────────────────────────────────────────────────────────────── */

    public static function admin_status( $order ): void {
        $s = self::for_order( $order );
        if ( ! $s ) return;
        echo '<div id="swi-om-track-' . (int) $order->get_id() . '">' . self::admin_status_html( $order, $s ) . '</div>';
    }

    private static function admin_status_html( WC_Order $order, array $s ): string {
        $status  = (string) $order->get_meta( self::STATUS_META ) ?: 'created';
        $events  = (array) $order->get_meta( self::EVENTS_META );
        $checked = (int) $order->get_meta( self::CHECKED_META );
        $nonce   = wp_create_nonce( 'swi_om_track' );
        $id      = (int) $order->get_id();
        $color   = class_exists( 'SWI_Smartpost_Tracking' ) ? SWI_Smartpost_Tracking::status_color( $status ) : '#374151';

        $h  = '<div style="margin-top:10px;padding:10px 12px;background:#f9fafb;border:1px solid #e5e7eb;border-radius:6px;">';
        $h .= '<strong style="font-size:12px;">' . esc_html__( 'Shipment status', 'smart-wp-integrations' ) . ' (Omniva):</strong> ';
        $h .= '<span style="font-size:12px;font-weight:600;color:' . esc_attr( $color ) . ';">' . esc_html( self::status_label( $status, $s['point'] ) ) . '</span>';
        if ( $events ) {
            $h .= '<ul style="margin:6px 0 0;padding-left:16px;font-size:12px;color:#374151;">';
            foreach ( $events as $e ) {
                $ts = strtotime( (string) $e['date'] );
                $h .= '<li>' . esc_html( $ts ? wp_date( 'd.m.Y H:i', $ts ) : '' ) . ' — ' . esc_html( $e['name'] ?: $e['code'] )
                    . ( $e['location'] ? ' <span style="color:#6b7280;">(' . esc_html( $e['location'] ) . ')</span>' : '' ) . '</li>';
            }
            $h .= '</ul>';
        }
        $h .= '<div style="margin-top:6px;font-size:11px;color:#6b7280;">'
            . ( $checked ? esc_html( sprintf( __( 'Checked %s', 'smart-wp-integrations' ), wp_date( 'd.m.Y H:i', $checked ) ) ) : esc_html__( 'Not checked yet', 'smart-wp-integrations' ) )
            . ' &nbsp; <a href="' . esc_url( swi_omniva_tracking_url( $s['barcode'] ) ) . '" target="_blank" rel="noopener">omniva.ee →</a>'
            . ' &nbsp; <button type="button" class="button button-small" onclick="swiOmTrackRefresh(this,' . $id . ',\'' . esc_js( $nonce ) . '\')">' . esc_html__( 'Refresh status', 'smart-wp-integrations' ) . '</button></div>';
        $h .= '</div>';
        $h .= '<script>if(!window.swiOmTrackRefresh){window.swiOmTrackRefresh=function(b,id,n){b.disabled=true;var f=new FormData();f.append("action","swi_om_track_refresh");f.append("order_id",id);f.append("nonce",n);'
            . 'fetch(ajaxurl,{method:"POST",body:f,credentials:"same-origin"}).then(function(r){return r.json();}).then(function(r){var w=document.getElementById("swi-om-track-"+id);'
            . 'if(r&&r.success&&w){w.innerHTML=r.data.html;}else{b.disabled=false;alert((r&&r.data&&r.data.message)||' . wp_json_encode( __( 'Error', 'smart-wp-integrations' ) ) . ');}}).catch(function(){b.disabled=false;});};}</script>';
        return $h;
    }

    /** „Uuenda olekut“: ühe saadetise kõik sündmused (OMX GET shipments/{barCode}). */
    public static function ajax_refresh(): void {
        check_ajax_referer( 'swi_om_track', 'nonce' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error( [ 'message' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ], 403 );
        $order = wc_get_order( absint( $_POST['order_id'] ?? 0 ) );
        $s     = self::for_order( $order );
        if ( ! $s ) wp_send_json_error( [ 'message' => __( 'Order not found.', 'smart-wp-integrations' ) ] );
        if ( ! self::enabled( $s['key'] ) ) wp_send_json_error( [ 'message' => __( 'The module is disabled.', 'smart-wp-integrations' ) ] );

        $data = self::get( '/api/omniva/tracking', [ 'barcode' => $s['barcode'] ], self::license( $s['key'] ) );
        if ( is_wp_error( $data ) ) wp_send_json_error( [ 'message' => $data->get_error_message() ] );
        self::apply( $order, $s, (array) ( $data['events'] ?? [] ), true );
        wp_send_json_success( [ 'html' => self::admin_status_html( wc_get_order( $order->get_id() ), $s ) ] );
    }

    /** Tellimuste nimekirja „Saadetis“ veerg (SWI_Smartpost_Tracking::render_column kutsub filtriga). */
    public static function column_html( string $html, $order ): string {
        if ( $html !== '' ) return $html;
        $s = self::for_order( $order );
        if ( ! $s ) return $html;
        $status = (string) $order->get_meta( self::STATUS_META ) ?: 'created';
        $color  = class_exists( 'SWI_Smartpost_Tracking' ) ? SWI_Smartpost_Tracking::status_color( $status ) : '#374151';
        return '<span style="font-size:12px;font-weight:600;color:' . esc_attr( $color ) . ';" title="' . esc_attr( $s['label'] . ' · ' . $s['barcode'] ) . '">'
            . esc_html( self::status_label( $status, $s['point'] ) ) . '</span>';
    }
}
