<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class SWI_Rik_Module {

    public function __construct() {
        // Kassa väljad: ühine SWI_Company_Fields („Olen ettevõte“); siin ainult automaatne täitmine
        add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_rik_script' ] );

        // AJAX — priority 5 nii et see käivitub enne Erply versiooni kui mõlemad aktiivsed
        add_action( 'wp_ajax_swi_rik_lookup',        [ $this, 'handle_rik_lookup' ], 5 );
        add_action( 'wp_ajax_nopriv_swi_rik_lookup', [ $this, 'handle_rik_lookup' ], 5 );

        // Admin: ühenduse test
        add_action( 'wp_ajax_swi_rik_test', [ $this, 'handle_test' ] );
    }

    public function enqueue_rik_script(): void {
        if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) return;
        wp_enqueue_script(
            'swi-rik-checkout',
            plugin_dir_url( dirname( dirname( __FILE__ ) ) ) . 'erply/swi-rik-checkout.js',
            [ 'jquery' ],
            '1.0.1',
            true
        );
        // Plokk-kassa: ühised ettevõtte väljad (swi/reg_no → swi/company_name)
        wp_enqueue_script( 'swi-rik-blocks', plugin_dir_url( __FILE__ ) . 'swi-rik-blocks.js', [ 'wp-data' ], '1.0.0', true );
        wp_localize_script( 'swi-rik-blocks', 'swiRik', [ 'ajaxurl' => admin_url( 'admin-ajax.php' ), 'nonce' => wp_create_nonce( 'swi_rik_nonce' ) ] );
        wp_localize_script( 'swi-rik-checkout', 'swiRik', [
            'ajaxurl'         => admin_url( 'admin-ajax.php' ),
            'nonce'           => wp_create_nonce( 'swi_rik_nonce' ),
            'autofillAddress' => '0',   // tasuta Äriregistri päring aadressi ei anna
            'regRequired'     => '0',   // kohustuslikkus: SWI_Company_Fields
        ] );
    }

    public function handle_rik_lookup(): void {
        check_ajax_referer( 'swi_rik_nonce', 'security' );
        $reg_code = preg_replace( '/\D/', '', $_POST['reg_code'] ?? '' );
        if ( ! $reg_code || strlen( $reg_code ) < 7 || strlen( $reg_code ) > 8 ) {
            wp_send_json_error( [ 'error' => 'Vigane registrikood.' ] );
        }

        $api_url = get_option( 'smart_wp_integration_server_url', '' );
        $lic_key = get_option( 'swi_rik_license_key', '' );

        if ( ! $api_url || ! $lic_key ) {
            wp_send_json_error( [ 'error' => 'Äriregistri mooduli litsentsi võti puudub seadistustes.' ] );
        }

        $resp = wp_remote_get( trailingslashit( $api_url ) . 'api/rik/company?reg_code=' . urlencode( $reg_code ), [
            'headers' => [ 'X-License-Token' => $lic_key, 'Accept' => 'application/json' ],
            'timeout' => 15,
        ] );

        if ( is_wp_error( $resp ) ) {
            wp_send_json_error( [ 'error' => $resp->get_error_message() ] );
        }

        $data = json_decode( wp_remote_retrieve_body( $resp ), true );
        if ( empty( $data['ok'] ) ) {
            wp_send_json_error( [ 'error' => $data['error'] ?? 'Ettevõtet ei leitud.' ] );
        }

        wp_send_json_success( [
            'name'    => $data['name']    ?? '',
            'vat'     => $data['vat']     ?? '',
            'address' => $data['address'] ?? '',
        ] );
    }

    public function handle_test(): void {
        check_ajax_referer( 'my_nonce', 'security' );
        if ( ! current_user_can( 'manage_woocommerce' ) ) {
            wp_send_json_error( [ 'error' => 'Puuduvad õigused.' ] );
        }

        $api_url = get_option( 'smart_wp_integration_server_url', '' );
        $lic_key = get_option( 'swi_rik_license_key', '' );

        if ( ! $api_url || ! $lic_key ) {
            wp_send_json_error( [ 'error' => 'Litsentsi võti puudub seadistustest.' ] );
        }

        $resp = wp_remote_get(
            trailingslashit( $api_url ) . 'api/rik/company?reg_code=10137319',
            [ 'headers' => [ 'X-License-Token' => $lic_key, 'Accept' => 'application/json' ], 'timeout' => 15 ]
        );

        if ( is_wp_error( $resp ) ) {
            wp_send_json_error( [ 'error' => $resp->get_error_message() ] );
        }

        $data = json_decode( wp_remote_retrieve_body( $resp ), true );
        if ( empty( $data['ok'] ) ) {
            wp_send_json_error( [ 'error' => $data['error'] ?? 'Äriregistrist ei saadud vastust.' ] );
        }

        wp_send_json_success( [ 'name' => $data['name'] ?? '' ] );
    }
}
