<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Pakiautomaadi/punkti tarneviisi alus. Alamklass annab kulleri võtme (CARRIER) ja punktide nimekirja (fetch_points).
 * Punkt salvestub tellimusele: _swi_pickup_carrier, _swi_pickup_code, _swi_pickup_name.
 */
abstract class SWI_Pickup_Shipping extends WC_Shipping_Method {

    const CARRIER = '';

    /** Punktid riigi kaupa: [ ['code' => '…', 'name' => '…', 'city' => '…', 'address' => '…'], … ] (ilma vahemäluta). */
    abstract protected static function fetch_points( string $country ): array;

    public function __construct( $instance_id = 0 ) {
        $c = SWI_Carriers::get( static::CARRIER );
        $this->id                 = $c['method'];
        $this->instance_id        = absint( $instance_id );
        $this->method_title       = $c['label'];
        $this->method_description = SWI_Carriers::is_pickup( $c )
            ? sprintf( __( '%s — the customer chooses a %s at checkout. Prices: Smart WP Integration → %s.', 'smart-wp-integrations' ), $c['label'], $c['point'], $c['label'] )
            : sprintf( __( '%s — delivery to address. Prices: Smart WP Integration → %s.', 'smart-wp-integrations' ), $c['label'], $c['label'] );
        $this->supports           = [ 'shipping-zones' ];
        $this->title              = SWI_Carriers::opt( $c, 'title', $c['label'] ) ?: $c['label'];
    }

    public function calculate_shipping( $package = [] ): void {
        $c = SWI_Carriers::get( static::CARRIER );
        if ( ! SWI_Carriers::enabled( $c ) ) return;
        $cc  = strtoupper( (string) ( $package['destination']['country'] ?? '' ) );
        $row = SWI_Carriers::prices( $c )[ $cc ] ?? null;
        if ( ! isset( $c['countries'][ $cc ] ) || ! $row || ( $row['enabled'] ?? 'no' ) !== 'yes' ) return;

        $weight = 0.0;
        foreach ( (array) ( $package['contents'] ?? [] ) as $item ) {
            $p = $item['data'] ?? null;
            if ( $p instanceof WC_Product && $p->get_weight() ) $weight += (float) wc_get_weight( $p->get_weight(), 'kg' ) * (float) $item['quantity'];
        }
        $size = $weight <= 2 ? 'xs' : ( $weight <= 5 ? 's' : ( $weight <= 10 ? 'm' : ( $weight <= 20 ? 'l' : 'xl' ) ) );
        if ( ( $row[ $size ] ?? '' ) === '' ) return;                       // seda suurust ei pakuta
        $cost = (float) $row[ $size ];
        $free = ( $row['free'] ?? '' ) !== '' ? (float) $row['free'] : 0;
        if ( $free > 0 && (float) ( $package['cart_subtotal'] ?? 0 ) >= $free ) $cost = 0;

        $this->add_rate( [ 'id' => $this->get_rate_id(), 'label' => $this->title, 'cost' => $cost, 'package' => $package ] );
    }

    /* ─── Punktid (vahemälu 12 h) ─── */

    public static function points( string $country ): array {
        $country = strtoupper( $country );
        $key     = 'swi_points_' . static::CARRIER . '_' . strtolower( $country );
        $cached  = get_transient( $key );
        if ( is_array( $cached ) ) return $cached;
        $points = static::fetch_points( $country );
        usort( $points, fn( $a, $b ) => strcasecmp( $a['city'] . $a['name'], $b['city'] . $b['name'] ) );
        // Tühi tulemus (viga/konto puudub) ka 10 min meelde — kassa ei oota igal laadimisel uuesti
        set_transient( $key, $points, $points ? 12 * HOUR_IN_SECONDS : 10 * MINUTE_IN_SECONDS );
        return $points;
    }

    public static function point_label( array $p ): string {
        return trim( ( $p['city'] ? $p['city'] . ' – ' : '' ) . $p['name'] . ( $p['address'] ? ', ' . $p['address'] : '' ) );
    }

    public static function find_point( string $country, string $code ): ?array {
        foreach ( static::points( $country ) as $p ) if ( (string) $p['code'] === $code ) return $p;
        return null;
    }
}

/* ═══ Kassa: valik, kontroll ja salvestus kõigile punktikulleritele (üks kord) ═══ */

class SWI_Pickup_Checkout {

    public static function init(): void {
        add_action( 'woocommerce_after_shipping_rate', [ __CLASS__, 'classic_select' ], 10, 2 );
        add_action( 'woocommerce_checkout_process', [ __CLASS__, 'classic_validate' ] );
        add_action( 'woocommerce_checkout_create_order', [ __CLASS__, 'classic_save' ], 10, 2 );
        add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ __CLASS__, 'block_save' ], 10, 2 );
        add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue' ] );
        foreach ( [ 'wp_ajax_', 'wp_ajax_nopriv_' ] as $h ) {
            add_action( $h . 'swi_pickup_points', [ __CLASS__, 'ajax_points' ] );
            add_action( $h . 'swi_pickup_set', [ __CLASS__, 'ajax_set' ] );
        }
        // Valitud punkt kliendile (tänuleht, tellimuse vaade, e-kirjad) ja adminile
        add_action( 'woocommerce_order_details_after_customer_details', [ __CLASS__, 'show_point' ] );
        add_action( 'woocommerce_email_customer_details', [ __CLASS__, 'show_point_email' ], 30, 3 );
    }

    /** Aktiivsete punktikulleride klassid meetodi ID järgi. */
    private static function active(): array {
        $out = [];
        foreach ( SWI_Carriers::all() as $key => $c ) {
            if ( ( $c['kind'] ?? 'pickup' ) === 'pickup' && SWI_Carriers::enabled( $c ) && class_exists( $c['class'] ) ) $out[ $c['method'] ] = $c + [ 'key' => $key ];
        }
        return $out;
    }

    private static function chosen_carrier(): ?array {
        $chosen = WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods', [] ) : [];
        foreach ( $chosen as $rate ) {
            $method = explode( ':', (string) $rate )[0];
            if ( $c = self::active()[ $method ] ?? null ) return $c;
        }
        return null;
    }

    private static function session_point( string $key ): string {
        return WC()->session ? (string) WC()->session->get( 'swi_pickup_' . $key, '' ) : '';
    }

    public static function classic_select( $rate, $index ): void {
        if ( ! ( $rate instanceof WC_Shipping_Rate ) || ! ( $c = self::active()[ $rate->get_method_id() ] ?? null ) ) return;
        $chosen = WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods', [] ) : [];
        if ( ! in_array( $rate->get_id(), $chosen, true ) ) return;
        $country = WC()->customer ? ( WC()->customer->get_shipping_country() ?: WC()->customer->get_billing_country() ) : 'EE';
        $points  = call_user_func( [ $c['class'], 'points' ], $country );
        $sel     = self::session_point( $c['key'] );
        echo '<div class="swi-pickup-classic" style="margin:8px 0 4px;">';
        if ( ! $points ) { echo '<em style="font-size:13px;">' . esc_html( ucfirst( sprintf( __( 'Could not load the %s list.', 'smart-wp-integrations' ), $c['point'] ) ) ) . '</em></div>'; return; }
        echo '<input type="search" class="swi-pickup-filter input-text" placeholder="' . esc_attr( sprintf( __( 'Search %s…', 'smart-wp-integrations' ), $c['point'] ) ) . '" style="width:100%;max-width:420px;margin-bottom:6px;">';
        echo '<select name="swi_pickup_code[' . esc_attr( $c['key'] ) . ']" class="swi-pickup-select" data-carrier="' . esc_attr( $c['key'] ) . '" style="width:100%;max-width:420px;">';
        echo '<option value="">' . esc_html( sprintf( __( '— Choose %s —', 'smart-wp-integrations' ), $c['point'] ) ) . '</option>';
        foreach ( $points as $p ) echo '<option value="' . esc_attr( $p['code'] ) . '"' . selected( $sel, (string) $p['code'], false ) . '>' . esc_html( call_user_func( [ $c['class'], 'point_label' ], $p ) ) . '</option>';
        echo '</select></div>';
    }

    public static function classic_validate(): void {
        if ( ! ( $c = self::chosen_carrier() ) ) return;
        $code = sanitize_text_field( wp_unslash( $_POST['swi_pickup_code'][ $c['key'] ] ?? '' ) ) ?: self::session_point( $c['key'] );
        if ( $code === '' ) wc_add_notice( sprintf( __( 'Please choose a %s (%s).', 'smart-wp-integrations' ), $c['point'], $c['label'] ), 'error' );
    }

    public static function classic_save( WC_Order $order, $data ): void {
        if ( ! ( $c = self::chosen_carrier() ) ) return;
        $code = sanitize_text_field( wp_unslash( $_POST['swi_pickup_code'][ $c['key'] ] ?? '' ) ) ?: self::session_point( $c['key'] );
        self::store( $order, $c, $code );
    }

    /** Plokk-kassa: vahesalvestus (PUT) salvestab punkti, esitamine (POST) nõuab punkti. */
    public static function block_save( WC_Order $order, $request ): void {
        $c = null;
        foreach ( $order->get_shipping_methods() as $m ) { if ( $c = self::active()[ $m->get_method_id() ] ?? null ) break; }
        if ( ! $c ) {
            foreach ( [ '_swi_pickup_carrier', '_swi_pickup_code', '_swi_pickup_name' ] as $k ) $order->delete_meta_data( $k );
            return;
        }
        $code = self::session_point( $c['key'] );
        if ( $code === '' && $request instanceof WP_REST_Request && strtoupper( $request->get_method() ) === 'POST'
            && class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'swi_pickup_missing', sprintf( __( 'Please choose a %s (%s).', 'smart-wp-integrations' ), $c['point'], $c['label'] ), 400 );
        }
        self::store( $order, $c, $code );
    }

    private static function store( WC_Order $order, array $c, string $code ): void {
        if ( $code === '' ) return;
        $country = $order->get_shipping_country() ?: $order->get_billing_country() ?: 'EE';
        $p = call_user_func( [ $c['class'], 'find_point' ], $country, $code );
        $order->update_meta_data( '_swi_pickup_carrier', $c['key'] );
        $order->update_meta_data( '_swi_pickup_code', $code );
        $order->update_meta_data( '_swi_pickup_name', $p ? call_user_func( [ $c['class'], 'point_label' ], $p ) : $code );
    }

    public static function ajax_points(): void {
        check_ajax_referer( 'swi_pickup', 'nonce' );
        $key = sanitize_key( $_GET['carrier'] ?? '' );
        $c   = SWI_Carriers::get( $key );
        if ( ! $c || ! SWI_Carriers::enabled( $c ) ) wp_send_json_error();
        $country = strtoupper( sanitize_key( $_GET['country'] ?? 'EE' ) );
        $points  = array_map( fn( $p ) => [ 'code' => (string) $p['code'], 'label' => call_user_func( [ $c['class'], 'point_label' ], $p ) ],
            call_user_func( [ $c['class'], 'points' ], $country ) );
        wp_send_json_success( [ 'points' => $points, 'selected' => self::session_point( $key ) ] );
    }

    public static function ajax_set(): void {
        check_ajax_referer( 'swi_pickup', 'nonce' );
        $key = sanitize_key( $_POST['carrier'] ?? '' );
        if ( ! SWI_Carriers::get( $key ) || ! WC()->session ) wp_send_json_error();
        WC()->session->set( 'swi_pickup_' . $key, sanitize_text_field( wp_unslash( $_POST['code'] ?? '' ) ) );
        wp_send_json_success();
    }

    public static function enqueue(): void {
        if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ! ( $active = self::active() ) ) return;
        $carriers = [];
        foreach ( $active as $method => $c ) $carriers[ $method ] = [ 'key' => $c['key'], 'point' => $c['point'], 'label' => $c['label'],
            'choose' => sprintf( __( 'Choose %s', 'smart-wp-integrations' ), $c['point'] ),
            'search' => sprintf( __( 'Search %s (city, name)…', 'smart-wp-integrations' ), $c['point'] ),
            'placeholder' => sprintf( __( '— Choose %s —', 'smart-wp-integrations' ), $c['point'] ) ];
        wp_enqueue_script( 'swi-pickup', plugin_dir_url( __FILE__ ) . 'swi-pickup.js', [ 'jquery' ], '1.0.1', true );
        wp_localize_script( 'swi-pickup', 'swiPickup', [ 'ajaxurl' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'swi_pickup' ), 'carriers' => $carriers, 'loading' => __( 'Loading…', 'smart-wp-integrations' ) ] );
    }

    public static function show_point( $order ): void {
        if ( ! ( $order instanceof WC_Order ) || ! ( $name = $order->get_meta( '_swi_pickup_name' ) ) || ! ( $c = SWI_Carriers::for_order( $order ) ) ) return;
        echo '<section class="woocommerce-swi-pickup" style="margin-top:1em;"><h2 class="woocommerce-column__title">' . esc_html( ucfirst( $c['point'] ) ) . '</h2><p>' . esc_html( $c['label'] . ': ' . $name ) . '</p></section>';
    }

    public static function show_point_email( $order, $sent_to_admin, $plain_text ): void {
        if ( ! ( $order instanceof WC_Order ) || ! ( $name = $order->get_meta( '_swi_pickup_name' ) ) || ! ( $c = SWI_Carriers::for_order( $order ) ) ) return;
        if ( $plain_text ) { echo "\n" . ucfirst( $c['point'] ) . ': ' . $c['label'] . ' – ' . $name . "\n"; return; }
        echo '<p style="margin:0 0 16px;"><strong>' . esc_html( ucfirst( $c['point'] ) ) . ':</strong> ' . esc_html( $c['label'] . ' – ' . $name ) . '</p>';
    }
}

/* ═══ Omniva ═══ */

abstract class SWI_Omniva_Points_Shipping extends SWI_Pickup_Shipping {
    const OMNIVA_TYPE = '0';   // locations.json TYPE: 0 = pakiautomaat, 1 = postkontor

    protected static function fetch_points( string $country ): array {
        $all = get_transient( 'swi_omniva_locations_raw' );
        if ( ! is_array( $all ) ) {
            $resp = wp_remote_get( 'https://www.omniva.ee/locations.json', [ 'timeout' => 20 ] );
            $all  = is_wp_error( $resp ) ? null : json_decode( wp_remote_retrieve_body( $resp ), true );
            if ( ! is_array( $all ) ) return [];
            set_transient( 'swi_omniva_locations_raw', $all, 12 * HOUR_IN_SECONDS );
        }
        $out = [];
        foreach ( $all as $l ) {
            if ( ( $l['A0_NAME'] ?? '' ) !== $country || (string) ( $l['TYPE'] ?? '' ) !== static::OMNIVA_TYPE || empty( $l['ZIP'] ) ) continue;
            if ( stripos( (string) $l['NAME'], 'ettevõttesisene' ) !== false ) continue;   // Omniva sisemine, klientidele mitte
            $v      = fn( string $k ) => ( ( $l[ $k ] ?? '' ) === 'NULL' ) ? '' : trim( (string) ( $l[ $k ] ?? '' ) );
            // Linn: A3 (asula), aga linnaosa korral A2 (nt Tallinn); tänav: A5 + maja nr (kui A5 pole nime kordus)
            $city   = ( $v( 'A3_NAME' ) !== '' && stripos( $v( 'A3_NAME' ), 'linnaosa' ) === false ) ? $v( 'A3_NAME' ) : $v( 'A2_NAME' );
            $street = $v( 'A5_NAME' ) !== '' && $v( 'A5_NAME' ) !== $v( 'A2_NAME' ) ? trim( $v( 'A5_NAME' ) . ' ' . $v( 'A7_NAME' ) ) : '';
            if ( $city === trim( (string) $l['NAME'] ) || $city === $v( 'A5_NAME' ) ) $city = $v( 'A1_NAME' );
            $out[] = [ 'code' => (string) $l['ZIP'], 'name' => trim( (string) $l['NAME'] ), 'city' => trim( (string) $city ), 'address' => $street ];
        }
        return $out;
    }
}

class SWI_Omniva_PM_Shipping extends SWI_Omniva_Points_Shipping {
    const CARRIER     = 'omniva_pm';
    const OMNIVA_TYPE = '0';
}

class SWI_Omniva_PO_Shipping extends SWI_Omniva_Points_Shipping {
    const CARRIER     = 'omniva_po';
    const OMNIVA_TYPE = '1';
}

/* ═══ Venipak ═══ */

class SWI_Venipak_PM_Shipping extends SWI_Pickup_Shipping {
    const CARRIER = 'venipak_pm';

    /** Avalik nimekiri; „code“ pole unikaalne (nt kõik uDrop automaadid) → valikus id, saadetisele code = ext_code. */
    protected static function fetch_points( string $country ): array {
        $all = get_transient( 'swi_venipak_points_raw' );
        if ( ! is_array( $all ) ) {
            $resp = wp_remote_get( 'https://go.venipak.lt/ws/get_pickup_points', [ 'timeout' => 25 ] );
            $all  = is_wp_error( $resp ) ? null : json_decode( wp_remote_retrieve_body( $resp ), true );
            if ( ! is_array( $all ) ) return [];
            $all = array_map( fn( $p ) => array_intersect_key( $p, array_flip( [ 'id', 'code', 'name', 'display_name', 'city', 'address', 'zip', 'country', 'type' ] ) ), $all );
            set_transient( 'swi_venipak_points_raw', $all, 12 * HOUR_IN_SECONDS );
        }
        $out = [];
        foreach ( $all as $p ) {
            if ( ( $p['country'] ?? '' ) !== $country || empty( $p['id'] ) || empty( $p['code'] ) ) continue;
            $out[] = [ 'code' => (string) $p['id'], 'name' => trim( (string) ( $p['display_name'] ?: $p['name'] ) ), 'city' => trim( (string) $p['city'] ),
                       'address' => trim( (string) $p['address'] ), 'zip' => (string) $p['zip'], 'ext_code' => (string) $p['code'] ];
        }
        return $out;
    }
}

class SWI_Venipak_Courier_Shipping extends SWI_Pickup_Shipping {
    const CARRIER = 'venipak_courier';
    protected static function fetch_points( string $country ): array { return []; }
}

/* ═══ DPD ═══ */

class SWI_DPD_PM_Shipping extends SWI_Pickup_Shipping {
    const CARRIER = 'dpd_pm';

    /** DPD punktid nõuavad DPD API kasutajat → vaheserver (GET /api/dpd/points, mooduli litsentsiga). */
    protected static function fetch_points( string $country ): array {
        $c   = SWI_Carriers::get( self::CARRIER );
        $key = trim( (string) SWI_Carriers::opt( $c, 'license_key' ) );
        if ( $key === '' || ! class_exists( 'LocalApiClient' ) ) return [];
        $resp = wp_remote_get( add_query_arg( 'country', $country, rtrim( LocalApiClient::get_base_url_public(), '/' ) . '/api/dpd/points' ), [
            'timeout' => 40, 'headers' => [ 'X-License-Token' => $key, 'Accept' => 'application/json' ] ] );
        $data = is_wp_error( $resp ) ? null : json_decode( wp_remote_retrieve_body( $resp ), true );
        if ( empty( $data['ok'] ) ) return [];
        return array_map( fn( $p ) => [ 'code' => (string) $p['code'], 'name' => (string) $p['name'], 'city' => (string) $p['city'],
            'address' => (string) $p['address'], 'zip' => (string) ( $p['zip'] ?? '' ) ], (array) ( $data['points'] ?? [] ) );
    }
}
