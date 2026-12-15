<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SWI_Smartpost_Courier_Shipping extends WC_Shipping_Method {

    const PICKUP_TIME_META = '_swi_spc_pickup_time';
    const BARCODE_META     = '_swi_spc_barcode';

    public function __construct( $instance_id = 0 ) {
        $this->id                 = 'swi_smartpost_courier';
        $this->instance_id        = absint( $instance_id );
        $this->method_title       = __( 'Smartpost courier', 'smart-wp-integrations' );
        $this->method_description = __( 'Itella Smartpost courier service. Configure in Smart WP Integration settings.', 'smart-wp-integrations' );
        $this->supports           = [ 'shipping-zones' ];
        $this->title              = get_option( 'swi_spc_title', __( 'Smartpost courier', 'smart-wp-integrations' ) ) ?: __( 'Smartpost courier', 'smart-wp-integrations' );
    }

    /** Kassa konksud registreeritakse ÜKS kord plugina käivitamisel (init), mitte konstruktoris. */
    public static function register_hooks(): void {
        static $done = false;
        if ( $done ) return;
        $done = true;
        $i = new self();
        add_action( 'woocommerce_review_order_after_shipping',        [ $i, 'render_pickup_time' ] );
        add_action( 'woocommerce_after_checkout_validation',          [ $i, 'validate_pickup_time' ] );
        add_action( 'woocommerce_checkout_update_order_meta',         [ $i, 'save_pickup_time' ] );
        add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $i, 'save_block_pickup_time' ], 10, 2 );
        add_action( 'wp_ajax_swi_spc_set_time',                       [ $i, 'ajax_set_time' ] );
        add_action( 'wp_ajax_nopriv_swi_spc_set_time',                [ $i, 'ajax_set_time' ] );
        add_action( 'wp_footer',                                      [ $i, 'block_script' ] );
    }

    public function calculate_shipping( $package = [] ): void {
        if ( get_option( 'swi_spc_enable' ) !== 'yes' ) return;

        $countries    = (array) get_option( 'swi_spc_countries', [ 'EE' ] );
        $dest_country = strtoupper( $package['destination']['country'] ?? 'EE' );
        if ( $dest_country && ! in_array( $dest_country, $countries, true ) ) return;

        $prices      = json_decode( get_option( 'swi_spc_prices', '{}' ), true ) ?: [];
        $cc_prices   = $prices[ $dest_country ] ?? [];
        $cart_weight = WC()->cart ? (float) WC()->cart->get_cart_contents_weight() : 0;

        if ( $cart_weight <= 2 )       $sz = 'xs';
        elseif ( $cart_weight <= 5 )   $sz = 's';
        elseif ( $cart_weight <= 10 )  $sz = 'm';
        elseif ( $cart_weight <= 20 )  $sz = 'l';
        else                           $sz = 'xl';

        $cost = isset( $cc_prices[ $sz ] ) && $cc_prices[ $sz ] !== ''
            ? (float) $cc_prices[ $sz ]
            : 4.99;

        $free_min = isset( $cc_prices['free'] ) && $cc_prices['free'] !== ''
            ? (float) $cc_prices['free']
            : 0;

        if ( $free_min > 0 && ( (float) ( $package['cart_subtotal'] ?? 0 ) ) >= $free_min ) {
            $cost = 0;
        }

        $this->add_rate( [
            'id'    => $this->get_rate_id(),
            'label' => get_option( 'swi_spc_title', __( 'Smartpost courier', 'smart-wp-integrations' ) ) ?: __( 'Smartpost courier', 'smart-wp-integrations' ),
            'cost'  => $cost,
        ] );
    }

    public static function get_pickup_times(): array {
        return [
            '1' => __( 'Any time', 'smart-wp-integrations' ),
            '2' => __( '09:00 – 17:00', 'smart-wp-integrations' ),
            '3' => __( '17:00 – 21:00', 'smart-wp-integrations' ),
        ];
    }

    public function render_pickup_time(): void {
        $chosen = WC()->session ? (array) WC()->session->get( 'chosen_shipping_methods', [] ) : [];
        $active = false;
        foreach ( $chosen as $method ) {
            if ( explode( ':', (string) $method )[0] === $this->id ) { $active = true; break; }
        }
        if ( ! $active ) return;

        $current = WC()->session ? WC()->session->get( 'swi_spc_pickup_time', '' ) : '';
        $times   = self::get_pickup_times();
        ?>
        <tr class="swi-spc-time-row">
            <th><?php esc_html_e( 'Preferred delivery time', 'smart-wp-integrations' ); ?></th>
            <td>
                <select name="swi_spc_pickup_time" id="swi_spc_pickup_time">
                    <option value=""><?php esc_html_e( '— Choose a time slot —', 'smart-wp-integrations' ); ?></option>
                    <?php foreach ( $times as $k => $v ) : ?>
                    <option value="<?php echo esc_attr( $k ); ?>" <?php selected( $current, $k ); ?>><?php echo esc_html( $v ); ?></option>
                    <?php endforeach; ?>
                </select>
            </td>
        </tr>
        <?php
    }

    public function validate_pickup_time(): void {
        $chosen = (array) ( $_POST['shipping_method'] ?? [] );
        $using  = false;
        foreach ( $chosen as $method ) {
            if ( explode( ':', (string) $method )[0] === $this->id ) { $using = true; break; }
        }
        if ( ! $using ) return;

        $time = sanitize_text_field( wp_unslash( $_POST['swi_spc_pickup_time'] ?? '' ) );
        if ( ! $time ) {
            wc_add_notice( __( 'Please choose a delivery time slot.', 'smart-wp-integrations' ), 'error' );
        } else {
            if ( WC()->session ) WC()->session->set( 'swi_spc_pickup_time', $time );
        }
    }

    public function save_pickup_time( int $order_id ): void {
        $time = sanitize_text_field( wp_unslash( $_POST['swi_spc_pickup_time'] ?? '' ) );
        if ( $time ) {
            update_post_meta( $order_id, self::PICKUP_TIME_META, $time );
        }
    }

    public function save_block_pickup_time( \WC_Order $order, \WP_REST_Request $request ): void {
        $uses = false;
        foreach ( $order->get_shipping_methods() as $m ) {
            if ( $m->get_method_id() === $this->id ) { $uses = true; break; }
        }
        if ( ! $uses ) {
            $order->delete_meta_data( self::PICKUP_TIME_META );
            return;
        }
        $time = WC()->session ? sanitize_text_field( WC()->session->get( 'swi_spc_pickup_time', '' ) ) : '';
        if ( ! isset( self::get_pickup_times()[ $time ] ) ) $time = '1';   // plokk-kassa vaikimisi „Igal ajal“
        $order->update_meta_data( self::PICKUP_TIME_META, $time );
    }

    public function ajax_set_time(): void {
        $time = sanitize_text_field( wp_unslash( $_POST['time'] ?? '' ) );
        if ( ! isset( self::get_pickup_times()[ $time ] ) ) wp_send_json_error( null, 400 );
        if ( WC()->session ) WC()->session->set( 'swi_spc_pickup_time', $time );
        wp_send_json_success();
    }

    /** Plokk-kassa: ajavahemiku valik Smartpost kulleri tarneviisi alla. */
    public function block_script(): void {
        if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || get_option( 'swi_spc_enable' ) !== 'yes' ) return;
        $current = WC()->session ? (string) WC()->session->get( 'swi_spc_pickup_time', '' ) : '';
        if ( ! isset( self::get_pickup_times()[ $current ] ) ) $current = '1';
        ?>
        <script>
        (function(){
            if (!document.querySelector('.wp-block-woocommerce-checkout, .wc-block-checkout')) return;
            var TIMES = <?php echo wp_json_encode( self::get_pickup_times() ); ?>;
            var CUR   = <?php echo wp_json_encode( $current ); ?>;
            var AJAX  = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
            function save(v){
                var fd = new FormData(); fd.append('action','swi_spc_set_time'); fd.append('time', v);
                fetch(AJAX, { method:'POST', body:fd, credentials:'same-origin' });
            }
            function sync(){
                var inp = document.querySelector('input[type="radio"][value^="swi_smartpost_courier:"]');
                if (!inp) return;
                var wrap = document.getElementById('swi-spc-block-wrap');
                if (!wrap) {
                    wrap = document.createElement('div');
                    wrap.id = 'swi-spc-block-wrap';
                    wrap.style.cssText = 'margin:10px 0 4px;padding:10px;background:#f9f9f9;border:1px solid #e5e7eb;border-radius:4px;';
                    var lbl = document.createElement('label');
                    lbl.textContent = <?php echo wp_json_encode( __( 'Preferred delivery time', 'smart-wp-integrations' ) ); ?>;
                    lbl.style.cssText = 'display:block;font-weight:600;margin-bottom:6px;font-size:13px;';
                    var sel = document.createElement('select');
                    sel.id = 'swi-spc-block-sel';
                    sel.style.cssText = 'width:100%;max-width:420px;padding:6px 8px;border:1px solid #ccc;border-radius:3px;font-size:13px;';
                    Object.keys(TIMES).forEach(function(k){
                        var o = document.createElement('option'); o.value = k; o.textContent = TIMES[k];
                        if (k === CUR) o.selected = true; sel.appendChild(o);
                    });
                    sel.addEventListener('change', function(){ CUR = sel.value; save(sel.value); });
                    wrap.appendChild(lbl); wrap.appendChild(sel);
                    (inp.closest('.wc-block-components-radio-control__option') || inp.parentElement).appendChild(wrap);
                }
                wrap.style.display = inp.checked ? 'block' : 'none';
            }
            new MutationObserver(sync).observe(document.body, { childList:true, subtree:true });
            document.addEventListener('change', function(){ setTimeout(sync, 50); });
            sync();
        })();
        </script>
        <?php
    }
}
