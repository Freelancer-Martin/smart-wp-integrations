<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Ettevõtte väljad kassas — ühine kõigile raamatupidamismoodulitele (Merit, Simplebooks, Smart Accounts,
 * Erply). Sama lahendus mis wordpress.org Meriti pluginas (woocommerce-extra-fields.php):
 *
 * - Kontaktandmetes linnuke „Olen ettevõte“; selle peale aadressiplokis Ettevõtte nimi, Registrikood, KMKR
 * - Linnukesega kohustuslikud: ettevõtte nimi ja registrikood (Eesti aadressil kontrollnumbriga)
 * - Salvestus ühtsetesse kohtadesse: billing_company, _billing_reg_no, _billing_vat_no
 * - SWI_Company_Fields::get() loeb ka vanu võtmeid (merit-aktiva/*, myplugin/*, E-liidese company_code/kmkr)
 */
class SWI_Company_Fields {

    const NS = 'swi/';

    /** Kas mõni moodul, mis ettevõtte andmeid kasutab, on sees. */
    public static function active(): bool {
        foreach ( [ 'smart_wp_integtaion_enable', 'swi_simplebooks_enable', 'swi_smartaccounts_enable', 'swi_erply_enable', 'swi_rik_enable' ] as $opt ) {
            if ( get_option( $opt ) === 'yes' ) return true;
        }
        return false;
    }

    /**
     * Tellimuse ettevõtte väli: is_company | company_name | reg_no | vat_no.
     * Ühtsed võtmed, siis kassa lisaväljad (_wc_other/, _wc_billing/) ja vanad pluginad.
     */
    public static function get( \WC_Order $order, string $field ): string {
        $keys = [
            'is_company'   => [ 'swi/is_company', 'merit-aktiva/is_company', 'myplugin/is_company' ],
            'company_name' => [ 'swi/company_name', 'merit-aktiva/company_name' ],
            'reg_no'       => [ '_billing_reg_no', 'billing_reg_no', 'swi/reg_no', 'merit-aktiva/registration_number', 'myplugin/registration_number', 'company_code' ],
            'vat_no'       => [ '_billing_vat_no', 'billing_vat_no', 'swi/vat_no', 'merit-aktiva/kmkr_number', 'myplugin/kmkr_number', 'company_kmkr' ],
        ][ $field ] ?? [];
        foreach ( $keys as $key ) {
            $groups = str_contains( $key, '/' ) ? [ '_wc_other/', '_wc_billing/', '' ] : [ '' ];
            foreach ( $groups as $group ) {
                $v = $order->get_meta( $group . $key, true );
                if ( is_array( $v ) ) $v = reset( $v );
                $v = trim( (string) $v );
                if ( $v !== '' ) return $v;
            }
        }
        if ( $field === 'company_name' ) {
            return trim( (string) preg_replace( '/\s+/u', ' ', (string) $order->get_billing_company() ) );
        }
        return '';
    }

    /** Eesti äriregistri koodi kontroll (kaalud 1–7, siis 3–9, mod 11). */
    public static function valid_ee_reg_no( string $value ): bool {
        $value = preg_replace( '/[^0-9]/', '', $value );
        if ( strlen( $value ) !== 8 ) return false;
        $d   = array_map( 'intval', str_split( $value ) );
        $sum = 0;
        for ( $i = 0; $i < 7; $i++ ) $sum += $d[ $i ] * ( $i + 1 );
        $r = $sum % 11;
        if ( $r < 10 ) return $r === $d[7];
        $sum = 0;
        for ( $i = 0; $i < 7; $i++ ) $sum += $d[ $i ] * ( $i + 3 );
        $r = $sum % 11;
        return ( $r < 10 ? $r : 0 ) === $d[7];
    }

    private static function reg_label(): string {
        return (string) ( get_option( 'swi_rik_reg_label', __( 'Registry code', 'smart-wp-integrations' ) ) ?: __( 'Registry code', 'smart-wp-integrations' ) );
    }

    private static function vat_label(): string {
        return (string) ( get_option( 'swi_rik_vat_label', __( 'VAT number', 'smart-wp-integrations' ) ) ?: __( 'VAT number', 'smart-wp-integrations' ) );
    }

    /** Reegel: väli nähtav ainult linnukesega „Olen ettevõte“ (kontaktivälja väärtus dokumendis). */
    private static function hidden_unless_company(): array {
        return [
            'type'       => 'object',
            'properties' => [
                'customer' => [
                    'properties' => [
                        'additional_fields' => [
                            'properties' => [ self::NS . 'is_company' => [ 'not' => [ 'const' => true ] ] ],
                        ],
                    ],
                ],
            ],
        ];
    }

    public function __construct() {
        if ( ! self::active() ) return;

        // Plokikassa
        add_action( 'woocommerce_init', [ $this, 'register_block_fields' ] );
        add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'checkout_order_update' ], 10, 2 );
        add_action( 'woocommerce_set_additional_field_value', [ $this, 'sync_field_value' ], 10, 4 );
        foreach ( [ 'reg_no', 'vat_no', 'company_name', 'is_company' ] as $f ) {
            add_filter( 'woocommerce_get_default_value_for_' . self::NS . $f, function ( $value, $group, $obj ) use ( $f ) {
                if ( ! ( $obj instanceof \WC_Order ) ) return $value;
                if ( $f === 'is_company' ) return ( self::get( $obj, 'reg_no' ) !== '' ) ? true : $value;
                $v = self::get( $obj, $f );
                return $v !== '' ? $v : $value;
            }, 10, 3 );
        }

        // Klassikaline kassa
        add_filter( 'woocommerce_checkout_fields', [ $this, 'classic_fields' ], 20 );
        add_action( 'woocommerce_after_checkout_validation', [ $this, 'classic_validate' ], 10, 2 );
        add_action( 'woocommerce_checkout_update_order_meta', [ $this, 'save_classic_fields' ] );
    }

    public function register_block_fields(): void {
        if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) return;
        try {
            // 1. „Olen ettevõte“ — kontaktandmetes, nähtav kohe
            woocommerce_register_additional_checkout_field( [
                'id'       => self::NS . 'is_company',
                'type'     => 'checkbox',
                'label'    => __( 'I am a company', 'smart-wp-integrations' ),
                'location' => 'contact',
            ] );
            // 2.–4. ainult linnukesega (kohustuslikkus kontrollitakse checkout_order_update'is)
            woocommerce_register_additional_checkout_field( [
                'id'                => self::NS . 'company_name',
                'label'             => __( 'Company name', 'smart-wp-integrations' ),
                'type'              => 'text',
                'location'          => 'address',
                'required'          => false,
                'hidden'            => self::hidden_unless_company(),
                'attributes'        => [ 'autocomplete' => 'organization' ],
                'sanitize_callback' => fn( $v ) => trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( (string) $v ) ) ),
            ] );
            woocommerce_register_additional_checkout_field( [
                'id'                => self::NS . 'reg_no',
                'label'             => self::reg_label(),
                'type'              => 'text',
                'location'          => 'address',
                'required'          => false,
                'hidden'            => self::hidden_unless_company(),
                'attributes'        => [ 'autocomplete' => 'off', 'maxLength' => 20 ],
                'sanitize_callback' => fn( $v ) => strtoupper( (string) preg_replace( '/[^0-9A-Za-z\-]/', '', trim( (string) $v ) ) ),
            ] );
            woocommerce_register_additional_checkout_field( [
                'id'                => self::NS . 'vat_no',
                'label'             => self::vat_label(),
                'optionalLabel'     => self::vat_label() . ' (valikuline)',
                'type'              => 'text',
                'location'          => 'address',
                'required'          => false,
                'hidden'            => self::hidden_unless_company(),
                'attributes'        => [ 'autocomplete' => 'off', 'maxLength' => 20 ],
                'sanitize_callback' => fn( $v ) => strtoupper( (string) preg_replace( '/\s+/', '', trim( (string) $v ) ) ),
            ] );
        } catch ( \Throwable $e ) {
            error_log( 'SWI ettevõtte väljade registreerimine ebaõnnestus: ' . $e->getMessage() );
        }
    }

    /** Admin/kassa salvestus → ühtsed võtmed (kõik moodulid loevad neid). */
    public function sync_field_value( $key, $value, $group, $wc_object ): void {
        if ( ! ( $wc_object instanceof \WC_Order ) || ! str_starts_with( (string) $key, self::NS ) ) return;
        if ( $group === 'shipping' ) return;
        $value = trim( (string) $value );
        switch ( $key ) {
            case self::NS . 'reg_no':
                $value === '' ? $wc_object->delete_meta_data( '_billing_reg_no' ) : $wc_object->update_meta_data( '_billing_reg_no', $value );
                break;
            case self::NS . 'vat_no':
                $value === '' ? $wc_object->delete_meta_data( '_billing_vat_no' ) : $wc_object->update_meta_data( '_billing_vat_no', strtoupper( $value ) );
                break;
            case self::NS . 'company_name':
                if ( $value !== '' ) $wc_object->set_billing_company( $value );
                break;
        }
    }

    /**
     * Plokikassa: linnukesega kohustuslikud ettevõtte nimi ja registrikood (Eesti aadressil kontrollnumbriga);
     * linnukeseta ettevõtte andmeid tellimusele ei jäeta.
     */
    public function checkout_order_update( $order, $request = null ): void {
        if ( ! ( $order instanceof \WC_Order ) ) return;
        $is_company = (string) $order->get_meta( '_wc_other/' . self::NS . 'is_company' ) === '1';

        // Esimese versiooni jääk (linnuke aadressiplokis) — ei kehti enam
        $order->delete_meta_data( '_wc_billing/' . self::NS . 'is_company' );
        $order->delete_meta_data( '_wc_shipping/' . self::NS . 'is_company' );

        if ( ! $is_company ) {
            foreach ( [ '_billing_reg_no', '_billing_vat_no', '_swi_company_name_from_field' ] as $k ) $order->delete_meta_data( $k );
            foreach ( [ 'company_name', 'reg_no', 'vat_no' ] as $f ) {
                $order->delete_meta_data( '_wc_billing/' . self::NS . $f );
                $order->delete_meta_data( '_wc_shipping/' . self::NS . $f );
            }
            // Kui WooCommerce'i enda „Company“ väli on kassas peidetud, saab ettevõtte nimi tulla ainult
            // meie väljast või kasutajakontolt eelmisest tellimusest → linnukeseta see ei kehti
            if ( get_option( 'woocommerce_checkout_company_field', 'optional' ) === 'hidden' ) {
                $order->set_billing_company( '' );
                $order->set_shipping_company( '' );
            }
            self::clear_customer_company();
            return;
        }

        $name = trim( (string) $order->get_meta( '_wc_billing/' . self::NS . 'company_name' ) ) ?: trim( (string) $order->get_billing_company() );
        $reg  = trim( (string) $order->get_meta( '_wc_billing/' . self::NS . 'reg_no' ) );
        $vat  = strtoupper( trim( (string) $order->get_meta( '_wc_billing/' . self::NS . 'vat_no' ) ) );

        $missing = [];
        if ( $name === '' ) $missing[] = __( 'Company name', 'smart-wp-integrations' );
        if ( $reg === '' )  $missing[] = self::reg_label();
        $error = $missing ? __( 'To order as a company, fill in: ', 'smart-wp-integrations' ) . implode( ', ', $missing ) . '.' : '';
        if ( ! $error && $order->get_billing_country() === 'EE' && ! self::valid_ee_reg_no( $reg ) ) {
            $error = self::reg_label() . __( ' is not a valid Estonian business registry code.', 'smart-wp-integrations' );
        }
        // Kassa vahesalvestus (PUT, nt linnukese panemisel): viga alles tellimuse esitamisel (POST)
        if ( $error && $request instanceof \WP_REST_Request && strtoupper( $request->get_method() ) !== 'POST' ) return;
        if ( $error && class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
            throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'swi_company_fields_invalid', $error, 400 );
        }

        $order->set_billing_company( $name );
        $order->update_meta_data( '_swi_company_name_from_field', '1' );
        $order->update_meta_data( '_billing_reg_no', $reg );
        $vat === '' ? $order->delete_meta_data( '_billing_vat_no' ) : $order->update_meta_data( '_billing_vat_no', $vat );
    }

    /** Linnukeseta: kasutajakontole jäänud ettevõtte andmed ära, et järgmine kassa neid ette ei täidaks. */
    private static function clear_customer_company(): void {
        $customer = function_exists( 'WC' ) ? WC()->customer : null;
        if ( ! ( $customer instanceof \WC_Customer ) || ! $customer->get_id() ) return;
        $changed = false;
        foreach ( [ 'billing', 'shipping' ] as $g ) {
            foreach ( [ 'is_company', 'company_name', 'reg_no', 'vat_no' ] as $f ) {
                if ( $customer->meta_exists( '_wc_' . $g . '/' . self::NS . $f ) ) {
                    $customer->delete_meta_data( '_wc_' . $g . '/' . self::NS . $f );
                    $changed = true;
                }
            }
        }
        if ( get_option( 'woocommerce_checkout_company_field', 'optional' ) === 'hidden' && $customer->get_billing_company() !== '' ) {
            $customer->set_billing_company( '' );
            $customer->set_shipping_company( '' );
            $changed = true;
        }
        if ( $changed ) $customer->save();
    }

    /* ─── Klassikaline kassa ─── */

    public function classic_fields( array $fields ): array {
        if ( ! isset( $fields['billing']['billing_is_company'] ) ) {
            $fields['billing']['billing_is_company'] = [
                'label' => __( 'I am a company', 'smart-wp-integrations' ), 'type' => 'checkbox', 'required' => false, 'class' => [ 'form-row-wide' ], 'priority' => 25,
            ];
        }
        if ( isset( $fields['billing']['billing_company'] ) ) {
            $fields['billing']['billing_company']['priority'] = 26;
        }
        if ( ! isset( $fields['billing']['billing_reg_no'] ) ) {
            $fields['billing']['billing_reg_no'] = [
                'label' => self::reg_label(), 'type' => 'text', 'required' => false, 'class' => [ 'form-row-first' ], 'priority' => 27, 'placeholder' => __( 'E.g. 12345678', 'smart-wp-integrations' ),
            ];
        }
        if ( ! isset( $fields['billing']['billing_vat_no'] ) ) {
            $fields['billing']['billing_vat_no'] = [
                'label' => self::vat_label(), 'type' => 'text', 'required' => false, 'class' => [ 'form-row-last' ], 'priority' => 28,
            ];
        }
        add_action( 'woocommerce_after_checkout_billing_form', [ $this, 'classic_toggle_script' ] );
        return $fields;
    }

    public function classic_toggle_script(): void {
        ?>
        <script>
        jQuery(function($){
            function swiCompany(){ var on = $('#billing_is_company').is(':checked'); $('#billing_company_field, #billing_reg_no_field, #billing_vat_no_field').toggle(on); }
            $(document.body).on('change', '#billing_is_company', swiCompany); swiCompany();
        });
        </script>
        <?php
    }

    public function classic_validate( $data, $errors ): void {
        if ( empty( $_POST['billing_is_company'] ) ) return;
        $name = trim( sanitize_text_field( wp_unslash( $_POST['billing_company'] ?? '' ) ) );
        $reg  = trim( sanitize_text_field( wp_unslash( $_POST['billing_reg_no'] ?? '' ) ) );
        $missing = [];
        if ( $name === '' ) $missing[] = __( 'Company name', 'smart-wp-integrations' );
        if ( $reg === '' )  $missing[] = self::reg_label();
        if ( $missing ) {
            $errors->add( 'swi_company', __( 'To order as a company, fill in: ', 'smart-wp-integrations' ) . implode( ', ', $missing ) . '.' );
        } elseif ( ( $_POST['billing_country'] ?? '' ) === 'EE' && ! self::valid_ee_reg_no( $reg ) ) {
            $errors->add( 'swi_company', self::reg_label() . __( ' is not a valid Estonian business registry code.', 'smart-wp-integrations' ) );
        }
    }

    public function save_classic_fields( int $order_id ): void {
        $order = wc_get_order( $order_id );
        if ( ! $order ) return;
        if ( empty( $_POST['billing_is_company'] ) ) {
            if ( isset( $_POST['billing_is_company'] ) || isset( $_POST['billing_reg_no'] ) ) {
                $order->delete_meta_data( '_billing_reg_no' );
                $order->delete_meta_data( '_billing_vat_no' );
                $order->set_billing_company( '' );
                $order->save();
            }
            return;
        }
        $reg = strtoupper( trim( sanitize_text_field( wp_unslash( $_POST['billing_reg_no'] ?? '' ) ) ) );
        $vat = strtoupper( preg_replace( '/\s+/', '', trim( sanitize_text_field( wp_unslash( $_POST['billing_vat_no'] ?? '' ) ) ) ) );
        $reg === '' ? $order->delete_meta_data( '_billing_reg_no' ) : $order->update_meta_data( '_billing_reg_no', $reg );
        $vat === '' ? $order->delete_meta_data( '_billing_vat_no' ) : $order->update_meta_data( '_billing_vat_no', $vat );
        $order->save();
    }
}
