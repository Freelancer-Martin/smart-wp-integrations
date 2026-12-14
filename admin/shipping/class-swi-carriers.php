<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Pakiautomaatide/punktide kullerid (Omniva pakiautomaat/postipunkt, Venipak, DPD) — ühine register.
 * Iga kulleri valikud: <prefix>_enable, _license_key, _title, _prices (JSON {CC:{enabled,xs..xl,free}}),
 * _auto_send, _add_tracking, _status_after_label, _sender_name/_phone/_email.
 */
class SWI_Carriers {

    public const SIZES = [ 'xs' => 'XS (kuni 2 kg)', 's' => 'S (kuni 5 kg)', 'm' => 'M (kuni 10 kg)', 'l' => 'L (kuni 20 kg)', 'xl' => 'XL (üle 20 kg)' ];

    public static function all(): array {
        return [
            'omniva_pm' => [
                'label'     => 'Omniva pakiautomaat',
                'method'    => 'swi_omniva_pm',
                'class'     => 'SWI_Omniva_PM_Shipping',
                'prefix'    => 'swi_ompm',
                'api'       => 'omniva',
                'channel'   => 'PARCEL_MACHINE',
                'countries' => [ 'EE' => 'Eesti', 'LV' => 'Läti', 'LT' => 'Leedu' ],
                'point'     => 'pakiautomaat',
                'tracking'  => 'https://www.omniva.ee/private/track_and_trace/?barcode=',
                'icon'      => '🟠',
                'product'   => 'Omniva pakiautomaat',
            ],
            'omniva_po' => [
                'label'     => 'Omniva postipunkt',
                'method'    => 'swi_omniva_po',
                'class'     => 'SWI_Omniva_PO_Shipping',
                'prefix'    => 'swi_ompo',
                'api'       => 'omniva',
                'channel'   => 'POST_OFFICE',
                'countries' => [ 'EE' => 'Eesti' ],
                'point'     => 'postkontor',
                'tracking'  => 'https://www.omniva.ee/private/track_and_trace/?barcode=',
                'icon'      => '🏤',
                'product'   => 'Omniva postipunkt',
            ],
            'venipak_pm' => [
                'label'     => 'Venipak pakiautomaat',
                'method'    => 'swi_venipak_pm',
                'class'     => 'SWI_Venipak_PM_Shipping',
                'prefix'    => 'swi_vppm',
                'api'       => 'venipak',
                'channel'   => 'PICKUP',
                'countries' => [ 'EE' => 'Eesti', 'LV' => 'Läti', 'LT' => 'Leedu' ],
                'point'     => 'pakiautomaat',
                'tracking'  => 'https://venipak.ee/tracking/track/',
                'icon'      => '🟢',
                'product'   => 'Venipak',
            ],
            'venipak_courier' => [
                'label'     => 'Venipak kuller',
                'kind'      => 'courier',
                'method'    => 'swi_venipak_courier',
                'class'     => 'SWI_Venipak_Courier_Shipping',
                'prefix'    => 'swi_vpc',
                'api'       => 'venipak',
                'channel'   => 'COURIER',
                'countries' => [ 'EE' => 'Eesti', 'LV' => 'Läti', 'LT' => 'Leedu' ],
                'point'     => '',
                'tracking'  => 'https://venipak.ee/tracking/track/',
                'icon'      => '🚚',
                'product'   => 'Venipak',
            ],
            'dpd_pm' => [
                'label'     => 'DPD pakiautomaat',
                'method'    => 'swi_dpd_pm',
                'class'     => 'SWI_DPD_PM_Shipping',
                'prefix'    => 'swi_dpdpm',
                'api'       => 'dpd',
                'channel'   => 'PICKUP',
                'countries' => [ 'EE' => 'Eesti', 'LV' => 'Läti', 'LT' => 'Leedu' ],
                'point'     => 'pakiautomaat',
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
        $off    = $on ? '' : ' disabled title="Lülita ' . esc_attr( $c['label'] ) . ' sisse ja salvesta"';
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
                        <span id="swi_l_<?php echo $id; ?>" class="swi-toggle-label"><?php echo $on ? 'Lubatud' : 'Keelatud'; ?></span>
                    </div>
                </td></tr></table>
            <?php
        };
        ?>
        <div class="swi-tabview" id="swi-tab-<?php echo esc_attr( $key ); ?>">
            <nav class="swi-sidebar">
                <div class="swi-sidebar-label"><?php echo esc_html( $c['label'] ); ?></div>
                <div class="swi-nav-item active" data-panel="<?php echo esc_attr( $key ); ?>-general" onclick="swiPanel('<?php echo esc_js( $key ); ?>-general', this, '<?php echo esc_js( $key ); ?>')">
                    <span class="swi-nav-icon">⚙</span> Üldseaded
                </div>
                <div class="swi-nav-item" data-panel="<?php echo esc_attr( $key ); ?>-prices" onclick="swiPanel('<?php echo esc_js( $key ); ?>-prices', this, '<?php echo esc_js( $key ); ?>')">
                    <span class="swi-nav-icon">💶</span> Hinnad
                </div>
                <div class="swi-nav-item" data-panel="<?php echo esc_attr( $key ); ?>-shipments" onclick="swiPanel('<?php echo esc_js( $key ); ?>-shipments', this, '<?php echo esc_js( $key ); ?>')">
                    <span class="swi-nav-icon">🏷</span> Saadetised
                </div>
            </nav>
            <div class="swi-content">
                <div class="swi-panel active" id="swi-panel-<?php echo esc_attr( $key ); ?>-general">
                    <div class="swi-section-title"><?php echo esc_html( $c['label'] ); ?> – Üldseaded</div>
                    <div class="swi-section-desc"><?php echo self::is_pickup( $c ) ? 'Kassas valib klient ' . esc_html( $c['point'] ) . 'i.' : 'Kuller toob paki kliendi aadressile.'; ?> Kulleri konto andmed sisestatakse rakenduses: <em>Minu litsentsid → Seadista → <?php echo esc_html( $c['product'] ); ?></em>.</div>
                    <div class="swi-card">
                        <?php $toggle( $p . '_enable', 'Luba ' . $c['label'], $on ); ?>
                        <table class="form-table">
                            <tr><th style="width:200px;">Litsentsi võti</th><td><input type="text" name="<?php echo esc_attr( $p ); ?>_license_key" class="regular-text" value="<?php echo esc_attr( self::opt( $c, 'license_key' ) ); ?>" placeholder="Kopeeri rakenduse litsentsi lehelt"></td></tr>
                            <tr><th>Nimi kassas</th><td><input type="text" name="<?php echo esc_attr( $p ); ?>_title" class="regular-text" value="<?php echo esc_attr( self::opt( $c, 'title', $c['label'] ) ); ?>"></td></tr>
                        </table>
                    </div>
                    <div class="swi-card">
                        <p style="margin:0 0 6px;font-weight:600;font-size:12.5px;">Ühenduse test</p>
                        <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Kontrollib vaheserveri kaudu kulleri konto andmeid (rakenduses sisestatud).</p>
                        <button type="button" class="button button-secondary swi-conn-test" data-action="swi_<?php echo esc_attr( $key ); ?>_connection_test"<?php echo $off; ?>>Testi ühendust</button>
                        <span class="swi-conn-test-result" style="margin-left:12px;font-size:12.5px;"></span>
                        <?php if ( ! $on ) : ?><span style="margin-left:8px;font-size:12px;color:#b45309;">Lülita <?php echo esc_html( $c['label'] ); ?> sisse ja salvesta.</span><?php endif; ?>
                    </div>
                    <div class="swi-alert info">ℹ <div>Lisa tarneviis WooCommerce'is tarnetsooni: <em>WooCommerce → Seaded → Tarne → tsoon → Lisa tarneviis → <?php echo esc_html( $c['label'] ); ?></em>.</div></div>
                </div>

                <div class="swi-panel" id="swi-panel-<?php echo esc_attr( $key ); ?>-prices">
                    <div class="swi-section-title"><?php echo esc_html( $c['label'] ); ?> – Hinnad</div>
                    <div class="swi-section-desc">Hind paki suuruse järgi (korvi kaal). Tühi hind = selle suurusega tarneviisi ei pakuta. „Tasuta alates“ = ostukorvi summast alates tasuta.</div>
                    <div class="swi-card">
                        <table class="widefat"><thead><tr><th>Riik</th><?php foreach ( self::SIZES as $s => $l ) : ?><th style="text-align:center;"><?php echo esc_html( $l ); ?></th><?php endforeach; ?><th style="text-align:center;">Tasuta alates €</th></tr></thead><tbody>
                        <?php foreach ( $c['countries'] as $cc => $cname ) : $row = (array) ( $prices[ $cc ] ?? [] ); ?>
                            <tr><td><label><input type="checkbox" name="<?php echo esc_attr( $p ); ?>_price[<?php echo esc_attr( $cc ); ?>][enabled]" value="yes"<?php checked( ( $row['enabled'] ?? 'no' ) === 'yes' ); ?>> <?php echo esc_html( $cname ); ?></label></td>
                            <?php foreach ( array_keys( self::SIZES ) as $s ) : ?><td style="text-align:center;"><input type="text" name="<?php echo esc_attr( $p ); ?>_price[<?php echo esc_attr( $cc ); ?>][<?php echo esc_attr( $s ); ?>]" value="<?php echo esc_attr( $row[ $s ] ?? '' ); ?>" style="width:64px;text-align:center;" placeholder="—"></td><?php endforeach; ?>
                                <td style="text-align:center;"><input type="text" name="<?php echo esc_attr( $p ); ?>_price[<?php echo esc_attr( $cc ); ?>][free]" value="<?php echo esc_attr( $row['free'] ?? '' ); ?>" style="width:64px;text-align:center;" placeholder="—"></td></tr>
                        <?php endforeach; ?>
                        </tbody></table>
                        <p style="margin:8px 0 0;font-size:12px;color:#6b7280;">Hinnad on ilma käibemaksuta — kassas lisab WooCommerce käibemaksu tarne maksuklassi järgi (nt 2,99 → 3,71 € 24% KM-ga).</p>
                    </div>
                </div>

                <div class="swi-panel" id="swi-panel-<?php echo esc_attr( $key ); ?>-shipments">
                    <div class="swi-section-title"><?php echo esc_html( $c['label'] ); ?> – Saadetised</div>
                    <div class="swi-section-desc">Saadetise loomine kulleri süsteemi, pakisilt ja jälgimine. Tellimuse lehel on nupud „Loo saadetis“ ja „Prindi pakisilt“.</div>
                    <div class="swi-card">
                        <table class="form-table">
                            <tr><th style="width:200px;">Saatja nimi</th><td><input type="text" name="<?php echo esc_attr( $p ); ?>_sender_name" class="regular-text" value="<?php echo esc_attr( self::opt( $c, 'sender_name', get_bloginfo( 'name' ) ) ); ?>"></td></tr>
                            <tr><th>Saatja telefon</th><td><input type="text" name="<?php echo esc_attr( $p ); ?>_sender_phone" class="regular-text" value="<?php echo esc_attr( self::opt( $c, 'sender_phone' ) ); ?>" placeholder="+372…"></td></tr>
                            <tr><th>Saatja e-post</th><td><input type="email" name="<?php echo esc_attr( $p ); ?>_sender_email" class="regular-text" value="<?php echo esc_attr( self::opt( $c, 'sender_email', get_option( 'admin_email' ) ) ); ?>"></td></tr>
                            <tr><th>Staatus pärast pakisilti</th><td><select name="<?php echo esc_attr( $p ); ?>_status_after_label"><option value="">— ära muuda —</option>
                                <?php foreach ( $sts as $sk => $sl ) : ?><option value="<?php echo esc_attr( $sk ); ?>"<?php selected( self::opt( $c, 'status_after_label' ), $sk ); ?>><?php echo esc_html( $sl ); ?></option><?php endforeach; ?></select></td></tr>
                        </table>
                        <p style="margin:0 0 8px;font-size:12px;color:#6b7280;">Saatja aadress võetakse WooCommerce'i poe aadressist (<em>Seaded → Üldine</em>).</p>
                        <?php $toggle( $p . '_auto_send', 'Loo saadetis automaatselt, kui tellimus läheb „Processing“ või „Completed“ staatusesse', self::opt( $c, 'auto_send' ) === 'yes' ); ?>
                        <?php $toggle( $p . '_add_tracking', 'Lisa jälgimiskood ja link kliendi e-kirjale', self::opt( $c, 'add_tracking', 'yes' ) === 'yes' ); ?>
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
        foreach ( [ 'enable', 'auto_send', 'add_tracking' ] as $t ) {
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
        foreach ( self::all() as $c ) foreach ( [ 'enable', 'license_key', 'title', 'prices', 'sender_name', 'sender_phone', 'sender_email', 'status_after_label', 'auto_send', 'add_tracking' ] as $f ) $keys[] = $c['prefix'] . '_' . $f;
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
