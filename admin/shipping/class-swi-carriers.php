<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Pakiautomaatide/punktide kullerid (Omniva pakiautomaat/postipunkt, Venipak, DPD) — ühine register.
 * Iga kulleri valikud: <prefix>_enable, _license_key, _title, _prices (JSON {CC:{enabled,xs..xl,free}}),
 * _auto_send, _add_tracking, _status_after_label, _sender_name/_phone/_email.
 */
class SWI_Carriers {

    public const SIZES = [ 'xs' => 'XS (up to 2 kg)', 's' => 'S (up to 5 kg)', 'm' => 'M (up to 10 kg)', 'l' => 'L (up to 20 kg)', 'xl' => 'XL (over 20 kg)' ];

    /** Suuruste sildid kasutaja keeles (SIZES võtmed on samad). */
    public static function size_labels(): array {
        return [
            'xs' => __( 'XS (up to 2 kg)', 'smart-wp-integrations' ),
            's'  => __( 'S (up to 5 kg)', 'smart-wp-integrations' ),
            'm'  => __( 'M (up to 10 kg)', 'smart-wp-integrations' ),
            'l'  => __( 'L (up to 20 kg)', 'smart-wp-integrations' ),
            'xl' => __( 'XL (over 20 kg)', 'smart-wp-integrations' ),
        ];
    }

    public static function all(): array {
        return [
            'omniva_pm' => [
                'label'     => __( 'Omniva parcel locker', 'smart-wp-integrations' ),
                'method'    => 'swi_omniva_pm',
                'class'     => 'SWI_Omniva_PM_Shipping',
                'prefix'    => 'swi_ompm',
                'api'       => 'omniva',
                'channel'   => 'PARCEL_MACHINE',
                'countries' => [ 'EE' => __( 'Estonia', 'smart-wp-integrations' ), 'LV' => __( 'Latvia', 'smart-wp-integrations' ), 'LT' => __( 'Lithuania', 'smart-wp-integrations' ) ],
                'point'     => __( 'parcel locker', 'smart-wp-integrations' ),
                'tracking'  => 'https://www.omniva.ee/private/track_and_trace/?barcode=',
                'icon'      => '🟠',
                'product'   => 'Omniva pakiautomaat',
            ],
            'omniva_po' => [
                'label'     => __( 'Omniva post office', 'smart-wp-integrations' ),
                'method'    => 'swi_omniva_po',
                'class'     => 'SWI_Omniva_PO_Shipping',
                'prefix'    => 'swi_ompo',
                'api'       => 'omniva',
                'channel'   => 'POST_OFFICE',
                'countries' => [ 'EE' => __( 'Estonia', 'smart-wp-integrations' ) ],
                'point'     => __( 'post office', 'smart-wp-integrations' ),
                'tracking'  => 'https://www.omniva.ee/private/track_and_trace/?barcode=',
                'icon'      => '🏤',
                'product'   => 'Omniva postipunkt',
            ],
            'venipak_pm' => [
                'label'     => __( 'Venipak parcel locker', 'smart-wp-integrations' ),
                'method'    => 'swi_venipak_pm',
                'class'     => 'SWI_Venipak_PM_Shipping',
                'prefix'    => 'swi_vppm',
                'api'       => 'venipak',
                'channel'   => 'PICKUP',
                'countries' => [ 'EE' => __( 'Estonia', 'smart-wp-integrations' ), 'LV' => __( 'Latvia', 'smart-wp-integrations' ), 'LT' => __( 'Lithuania', 'smart-wp-integrations' ) ],
                'point'     => __( 'parcel locker', 'smart-wp-integrations' ),
                'tracking'  => 'https://venipak.ee/tracking/track/',
                'icon'      => '🟢',
                'product'   => 'Venipak',
            ],
            'venipak_courier' => [
                'label'     => __( 'Venipak courier', 'smart-wp-integrations' ),
                'kind'      => 'courier',
                'method'    => 'swi_venipak_courier',
                'class'     => 'SWI_Venipak_Courier_Shipping',
                'prefix'    => 'swi_vpc',
                'api'       => 'venipak',
                'channel'   => 'COURIER',
                'countries' => [ 'EE' => __( 'Estonia', 'smart-wp-integrations' ), 'LV' => __( 'Latvia', 'smart-wp-integrations' ), 'LT' => __( 'Lithuania', 'smart-wp-integrations' ) ],
                'point'     => '',
                'tracking'  => 'https://venipak.ee/tracking/track/',
                'icon'      => '🚚',
                'product'   => 'Venipak',
            ],
            'dpd_pm' => [
                'label'     => __( 'DPD parcel locker', 'smart-wp-integrations' ),
                'method'    => 'swi_dpd_pm',
                'class'     => 'SWI_DPD_PM_Shipping',
                'prefix'    => 'swi_dpdpm',
                'api'       => 'dpd',
                'channel'   => 'PICKUP',
                'countries' => [ 'EE' => __( 'Estonia', 'smart-wp-integrations' ), 'LV' => __( 'Latvia', 'smart-wp-integrations' ), 'LT' => __( 'Lithuania', 'smart-wp-integrations' ) ],
                'point'     => __( 'parcel locker', 'smart-wp-integrations' ),
                'tracking'  => 'https://www.dpdgroup.com/ee/mydpd/my-parcels/track?lang=et_et&parcelNumber=',
                'icon'      => '🔴',
                'product'   => 'DPD pakiautomaatid',
            ],
        ];
    }

    public static function get( string $key ): ?array {
        $c = self::all()[ $key ] ?? null;
        return $c ? $c + [ 'key' => $key, 'kind' => 'pickup' ] : null;
    }

    public static function is_pickup( array $c ): bool {
        return ( $c['kind'] ?? 'pickup' ) === 'pickup';
    }

    public static function by_method( string $method_id ): ?array {
        foreach ( self::all() as $key => $c ) if ( $c['method'] === $method_id ) return $c + [ 'key' => $key, 'kind' => 'pickup' ];
        return null;
    }

    public static function opt( array $c, string $name, $default = '' ) {
        return get_option( $c['prefix'] . '_' . $name, $default );
    }

    public static function enabled( array $c ): bool {
        return self::opt( $c, 'enable' ) === 'yes';
    }

    public static function prices( array $c ): array {
        $p = json_decode( (string) self::opt( $c, 'prices', '' ), true );
        if ( is_array( $p ) && $p ) return $p;
        // Vaikimisi: kõik kulleri riigid sees, hinnad tühjad (= tarneviisi ei näidata, kuni hind on sisestatud)
        return array_map( fn() => [ 'enabled' => 'yes' ], $c['countries'] );
    }

    /** Tellimuse punktikulleri (meta või tarneviisi järgi). */
    public static function for_order( \WC_Order $order ): ?array {
        $key = (string) $order->get_meta( '_swi_pickup_carrier' );
        if ( $key && ( $c = self::get( $key ) ) ) return $c;
        foreach ( $order->get_shipping_methods() as $m ) {
            if ( $c = self::by_method( $m->get_method_id() ) ) return $c;
        }
        return null;
    }

    /* ─── Seadete tab (ühine kõigile punktikulleritele) ─── */

    public static function render_tab( string $key ): void {
        $c = self::get( $key );
        if ( ! $c ) return;
        $p      = $c['prefix'];
        $on     = self::enabled( $c );
        $off    = $on ? '' : ' disabled title="' . esc_attr( sprintf( __( 'Enable %s and save', 'smart-wp-integrations' ), $c['label'] ) ) . '"';
        $prices = self::prices( $c );
        $sts    = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : [];
        // Sama HTML mis seadete lehe render_toggle (swiToggle JS + stiilid)
        $toggle = function ( string $name, string $label, bool $on ) {
            $id = esc_attr( $name ); ?>
            <table class="form-table" style="margin-bottom:4px;"><tr>
                <th style="width:230px;padding:10px 0;font-size:12.5px;font-weight:600;color:#374151;"><?php echo esc_html( $label ); ?></th>
                <td style="padding:8px 0;">
                    <input type="hidden" name="<?php echo $id; ?>" id="swi_h_<?php echo $id; ?>" value="<?php echo $on ? 'yes' : 'no'; ?>">
                    <div class="swi-toggle-wrap" onclick="swiToggle('<?php echo $id; ?>')" style="cursor:pointer;">
                        <div id="swi_t_<?php echo $id; ?>" class="swi-toggle-track<?php echo $on ? ' on' : ''; ?>"><div class="swi-toggle-thumb"></div></div>
                        <span id="swi_l_<?php echo $id; ?>" class="swi-toggle-label"><?php echo $on ? esc_html__( 'Enabled', 'smart-wp-integrations' ) : esc_html__( 'Disabled', 'smart-wp-integrations' ); ?></span>
                    </div>
                </td></tr></table>
            <?php
        };
        ?>
        <div class="swi-tabview" id="swi-tab-<?php echo esc_attr( $key ); ?>">
            <nav class="swi-sidebar">
                <div class="swi-sidebar-label"><?php echo esc_html( $c['label'] ); ?></div>
                <div class="swi-nav-item active" data-panel="<?php echo esc_attr( $key ); ?>-general" onclick="swiPanel('<?php echo esc_js( $key ); ?>-general', this, '<?php echo esc_js( $key ); ?>')">
                    <span class="swi-nav-icon">⚙</span> <?php esc_html_e( 'General', 'smart-wp-integrations' ); ?>
                </div>
                <div class="swi-nav-item" data-panel="<?php echo esc_attr( $key ); ?>-prices" onclick="swiPanel('<?php echo esc_js( $key ); ?>-prices', this, '<?php echo esc_js( $key ); ?>')">
                    <span class="swi-nav-icon">💶</span> <?php esc_html_e( 'Prices', 'smart-wp-integrations' ); ?>
                </div>
                <div class="swi-nav-item" data-panel="<?php echo esc_attr( $key ); ?>-shipments" onclick="swiPanel('<?php echo esc_js( $key ); ?>-shipments', this, '<?php echo esc_js( $key ); ?>')">
                    <span class="swi-nav-icon">🏷</span> <?php esc_html_e( 'Shipments', 'smart-wp-integrations' ); ?>
                </div>
            </nav>
            <div class="swi-content">
                <div class="swi-panel active" id="swi-panel-<?php echo esc_attr( $key ); ?>-general">
                    <div class="swi-section-title"><?php echo esc_html( $c['label'] ); ?> – <?php esc_html_e( 'General', 'smart-wp-integrations' ); ?></div>
                    <div class="swi-section-desc"><?php echo self::is_pickup( $c ) ? esc_html( sprintf( __( 'At checkout the customer chooses a %s.', 'smart-wp-integrations' ), $c['point'] ) ) : esc_html__( 'The courier delivers the parcel to the customer\'s address.', 'smart-wp-integrations' ); ?> <?php esc_html_e( 'The courier account details are entered in the app:', 'smart-wp-integrations' ); ?> <em><?php esc_html_e( 'My licenses → Configure →', 'smart-wp-integrations' ); ?> <?php echo esc_html( $c['product'] ); ?></em>.</div>
                    <div class="swi-card">
                        <?php $toggle( $p . '_enable', sprintf( __( 'Enable %s', 'smart-wp-integrations' ), $c['label'] ), $on ); ?>
                        <table class="form-table">
                            <tr><th style="width:200px;"><?php esc_html_e( 'License key', 'smart-wp-integrations' ); ?></th><td><input type="text" name="<?php echo esc_attr( $p ); ?>_license_key" class="regular-text" value="<?php echo esc_attr( self::opt( $c, 'license_key' ) ); ?>" placeholder="<?php esc_attr_e( 'Copy from the app\'s license page', 'smart-wp-integrations' ); ?>"></td></tr>
                            <tr><th><?php esc_html_e( 'Name at checkout', 'smart-wp-integrations' ); ?></th><td><input type="text" name="<?php echo esc_attr( $p ); ?>_title" class="regular-text" value="<?php echo esc_attr( self::opt( $c, 'title', $c['label'] ) ); ?>"></td></tr>
                        </table>
                    </div>
                    <div class="swi-card">
                        <p style="margin:0 0 6px;font-weight:600;font-size:12.5px;"><?php esc_html_e( 'Connection test', 'smart-wp-integrations' ); ?></p>
                        <p style="margin:0 0 12px;font-size:12px;color:#6b7280;"><?php esc_html_e( 'Checks the courier account details (entered in the app) via the proxy server.', 'smart-wp-integrations' ); ?></p>
                        <button type="button" class="button button-secondary swi-conn-test" data-action="swi_<?php echo esc_attr( $key ); ?>_connection_test"<?php echo $off; ?>><?php esc_html_e( 'Test connection', 'smart-wp-integrations' ); ?></button>
                        <span class="swi-conn-test-result" style="margin-left:12px;font-size:12.5px;"></span>
                        <?php if ( ! $on ) : ?><span style="margin-left:8px;font-size:12px;color:#b45309;"><?php echo esc_html( sprintf( __( 'Enable %s and save.', 'smart-wp-integrations' ), $c['label'] ) ); ?></span><?php endif; ?>
                    </div>
                    <div class="swi-alert info">ℹ <div><?php esc_html_e( 'Add the shipping method to a WooCommerce shipping zone:', 'smart-wp-integrations' ); ?> <em><?php esc_html_e( 'WooCommerce → Settings → Shipping → zone → Add shipping method →', 'smart-wp-integrations' ); ?> <?php echo esc_html( $c['label'] ); ?></em>.</div></div>
                </div>

                <div class="swi-panel" id="swi-panel-<?php echo esc_attr( $key ); ?>-prices">
                    <div class="swi-section-title"><?php echo esc_html( $c['label'] ); ?> – <?php esc_html_e( 'Prices', 'smart-wp-integrations' ); ?></div>
                    <div class="swi-section-desc"><?php esc_html_e( 'Price by parcel size (cart weight). Empty price = the shipping method is not offered for that size. “Free from” = free from this cart total.', 'smart-wp-integrations' ); ?></div>
                    <div class="swi-card">
                        <table class="widefat"><thead><tr><th><?php esc_html_e( 'Country', 'smart-wp-integrations' ); ?></th><?php foreach ( self::size_labels() as $s => $l ) : ?><th style="text-align:center;"><?php echo esc_html( $l ); ?></th><?php endforeach; ?><th style="text-align:center;"><?php esc_html_e( 'Free from €', 'smart-wp-integrations' ); ?></th></tr></thead><tbody>
                        <?php foreach ( $c['countries'] as $cc => $cname ) : $row = (array) ( $prices[ $cc ] ?? [] ); ?>
                            <tr><td><label><input type="checkbox" name="<?php echo esc_attr( $p ); ?>_price[<?php echo esc_attr( $cc ); ?>][enabled]" value="yes"<?php checked( ( $row['enabled'] ?? 'no' ) === 'yes' ); ?>> <?php echo esc_html( $cname ); ?></label></td>
                            <?php foreach ( array_keys( self::SIZES ) as $s ) : ?><td style="text-align:center;"><input type="text" name="<?php echo esc_attr( $p ); ?>_price[<?php echo esc_attr( $cc ); ?>][<?php echo esc_attr( $s ); ?>]" value="<?php echo esc_attr( $row[ $s ] ?? '' ); ?>" style="width:64px;text-align:center;" placeholder="—"></td><?php endforeach; ?>
                                <td style="text-align:center;"><input type="text" name="<?php echo esc_attr( $p ); ?>_price[<?php echo esc_attr( $cc ); ?>][free]" value="<?php echo esc_attr( $row['free'] ?? '' ); ?>" style="width:64px;text-align:center;" placeholder="—"></td></tr>
                        <?php endforeach; ?>
                        </tbody></table>
                        <p style="margin:8px 0 0;font-size:12px;color:#6b7280;"><?php esc_html_e( 'Prices are excl. VAT — at checkout WooCommerce adds VAT according to the shipping tax class (e.g. 2.99 → 3.71 € with 24% VAT).', 'smart-wp-integrations' ); ?></p>
                    </div>
                </div>

                <div class="swi-panel" id="swi-panel-<?php echo esc_attr( $key ); ?>-shipments">
                    <div class="swi-section-title"><?php echo esc_html( $c['label'] ); ?> – <?php esc_html_e( 'Shipments', 'smart-wp-integrations' ); ?></div>
                    <div class="swi-section-desc"><?php esc_html_e( 'Creating the shipment in the courier system, parcel label and tracking. The order page has the buttons “Create shipment” and “Print parcel label”.', 'smart-wp-integrations' ); ?></div>
                    <div class="swi-card">
                        <table class="form-table">
                            <tr><th style="width:200px;"><?php esc_html_e( 'Sender name', 'smart-wp-integrations' ); ?></th><td><input type="text" name="<?php echo esc_attr( $p ); ?>_sender_name" class="regular-text" value="<?php echo esc_attr( self::opt( $c, 'sender_name', get_bloginfo( 'name' ) ) ); ?>"></td></tr>
                            <tr><th><?php esc_html_e( 'Sender phone', 'smart-wp-integrations' ); ?></th><td><input type="text" name="<?php echo esc_attr( $p ); ?>_sender_phone" class="regular-text" value="<?php echo esc_attr( self::opt( $c, 'sender_phone' ) ); ?>" placeholder="+372…"></td></tr>
                            <tr><th><?php esc_html_e( 'Sender email', 'smart-wp-integrations' ); ?></th><td><input type="email" name="<?php echo esc_attr( $p ); ?>_sender_email" class="regular-text" value="<?php echo esc_attr( self::opt( $c, 'sender_email', get_option( 'admin_email' ) ) ); ?>"></td></tr>
                            <tr><th><?php esc_html_e( 'Status after parcel label', 'smart-wp-integrations' ); ?></th><td><select name="<?php echo esc_attr( $p ); ?>_status_after_label"><option value=""><?php esc_html_e( '— Don\'t change —', 'smart-wp-integrations' ); ?></option>
                                <?php foreach ( $sts as $sk => $sl ) : ?><option value="<?php echo esc_attr( $sk ); ?>"<?php selected( self::opt( $c, 'status_after_label' ), $sk ); ?>><?php echo esc_html( $sl ); ?></option><?php endforeach; ?></select></td></tr>
                        </table>
                        <p style="margin:0 0 8px;font-size:12px;color:#6b7280;"><?php esc_html_e( 'The sender address is taken from the WooCommerce store address', 'smart-wp-integrations' ); ?> (<em><?php esc_html_e( 'Settings → General', 'smart-wp-integrations' ); ?></em>).</p>
                        <?php $toggle( $p . '_auto_send', __( 'Create the shipment automatically when the order moves to “Processing” or “Completed”', 'smart-wp-integrations' ), self::opt( $c, 'auto_send' ) === 'yes' ); ?>
                        <?php $toggle( $p . '_add_tracking', __( 'Add the tracking code and link to the customer email', 'smart-wp-integrations' ), self::opt( $c, 'add_tracking', 'yes' ) === 'yes' ); ?>
                        <?php $toggle( $p . '_notify_customer', __( 'Notify the customer by email when the shipment is created (tracking code + link)', 'smart-wp-integrations' ), self::opt( $c, 'notify_customer' ) === 'yes' ); ?>
                        <?php if ( $c['api'] === 'omniva' ) $toggle( $p . '_complete_on_delivery', __( 'Mark the order as completed when the parcel has been delivered', 'smart-wp-integrations' ), self::opt( $c, 'complete_on_delivery' ) === 'yes' ); ?>
                    </div>
                </div>
            </div>
        </div>
        <?php
    }

    public static function save_tab( string $key ): void {
        $c = self::get( $key );
        if ( ! $c ) return;
        $p = $c['prefix'];
        foreach ( [ 'license_key', 'title', 'sender_name', 'sender_phone', 'status_after_label' ] as $f ) {
            if ( isset( $_POST[ $p . '_' . $f ] ) ) update_option( $p . '_' . $f, sanitize_text_field( wp_unslash( $_POST[ $p . '_' . $f ] ) ) );
        }
        if ( isset( $_POST[ $p . '_sender_email' ] ) ) update_option( $p . '_sender_email', sanitize_email( wp_unslash( $_POST[ $p . '_sender_email' ] ) ) );
        foreach ( [ 'enable', 'auto_send', 'add_tracking', 'notify_customer', 'complete_on_delivery' ] as $t ) {
            update_option( $p . '_' . $t, ( ( $_POST[ $p . '_' . $t ] ?? '' ) === 'yes' ) ? 'yes' : 'no' );
        }
        if ( isset( $_POST[ $p . '_price' ] ) && is_array( $_POST[ $p . '_price' ] ) ) {
            $out = [];
            foreach ( $c['countries'] as $cc => $n ) {
                $row = (array) ( wp_unslash( $_POST[ $p . '_price' ] )[ $cc ] ?? [] );
                $out[ $cc ]['enabled'] = ( $row['enabled'] ?? '' ) === 'yes' ? 'yes' : 'no';
                foreach ( array_merge( array_keys( self::SIZES ), [ 'free' ] ) as $s ) {
                    $v = str_replace( ',', '.', trim( (string) ( $row[ $s ] ?? '' ) ) );
                    $out[ $cc ][ $s ] = $v === '' ? '' : (string) max( 0, (float) $v );
                }
            }
            update_option( $p . '_prices', wp_json_encode( $out ) );
        }
    }

    /** Ekspordi/impordi võtmed. */
    public static function option_keys(): array {
        $keys = [];
        foreach ( self::all() as $c ) foreach ( [ 'enable', 'license_key', 'title', 'prices', 'sender_name', 'sender_phone', 'sender_email', 'status_after_label', 'auto_send', 'add_tracking', 'notify_customer', 'complete_on_delivery' ] as $f ) $keys[] = $c['prefix'] . '_' . $f;
        return $keys;
    }
}

if ( ! function_exists( 'swi_woo_sender_defaults' ) ) {
    /** Saatja vaikeväärtused WooCommerce'ist: nimi = e-kirjade saatja nimi / saidi nimi, e-post = e-kirjade saatja / admin. Telefoni WooCommerce'is pole. */
    function swi_woo_sender_defaults(): array {
        return [
            'name'  => trim( (string) get_option( 'woocommerce_email_from_name', '' ) ) ?: (string) get_bloginfo( 'name' ),
            'email' => trim( (string) get_option( 'woocommerce_email_from_address', '' ) ) ?: (string) get_option( 'admin_email', '' ),
        ];
    }
}

if ( ! function_exists( 'swi_smartpost_tracking_url' ) ) {
    /** Smartposti jälgimislink kliendi keeles (eesti / inglise). */
    function swi_smartpost_tracking_url( string $barcode ): string {
        // Plugina keel (seade swi_plugin_language või WordPressi keel) — sama mis teadete tekstil
        $locale = class_exists( 'Smart_Wp_Integrations_i18n' ) ? Smart_Wp_Integrations_i18n::locale() : determine_locale();
        $et     = str_starts_with( (string) $locale, 'et' );
        return ( $et ? 'https://www.smartposti.ee/saadetise-jalgimine/' : 'https://www.smartposti.ee/en/tracking/' ) . rawurlencode( $barcode );
    }
}

if ( ! function_exists( 'swi_omniva_tracking_url' ) ) {
    /** Omniva jälgimislink (üks koht — kui Omniva muudab lingi kuju, muuda siin). */
    function swi_omniva_tracking_url( string $barcode ): string {
        return 'https://www.omniva.ee/private/track_and_trace/?barcode=' . rawurlencode( $barcode );
    }
}

if ( ! function_exists( 'swi_shipping_content' ) ) {
    /** Paki sisu pakisildile (Smartpost „content“): tooted koos kogusega, max 100 märki. */
    function swi_shipping_content( WC_Order $order ): string {
        $parts = [];
        foreach ( $order->get_items() as $item ) {
            $parts[] = $item->get_name() . ( $item->get_quantity() > 1 ? ' ×' . $item->get_quantity() : '' );
        }
        $text = implode( ', ', $parts );
        return mb_strlen( $text ) > 100 ? mb_substr( $text, 0, 99 ) . '…' : $text;
    }
}

if ( ! function_exists( 'swi_shipping_sender' ) ) {
    /** Saatja andmed saadetisele: plugina seade, tühja korral WooCommerce'i väärtus (nimi, e-post). */
    function swi_shipping_sender( string $prefix ): array {
        $d = swi_woo_sender_defaults();
        return [
            'name'  => trim( (string) get_option( $prefix . '_sender_name', '' ) )  ?: $d['name'],
            'phone' => trim( (string) get_option( $prefix . '_sender_phone', '' ) ),
            'email' => trim( (string) get_option( $prefix . '_sender_email', '' ) ) ?: $d['email'],
        ];
    }
}
