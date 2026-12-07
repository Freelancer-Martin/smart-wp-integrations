<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Ettevõtte väljad kassas: Registrikood ja KMKR nr.
 *
 * Plugina põhiosa (mitte RIK mooduli oma): ettevõttele arve tegemine on raamatupidamise põhiasi.
 * Aktiivne, kui mõni raamatupidamismoodul või RIK on sees. RIK moodul lisab peale ainult
 * äriregistrist automaatse täitmise.
 *
 * - Plokikassa (Checkout block): woocommerce_register_additional_checkout_field, aadressiplokis
 * - Klassikaline kassa: woocommerce_checkout_fields (kui RIK moodul neid juba ei lisanud)
 * - Salvestus alati võtmetesse _billing_reg_no / _billing_vat_no — neid loevad Merit, Simplebooks,
 *   Smart Accounts, Erply, Standard Books
 */
class SWI_Company_Fields {

    const COMPANY = 'swi/is_company';
    const REG     = 'swi/reg_no';
    const VAT     = 'swi/vat_no';

    /** Reegel: väli peidus, kui linnuke „Ostan ettevõttena“ pole sees (aadressi kontekstis). */
    private static function hidden_unless_company(): array {
        return [
            'type'       => 'object',
            'properties' => [
                'customer' => [
                    'properties' => [
                        'address' => [
                            'properties' => [
                                self::COMPANY => [ 'not' => [ 'const' => true ] ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /** Reegel: kohustuslik, kui linnuke on sees. */
    private static function required_if_company(): array {
        return [
            'type'       => 'object',
            'properties' => [
                'customer' => [
                    'properties' => [
                        'address' => [
                            'properties' => [ self::COMPANY => [ 'const' => true ] ],
                            'required'   => [ self::COMPANY ],
                        ],
                    ],
                ],
            ],
        ];
    }

    /** Kas mõni moodul, mis ettevõtte andmeid kasutab, on sees. */
    public static function active(): bool {
        foreach ( [ 'smart_wp_integtaion_enable', 'swi_simplebooks_enable', 'swi_smartaccounts_enable', 'swi_erply_enable', 'swi_stdb_enable', 'swi_rik_enable' ] as $opt ) {
            if ( get_option( $opt ) === 'yes' ) return true;
        }
        return false;
    }

    private static function reg_label(): string {
        return (string) ( get_option( 'swi_rik_reg_label', 'Registrikood' ) ?: 'Registrikood' );
    }

    private static function vat_label(): string {
        return (string) ( get_option( 'swi_rik_vat_label', 'KMKR nr' ) ?: 'KMKR nr' );
    }

    private static function show_vat(): bool {
        return get_option( 'swi_rik_show_vat', 'yes' ) !== 'no';
    }

    public function __construct() {
        if ( ! self::active() ) return;

        // Plokikassa
        add_action( 'woocommerce_init', [ $this, 'register_block_fields' ] );
        add_action( 'woocommerce_set_additional_field_value', [ $this, 'sync_block_value' ], 10, 4 );
        add_filter( 'woocommerce_get_default_value_for_' . self::REG, [ $this, 'legacy_reg_value' ], 10, 3 );
        add_filter( 'woocommerce_get_default_value_for_' . self::VAT, [ $this, 'legacy_vat_value' ], 10, 3 );
        add_filter( 'woocommerce_get_default_value_for_' . self::COMPANY, [ $this, 'legacy_company_value' ], 10, 3 );
        // Linnukeseta: registrikoodi/KMKR-i tellimusele ei jäeta (väljad võisid varasemast täidetud olla)
        add_action( 'woocommerce_store_api_checkout_update_order_from_request', [ $this, 'drop_unless_company' ], 20, 1 );

        // Klassikaline kassa (RIK moodul registreerib prioriteediga 10 — siis meie omi ei lisata)
        add_filter( 'woocommerce_checkout_fields', [ $this, 'classic_fields' ], 20 );
        add_action( 'woocommerce_checkout_update_order_meta', [ $this, 'save_classic_fields' ] );
    }

    public function register_block_fields(): void {
        if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) return;
        try {
            woocommerce_register_additional_checkout_field( [
                'id'       => self::COMPANY,
                'label'    => 'Ostan ettevõttena',
                'location' => 'address',
                'type'     => 'checkbox',
            ] );
            woocommerce_register_additional_checkout_field( [
                'id'         => self::REG,
                'label'      => self::reg_label(),
                'location'   => 'address',
                'type'       => 'text',
                'required'   => self::required_if_company(),
                'hidden'     => self::hidden_unless_company(),
                'attributes' => [ 'autocomplete' => 'off', 'maxLength' => 20 ],
            ] );
            if ( self::show_vat() ) {
                woocommerce_register_additional_checkout_field( [
                    'id'            => self::VAT,
                    'label'         => self::vat_label(),
                    'optionalLabel' => self::vat_label() . ' (valikuline)',
                    'location'      => 'address',
                    'type'          => 'text',
                    'required'      => false,
                    'hidden'        => self::hidden_unless_company(),
                    'attributes'    => [ 'autocomplete' => 'off', 'maxLength' => 20 ],
                ] );
            }
        } catch ( \Throwable $e ) {
            error_log( 'SWI ettevõtte väljade registreerimine ebaõnnestus: ' . $e->getMessage() );
        }
    }

    /** Plokikassa / admin salvestus → ühtsed võtmed _billing_reg_no / _billing_vat_no. */
    public function sync_block_value( $key, $value, $group, $wc_object ): void {
        if ( $group !== 'billing' || ! ( $wc_object instanceof \WC_Order ) ) return;
        $map = [ self::REG => '_billing_reg_no', self::VAT => '_billing_vat_no' ];
        if ( ! isset( $map[ $key ] ) ) return;
        $value = strtoupper( trim( sanitize_text_field( (string) $value ) ) );
        if ( $value === '' ) {
            $wc_object->delete_meta_data( $map[ $key ] );
        } else {
            $wc_object->update_meta_data( $map[ $key ], $value );
        }
    }

    /** Vanadel tellimustel (_billing_reg_no) näitab admin väärtust ka uues väljas. */
    public function legacy_reg_value( $value, $group, $wc_object ) {
        return $this->legacy_value( $value, $group, $wc_object, '_billing_reg_no' );
    }

    /** Vanal tellimusel, millel on registrikood, on linnuke adminis sees. */
    public function legacy_company_value( $value, $group, $wc_object ) {
        if ( $group === 'billing' && $wc_object instanceof \WC_Order && (string) $wc_object->get_meta( '_billing_reg_no' ) !== '' ) {
            return '1';
        }
        return $value;
    }

    public function drop_unless_company( $order ): void {
        if ( ! ( $order instanceof \WC_Order ) ) return;
        if ( (string) $order->get_meta( '_wc_billing/' . self::COMPANY ) === '1' ) return;
        foreach ( [ '_billing_reg_no', '_billing_vat_no', '_wc_billing/' . self::REG, '_wc_billing/' . self::VAT ] as $k ) {
            $order->delete_meta_data( $k );
        }
    }

    public function legacy_vat_value( $value, $group, $wc_object ) {
        return $this->legacy_value( $value, $group, $wc_object, '_billing_vat_no' );
    }

    private function legacy_value( $value, $group, $wc_object, string $meta ) {
        if ( $group === 'billing' && $wc_object instanceof \WC_Order ) {
            $v = (string) $wc_object->get_meta( $meta );
            if ( $v !== '' ) return $v;
        }
        return $value;
    }

    public function classic_fields( array $fields ): array {
        if ( ! isset( $fields['billing']['billing_is_company'] ) ) {
            $fields['billing']['billing_is_company'] = [
                'label'    => 'Ostan ettevõttena',
                'type'     => 'checkbox',
                'required' => false,
                'class'    => [ 'form-row-wide' ],
                'priority' => 105,
            ];
            add_action( 'woocommerce_after_checkout_billing_form', [ $this, 'classic_toggle_script' ] );
        }
        if ( ! isset( $fields['billing']['billing_reg_no'] ) ) {
            $fields['billing']['billing_reg_no'] = [
                'label'       => self::reg_label(),
                'type'        => 'text',
                'required'    => false,
                'class'       => [ self::show_vat() ? 'form-row-first' : 'form-row-wide' ],
                'priority'    => 110,
                'placeholder' => 'Näit. 12345678',
            ];
        }
        if ( self::show_vat() && ! isset( $fields['billing']['billing_vat_no'] ) ) {
            $fields['billing']['billing_vat_no'] = [
                'label'    => self::vat_label(),
                'type'     => 'text',
                'required' => false,
                'class'    => [ 'form-row-last' ],
                'priority' => 120,
            ];
        }
        return $fields;
    }

    public function classic_toggle_script(): void {
        ?>
        <script>
        jQuery(function($){
            function swiCompany(){ var on = $('#billing_is_company').is(':checked'); $('#billing_reg_no_field, #billing_vat_no_field').toggle(on); }
            $(document.body).on('change', '#billing_is_company', swiCompany); swiCompany();
        });
        </script>
        <?php
    }

    public function save_classic_fields( int $order_id ): void {
        $order = wc_get_order( $order_id );
        if ( ! $order ) return;
        if ( isset( $_POST['billing_reg_no'] ) && empty( $_POST['billing_is_company'] ) && empty( $_POST['billing_company'] ) ) {
            return; // linnukeseta ettevõtte välju ei salvestata
        }
        $changed = false;
        foreach ( [ 'billing_reg_no' => '_billing_reg_no', 'billing_vat_no' => '_billing_vat_no' ] as $post => $meta ) {
            if ( ! empty( $_POST[ $post ] ) ) {
                $order->update_meta_data( $meta, strtoupper( trim( sanitize_text_field( wp_unslash( $_POST[ $post ] ) ) ) ) );
                $changed = true;
            }
        }
        if ( $changed ) $order->save();
    }
}
