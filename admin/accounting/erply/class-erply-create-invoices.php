<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function swi_erply_log_history( int $order_id, string $status, string $message ): void {
    $history = get_option( 'swi_erply_send_history', [] );
    if ( ! is_array( $history ) ) $history = [];
    array_unshift( $history, [
        'time'     => current_time( 'Y-m-d H:i:s' ),
        'order_id' => $order_id,
        'status'   => $status,
        'message'  => $message,
    ] );
    update_option( 'swi_erply_send_history', array_slice( $history, 0, 50 ), false );
}

/**
 * Erply: müügiarve (INVWAYBILL) WooCommerce'i tellimusest vaheserveri kaudu.
 * Ettevõtte andmed: ühine SWI_Company_Fields („Olen ettevõte“); registrikoodi automaatne täitmine: RIK moodul.
 */
class SWI_Erply_Create_Invoices {

    private static ?self $instance = null;

    /** Ühine objekt: hookid konstruktoris, teist objekti luua ei tohi (hookid topelt). */
    public static function instance(): self {
        if ( self::$instance === null ) self::$instance = new self();
        return self::$instance;
    }

    public function __construct() {
        $status = get_option( 'swi_erply_order_status', 'wc-completed' );
        $hook   = 'woocommerce_order_status_' . ( str_starts_with( $status, 'wc-' ) ? substr( $status, 3 ) : $status );
        add_action( $hook, [ $this, 'auto_send_order' ], 20, 1 );

        add_action( 'wp_ajax_swi_erply_order_send',       [ $this, 'handle_order_send' ] );
        add_action( 'wp_ajax_swi_erply_sync_check',       [ $this, 'handle_sync_check' ] );
        add_action( 'wp_ajax_swi_erply_sync_resend',      [ $this, 'handle_order_send' ] );
        add_action( 'wp_ajax_swi_erply_reset_sent',       [ $this, 'handle_reset_sent' ] );
        add_action( 'wp_ajax_swi_erply_reset_single',     [ $this, 'handle_reset_single' ] );
        add_action( 'wp_ajax_swi_erply_manual_send',      [ $this, 'handle_manual_send' ] );
        add_action( 'wp_ajax_swi_erply_connection_test',  [ $this, 'handle_connection_test' ] );
        add_action( 'wp_ajax_swi_erply_clear_history',    [ $this, 'handle_clear_history' ] );
        add_action( 'wp_ajax_swi_erply_load_list',        [ $this, 'handle_load_list' ] );
        add_action( 'wp_ajax_swi_erply_invoice_status',   [ $this, 'handle_invoice_status' ] );
        add_action( 'wp_ajax_swi_erply_mark_paid',        [ $this, 'handle_mark_paid' ] );
        add_action( 'wp_ajax_swi_erply_create_credit',    [ $this, 'handle_create_credit' ] );
        add_action( 'wp_ajax_swi_erply_delete_invoice',   [ $this, 'handle_delete_invoice' ] );
        add_filter( 'swi_erply_metabox_buttons',          [ $this, 'metabox_buttons' ], 10, 2 );
        add_action( 'wp_ajax_swi_erply_sync_stock',       [ $this, 'handle_sync_stock' ] );
        add_action( 'swi_erply_stock_cron',               [ $this, 'sync_stock' ] );

        // Massiline toiming tellimuste nimekirjas
        add_filter( 'bulk_actions-edit-shop_order', [ $this, 'add_bulk_action' ] );
        add_filter( 'bulk_actions-woocommerce_page_wc-orders', [ $this, 'add_bulk_action' ] );
        add_filter( 'handle_bulk_actions-edit-shop_order', [ $this, 'handle_list_bulk_action' ], 10, 3 );
        add_filter( 'handle_bulk_actions-woocommerce_page_wc-orders', [ $this, 'handle_list_bulk_action' ], 10, 3 );
        add_action( 'admin_notices', [ $this, 'show_list_bulk_notice' ] );

        // Saatmata tellimuste kontroll (ajastus: swi_ensure_background_jobs())
        add_action( 'swi_erply_cron_send', [ $this, 'cron_send_orders' ] );
        add_action( 'admin_notices', [ $this, 'show_paused_notice' ] );
        add_action( 'admin_notices', [ $this, 'show_stuck_notice' ] );
        add_action( 'admin_init', [ $this, 'dismiss_paused_notice' ] );
    }

    /* ─── Saatmine ─── */

    private static function sent_ok( array $res ): bool {
        return isset( $res['status'] ) && in_array( $res['status'], [ 'ok', 'queued' ], true );
    }

    public function auto_send_order( int $order_id ): void {
        if ( get_option( 'swi_erply_enable' ) !== 'yes' ) return;
        $order = wc_get_order( $order_id );
        if ( ! $order || $order->get_type() !== 'shop_order' ) return;
        if ( $order->get_meta( '_swi_sent_erply' ) || $order->get_meta( '_swi_erply_deleted' ) ) return;
        $this->send( $order, __( 'automatic', 'smart-wp-integrations' ) );
    }

    /** Saada tellimus; tagastab [ok, teade]. */
    private function send( \WC_Order $order, string $how ): array {
        $payload = $this->build_payload( $order );
        if ( ! $payload ) return [ false, $this->last_build_error ?: __( 'Failed to build the invoice.', 'smart-wp-integrations' ) ];
        $res = LocalApiClient::sendEncryptedOrder( $payload, 'erply' );
        if ( self::sent_ok( $res ) ) {
            self::record_success( $order, $res, $payload, $how );
            return [ true, __( 'Invoice sent to Erply (order ', 'smart-wp-integrations' ) . $payload['number'] . ').' ];
        }
        return [ false, self::record_failure( $order, $res, $how ) ];
    }

    public function handle_order_send(): void {
        self::ajax_guard();
        $order = wc_get_order( (int) ( $_POST['order_id'] ?? 0 ) );
        if ( ! $order ) wp_send_json_error( [ 'error' => __( 'Order not found.', 'smart-wp-integrations' ) ] );
        foreach ( [ '_swi_sent_erply', '_swi_erply_retry', '_swi_erply_retry_count' ] as $k ) $order->delete_meta_data( $k );
        $order->save();
        [ $ok, $msg ] = $this->send( $order, wp_doing_ajax() && ( $_POST['action'] ?? '' ) === 'swi_erply_sync_resend' ? __( 'from sync', 'smart-wp-integrations' ) : __( 'from the order page', 'smart-wp-integrations' ) );
        $ok ? wp_send_json_success( [ 'message' => $msg ] ) : wp_send_json_error( [ 'error' => $msg ] );
    }

    public function handle_manual_send(): void {
        self::ajax_guard();
        $order   = wc_get_order( (int) ( $_POST['order_id'] ?? 0 ) );
        $preview = ! empty( $_POST['preview_only'] );
        if ( ! $order ) wp_send_json_error( [ 'error' => __( 'Order not found.', 'smart-wp-integrations' ) ] );
        if ( $preview ) {
            $payload = $this->build_payload( $order, true );
            $payload ? wp_send_json_success( [ 'payload' => $payload ] ) : wp_send_json_error( [ 'error' => $this->last_build_error ] );
        }
        $order->delete_meta_data( '_swi_sent_erply' );
        $order->save();
        [ $ok, $msg ] = $this->send( $order, __( 'Tools', 'smart-wp-integrations' ) );
        $ok ? wp_send_json_success( [ 'message' => $msg ] ) : wp_send_json_error( [ 'error' => $msg ] );
    }

    /* ─── Payload ─── */

    const MAX_ROUNDING = 0.05;

    public string $last_build_error = '';

    private static function clean_name( string $name ): string {
        return trim( (string) preg_replace( '/\s+/u', ' ', $name ) );
    }

    /** Rea KM määr WooCommerce'i maksumäärast; maksumäärata arvutatud summadest (1 komakoht). */
    private static function line_vat_rate( \WC_Order_Item $item, float $net, float $tax ): float {
        foreach ( (array) ( $item->get_taxes()['total'] ?? [] ) as $rate_id => $amount ) {
            if ( $amount === '' || $amount === null ) continue;
            $pct = \WC_Tax::get_rate_percent_value( (int) $rate_id );
            if ( $pct > 0 || (float) $amount == 0.0 ) return round( (float) $pct, 2 );
        }
        $r = abs( $net ) > 0.00001 ? round( $tax / $net * 100, 1 ) : 0.0;
        return $r == 0.0 ? 0.0 : $r;
    }

    private static function item_code( $product ): string {
        return $product ? trim( (string) $product->get_sku() ) : '';
    }

    private function fail_build( \WC_Order $order, string $message, bool $dry ): ?array {
        $this->last_build_error = $message;
        if ( $dry ) return null;
        if ( $order->get_meta( '_swi_erply_build_error' ) !== $message ) {
            $order->update_meta_data( '_swi_erply_build_error', $message );
            $order->save();
            $order->add_order_note( __( 'Erply: invoice not sent — ', 'smart-wp-integrations' ) . $message );
            swi_erply_log_history( $order->get_id(), 'error', $message );
            self::notify_failure( $order, $message );
        }
        return null;
    }

    /**
     * Payload: read (neto hind, KM määr WooCommerce'ist; toode Erplys SKU järgi), transport, tasud.
     * Kaitsed: summa ja KM = tellimuse omad, KM 0% Eesti/EL eraisikule, kliendi nimi.
     */
    public function build_payload( \WC_Order $order, bool $dry = false ): ?array {
        $this->last_build_error = '';
        $fields  = class_exists( 'SWI_Company_Fields' );
        $company = self::clean_name( (string) $order->get_billing_company() );
        $reg_no  = $fields ? SWI_Company_Fields::get( $order, 'reg_no' ) : (string) $order->get_meta( '_billing_reg_no' );
        $vat_no  = $fields ? SWI_Company_Fields::get( $order, 'vat_no' ) : (string) $order->get_meta( '_billing_vat_no' );
        $country = $order->get_billing_country() ?: ( $order->get_shipping_country() ?: 'EE' );
        $first   = self::clean_name( (string) $order->get_billing_first_name() );
        $last    = self::clean_name( (string) $order->get_billing_last_name() );
        $is_company = $company !== '' || $reg_no !== '';
        if ( ( $company !== '' ? $company : trim( $first . ' ' . $last ) ) === '' ) {
            return $this->fail_build( $order, __( 'Customer name is missing — add the billing name or company name to the order.', 'smart-wp-integrations' ), $dry );
        }

        $items = [];
        $add = function ( string $sku, string $name, float $qty, float $net, float $rate ) use ( &$items ) {
            $items[] = [ 'sku' => $sku, 'name' => $name, 'quantity' => $qty, 'price' => round( $net / $qty, 4 ), 'vat' => $rate, '_net' => $net ];
        };
        foreach ( $order->get_items() as $item ) {
            /** @var \WC_Order_Item_Product $item */
            $qty = (float) $item->get_quantity();
            if ( $qty == 0.0 ) continue;
            $net = (float) $item->get_total(); $tax = (float) $item->get_total_tax();
            $add( self::item_code( $item->get_product() ), $item->get_name(), $qty, $net, self::line_vat_rate( $item, $net, $tax ) );
        }
        $ship_map = (array) get_option( 'swi_erply_shipping_map', [] );
        foreach ( $order->get_items( 'shipping' ) as $ship ) {
            $net = (float) $ship->get_total(); if ( $net == 0.0 ) continue;
            $code = (string) ( $ship_map[ $ship->get_method_id() . ':' . $ship->get_instance_id() ] ?? $ship_map[ $ship->get_method_id() ] ?? '' );
            $add( $code !== '' ? $code : 'TRANSPORT', $ship->get_name() ?: 'Transport', 1, $net, self::line_vat_rate( $ship, $net, (float) $ship->get_total_tax() ) );
        }
        foreach ( $order->get_items( 'fee' ) as $fee ) {
            $net = (float) $fee->get_total(); if ( $net == 0.0 ) continue;
            $add( 'FEE', $fee->get_name() ?: 'Tasu', 1, $net, self::line_vat_rate( $fee, $net, (float) $fee->get_total_tax() ) );
        }
        if ( ! $items ) return $this->fail_build( $order, __( 'The order has no invoice lines.', 'smart-wp-integrations' ), $dry );

        $order_tax = round( (float) $order->get_total_tax(), 2 );
        $order_net = round( (float) $order->get_total() - $order_tax, 2 );
        $rows_net = 0.0; $rows_tax = 0.0;
        foreach ( $items as $it ) { $rows_net += round( $it['quantity'] * $it['price'], 2 ); $rows_tax += $it['_net'] * $it['vat'] / 100; }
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
        $country_vat = (int) ( ( (array) get_option( 'swi_erply_country_vat_map', [] ) )[ $country ] ?? 0 );
        foreach ( $items as &$it ) {
            unset( $it['_net'] );
            if ( $country_vat ) $it['vat_rate_id'] = $country_vat;
        }
        unset( $it );

        if ( ! $dry && $order->get_meta( '_swi_erply_build_error' ) ) {
            $order->delete_meta_data( '_swi_erply_build_error' );
            $order->save();
        }

        $created = $order->get_date_created();
        $date    = $created ? $created->date( 'Y-m-d' ) : current_time( 'Y-m-d' );
        $days    = (int) get_option( 'swi_erply_payment_days', 14 );

        // Makstud tellimus + makseviis seotud → laekumine kohe arvele
        $payment = null;
        $type_id = (int) ( ( (array) get_option( 'swi_erply_payment_map', [] ) )[ $order->get_payment_method() ] ?? 0 );
        $paid    = swi_order_paid_date( $order );
        if ( $type_id > 0 && $paid ) $payment = [ 'type_id' => $type_id, 'date' => $paid->date( 'Y-m-d' ) ];

        $countries = WC()->countries ? WC()->countries->get_countries() : [];
        return [
            'payment'      => $payment,
            'notes'        => trim( (string) get_option( 'swi_erply_additional_info', '' ) ),
            'project_id'   => self::resolve_project( $order ) ?: null,
            'warehouse_id' => (int) get_option( 'swi_erply_warehouse_id', 0 ) ?: null,
            'id'         => $order->get_id(),
            'order_no'   => (string) $order->get_order_number(),
            'number'     => (string) $order->get_order_number(),
            'date'       => $date,
            'due'        => date( 'Y-m-d', strtotime( '+' . max( 0, $days ) . ' days', strtotime( $date ) ) ),
            'currency'   => $order->get_currency() ?: 'EUR',
            'total'      => round( (float) $order->get_total(), 2 ),
            'total_tax'  => $order_tax,
            'first_name' => $first,
            'last_name'  => $last,
            'company'    => $company,
            'email'      => trim( (string) $order->get_billing_email() ),
            'phone'      => (string) $order->get_billing_phone(),
            'is_company' => $is_company,
            'eu_member'  => in_array( $country, $eu, true ),
            'billing'    => [
                'address_1'    => $order->get_billing_address_1(),
                'address_2'    => $order->get_billing_address_2(),
                'city'         => $order->get_billing_city(),
                'postcode'     => $order->get_billing_postcode(),
                'country'      => $country,
                'country_name' => html_entity_decode( (string) ( $countries[ $country ] ?? $country ) ),
            ],
            'meta_data'  => [ 'company_reg_no' => $reg_no, 'company_vat_no' => $vat_no ],
            'items'      => $items,
        ];
    }

    /* ─── Vaheserver ─── */

    public static function proxy( string $method, string $path, array $body = [], int $timeout = 30 ): array {
        $url  = rtrim( LocalApiClient::get_base_url_public(), '/' ) . '/api/erply/' . ltrim( $path, '/' );
        $args = [ 'method' => $method, 'timeout' => $timeout, 'headers' => [
            'X-License-Token' => (string) get_option( 'swi_erply_license_key', '' ), 'Accept' => 'application/json', 'Content-Type' => 'application/json' ] ];
        if ( $method === 'GET' ) $url = add_query_arg( $body, $url ); else $args['body'] = wp_json_encode( $body );
        $resp = wp_remote_request( $url, $args );
        if ( is_wp_error( $resp ) ) return [ 'ok' => false, 'code' => 0, 'data' => [], 'error' => __( 'Cannot connect to the proxy server: ', 'smart-wp-integrations' ) . $resp->get_error_message() ];
        $code = (int) wp_remote_retrieve_response_code( $resp );
        $data = json_decode( wp_remote_retrieve_body( $resp ), true );
        if ( ! is_array( $data ) ) return [ 'ok' => false, 'code' => $code, 'data' => [], 'error' => __( 'The proxy server is not responding (HTTP ', 'smart-wp-integrations' ) . $code . ').' ];
        $ok = $code >= 200 && $code < 300 && ( $data['ok'] ?? true );
        return [ 'ok' => (bool) $ok, 'code' => $code, 'data' => $data, 'error' => $ok ? '' : (string) ( $data['error'] ?? $data['message'] ?? 'HTTP ' . $code ) ];
    }

    private static function ajax_guard(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_send_json_error( [ 'error' => __( 'Insufficient permissions.', 'smart-wp-integrations' ) ] );
    }

    private static function order_from_post( bool $must_be_sent = true ): \WC_Order {
        $order = wc_get_order( (int) ( $_POST['order_id'] ?? 0 ) );
        if ( ! $order ) wp_send_json_error( [ 'error' => __( 'Order not found.', 'smart-wp-integrations' ) ] );
        if ( $must_be_sent && ! $order->get_meta( '_swi_erply_invoice_id' ) ) wp_send_json_error( [ 'error' => __( 'The invoice has not been sent to Erply.', 'smart-wp-integrations' ) ] );
        return $order;
    }

    /* ─── Tööriistad ─── */

    public function handle_connection_test(): void {
        self::ajax_guard();
        $r = self::proxy( 'GET', 'test', [], 15 );
        $r['ok'] ? wp_send_json_success( [ 'message' => $r['data']['message'] ?? __( 'Connection works.', 'smart-wp-integrations' ) ] ) : wp_send_json_error( [ 'error' => $r['error'] ] );
    }

    /** AJAX: Erply nimekiri vahemällu — payment_types | vatrates | projects | warehouses. */
    public function handle_load_list(): void {
        self::ajax_guard();
        $what = sanitize_key( $_POST['what'] ?? 'payment_types' );
        if ( $what === 'payment_types' ) {
            $r = self::proxy( 'GET', 'payment-types' );
            $rows = (array) ( $r['data']['payment_types'] ?? [] );
        } elseif ( in_array( $what, [ 'vatrates', 'projects', 'warehouses' ], true ) ) {
            $r = self::proxy( 'GET', 'lists', [ 'what' => $what ] );
            $rows = (array) ( $r['data']['list'] ?? [] );
        } else {
            wp_send_json_error( [ 'error' => __( 'Unknown list.', 'smart-wp-integrations' ) ] );
        }
        if ( ! $r['ok'] ) wp_send_json_error( [ 'error' => $r['error'] ] );
        $list = [];
        foreach ( $rows as $row ) {
            $id = (int) $row['id'];
            if ( $what === 'payment_types' ) $list[ $id ] = $row['name'] . ( $row['type'] ? ' (' . $row['type'] . ')' : '' );
            if ( $what === 'vatrates' )      $list[ $id ] = str_contains( (string) $row['name'], '%' ) ? $row['name'] : $row['name'] . ' (' . rtrim( rtrim( number_format( (float) $row['rate'], 2, '.', '' ), '0' ), '.' ) . '%)';
            if ( $what === 'projects' )      $list[ $id ] = $row['name'];
            if ( $what === 'warehouses' )    $list[ $id ] = $row['name'] . ( $row['code'] ? ' (' . $row['code'] . ')' : '' );
        }
        update_option( 'swi_erply_' . $what . '_cache', $list, false );
        wp_send_json_success( [ 'count' => count( $list ) ] );
    }

    /** Laoseis Erplyst: toote SKU = Erply toote kood, ainult laoarvestusega tooted; negatiivne → 0. */
    public function sync_stock(): array {
        $products = array_filter( wc_get_products( [ 'limit' => -1, 'type' => [ 'simple', 'variation' ], 'return' => 'objects' ] ),
            fn( $p ) => $p->managing_stock() && trim( (string) $p->get_sku() ) !== '' );
        if ( ! $products ) return [ 'updated' => 0, 'checked' => 0, 'in_warehouse' => 0, 'error' => null ];
        $r = self::proxy( 'POST', 'stock', [ 'codes' => array_values( array_map( fn( $p ) => trim( $p->get_sku() ), $products ) ),
            'warehouse_id' => (int) get_option( 'swi_erply_warehouse_id', 0 ) ], 90 );
        if ( ! $r['ok'] ) {
            update_option( 'swi_erply_stock_last_sync', current_time( 'mysql' ) . __( ' — error: ', 'smart-wp-integrations' ) . $r['error'], false );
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
        update_option( 'swi_erply_stock_last_sync', current_time( 'mysql' ) . ' — ' . sprintf( __( 'in Erply %1$d products, checked %2$d, updated %3$d', 'smart-wp-integrations' ), count( $stock ), $checked, $updated ), false );
        return [ 'updated' => $updated, 'checked' => $checked, 'in_warehouse' => count( $stock ), 'error' => null ];
    }

    public function handle_sync_stock(): void {
        self::ajax_guard();
        $res = $this->sync_stock();
        if ( ! empty( $res['error'] ) ) wp_send_json_error( [ 'error' => $res['error'] ] );
        wp_send_json_success( $res );
    }

    /** Projekt tootele: kategooria (ka ülem) → vaikimisi projekt. */
    private static function resolve_project( \WC_Order $order ): int {
        $map = (array) get_option( 'swi_erply_category_project_map', [] );
        if ( $map ) {
            foreach ( $order->get_items() as $item ) {
                $product = $item->get_product();
                if ( ! $product ) continue;
                $pid = $product->get_parent_id() ?: $product->get_id();
                foreach ( (array) wc_get_product_term_ids( $pid, 'product_cat' ) as $tid ) {
                    foreach ( array_merge( [ (int) $tid ], get_ancestors( (int) $tid, 'product_cat', 'taxonomy' ) ) as $t ) {
                        if ( ! empty( $map[ $t ] ) ) return (int) $map[ $t ];
                    }
                }
            }
        }
        return (int) get_option( 'swi_erply_project_default', 0 );
    }

    /** E-mail administraatorile püsiva vea korral (sama teadet ei korrata). */
    private static function notify_failure( \WC_Order $order, string $message ): void {
        if ( get_option( 'swi_erply_email_notify' ) !== 'yes' ) return;
        $hash = md5( $message );
        if ( $order->get_meta( '_swi_erply_notified' ) === $hash ) return;
        $order->update_meta_data( '_swi_erply_notified', $hash );
        $order->save();
        wp_mail( get_option( 'admin_email' ), __( 'Erply: invoice sending failed #', 'smart-wp-integrations' ) . $order->get_id(),
            __( 'For order #', 'smart-wp-integrations' ) . $order->get_id() . __( ' the invoice was not sent to Erply.', 'smart-wp-integrations' ) . __( '

Reason: ', 'smart-wp-integrations' ) . $message . "\n\n"
            . __( 'Order: ', 'smart-wp-integrations' ) . $order->get_edit_order_url() . "\n" . __( 'Settings: ', 'smart-wp-integrations' ) . admin_url( 'admin.php?page=wc-settings&tab=smart_wp_integration' ) );
    }

    public function handle_sync_check(): void {
        self::ajax_guard();
        $orders = wc_get_orders( [ 'type' => 'shop_order', 'limit' => 100, 'status' => get_option( 'swi_erply_order_status', 'wc-completed' ) ] );
        $ids    = array_filter( array_map( fn( $o ) => (int) $o->get_meta( '_swi_erply_invoice_id' ), $orders ) );
        $existing = []; $verified = false;
        if ( $ids ) {
            $r = self::proxy( 'POST', 'verify-invoices', [ 'invoice_ids' => array_values( $ids ) ] );
            if ( $r['ok'] ) { $existing = array_flip( array_map( 'intval', (array) ( $r['data']['existing'] ?? [] ) ) ); $verified = true; }
        }
        $rows = [];
        foreach ( $orders as $o ) {
            $inv  = (int) $o->get_meta( '_swi_erply_invoice_id' );
            $sent = (string) $o->get_meta( '_swi_sent_erply' );
            $in   = $inv ? ( $verified ? isset( $existing[ $inv ] ) : true ) : false;
            $rows[] = [ 'order_id' => $o->get_id(), 'number' => $o->get_order_number(), 'edit_url' => $o->get_edit_order_url(),
                        'erply_no' => (string) $o->get_meta( '_swi_erply_invoice_no' ), 'total_html' => wc_price( $o->get_total() ),
                        'in_erply' => $in, 'deleted' => (bool) $o->get_meta( '_swi_erply_deleted' ),
                        'error' => (string) ( $o->get_meta( '_swi_erply_send_error' ) ?: $o->get_meta( '_swi_erply_build_error' ) ),
                        'meta_sent' => $sent ? date( 'd.m.Y H:i', strtotime( $sent ) ) : null ];
        }
        wp_send_json_success( [ 'rows' => $rows, 'missing_count' => count( array_filter( $rows, fn( $r ) => ! $r['in_erply'] ) ), 'verified' => $verified || ! $ids ] );
    }

    public function handle_reset_sent(): void {
        self::ajax_guard();
        $n = 0;
        foreach ( wc_get_orders( [ 'type' => 'shop_order', 'limit' => -1, 'meta_key' => '_swi_sent_erply', 'meta_compare' => 'EXISTS' ] ) as $o ) {
            foreach ( [ '_swi_sent_erply', '_swi_erply_invoice_id', '_swi_erply_invoice_no', '_swi_erply_payment_sent' ] as $k ) $o->delete_meta_data( $k );
            $o->save(); $n++;
        }
        wp_send_json_success( [ 'message' => $n . __( ' order sent markers removed.', 'smart-wp-integrations' ) ] );
    }

    public function handle_reset_single(): void {
        self::ajax_guard();
        $order = self::order_from_post( false );
        foreach ( [ '_swi_sent_erply', '_swi_erply_invoice_id', '_swi_erply_invoice_no', '_swi_erply_payment_sent' ] as $k ) $order->delete_meta_data( $k );
        $order->save();
        self::proxy( 'POST', 'reset-reference', [ 'reference_no' => (string) $order->get_order_number() ], 10 );
        wp_send_json_success( [ 'message' => __( 'Order #', 'smart-wp-integrations' ) . $order->get_order_number() . __( ' marked as missing.', 'smart-wp-integrations' ) ] );
    }

    public function handle_clear_history(): void {
        self::ajax_guard();
        delete_option( 'swi_erply_send_history' );
        wp_send_json_success( [ 'message' => __( 'History cleared.', 'smart-wp-integrations' ) ] );
    }

    /* ─── Tellimuse kast ─── */

    public function metabox_buttons( array $buttons, \WC_Order $order ): array {
        $paid = $order->get_meta( '_swi_erply_payment_sent' );
        $buttons = [
            [ 'swi_erply_invoice_status', __( 'Check Erply invoice status', 'smart-wp-integrations' ), '' ],
            [ 'swi_erply_mark_paid', $paid ? __( '✓ Payment registered (', 'smart-wp-integrations' ) . date( 'd.m.y', strtotime( $paid ) ) . __( ') — check again', 'smart-wp-integrations' ) : __( 'Mark as paid in Erply', 'smart-wp-integrations' ), '' ],
        ];
        foreach ( $order->get_refunds() as $refund ) {
            if ( ! $refund->get_meta( '_swi_erply_credit_sent' ) ) {
                $buttons[] = [ 'swi_erply_create_credit', __( 'Create credit invoice (refund #', 'smart-wp-integrations' ) . $refund->get_id() . ')', 'confirm' ];
                break;
            }
        }
        $buttons[] = [ 'swi_erply_delete_invoice', __( 'Delete Erply invoice', 'smart-wp-integrations' ), 'danger' ];
        return $buttons;
    }

    public function handle_invoice_status(): void {
        self::ajax_guard();
        $order = self::order_from_post();
        $r = self::proxy( 'GET', 'invoice/status', [ 'invoice_id' => (int) $order->get_meta( '_swi_erply_invoice_id' ) ] );
        if ( ! $r['ok'] ) wp_send_json_error( [ 'error' => $r['error'] ] );
        $d = $r['data']; $money = fn( $v ) => number_format( (float) $v, 2, ',', ' ' ) . ' €';
        $state = (float) $d['outstanding'] <= 0.004 ? __( '✓ Paid', 'smart-wp-integrations' ) : __( 'Unpaid, balance ', 'smart-wp-integrations' ) . $money( $d['outstanding'] );
        wp_send_json_success( [ 'message' => __( 'Erply invoice ', 'smart-wp-integrations' ) . $d['number'] . ' · ' . $money( $d['total'] ) . ' · ' . $state ] );
    }

    public function handle_mark_paid(): void {
        self::ajax_guard();
        $order = self::order_from_post();
        $type  = (int) ( ( (array) get_option( 'swi_erply_payment_map', [] ) )[ $order->get_payment_method() ] ?? 0 ) ?: (int) get_option( 'swi_erply_payment_type', 0 );
        if ( ! $type ) wp_send_json_error( [ 'error' => __( 'Choose the payment method under Erply → Payments → “Mark as paid”.', 'smart-wp-integrations' ) ] );
        $paid = $order->get_date_paid();
        $r = self::proxy( 'POST', 'payment', [ 'invoice_id' => (int) $order->get_meta( '_swi_erply_invoice_id' ), 'type_id' => $type,
            'date' => $paid ? $paid->date( 'Y-m-d' ) : current_time( 'Y-m-d' ) ] );
        if ( ! $r['ok'] ) wp_send_json_error( [ 'error' => $r['error'] ] );
        $msg = (string) ( $r['data']['message'] ?? __( 'Payment registered.', 'smart-wp-integrations' ) );
        if ( empty( $r['data']['already_paid'] ) ) {
            $order->update_meta_data( '_swi_erply_payment_sent', current_time( 'mysql' ) );
            $order->save();
            $order->add_order_note( 'Erply: ' . $msg );
        }
        wp_send_json_success( [ 'message' => $msg ] );
    }

    public function handle_delete_invoice(): void {
        self::ajax_guard();
        $order = self::order_from_post();
        $no    = (string) ( $order->get_meta( '_swi_erply_invoice_no' ) ?: $order->get_meta( '_swi_erply_invoice_id' ) );
        $r = self::proxy( 'POST', 'invoice/delete', [ 'invoice_id' => (int) $order->get_meta( '_swi_erply_invoice_id' ) ] );
        if ( ! $r['ok'] ) wp_send_json_error( [ 'error' => $r['error'] ] );
        foreach ( [ '_swi_sent_erply', '_swi_erply_invoice_id', '_swi_erply_invoice_no', '_swi_erply_payment_sent', '_swi_erply_retry', '_swi_erply_retry_count' ] as $k ) $order->delete_meta_data( $k );
        $order->update_meta_data( '_swi_erply_deleted', current_time( 'mysql' ) );
        $order->save();
        $msg = __( 'Invoice ', 'smart-wp-integrations' ) . $no . __( ' deleted from Erply. It will not be resent automatically — if needed, “Send” creates a new one.', 'smart-wp-integrations' );
        $order->add_order_note( 'Erply: ' . $msg );
        swi_erply_log_history( $order->get_id(), 'ok', __( 'Deleted: ', 'smart-wp-integrations' ) . $no );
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
        $add = function ( string $sku, string $name, float $qty, float $net, float $rate ) use ( &$items ) {
            if ( $net == 0.0 ) return;
            $qty = $qty == 0.0 ? -1.0 : -abs( $qty );
            $items[] = [ 'sku' => $sku, 'name' => $name, 'quantity' => $qty, 'price' => round( abs( $net ) / abs( $qty ), 4 ), 'vat' => $rate ];
        };
        foreach ( $refund->get_items() as $it ) { [ $n, $r ] = $line( $it ); $add( self::item_code( $it->get_product() ), $it->get_name(), (float) $it->get_quantity(), $n, $r ); }
        foreach ( $refund->get_items( 'shipping' ) as $it ) { [ $n, $r ] = $line( $it ); $add( 'TRANSPORT', $it->get_name() ?: 'Transport', 0, $n, $r ); }
        foreach ( $refund->get_items( 'fee' ) as $it ) { [ $n, $r ] = $line( $it ); $add( 'FEE', $it->get_name() ?: 'Tasu', 0, $n, $r ); }
        $gross = round( abs( (float) $refund->get_amount() ), 2 );
        if ( ! $items ) {
            if ( $gross <= 0 ) { $this->last_build_error = __( 'The refund amount is 0.', 'smart-wp-integrations' ); return null; }
            $by = [];
            foreach ( $base['items'] as $it ) $by[ (string) $it['vat'] ] = ( $by[ (string) $it['vat'] ] ?? 0 ) + $it['quantity'] * $it['price'];
            $share = (float) $order->get_total() > 0 ? $gross / (float) $order->get_total() : 0;
            foreach ( $by as $r => $net ) $add( 'REFUND', 'Tagastus' . ( $reason !== '' ? ': ' . $reason : '' ), -1, -round( $net * $share, 2 ), (float) $r );
        }
        if ( ! $items ) { $this->last_build_error = __( 'The refund has no lines to credit.', 'smart-wp-integrations' ); return null; }
        $date = $refund->get_date_created() ? $refund->get_date_created()->date( 'Y-m-d' ) : current_time( 'Y-m-d' );
        return array_merge( $base, [ 'number' => $base['number'] . '-C' . $refund->get_id(), 'credit_for' => (int) $order->get_meta( '_swi_erply_invoice_id' ),
            'date' => $date, 'due' => $date, 'total' => -$gross, 'items' => $items, 'payment' => null ] );
    }

    public function handle_create_credit(): void {
        self::ajax_guard();
        $order  = self::order_from_post();
        $refund = null;
        foreach ( array_reverse( $order->get_refunds() ) as $c ) { if ( ! $c->get_meta( '_swi_erply_credit_sent' ) ) { $refund = $c; break; } }
        if ( ! $refund ) wp_send_json_error( [ 'error' => __( 'No uncredited refunds found.', 'smart-wp-integrations' ) ] );
        $payload = $this->build_credit_payload( $order, $refund );
        if ( ! $payload ) wp_send_json_error( [ 'error' => $this->last_build_error ?: __( 'Failed to build the credit invoice.', 'smart-wp-integrations' ) ] );
        $res = LocalApiClient::sendEncryptedOrder( $payload, 'erply' );
        if ( self::sent_ok( $res ) ) {
            $no = (string) ( $res['response']['result']['number'] ?? $payload['number'] );
            $refund->update_meta_data( '_swi_erply_credit_sent', current_time( 'mysql' ) );
            $refund->update_meta_data( '_swi_erply_credit_no', $no );
            $refund->save();
            $order->add_order_note( __( 'Erply: credit invoice ', 'smart-wp-integrations' ) . $no . __( ' created.', 'smart-wp-integrations' ) );
            swi_erply_log_history( $order->get_id(), 'ok', __( 'Credit invoice ', 'smart-wp-integrations' ) . $no );
            wp_send_json_success( [ 'message' => __( 'Credit invoice ', 'smart-wp-integrations' ) . $no . __( ' created.', 'smart-wp-integrations' ) ] );
        }
        $msg = self::humanize_error( $res );
        $order->add_order_note( __( 'Erply: credit invoice creation failed — ', 'smart-wp-integrations' ) . $msg );
        wp_send_json_error( [ 'error' => $msg ] );
    }

    /* ─── Massiline toiming, saatmata tellimuste kontroll, välja/sisse ─── */

    public function add_bulk_action( $actions ) {
        if ( get_option( 'swi_erply_enable' ) === 'yes' ) $actions['swi_erply_send'] = __( 'Send to Erply', 'smart-wp-integrations' );
        return $actions;
    }

    public function handle_list_bulk_action( $redirect_url, $action, $ids ) {
        if ( $action !== 'swi_erply_send' || ! current_user_can( 'manage_woocommerce' ) ) return $redirect_url;
        $ok = $fail = $skip = 0;
        foreach ( array_map( 'absint', (array) $ids ) as $id ) {
            $order = wc_get_order( $id );
            if ( ! $order ) continue;
            if ( $order->get_meta( '_swi_sent_erply' ) ) { $skip++; continue; }
            [ $sent ] = $this->send( $order, __( 'bulk send', 'smart-wp-integrations' ) );
            $sent ? $ok++ : $fail++;
            usleep( 300000 );
        }
        return add_query_arg( [ 'swi_erply_bulk' => $ok . '-' . $fail . '-' . $skip ], $redirect_url );
    }

    public function show_list_bulk_notice(): void {
        if ( empty( $_GET['swi_erply_bulk'] ) ) return;
        [ $ok, $fail, $skip ] = array_pad( array_map( 'absint', explode( '-', sanitize_text_field( wp_unslash( $_GET['swi_erply_bulk'] ) ) ) ), 3, 0 );
        printf( '<div class="notice %s is-dismissible"><p>' . esc_html__( 'Erply: sent %d, failed %d, already sent %d.%s', 'smart-wp-integrations' ) . '</p></div>',
            esc_attr( $fail ? 'notice-warning' : 'notice-success' ), $ok, $fail, $skip, $fail ? __( ' You\'ll find the reasons in the order notes.', 'smart-wp-integrations' ) : '' );
    }

    /** Saatmata tellimuste kontroll (iga 10 min): ainult pärast kontrolli algust loodud, mitte kustutatud/vigased. */
    public function cron_send_orders(): void {
        if ( get_option( 'swi_erply_enable' ) !== 'yes' ) return;
        $since = (int) get_option( 'swi_erply_sweep_since', 0 );
        if ( ! $since ) { update_option( 'swi_erply_sweep_since', time(), false ); return; }
        $orders = wc_get_orders( [ 'type' => 'shop_order', 'limit' => 10, 'status' => get_option( 'swi_erply_order_status', 'wc-completed' ),
            'orderby' => 'id', 'order' => 'ASC', 'date_created' => $since . '...' . ( time() - 120 ),
            'meta_query' => [ 'relation' => 'AND',
                [ 'key' => '_swi_sent_erply', 'compare' => 'NOT EXISTS' ],
                [ 'key' => '_swi_erply_retry', 'compare' => 'NOT EXISTS' ],
                [ 'key' => '_swi_erply_send_error', 'compare' => 'NOT EXISTS' ],
                [ 'key' => '_swi_erply_build_error', 'compare' => 'NOT EXISTS' ],
                [ 'key' => '_swi_erply_deleted', 'compare' => 'NOT EXISTS' ] ] ] );
        foreach ( $orders as $order ) {
            $this->send( $order, 'cron' );
            usleep( 300000 );
        }
    }

    public static function on_enable_toggled( $old, $new ): void {
        $now = time();
        if ( $old === 'yes' && $new !== 'yes' ) { update_option( 'swi_erply_disabled_at', $now, false ); return; }
        if ( $old !== 'yes' && $new === 'yes' ) {
            $from = (int) get_option( 'swi_erply_disabled_at', 0 );
            update_option( 'swi_erply_sweep_since', $now, false );
            delete_option( 'swi_erply_disabled_at' );
            if ( $from ) {
                $prev = get_option( 'swi_erply_paused_range' );
                if ( is_array( $prev ) && ! empty( $prev[0] ) ) $from = min( $from, (int) $prev[0] );
                update_option( 'swi_erply_paused_range', [ $from, $now ], false );
            }
        }
    }

    public function show_paused_notice(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) || get_option( 'swi_erply_enable' ) !== 'yes' ) return;
        $range = get_option( 'swi_erply_paused_range' );
        if ( ! is_array( $range ) || empty( $range[0] ) ) return;
        $ids = wc_get_orders( [ 'type' => 'shop_order', 'limit' => 100, 'return' => 'ids',
            'status' => array_diff( array_keys( wc_get_order_statuses() ), [ 'wc-cancelled', 'wc-failed', 'wc-refunded', 'wc-checkout-draft' ] ),
            'date_created' => (int) $range[0] . '...' . (int) $range[1], 'meta_query' => [ [ 'key' => '_swi_sent_erply', 'compare' => 'NOT EXISTS' ] ] ] );
        if ( ! $ids ) { delete_option( 'swi_erply_paused_range' ); return; }
        $links = [];
        foreach ( array_slice( $ids, 0, 10 ) as $id ) { $o = wc_get_order( $id ); if ( $o ) $links[] = '<a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . (int) $id . '</a>'; }
        $dismiss = wp_nonce_url( add_query_arg( 'swi_erply_paused_dismiss', '1' ), 'swi_erply_paused_dismiss' );
        echo '<div class="notice notice-warning"><p><strong>Erply:</strong> ' . count( $ids ) . __( ' orders were placed while Erply was disabled and will not be sent automatically: ', 'smart-wp-integrations' )
            . implode( ', ', $links ) . ( count( $ids ) > 10 ? ' …' : '' ) . '.</p><p>' . esc_html__( 'If the invoices have not been entered manually, send them from the order box or from Tools.', 'smart-wp-integrations' ) . ' <a href="' . esc_url( $dismiss ) . '">' . esc_html__( 'Hide notice', 'smart-wp-integrations' ) . '</a></p></div>';
    }

    public function dismiss_paused_notice(): void {
        if ( empty( $_GET['swi_erply_paused_dismiss'] ) || ! current_user_can( 'manage_woocommerce' ) ) return;
        check_admin_referer( 'swi_erply_paused_dismiss' );
        delete_option( 'swi_erply_paused_range' );
        wp_safe_redirect( remove_query_arg( [ 'swi_erply_paused_dismiss', '_wpnonce' ] ) );
        exit;
    }

    /** Admin teade: püsiva veaga tellimused (v.a tühistatud/ebaõnnestunud/tagastatud). */
    public function show_stuck_notice(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) ) return;
        $stuck = wc_get_orders( [ 'type' => 'shop_order', 'limit' => 10,
            'status' => array_diff( array_keys( wc_get_order_statuses() ), [ 'wc-cancelled', 'wc-failed', 'wc-refunded', 'wc-checkout-draft' ] ),
            'meta_query' => [ 'relation' => 'AND',
                [ 'relation' => 'OR', [ 'key' => '_swi_erply_send_error', 'compare' => 'EXISTS' ], [ 'key' => '_swi_erply_build_error', 'compare' => 'EXISTS' ] ],
                [ 'key' => '_swi_sent_erply', 'compare' => 'NOT EXISTS' ] ] ] );
        if ( ! $stuck ) return;
        $items = [];
        foreach ( $stuck as $o ) {
            $why = (string) ( $o->get_meta( '_swi_erply_build_error' ) ?: $o->get_meta( '_swi_erply_send_error' ) );
            $items[] = '<li><a href="' . esc_url( $o->get_edit_order_url() ) . '">#' . (int) $o->get_id() . '</a> — ' . esc_html( $why ) . '</li>';
        }
        echo '<div class="notice notice-error"><p><strong>Erply:</strong> ' . count( $stuck ) . ' ' . esc_html__( 'orders could not be sent. Fix the cause and send again (from the order box or Erply → Tools).', 'smart-wp-integrations' ) . '</p>'
            . '<ul style="margin:0 0 8px 18px;list-style:disc;">' . implode( '', $items ) . '</ul></div>';
    }

    /* ─── Tulemuse käsitlemine ─── */

    public static function transient_summary( array $res ): ?string {
        $result = $res['response']['result'] ?? null;
        if ( is_array( $result ) ) return ! empty( $result['transient'] ) ? __( 'Erply temporarily unavailable', 'smart-wp-integrations' ) : null;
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
        return $msg !== '' ? $msg : __( 'Unknown error sending to Erply (HTTP ', 'smart-wp-integrations' ) . ( $res['http_code'] ?? '?' ) . ').';
    }

    public static function record_success( \WC_Order $order, array $res, array $payload, string $how ): void {
        $result = $res['response']['result'] ?? [];
        $order->update_meta_data( '_swi_sent_erply', current_time( 'mysql' ) );
        if ( ! empty( $result['invoice_id'] ) ) $order->update_meta_data( '_swi_erply_invoice_id', (int) $result['invoice_id'] );
        if ( ! empty( $result['number'] ) )     $order->update_meta_data( '_swi_erply_invoice_no', (string) $result['number'] );
        foreach ( [ '_swi_erply_send_error', '_swi_erply_build_error', '_swi_erply_retry', '_swi_erply_retry_count', '_swi_erply_deleted' ] as $k ) $order->delete_meta_data( $k );
        $order->save();
        $no = (string) ( $result['number'] ?? '' );
        $order->add_order_note( __( 'Erply: invoice ', 'smart-wp-integrations' ) . $no . __( ' sent (', 'smart-wp-integrations' ) . $how . ')' . ( ! empty( $result['existed'] ) ? __( ' — already existed in Erply', 'smart-wp-integrations' ) : '' ) . '.' );
        if ( ! empty( $result['warning'] ) ) $order->add_order_note( 'Erply: ' . $result['warning'] );
        swi_erply_log_history( $order->get_id(), 'ok', $how . __( ': invoice ', 'smart-wp-integrations' ) . $no );
        if ( ! empty( $result['payment'] ) ) {
            if ( ! empty( $result['payment']['success'] ) ) {
                $order->update_meta_data( '_swi_erply_payment_sent', current_time( 'mysql' ) );
                $order->save();
                $order->add_order_note( 'Erply: ' . ( $result['payment']['message'] ?? __( 'payment registered.', 'smart-wp-integrations' ) ) );
            } else {
                $order->add_order_note( __( 'Erply: invoice created, but the payment could not be registered — ', 'smart-wp-integrations' ) . ( $result['payment']['message'] ?? '' ) . __( ' Use “Mark as paid in Erply” in the order box.', 'smart-wp-integrations' ) );
            }
        }
    }

    /** Ajutine viga → korduskatse (kuni 3), püsiv → kohe veateade. Tagastab loetava teate. */
    public static function record_failure( \WC_Order $order, array $res, string $how ): string {
        $msg       = self::humanize_error( $res );
        $transient = self::transient_summary( $res ) !== null;
        $count     = (int) $order->get_meta( '_swi_erply_retry_count' );
        if ( $transient && $count < 3 ) {
            $order->update_meta_data( '_swi_erply_retry', '1' );
            $order->update_meta_data( '_swi_erply_retry_count', $count + 1 );
            $order->delete_meta_data( '_swi_erply_send_error' );
        } else {
            $order->delete_meta_data( '_swi_erply_retry' );
            $order->delete_meta_data( '_swi_erply_retry_count' );
            $order->update_meta_data( '_swi_erply_send_error', mb_substr( $msg, 0, 300 ) );
            self::notify_failure( $order, $msg );
        }
        $order->save();
        $order->add_order_note( __( 'Erply: sending failed (', 'smart-wp-integrations' ) . $how . ( $transient ? __( ', attempt ', 'smart-wp-integrations' ) . ( $count + 1 ) : '' ) . ') — ' . $msg );
        swi_erply_log_history( $order->get_id(), 'error', $how . ': ' . $msg );
        return $msg;
    }
}

// Välja/sisse lülitamise jälgija alati (klassi objekt luuakse ainult, kui Erply on sees)
add_action( 'update_option_swi_erply_enable', [ 'SWI_Erply_Create_Invoices', 'on_enable_toggled' ], 10, 2 );
