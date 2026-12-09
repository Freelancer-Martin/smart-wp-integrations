<?php
if ( ! defined( 'ABSPATH' ) ) exit;

add_filter( 'woocommerce_get_settings_pages', function( $settings ) {
    if ( ! class_exists( 'WC_Settings_Page' ) ) return $settings;

    class WC_Settings_Smart_WP_Integration extends WC_Settings_Page {

        private $opt_payment_map  = 'smart_wp_integtaion_payment_map';
        private $opt_shipping_map = 'smart_wp_integtaion_shipping_map';
        private $opt_tax_map      = 'smart_wp_integtaion_tax_map';
        private $opt_country_map  = 'smart_wp_integtaion_country_map';
        private $proxy_error      = null;

        public function __construct() {
            $this->id    = 'smart_wp_integration';
            $this->label = __( 'Smart WP', 'smart-wp-integration' );
            parent::__construct();
            add_action( 'woocommerce_admin_field_swi_country_map',  [ $this, 'field_country_map' ] );
            add_action( 'woocommerce_admin_field_swi_payment_map',  [ $this, 'field_payment_map' ] );
            add_action( 'woocommerce_admin_field_swi_tax_map',      [ $this, 'field_tax_map' ] );
            add_action( 'woocommerce_admin_field_swi_shipping_map', [ $this, 'field_shipping_map' ] );
            // Seadistuste eksport/import: AJAX-käsitlejad registreeritakse faili lõpus (klassi ei looda admin-ajax päringus)
        }

        public function get_settings( $section = '' ): array {
            $s = function_exists('wc_get_order_statuses') ? wc_get_order_statuses() : [];
            return array_merge(
                $this->s_connection(),
                $this->s_merit( $s ),
                $this->s_simplebooks( $s ),
                $this->s_smartaccounts( $s ),
                $this->s_erply( $s ),
                $this->s_standard_books( $s ),
                [
                    [ 'type' => 'swi_country_map',  'id' => $this->opt_country_map ],
                    [ 'type' => 'swi_payment_map',  'id' => $this->opt_payment_map ],
                    [ 'type' => 'swi_tax_map',      'id' => $this->opt_tax_map ],
                    [ 'type' => 'swi_shipping_map', 'id' => $this->opt_shipping_map ],
                ]
            );
        }

        private function s_server_url(): array {
            return [
                [ 'type' => 'title', 'id' => 'swi_server' ],
                [ 'type' => 'sectionend', 'id' => 'swi_server' ],
            ];
        }

        // Alias for get_settings() compat
        private function s_connection(): array { return $this->s_server_url(); }

        private function s_merit( array $s ): array {
            $client  = new MeritServersDataClient();
            $depts   = []; try { $depts = (array)$client->getDepartments(); } catch (\Exception $e) {}
            $saved   = get_option( 'smart_wp_integtaion_deparment', '' );
            if ( $saved && ! in_array( $saved, $depts, true ) ) $depts[] = $saved;
            $dopts   = [ '' => '— vali osakond —' ];
            foreach ( $depts as $c ) { $dopts[$c] = $c; }
            return [
                [ 'type' => 'title', 'id' => 'swi_merit_conn' ],
                [ 'name' => 'Litsentsi võti',   'type' => 'text', 'id' => 'smart_wp_integtaion_license_text', 'default' => '', 'desc' => 'Merit Aktiva litsentsi võti — kopeeri rakenduse litsentsi lehelt' ],
                [ 'name' => 'Krüptovõti (HEX)', 'type' => 'text', 'id' => 'smart_wp_integtaion_crypto_text',  'default' => '', 'desc' => '64-märgiline HEX — kopeeri rakenduse litsentsi lehelt' ],
                [ 'type' => 'sectionend', 'id' => 'swi_merit_conn' ],
                [ 'type' => 'title', 'id' => 'swi_merit' ],
                [ 'name' => 'Arve eesliides',             'type' => 'text',     'id' => 'smart_wp_integtaion_arve_eesliides', 'default' => 'WP' ],
                [ 'name' => 'Maksetähtaeg (päevades)',    'type' => 'text',     'id' => 'smart_wp_integtaion_maksetahtaeg',   'default' => '14' ],
                [ 'name' => 'Saada tellimused staatuses', 'type' => 'select',   'id' => 'smart_wp_integtaion_invoice_status', 'options' => $s, 'default' => 'wc-completed' ],
                [ 'name' => 'Arve ridade tüüp', 'type' => 'select', 'id' => 'smart_wp_integtaion_arve_ridade_tyyp', 'options' => [1=>'LaoKaup',2=>'Teenus',3=>'Kaup'], 'default' => 1 ],
                [ 'type' => 'sectionend', 'id' => 'swi_merit' ],
            ];
        }

        private function s_simplebooks( array $s ): array {
            return [
                [ 'type' => 'title', 'id' => 'swi_sb_conn' ],
                [ 'name' => 'Litsentsi võti',   'type' => 'text', 'id' => 'swi_simplebooks_license_key', 'default' => '', 'desc' => 'Simplebooks litsentsi võti — kopeeri rakenduse litsentsi lehelt' ],
                [ 'name' => 'Krüptovõti (HEX)', 'type' => 'text', 'id' => 'swi_simplebooks_crypto_key',  'default' => '', 'desc' => '64-märgiline HEX — kopeeri rakenduse litsentsi lehelt' ],
                [ 'type' => 'sectionend', 'id' => 'swi_sb_conn' ],
                [ 'type' => 'title', 'id' => 'swi_sb' ],
                [ 'name' => 'Arve eesliides',             'type' => 'text',     'id' => 'swi_simplebooks_prefix',        'default' => 'SB' ],
                [ 'name' => 'Saada tellimused staatuses', 'type' => 'select',   'id' => 'swi_simplebooks_order_status',  'options' => $s, 'default' => 'wc-completed' ],
                [ 'name' => 'Maksetähtaeg (päevades)',    'type' => 'number',   'id' => 'swi_simplebooks_payment_days',  'default' => '14', 'desc' => 'Mitu päeva on kliendil arve tasumiseks' ],
                [ 'type' => 'sectionend', 'id' => 'swi_sb' ],
            ];
        }

        private function s_smartaccounts( array $s ): array {
            return [
                [ 'type' => 'title', 'id' => 'swi_sa_conn' ],
                [ 'name' => 'Litsentsi võti',   'type' => 'text', 'id' => 'swi_smartaccounts_license_key', 'default' => '', 'desc' => 'Smart Accounts litsentsi võti — kopeeri rakenduse litsentsi lehelt' ],
                [ 'name' => 'Krüptovõti (HEX)', 'type' => 'text', 'id' => 'swi_smartaccounts_crypto_key',  'default' => '', 'desc' => '64-märgiline HEX — kopeeri rakenduse litsentsi lehelt' ],
                [ 'type' => 'sectionend', 'id' => 'swi_sa_conn' ],
                [ 'type' => 'title', 'id' => 'swi_sa' ],
                [ 'name' => 'Arve eesliides',             'type' => 'text',     'id' => 'swi_smartaccounts_prefix',        'default' => 'SA' ],
                [ 'name' => 'Saada tellimused staatuses', 'type' => 'select',   'id' => 'swi_smartaccounts_order_status',  'options' => $s, 'default' => 'wc-completed' ],
                [ 'name' => 'Maksetähtaeg (päeva)',       'type' => 'number',   'id' => 'swi_smartaccounts_payment_days',  'default' => '14', 'desc' => 'päeva alates arve kuupäevast' ],
                [ 'type' => 'sectionend', 'id' => 'swi_sa' ],
            ];
        }

        private function s_erply( array $s ): array {
            return [
                [ 'type' => 'title', 'id' => 'swi_erply_conn' ],
                [ 'name' => 'Litsentsi võti',   'type' => 'text', 'id' => 'swi_erply_license_key', 'default' => '', 'desc' => 'Erply litsentsi võti — kopeeri rakenduse litsentsi lehelt' ],
                [ 'name' => 'Krüptovõti (HEX)', 'type' => 'text', 'id' => 'swi_erply_crypto_key',  'default' => '', 'desc' => '64-märgiline HEX — kopeeri rakenduse litsentsi lehelt' ],
                [ 'type' => 'sectionend', 'id' => 'swi_erply_conn' ],
                [ 'type' => 'title', 'id' => 'swi_erply' ],
                [ 'name' => 'Maksetähtaeg (päeva)',       'type' => 'number', 'id' => 'swi_erply_payment_days', 'default' => '14', 'desc' => 'päeva alates arve kuupäevast' ],
                [ 'name' => 'Saada tellimused staatuses', 'type' => 'select', 'id' => 'swi_erply_order_status', 'options' => $s, 'default' => 'wc-completed' ],
                [ 'type' => 'sectionend', 'id' => 'swi_erply' ],
            ];
        }

        private function s_standard_books( array $s ): array {
            return [
                [ 'type' => 'title', 'id' => 'swi_stdb_conn' ],
                [ 'name' => 'Litsentsi võti',   'type' => 'text', 'id' => 'swi_stdb_license_key', 'default' => '', 'desc' => 'Standard Books litsentsi võti — kopeeri rakenduse litsentsi lehelt' ],
                [ 'name' => 'Krüptovõti (HEX)', 'type' => 'text', 'id' => 'swi_stdb_crypto_key',  'default' => '', 'desc' => '64-märgiline HEX — kopeeri rakenduse litsentsi lehelt' ],
                [ 'type' => 'sectionend', 'id' => 'swi_stdb_conn' ],
                [ 'type' => 'title', 'id' => 'swi_stdb' ],
                [ 'name' => 'Saada tellimused staatuses', 'type' => 'select', 'id' => 'swi_stdb_order_status', 'options' => $s, 'default' => 'wc-completed' ],
                [ 'type' => 'sectionend', 'id' => 'swi_stdb' ],
            ];
        }

        /* ─── OUTPUT ─── */
        public function output() {
            $s              = function_exists('wc_get_order_statuses') ? wc_get_order_statuses() : [];
            $conn_s         = $this->s_connection();
            $merit_s        = $this->s_merit( $s );
            $sb_s           = $this->s_simplebooks( $s );
            $sa_s           = $this->s_smartaccounts( $s );
            $erply_s        = $this->s_erply( $s );
            $stdb_s         = $this->s_standard_books( $s );
            $merit_on       = get_option('smart_wp_integtaion_enable')    === 'yes';
            $sb_on          = get_option('swi_simplebooks_enable')         === 'yes';
            $sa_on          = get_option('swi_smartaccounts_enable')       === 'yes';
            $erply_on       = get_option('swi_erply_enable')               === 'yes';
            $stdb_on        = get_option('swi_stdb_enable')                === 'yes';
            $rik_on         = get_option('swi_rik_enable')                 === 'yes';
            $smartpost_on   = get_option('swi_smartpost_enable')           === 'yes';

            if ( class_exists('LocalApiClient') ) {
                $this->proxy_error = LocalApiClient::pingServer();
            }
            ?>
            <style>
                :root {
                    --swi-brand:      #16a34a;
                    --swi-brand-dark: #15803d;
                    --swi-dark:       #111827;
                    --swi-muted:      #9ca3af;
                    --swi-text:       #111827;
                    --swi-border:     #e5e7eb;
                    --swi-light:      #f9fafb;
                    --swi-sidebar-w:  260px;
                }
                /* Ruum WP jalusele ("If you like WooCommerce…", versioon) — jalus on absoluutse positsiooniga lehe all */
                #wpbody-content { padding-bottom: 0 !important; }
                #wpcontent { padding-bottom: var(--swi-footer-h, 65px) !important; }
                .woocommerce-page #wpbody .wrap { margin: 0 !important; padding: 0 !important; }

                .swi-frame {
                    display: flex; flex-direction: column;
                    height: calc(100vh - 32px);
                    background: var(--swi-light);
                    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
                    font-size: 13px; color: var(--swi-text);
                    margin-left: -20px;
                }

                /* ── HEADER ── */
                .swi-header {
                    display: flex; align-items: center; justify-content: space-between;
                    background: var(--swi-dark); padding: 0 24px; height: 52px;
                    flex-shrink: 0;
                }
                .swi-logo { display:flex; align-items:center; gap:10px; color:#fff; font-size:14px; font-weight:700; }
                .swi-logo-icon { width:28px; height:28px; background:var(--swi-brand); border-radius:7px; display:flex; align-items:center; justify-content:center; font-size:15px; }
                .swi-logo-sub { font-size:10px; font-weight:400; color:#4b5563; margin-top:1px; }
                .swi-header-right { display:flex; align-items:center; gap:14px; }
                .swi-status { display:flex; align-items:center; gap:6px; font-size:11.5px; color:var(--swi-muted); }
                .swi-dot { width:7px; height:7px; border-radius:50%; flex-shrink:0; }
                .swi-dot.ok  { background:var(--swi-brand); box-shadow:0 0 0 2px rgba(22,163,74,.3); }
                .swi-dot.err { background:#ef4444; box-shadow:0 0 0 2px rgba(239,68,68,.3); }
                .swi-save-btn { background:var(--swi-brand); color:#fff !important; border:none; border-radius:7px; padding:8px 22px; font-size:13px; font-weight:600; cursor:pointer; transition:background .15s; }
                .swi-save-btn:hover { background:var(--swi-brand-dark) !important; }

                /* ── TOP TABS ── */
                .swi-tabs-wrap {
                    background: var(--swi-dark);
                    border-bottom: 1px solid #1f2937;
                    flex-shrink: 0;
                }
                .swi-tabs-row {
                    display: flex; align-items: center;
                    padding: 0 12px;
                    height: 40px;
                }
                .swi-tabs-row + .swi-tabs-row {
                    border-top: 1px solid #1f2937;
                }
                .swi-tabs-label {
                    display: flex; align-items: center;
                    padding: 0 16px 0 4px;
                    font-size: 10px; font-weight: 700; letter-spacing: .08em;
                    text-transform: uppercase; color: #4b5563;
                    white-space: nowrap; flex-shrink: 0;
                    border-right: 1px solid #1f2937; margin-right: 4px;
                    height: 100%;
                }
                .swi-tab {
                    display: flex; align-items: center; gap: 6px;
                    padding: 0 13px; height: 100%;
                    font-size: 12px; font-weight: 500;
                    color: #9ca3af; cursor: pointer;
                    border-bottom: 2px solid transparent;
                    transition: color .12s, border-color .12s;
                    white-space: nowrap; user-select: none;
                    flex-shrink: 0;
                }
                .swi-tab:hover { color: #d1d5db; }
                .swi-tab.active { color: #fff; border-bottom-color: var(--swi-brand); font-weight: 600; }
                .swi-tab-badge {
                    font-size: 9px; padding: 1px 5px; border-radius: 10px;
                    font-weight: 700; letter-spacing: .02em;
                }
                .swi-tab-badge.on  { background: rgba(22,163,74,.2);  color: #4ade80; }
                .swi-tab-badge.off { background: rgba(107,114,128,.15); color: #6b7280; }

                /* ── BODY ── */
                .swi-body { display:flex; flex:1; overflow:hidden; }

                /* ── SIDEBAR ── */
                .swi-sidebar {
                    width: var(--swi-sidebar-w);
                    background: #1a2333;
                    flex-shrink: 0; overflow-y: auto;
                    padding: 16px 0 24px;
                    border-right: 1px solid #1f2937;
                }
                .swi-sidebar-label {
                    padding: 6px 20px 8px;
                    font-size: 10px; font-weight: 700;
                    letter-spacing: .1em; text-transform: uppercase;
                    color: #374151;
                }
                .swi-nav-item {
                    display: flex; align-items: center; gap: 10px;
                    padding: 9px 20px;
                    color: #9ca3af; cursor: pointer;
                    border-left: 3px solid transparent;
                    font-size: 13px; font-weight: 500;
                    transition: background .1s, color .1s;
                    user-select: none;
                }
                .swi-nav-item:hover { background: rgba(255,255,255,.04); color: #d1d5db; }
                .swi-nav-item.active { background: rgba(22,163,74,.1); color: #fff; border-left-color: var(--swi-brand); font-weight: 600; }
                .swi-nav-icon { font-size: 15px; width: 22px; text-align: center; flex-shrink: 0; }

                /* ── CONTENT ── */
                .swi-content { flex:1; overflow-y:auto; padding:28px 32px 48px; }

                /* Tab views */
                .swi-tabview { display:none; height:100%; }
                .swi-tabview.active { display:flex; }

                /* Connection tab has no sidebar */
                .swi-tabview.no-sidebar .swi-sidebar { display:none; }
                .swi-tabview.no-sidebar .swi-content { border-left: none; }

                /* Panels */
                .swi-panel { display:none; }
                .swi-panel.active { display:block; }

                .swi-section-title { font-size:15px; font-weight:700; color:var(--swi-text); margin:0 0 4px; }
                .swi-section-desc  { font-size:12px; color:#6b7280; margin:0 0 20px; line-height:1.5; }
                .swi-card { background:#fff; border:1px solid var(--swi-border); border-radius:10px; padding:22px 28px; margin-bottom:18px; max-width:980px; }

                .swi-alert { display:flex; align-items:flex-start; gap:10px; padding:12px 16px; border-radius:8px; margin-bottom:16px; font-size:12.5px; line-height:1.5; }
                .swi-alert.err  { background:rgba(239,68,68,.07);  border:1px solid rgba(239,68,68,.18);  color:#991b1b; }
                .swi-alert.ok   { background:rgba(22,163,74,.06);  border:1px solid rgba(22,163,74,.18);  color:#14532d; }
                .swi-alert.info { background:rgba(59,130,246,.06); border:1px solid rgba(59,130,246,.18); color:#1e3a5f; }

                /* WC form-table override */
                .swi-card .form-table { margin:0; }
                .swi-card .form-table th { width:230px; padding:10px 0; font-size:12.5px; font-weight:600; color:#374151; vertical-align:top; }
                .swi-card .form-table td { padding:8px 0; vertical-align:top; }
                .swi-card .form-table input[type="text"],
                .swi-card .form-table input[type="url"],
                .swi-card .form-table select {
                    border:1px solid var(--swi-border); border-radius:6px;
                    padding:7px 10px; font-size:13px; min-width:420px; background:#fff;
                    transition:border-color .12s;
                }
                .swi-card .form-table input:focus,
                .swi-card .form-table select:focus { outline:none; border-color:var(--swi-brand); box-shadow:0 0 0 3px rgba(22,163,74,.1); }
                .swi-card .description { color:#9ca3af; font-size:11.5px; margin-top:4px; display:block; }
                .woocommerce-save-button { display:none !important; }

                /* Tables */
                .swi-card table.widefat { border:1px solid var(--swi-border); border-radius:8px; overflow:hidden; border-collapse:separate; border-spacing:0; width:100%; }
                .swi-card table.widefat thead th { background:var(--swi-light); padding:8px 12px; font-size:10.5px; font-weight:700; text-transform:uppercase; letter-spacing:.06em; color:#6b7280; border-bottom:1px solid var(--swi-border); }
                .swi-card table.widefat td { padding:8px 12px; border-bottom:1px solid var(--swi-border); vertical-align:middle; }
                .swi-card table.widefat tr:last-child td { border-bottom:none; }
                .swi-card table.widefat tr:nth-child(even) td { background:#fafafa; }
                .swi-card table.widefat input[type="text"],
                .swi-card table.widefat select { border:1px solid var(--swi-border); border-radius:5px; padding:5px 8px; font-size:12.5px; width:100%; min-width:0; }

                /* Toggle */
                .swi-toggle-wrap { display:flex; align-items:center; gap:10px; padding-top:4px; }
                .swi-toggle-track { width:40px; height:22px; background:#d1d5db; border-radius:100px; cursor:pointer; position:relative; transition:background .15s; flex-shrink:0; }
                .swi-toggle-track.on { background:var(--swi-brand); }
                .swi-toggle-thumb { position:absolute; top:2px; left:2px; width:18px; height:18px; border-radius:50%; background:#fff; box-shadow:0 1px 3px rgba(0,0,0,.2); transition:left .15s; }
                .swi-toggle-track.on .swi-toggle-thumb { left:20px; }
                .swi-toggle-label { font-size:12.5px; color:#6b7280; }
                .swi-toggle-track.on + .swi-toggle-label { color:var(--swi-brand); font-weight:600; }
                /* WooCommerce default nav margin override */
                body.woocommerce_page_wc-settings #mainform nav { margin: 0 !important; }

                /* ── MOBIIL (WordPressi mobiilipiir 782px) ── */
                @media (max-width: 782px) {
                    .swi-frame { height: auto !important; margin-left: -10px; margin-right: -10px; }
                    .swi-header { flex-wrap: wrap; height: auto; padding: 10px 12px; gap: 8px 12px; }
                    .swi-header-right { flex-wrap: wrap; gap: 8px 12px; margin-left: auto; }
                    .swi-tabs-row { overflow-x: auto; -webkit-overflow-scrolling: touch; scrollbar-width: thin; }
                    .swi-body { flex-direction: column; overflow: visible; }
                    .swi-tabview.active { flex-direction: column; height: auto; }
                    .swi-sidebar {
                        width: 100%; display: flex; overflow-x: auto; overflow-y: hidden;
                        padding: 0; border-right: none; border-bottom: 1px solid #1f2937;
                        -webkit-overflow-scrolling: touch;
                    }
                    .swi-sidebar-label { display: none; }
                    .swi-nav-item {
                        flex-shrink: 0; white-space: nowrap; padding: 12px 14px;
                        border-left: none; border-bottom: 3px solid transparent;
                    }
                    .swi-nav-item.active { border-left: none; border-bottom-color: var(--swi-brand); }
                    .swi-content { overflow: visible; padding: 16px 12px 32px; min-width: 0; }
                    .swi-card { padding: 16px; overflow-x: auto; max-width: 100%; }
                    .swi-card .form-table,
                    .swi-card .form-table tbody,
                    .swi-card .form-table tr,
                    .swi-card .form-table th,
                    .swi-card .form-table td { display: block; width: auto !important; }
                    .swi-card .form-table th { padding: 10px 0 2px; }
                    .swi-card .form-table input[type="text"],
                    .swi-card .form-table input[type="url"],
                    .swi-card .form-table input[type="number"],
                    .swi-card .form-table input[type="password"],
                    .swi-card .form-table select,
                    .swi-card .form-table textarea { min-width: 0 !important; width: 100% !important; max-width: 100%; box-sizing: border-box; }
                    .swi-card table.widefat { min-width: 520px; }
                }
            </style>

            <div class="swi-frame">

                <!-- HEADER -->
                <div class="swi-header">
                    <div class="swi-logo">
                        <div class="swi-logo-icon">🔗</div>
                        <div>
                            Smart WP Integration
                            <div class="swi-logo-sub">Merit Aktiva · Simplebooks · Smart Accounts</div>
                        </div>
                    </div>
                    <div class="swi-header-right">
                        <div class="swi-status">
                            <div class="swi-dot <?php echo $this->proxy_error ? 'err' : 'ok'; ?>"></div>
                            <?php echo $this->proxy_error ? 'Server ei vasta' : 'Server ühendatud'; ?>
                        </div>
                        <button type="submit" name="save" value="Save changes" class="swi-save-btn"
                            onclick="window.onbeforeunload=null;jQuery(window).off('beforeunload beforeunload.admin_settings beforeunload.wc_settings');">Salvesta</button>
                    </div>
                </div>

                <!-- TOP TABS -->
                <div class="swi-tabs-wrap">
                    <!-- Rida 1 -->
                    <div class="swi-tabs-row">
                        <div class="swi-tab active" data-tab="merit" onclick="swiTab('merit', this)">
                            📊 Merit Aktiva
                            <span class="swi-tab-badge <?php echo $merit_on ? 'on' : 'off'; ?>"><?php echo $merit_on ? 'aktiivne' : 'väljas'; ?></span>
                        </div>
                        <div class="swi-tab" data-tab="simplebooks" onclick="swiTab('simplebooks', this)">
                            📒 Simplebooks
                            <span class="swi-tab-badge <?php echo $sb_on ? 'on' : 'off'; ?>"><?php echo $sb_on ? 'aktiivne' : 'väljas'; ?></span>
                        </div>
                        <div class="swi-tab" data-tab="smartaccounts" onclick="swiTab('smartaccounts', this)">
                            🧮 Smart Accounts
                            <span class="swi-tab-badge <?php echo $sa_on ? 'on' : 'off'; ?>"><?php echo $sa_on ? 'aktiivne' : 'väljas'; ?></span>
                        </div>
                        <div class="swi-tab" data-tab="erply" onclick="swiTab('erply', this)">
                            🛒 Erply
                            <span class="swi-tab-badge <?php echo $erply_on ? 'on' : 'off'; ?>"><?php echo $erply_on ? 'aktiivne' : 'väljas'; ?></span>
                        </div>
                        <div class="swi-tab" data-tab="stdb" onclick="swiTab('stdb', this)">
                            📚 Standard Books
                            <span class="swi-tab-badge <?php echo $stdb_on ? 'on' : 'off'; ?>"><?php echo $stdb_on ? 'aktiivne' : 'väljas'; ?></span>
                        </div>
                        <div class="swi-tab" data-tab="rik" onclick="swiTab('rik', this)">
                            🏢 Äriregistri moodul
                            <span class="swi-tab-badge <?php echo $rik_on ? 'on' : 'off'; ?>"><?php echo $rik_on ? 'aktiivne' : 'väljas'; ?></span>
                        </div>
                    </div>
                    <!-- Rida 2 -->
                    <div class="swi-tabs-row">
                        <div class="swi-tab" data-tab="smartpost" onclick="swiTab('smartpost', this)">
                            📦 Smartpost
                            <span class="swi-tab-badge <?php echo $smartpost_on ? 'on' : 'off'; ?>"><?php echo $smartpost_on ? 'aktiivne' : 'väljas'; ?></span>
                        </div>
                        <div class="swi-tab" data-tab="spc" onclick="swiTab('spc', this)">
                            🚚 Smartpost Kuller
                            <?php $spc_badge_on = get_option('swi_spc_enable') === 'yes'; ?>
                            <span class="swi-tab-badge <?php echo $spc_badge_on ? 'on' : 'off'; ?>"><?php echo $spc_badge_on ? 'aktiivne' : 'väljas'; ?></span>
                        </div>
                        <div class="swi-tab" data-tab="iec" onclick="swiTab('iec', this)">
                            🌍 Itella kuller EU
                            <?php $iec_badge_on = get_option('swi_iec_enable') === 'yes'; ?>
                            <span class="swi-tab-badge <?php echo $iec_badge_on ? 'on' : 'off'; ?>"><?php echo $iec_badge_on ? 'aktiivne' : 'väljas'; ?></span>
                        </div>
                        <div class="swi-tab" data-tab="omniva" onclick="swiTab('omniva', this)">
                            🟠 Omniva kuller
                            <?php $omniva_badge_on = get_option('swi_omniva_enable') === 'yes'; ?>
                            <span class="swi-tab-badge <?php echo $omniva_badge_on ? 'on' : 'off'; ?>"><?php echo $omniva_badge_on ? 'aktiivne' : 'väljas'; ?></span>
                        </div>
                    </div>

                </div>

                <!-- ══ TAB: MERIT AKTIVA ══ -->
                <div class="swi-tabview active" id="swi-tab-merit">
                    <nav class="swi-sidebar">
                        <div class="swi-sidebar-label">Merit Aktiva</div>
                        <?php
                        $merit_nav = [
                            ['key'=>'merit-general',     'icon'=>'⚙',  'label'=>'Üldseaded'],
                            ['key'=>'merit-countries',   'icon'=>'🌍', 'label'=>'Riigid'],
                            ['key'=>'merit-payments',    'icon'=>'💳', 'label'=>'Maksed'],
                            ['key'=>'merit-taxes',       'icon'=>'📋', 'label'=>'Maksud'],
                            ['key'=>'merit-shipping',    'icon'=>'🚚', 'label'=>'Tarne'],
                            ['key'=>'merit-departments', 'icon'=>'🏢', 'label'=>'Osakonnad'],
                            ['key'=>'merit-locations',   'icon'=>'📦', 'label'=>'Laod'],
                            ['key'=>'merit-tools',       'icon'=>'🔧', 'label'=>'Tööriistad'],
                        ];
                        foreach ($merit_nav as $i => $item) : ?>
                        <div class="swi-nav-item <?php echo $i===0?'active':''; ?>"
                             data-panel="<?php echo esc_attr($item['key']); ?>"
                             onclick="swiPanel('<?php echo esc_js($item['key']); ?>', this, 'merit')">
                            <span class="swi-nav-icon"><?php echo $item['icon']; ?></span>
                            <?php echo esc_html($item['label']); ?>
                        </div>
                        <?php endforeach; ?>
                    </nav>
                    <div class="swi-content">
                        <div class="swi-panel active" id="swi-panel-merit-general">
                            <?php if ( isset($_GET['settings-updated']) ) : ?>
                            <div class="swi-alert ok">✓ <div><strong>Seaded on salvestatud.</strong></div></div>
                            <?php endif; ?>
                            <?php if ($this->proxy_error) : ?>
                            <div class="swi-alert err">⚠ <div><strong>Vaheserver ei ole kättesaadav.</strong><br><?php echo esc_html($this->proxy_error); ?></div></div>
                            <?php endif; ?>
                            <?php
                            // Feature 8: Setup wizard banner
                            $is_configured = !empty(get_option('smart_wp_integtaion_license_text')) && !empty(get_option('smart_wp_integtaion_crypto_text'));
                            if (!$is_configured) : ?>
                            <div style="background:#eff6ff;border:1px solid #bfdbfe;border-radius:8px;padding:20px;margin-bottom:24px;">
                                <h3 style="margin:0 0 8px;color:#1e40af;">👋 Tere tulemast Smart WP Integrations!</h3>
                                <p style="margin:0 0 12px;color:#1e3a8a;">Alustamiseks täida 3 sammu:</p>
                                <ol style="margin:0;color:#1e3a8a;padding-left:20px;">
                                    <li>Kopeeri <strong>Litsentsi võti</strong> ja <strong>Krüptovõti</strong> Laravel rakendusest</li>
                                    <li>Seadista <strong>Merit API võtmed</strong> Laravel rakenduses: Litsentsid → Seadista → Merit Aktiva</li>
                                    <li>Vajuta <strong>Salvesta seaded</strong></li>
                                </ol>
                            </div>
                            <?php endif; ?>
                            <?php
                            // Feature 2: Integratsiooni staatuse riba
                            $server_ok = class_exists('LocalApiClient') && LocalApiClient::pingServer() === null;
                            $last_send = get_option('swi_last_successful_send', '');
                            ?>
                            <div style="display:flex;gap:12px;margin-bottom:20px;flex-wrap:wrap;">
                                <span style="padding:4px 12px;border-radius:20px;font-size:12px;background:<?php echo $server_ok ? '#16a34a' : '#ef4444'; ?>;color:#fff;">● Server: <?php echo $server_ok ? 'OK' : 'Viga'; ?></span>
                                <span style="padding:4px 12px;border-radius:20px;font-size:12px;background:#e5e7eb;color:#374151;">Viimane saatmine: <?php echo $last_send ? esc_html($last_send) : '—'; ?></span>
                            </div>
                            <div class="swi-section-title">Merit Aktiva – Üldseaded</div>
                            <div class="swi-section-desc">Merit Aktiva API võtmed (API ID + API Key) seadista Laravel rakenduses jaotises <em>Litsentsid → Seadista → Merit Aktiva</em>.</div>
                            <div class="swi-card">
                                <?php $this->render_toggle('smart_wp_integtaion_enable', 'Luba Merit Aktiva', $merit_on); ?>
                                <?php
                                // Feature 4: E-mail teavitus toggle
                                $email_notify_on = get_option('swi_merit_email_notify') === 'yes';
                                $this->render_toggle('swi_merit_email_notify', 'E-mail teavitus ebaõnnestumisel', $email_notify_on);
                                $this->render_toggle('swi_merit_pdf_email', 'Arve PDF täidetud tellimuse e-kirjale', get_option('swi_merit_pdf_email') === 'yes');
                                ?>
                                <?php woocommerce_admin_fields($merit_s); ?>
                            </div>
                            <div class="swi-card">
                                <p style="margin:0 0 6px;font-weight:600;font-size:12.5px;">Ühenduse test</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Kontrollib vaheserveri kaudu ühendust Merit Aktivaga (rakenduses sisestatud API võtmetega).</p>
                                <button type="button" class="button button-secondary swi-conn-test" id="swi-merit-test-btn" data-action="swi_merit_connection_test">Testi ühendust</button>
                                <span class="swi-conn-test-result" style="margin-left:12px;font-size:12.5px;"></span>
                            </div>
                            <div class="swi-section-title" style="margin-top:24px;">Sünkroniseerimine</div>
                            <div class="swi-section-desc">Võrdle WooCommerce tellimusi Merit Aktiva arvetega. Puuduvaid arveid saad siit uuesti saata.</div>
                            <div class="swi-card">
                                <button type="button" id="swi-sync-btn" class="button button-secondary">Kontrolli sünkroniseerimist</button>
                                <span id="swi-sync-spinner" style="display:none;margin-left:10px;">Laen...</span>
                                <div id="swi-sync-result" style="margin-top:16px;"></div>
                            </div>
                            <?php // Feature 6: Arve eelvaade ?>
                            <div class="swi-section-title" style="margin-top:24px;">Arve eelvaade</div>
                            <div class="swi-section-desc">Kontrolli mis andmed Meriti lähevad enne päris saatmist.</div>
                            <div class="swi-card">
                                <input type="number" id="swi-preview-order-id" placeholder="Tellimuse ID (nt 34)" style="width:160px;margin-right:8px;">
                                <button type="button" id="swi-preview-btn" class="button button-secondary">Näita JSON</button>
                                <pre id="swi-preview-result" style="display:none;margin-top:12px;background:#f3f4f6;padding:12px;border-radius:4px;font-size:11px;overflow:auto;max-height:400px;"></pre>
                            </div>
                        </div>
                        <div class="swi-panel" id="swi-panel-merit-countries">
                            <div class="swi-section-title">Merit Aktiva – Riigi VAT seadistused</div>
                            <div class="swi-section-desc">Seo riik Merit Aktiva VAT koodiga. Vaikimisi riik kasutatakse kui ostja riiki ei tuvastata.</div>
                            <div class="swi-card"><?php $this->field_country_map(['id'=>$this->opt_country_map]); ?></div>
                        </div>
                        <div class="swi-panel" id="swi-panel-merit-payments">
                            <div class="swi-section-title">Merit Aktiva – Maksemeetodite kaardistus</div>
                            <div class="swi-section-desc">Seo WooCommerce maksemeetod Meriti makseviisiga — makstud tellimuse arve luuakse Meritis kohe tasutuna. Jäta tühjaks, kui makset ei registreerita (nt pangalink, mille Merit loeb ise pangast).</div>
                            <div class="swi-card">
                                <p style="margin:0 0 12px;">
                                    <button type="button" id="swi-load-paytypes-btn" class="button button-secondary">Lae Meriti makseviisid</button>
                                    <span id="swi-paytypes-spinner" style="display:none;margin-left:8px;font-size:12px;color:#666;">Laen...</span>
                                </p>
                                <?php $this->field_payment_map(['id'=>$this->opt_payment_map]); ?>
                            </div>
                        </div>
                        <div class="swi-panel" id="swi-panel-merit-taxes">
                            <div class="swi-section-title">Merit Aktiva – Maksude kaardistus</div>
                            <div class="swi-section-desc">Seo WooCommerce maksumäärad Merit Aktiva maksu ID-dega.</div>
                            <div class="swi-card">
                                <p style="margin:0 0 12px;">
                                    <button type="button" id="swi-load-vatcodes-btn" class="button button-secondary">Lae Merit maksumäärad</button>
                                    <span id="swi-vatcodes-spinner" style="display:none;margin-left:8px;font-size:12px;color:#666;">Laen...</span>
                                </p>
                                <?php
                                // Vaikimisi maks on ainult siin (üldseadete "Vaikimisi käibemaksumäär" eemaldatud).
                                // Hoiatus, kui ükski kehtiv (GUID) rida pole vaikimisi märgitud.
                                $has_default_tax = false;
                                foreach ((array) get_option($this->opt_tax_map, []) as $tm) {
                                    if (($tm['is_default'] ?? '') === 'yes' && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) ($tm['uuid'] ?? ''))) {
                                        $has_default_tax = true;
                                        break;
                                    }
                                }
                                if (!$has_default_tax) : ?>
                                <div style="background:#fef9c3;border:1px solid #fde68a;border-radius:6px;padding:10px 14px;margin-bottom:14px;font-size:12.5px;color:#92400e;">
                                    Märgi üks maks vaikimisi (Vaikimisi? = Jah) — seda kasutatakse, kui arverea KM määra kaardistusest ei leita. Vajadusel vajuta enne "Lae Merit maksumäärad".
                                </div>
                                <?php endif; ?>
                                <?php $this->field_tax_map(['id'=>$this->opt_tax_map]); ?>
                            </div>
                            <?php
                            $tax_zero_saved = (string) get_option('swi_merit_tax_zero', '');
                            $tax_eu_saved   = (string) get_option('swi_merit_tax_eu_reverse', '');
                            $tax_special    = [
                                ['swi_merit_tax_zero', $tax_zero_saved, 'Maks KM-ita ridadele (0%)', 'Kui real pole käibemaksu (nt eksport väljapoole EL-i) ja 0% määra pole kaardistuses.'],
                                ['swi_merit_tax_eu_reverse', $tax_eu_saved, 'EL ettevõte KMKR-iga', 'Teise EL riigi KMKR-iga ettevõtte KM-ita tellimus (pöördmaksustamine) — kõik read selle maksuga.'],
                            ];
                            ?>
                            <div class="swi-card">
                                <table class="form-table" style="margin-bottom:0;">
                                    <?php foreach ($tax_special as [$t_name, $t_val, $t_label, $t_desc]) : ?>
                                    <tr>
                                        <th style="width:230px;padding:10px 0;font-size:12.5px;font-weight:600;color:#374151;"><?php echo esc_html($t_label); ?></th>
                                        <td style="padding:8px 0;">
                                            <select name="<?php echo esc_attr($t_name); ?>" style="min-width:300px;">
                                                <?php foreach ($this->merit_tax_options($t_val, ['' => '— ei kasutata —']) as $vid => $vlabel) : ?>
                                                <option value="<?php echo esc_attr($vid); ?>" <?php selected($t_val, (string) $vid); ?>><?php echo esc_html($vlabel); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <p style="margin:4px 0 0;font-size:11px;color:#6b7280;"><?php echo esc_html($t_desc); ?></p>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>
                                </table>
                            </div>
                        </div>
                        <div class="swi-panel" id="swi-panel-merit-shipping">
                            <div class="swi-section-title">Merit Aktiva – Tarnemeetodite kaardistus</div>
                            <div class="swi-section-desc">Seo tarne-teenused Merit Aktiva artikli koodidega.</div>
                            <div class="swi-card"><?php $this->field_shipping_map(['id'=>$this->opt_shipping_map]); ?></div>
                            <?php
                            // Transpordiridade eraldi maksutüüp (nt SmartPost, Omniva, kuller)
                            $ship_vat_saved = get_option('swi_merit_shipping_maksumaar', '');
                            $ship_vat_opts  = $this->merit_tax_options((string) $ship_vat_saved);
                            ?>
                            <div class="swi-card">
                                <table class="form-table" style="margin-bottom:0;">
                                    <tr>
                                        <th style="width:230px;padding:10px 0;font-size:12.5px;font-weight:600;color:#374151;">Transpordi käibemaksumäär</th>
                                        <td style="padding:8px 0;">
                                            <select name="swi_merit_shipping_maksumaar" style="min-width:300px;">
                                                <option value="">— sama mis toodetel —</option>
                                                <?php foreach ($ship_vat_opts as $vid => $vlabel) : ?>
                                                <option value="<?php echo esc_attr($vid); ?>" <?php selected($ship_vat_saved, $vid); ?>><?php echo esc_html($vlabel); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <p style="margin:4px 0 0;font-size:11px;color:#6b7280;">Maksutüüp transpordiridadel. Arve KM kokkuvõte jagatakse maksutüüpide kaupa.</p>
                                        </td>
                                    </tr>
                                </table>
                            </div>
                        </div>

                        <?php // Feature 9: Osakonnad paneel ?>
                        <div class="swi-panel" id="swi-panel-merit-departments">
                            <div class="swi-section-title">Merit Aktiva – Osakonnad</div>
                            <div class="swi-section-desc">Seo WooCommerce tootekategooriad Merit Aktiva osakondadega.</div>
                            <?php
                            $client2      = new MeritServersDataClient();
                            $depts2       = [];
                            $dept_api_err = '';
                            try { $depts2 = (array) $client2->getDepartments(); } catch (\Exception $e) { $dept_api_err = $e->getMessage(); }
                            $saved_dept = get_option('smart_wp_integtaion_deparment', '');
                            if ($saved_dept && !in_array($saved_dept, $depts2, true)) $depts2[] = $saved_dept;
                            ?>
                            <div class="swi-card">
                                <?php if (empty($depts2) && !$dept_api_err) : ?>
                                <div style="background:#fef9c3;border:1px solid #fde68a;border-radius:6px;padding:10px 14px;margin-bottom:14px;font-size:12.5px;color:#92400e;">
                                    Merit Aktivas pole ühtegi osakonda loodud. Osakondi saad luua Merit Aktiva veebikeskkonnas: <strong>Seaded → Osakonnad</strong>. Sisesta osakonna kood käsitsi allpool.
                                </div>
                                <?php elseif ($dept_api_err) : ?>
                                <div style="background:#fee2e2;border:1px solid #fca5a5;border-radius:6px;padding:10px 14px;margin-bottom:14px;font-size:12.5px;color:#991b1b;">
                                    Merit API ei vastanud: <?php echo esc_html($dept_api_err); ?>
                                </div>
                                <?php endif; ?>
                                <table class="form-table" style="margin-bottom:0;">
                                    <tr>
                                        <th style="width:230px;padding:10px 0;font-size:12.5px;font-weight:600;color:#374151;">Vaikimisi osakond</th>
                                        <td style="padding:8px 0;">
                                            <?php if (!empty($depts2)) : ?>
                                            <select name="smart_wp_integtaion_deparment" style="min-width:300px;">
                                                <option value="">— kasuta vaikimisi (tühi) —</option>
                                                <?php foreach ($depts2 as $dc) : ?>
                                                <option value="<?php echo esc_attr($dc); ?>" <?php selected($saved_dept, $dc); ?>><?php echo esc_html($dc); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <?php else : ?>
                                            <input type="text" name="smart_wp_integtaion_deparment"
                                                value="<?php echo esc_attr($saved_dept); ?>"
                                                placeholder="nt. MYYK"
                                                style="min-width:300px;"
                                                class="regular-text">
                                            <p style="margin:4px 0 0;font-size:11px;color:#6b7280;">Sisesta osakonna kood täpselt nii nagu see Merit Aktivas on (tõstutundlik).</p>
                                            <?php endif; ?>
                                        </td>
                                    </tr>
                                    <?php
                                    $merit_banks = [];
                                    try { $merit_banks = (array) $client2->getBanks(); } catch (\Exception $e) {}
                                    $saved_bank = get_option('swi_merit_payment_bank_id', '');
                                    ?>
                                    <tr>
                                        <th style="width:230px;padding:10px 0;font-size:12.5px;font-weight:600;color:#374151;">Makse pangakonto</th>
                                        <td style="padding:8px 0;">
                                            <select name="swi_merit_payment_bank_id" style="min-width:300px;">
                                                <option value="">— vali pangakonto —</option>
                                                <?php foreach ($merit_banks as $bid => $bname) : ?>
                                                <option value="<?php echo esc_attr($bid); ?>" <?php selected($saved_bank, $bid); ?>><?php echo esc_html($bname); ?></option>
                                                <?php endforeach; ?>
                                                <?php if ($saved_bank && !isset($merit_banks[$saved_bank])) : ?>
                                                <option value="<?php echo esc_attr($saved_bank); ?>" selected><?php echo esc_html($saved_bank); ?></option>
                                                <?php endif; ?>
                                            </select>
                                            <p style="margin:4px 0 0;font-size:11px;color:#6b7280;">Konto, kuhu "Märgi makstuks Meritis" makse registreeritakse.</p>
                                        </td>
                                    </tr>
                                </table>
                            </div>
                            <?php
                            $categories = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false]);
                            $dept_map_saved = (array) get_option('swi_category_dept_map', []);
                            ?>
                            <div class="swi-card">
                                <p style="margin:0 0 12px;font-weight:600;font-size:12.5px;">Kategooria → Osakond kaardistus</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Kui toote kategooria leitakse siit tabelist, kasutatakse vastavat osakonda (eirab vaikimisi osakondi).</p>
                                <table class="widefat" id="swi-dept-map-table">
                                    <thead><tr>
                                        <th>Kategooria</th>
                                        <th>Osakond</th>
                                        <th style="width:40px;"></th>
                                    </tr></thead>
                                    <tbody>
                                    <?php if (!empty($dept_map_saved)) : foreach ($dept_map_saved as $cat_slug => $dept_val) : ?>
                                    <tr>
                                        <td>
                                            <select name="swi_dept_map_cat[]" style="width:100%;">
                                                <option value="">— kategooria —</option>
                                                <?php if (!is_wp_error($categories)) foreach ($categories as $cat) : ?>
                                                <option value="<?php echo esc_attr($cat->slug); ?>" <?php selected($cat_slug, $cat->slug); ?>><?php echo esc_html($cat->name); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                        <td>
                                            <?php if (!empty($depts2)) : ?>
                                            <select name="swi_dept_map_dept[]" style="width:100%;">
                                                <option value="">— kasuta vaikimisi —</option>
                                                <?php foreach ($depts2 as $dc) : ?>
                                                <option value="<?php echo esc_attr($dc); ?>" <?php selected($dept_val, $dc); ?>><?php echo esc_html($dc); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <?php else : ?>
                                            <input type="text" name="swi_dept_map_dept[]" value="<?php echo esc_attr($dept_val); ?>" placeholder="nt. MYYK" style="width:100%;">
                                            <?php endif; ?>
                                        </td>
                                        <td><button type="button" onclick="this.closest('tr').remove()" style="background:none;border:none;cursor:pointer;color:#b32d2e;font-size:16px;" title="Kustuta">✕</button></td>
                                    </tr>
                                    <?php endforeach; endif; ?>
                                    </tbody>
                                </table>
                                <p style="margin-top:12px;">
                                    <button type="button" id="swi-add-dept-row" class="button button-secondary">+ Lisa rida</button>
                                </p>
                                <script>
                                document.getElementById('swi-add-dept-row') && document.getElementById('swi-add-dept-row').addEventListener('click', function() {
                                    var tbody = document.querySelector('#swi-dept-map-table tbody');
                                    var cats = <?php echo wp_json_encode(!is_wp_error($categories) ? array_map(function($c){ return ['slug'=>$c->slug,'name'=>$c->name]; }, $categories) : []); ?>;
                                    var depts = <?php echo wp_json_encode(array_values($depts2)); ?>;
                                    var catOpts = '<option value="">— kategooria —</option>' + cats.map(function(c){ return '<option value="'+c.slug+'">'+c.name+'</option>'; }).join('');
                                    var deptCell = depts.length
                                        ? '<select name="swi_dept_map_dept[]" style="width:100%;"><option value="">— kasuta vaikimisi —</option>' + depts.map(function(d){ return '<option value="'+d+'">'+d+'</option>'; }).join('') + '</select>'
                                        : '<input type="text" name="swi_dept_map_dept[]" placeholder="nt. MYYK" style="width:100%;">';
                                    var tr = document.createElement('tr');
                                    tr.innerHTML = '<td><select name="swi_dept_map_cat[]" style="width:100%;">'+catOpts+'</select></td>'
                                        + '<td>' + deptCell + '</td>'
                                        + '<td><button type="button" onclick="this.closest(\'tr\').remove()" style="background:none;border:none;cursor:pointer;color:#b32d2e;font-size:16px;">✕</button></td>';
                                    tbody.appendChild(tr);
                                });
                                </script>
                            </div>
                        </div>

                        <?php
                        // Meriti laod: vaikeladu + kategooria → ladu (toote enda ladu on tootelehel)
                        $merit_locations = (array) get_option('swi_merit_locations_cache', []);
                        $saved_location  = (string) get_option('swi_merit_location_code', '1');
                        $loc_map_saved   = (array) get_option('swi_category_location_map', []);
                        $loc_categories  = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false]);
                        $loc_codes       = [];
                        foreach ($merit_locations as $loc) { $loc_codes[$loc['Code']] = $loc['Code'] . ($loc['Name'] !== '' ? ' — ' . $loc['Name'] : ''); }
                        $loc_select = function ($name, $value, $empty_label) use ($loc_codes) {
                            $codes = $loc_codes;
                            if ($value !== '' && !isset($codes[$value])) $codes[$value] = $value;
                            echo '<select name="' . esc_attr($name) . '" style="min-width:300px;">';
                            echo '<option value="">' . esc_html($empty_label) . '</option>';
                            foreach ($codes as $code => $label) {
                                echo '<option value="' . esc_attr($code) . '" ' . selected($value, (string) $code, false) . '>' . esc_html($label) . '</option>';
                            }
                            echo '</select>';
                        };
                        ?>
                        <div class="swi-panel" id="swi-panel-merit-locations">
                            <div class="swi-section-title">Merit Aktiva – Laod</div>
                            <div class="swi-section-desc">Vali ladu, kust kaup Meriti arvel maha läheb. Ladu saadetakse ainult siis, kui arve ridade tüüp on LaoKaup.</div>
                            <div class="swi-card">
                                <p style="margin:0 0 12px;">
                                    <button type="button" id="swi-load-locations-btn" class="button button-secondary">Lae laod Meritist</button>
                                    <span id="swi-locations-spinner" style="display:none;margin-left:8px;font-size:12px;color:#666;">Laen...</span>
                                </p>
                                <table class="form-table" style="margin-bottom:0;">
                                    <tr>
                                        <th style="width:230px;padding:10px 0;font-size:12.5px;font-weight:600;color:#374151;">Vaikeladu</th>
                                        <td style="padding:8px 0;">
                                            <?php $loc_select('swi_merit_location_code', $saved_location, '— ära saada ladu —'); ?>
                                            <p style="margin:4px 0 0;font-size:11px;color:#6b7280;">Kasutatakse, kui tootel ega selle kategoorial pole oma ladu.<?php if (empty($merit_locations)) : ?> Ladusid pole veel laaditud — vajuta "Lae laod Meritist".<?php endif; ?></p>
                                        </td>
                                    </tr>
                                </table>
                            </div>
                            <div class="swi-card">
                                <?php $this->render_toggle('swi_merit_stock_sync', 'Laoseisu sünkroonimine Meritist', get_option('swi_merit_stock_sync') === 'yes'); ?>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Iga tunni järel uuendatakse laoarvestusega toodete laoseis Meriti laoseisu järgi (toote SKU = Meriti kaubakood, ladu nagu arveridadel).</p>
                                <p style="margin:0;">
                                    <button type="button" id="swi-sync-stock-btn" class="button button-secondary">Sünkroniseeri laoseis kohe</button>
                                    <span id="swi-stock-spinner" style="display:none;margin-left:8px;font-size:12px;color:#666;">Laen...</span>
                                    <?php $last_stock = get_option('swi_merit_stock_last_sync', ''); if ($last_stock) : ?>
                                    <span style="margin-left:8px;font-size:12px;color:#6b7280;">Viimati: <?php echo esc_html($last_stock); ?></span>
                                    <?php endif; ?>
                                </p>
                            </div>
                            <div class="swi-card">
                                <p style="margin:0 0 12px;font-weight:600;font-size:12.5px;">Kategooria → Ladu kaardistus</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Toote enda ladu (Toote andmed → Laoseis) on eelisjärjekorras, seejärel kategooria (ka ülemkategooria), siis vaikeladu.</p>
                                <table class="widefat">
                                    <thead><tr><th>Kategooria</th><th>Ladu</th></tr></thead>
                                    <tbody>
                                    <?php if (!is_wp_error($loc_categories)) foreach ($loc_categories as $cat) : ?>
                                    <tr>
                                        <td><?php echo esc_html($cat->name); ?></td>
                                        <td><?php $loc_select('swi_loc_map[' . $cat->slug . ']', (string) ($loc_map_saved[$cat->slug] ?? ''), '— vaikeladu —'); ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <?php
                        // Feature 5 + 7: Tööriistad paneel
                        $history = (array) get_option('swi_send_history', []);
                        ?>
                        <div class="swi-panel" id="swi-panel-merit-tools">
                            <div class="swi-section-title">Tööriistad</div>
                            <div class="swi-section-desc">Seadistuste eksport/import ning saatmise ajalugu.</div>

                            <?php // Feature 5: Eksport ?>
                            <div class="swi-card">
                                <p style="margin:0 0 8px;font-weight:600;font-size:12.5px;">Seadistuste eksport</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Lae alla kõik seadistused JSON failina.</p>
                                <button type="button" id="swi-export-btn" class="button button-secondary">Ekspordi seaded</button>
                            </div>

                            <?php // Feature 5: Import ?>
                            <div class="swi-card">
                                <p style="margin:0 0 8px;font-weight:600;font-size:12.5px;">Seadistuste import</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Lae üles eelnevalt eksporditud JSON fail.</p>
                                <input type="file" id="swi-import-file" accept=".json" style="margin-right:8px;">
                                <button type="button" id="swi-import-btn" class="button button-secondary">Impordi seaded</button>
                                <span id="swi-import-status" style="margin-left:10px;font-size:12px;"></span>
                            </div>

                            <?php // Feature 7: Saatmise ajalugu ?>
                            <div class="swi-section-title" style="margin-top:24px;">Saatmise ajalugu</div>
                            <div class="swi-section-desc">Viimased 50 saatmiskatset.</div>
                            <div class="swi-card">
                                <?php if (empty($history)) : ?>
                                <p style="color:#9ca3af;font-size:12.5px;margin:0;">Saatmisi pole veel toimunud.</p>
                                <?php else : ?>
                                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
                                    <button type="button" id="swi-clear-history-btn" class="button button-small" style="color:#b32d2e;">Tühista ajalugu</button>
                                    <span style="font-size:12px;color:#6b7280;" id="swi-history-count"><?php echo count($history); ?> kirjet</span>
                                </div>
                                <table class="widefat striped" id="swi-history-table">
                                    <thead><tr>
                                        <th>Aeg</th>
                                        <th>Tellimus</th>
                                        <th>Staatus</th>
                                        <th>Sõnum</th>
                                    </tr></thead>
                                    <tbody>
                                    <?php foreach ($history as $i => $entry) :
                                        $entry_status = $entry['status'] ?? '';
                                        $color = $entry_status === 'ok' ? '#14532d' : '#991b1b';
                                        $bg    = $entry_status === 'ok' ? '#dcfce7' : '#fee2e2';
                                        $raw_msg = $entry['message'] ?? '';
                                        if (str_starts_with(trim($raw_msg), '{')) {
                                            $decoded = json_decode($raw_msg, true);
                                            if (is_array($decoded) && function_exists('swi_humanize_merit_error')) {
                                                $raw_msg = swi_humanize_merit_error($decoded);
                                            }
                                        }
                                    ?>
                                    <tr data-row="<?php echo $i; ?>">
                                        <td style="font-size:12px;"><?php echo esc_html($entry['time'] ?? ''); ?></td>
                                        <td><a href="<?php echo esc_url(admin_url('post.php?post=' . intval($entry['order_id'] ?? 0) . '&action=edit')); ?>" target="_blank">#<?php echo intval($entry['order_id'] ?? 0); ?></a></td>
                                        <td><span style="padding:2px 8px;border-radius:10px;font-size:11px;background:<?php echo $bg; ?>;color:<?php echo $color; ?>;"><?php echo esc_html($entry_status); ?></span></td>
                                        <td style="font-size:12px;"><?php echo esc_html($raw_msg); ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                                <div id="swi-history-pagination" style="display:flex;align-items:center;gap:4px;margin-top:12px;flex-wrap:wrap;"></div>
                                <script>
                                (function(){
                                    var PER_PAGE = 10;
                                    var rows = document.querySelectorAll('#swi-history-table tbody tr');
                                    var total = rows.length;
                                    var pages = Math.ceil(total / PER_PAGE);
                                    if (pages <= 1) return;
                                    var current = 1;
                                    function showPage(p) {
                                        current = p;
                                        rows.forEach(function(tr, i) {
                                            tr.style.display = (i >= (p-1)*PER_PAGE && i < p*PER_PAGE) ? '' : 'none';
                                        });
                                        renderPager();
                                    }
                                    function renderPager() {
                                        var nav = document.getElementById('swi-history-pagination');
                                        nav.innerHTML = '';
                                        for (var i = 1; i <= pages; i++) {
                                            var btn = document.createElement('button');
                                            btn.type = 'button';
                                            btn.textContent = i;
                                            btn.style.cssText = 'min-width:32px;padding:3px 8px;border-radius:4px;border:1px solid #d1d5db;cursor:pointer;font-size:12px;'
                                                + (i === current ? 'background:#2563eb;color:#fff;border-color:#2563eb;' : 'background:#fff;color:#374151;');
                                            (function(page){ btn.addEventListener('click', function(){ showPage(page); }); })(i);
                                            nav.appendChild(btn);
                                        }
                                    }
                                    showPage(1);
                                })();
                                </script>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- ══ TAB: SIMPLEBOOKS ══ -->
                <div class="swi-tabview" id="swi-tab-simplebooks">
                    <nav class="swi-sidebar">
                        <div class="swi-sidebar-label">Simplebooks</div>
                        <?php
                        $sb_nav = [
                            // Sama järjekord mis Merit Aktival (Maksud pole vaja — KM tüüp automaatne; Projektid = Osakonnad)
                            ['key'=>'sb-general',  'icon'=>'⚙',  'label'=>'Üldseaded'],
                            ['key'=>'sb-countries','icon'=>'🌍', 'label'=>'Riigid'],
                            ['key'=>'sb-payments', 'icon'=>'💳', 'label'=>'Maksed'],
                            ['key'=>'sb-shipping', 'icon'=>'🚚', 'label'=>'Tarne'],
                            ['key'=>'sb-projects', 'icon'=>'🏢', 'label'=>'Projektid'],
                            ['key'=>'sb-stock',    'icon'=>'📦', 'label'=>'Laod'],
                            ['key'=>'sb-tools',    'icon'=>'🔧', 'label'=>'Tööriistad'],
                        ];
                        foreach ($sb_nav as $i => $item) : ?>
                        <div class="swi-nav-item <?php echo $i===0?'active':''; ?>"
                             data-panel="<?php echo esc_attr($item['key']); ?>"
                             onclick="swiPanel('<?php echo esc_js($item['key']); ?>', this, 'simplebooks')">
                            <span class="swi-nav-icon"><?php echo $item['icon']; ?></span>
                            <?php echo esc_html($item['label']); ?>
                        </div>
                        <?php endforeach; ?>
                    </nav>
                    <div class="swi-content">

                        <!-- ── Üldseaded ── -->
                        <div class="swi-panel active" id="swi-panel-sb-general">
                            <?php if ( isset($_GET['settings-updated']) ) : ?>
                            <div class="swi-alert ok">✓ <div><strong>Seaded on salvestatud.</strong></div></div>
                            <?php endif; ?>
                            <?php if ($this->proxy_error) : ?>
                            <div class="swi-alert err">⚠ <div><strong>Vaheserver ei ole kättesaadav.</strong><br><?php echo esc_html($this->proxy_error); ?></div></div>
                            <?php endif; ?>
                            <div class="swi-section-title">Simplebooks – Üldseaded</div>
                            <div class="swi-section-desc">Simplebooks API võti seadista Laravel rakenduses jaotises <em>Litsentsid → Seadista → Simplebooks</em>. Plugin edastab tellimused automaatselt vaheserveri kaudu.</div>
                            <div class="swi-card">
                                <?php $this->render_toggle('swi_simplebooks_enable', 'Luba Simplebooks', $sb_on); ?>
                                <?php woocommerce_admin_fields($sb_s); ?>
                                <?php $this->render_toggle('swi_sb_pdf_email', 'Arve PDF täidetud tellimuse e-kirjale', get_option('swi_sb_pdf_email') === 'yes'); ?>
                                <?php $this->render_toggle('swi_sb_email_notify', 'E-mail teavitus ebaõnnestumisel', get_option('swi_sb_email_notify') === 'yes'); ?>
                                <?php $sb_info = (string) get_option( 'swi_sb_additional_info', '' ); ?>
                                <table class="form-table">
                                    <tr>
                                        <th>Lisatekst arvel</th>
                                        <td>
                                            <textarea name="swi_sb_additional_info" rows="2" style="width:100%;max-width:520px;" placeholder="nt Täname ostu eest!"><?php echo esc_textarea( $sb_info ); ?></textarea>
                                            <span class="description">Kuvatakse arve allosas. Tühi = lisateksti pole.</span>
                                        </td>
                                    </tr>
                                </table>
                            </div>
                            <div class="swi-card">
                                <p style="margin:0 0 6px;font-weight:600;font-size:12.5px;">Ühenduse test</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Kontrollib vaheserveri kaudu ühendust SimplBooksiga (rakenduses sisestatud API võtmetega).</p>
                                <button type="button" class="button button-secondary swi-conn-test" id="swi-sb-test-btn" data-action="swi_sb_connection_test">Testi ühendust</button>
                                <span class="swi-conn-test-result" style="margin-left:12px;font-size:12.5px;"></span>
                            </div>
                            <div class="swi-alert info">ℹ <div>Simplebooks ei vaja maksude kaardistust: iga rea KM määr tuleb WooCommerce'ist ja KM tüüp (nt „24% Sale of goods“, „0% EU sale“) valitakse SimplBooksi konto KM tüüpidest automaatselt.</div></div>
                        </div>

                        <!-- ── Maksed ── -->
                        <?php
                        $sb_accounts = (array) get_option( 'swi_sb_accounts_cache', [] );
                        $sb_pay_map  = (array) get_option( 'swi_sb_payment_map', [] );
                        $sb_pay_def  = (string) get_option( 'swi_sb_payment_account', '' );
                        $sb_gateways = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
                        $sb_acc_opts = function ( string $current, string $empty_label ) use ( $sb_accounts ) {
                            $h = '<option value="">' . esc_html( $empty_label ) . '</option>';
                            foreach ( $sb_accounts as $aid => $aname ) {
                                $h .= '<option value="' . esc_attr( $aid ) . '"' . selected( (string) $current, (string) $aid, false ) . '>' . esc_html( $aname ) . '</option>';
                            }
                            if ( $current !== '' && ! isset( $sb_accounts[ $current ] ) ) {
                                $h .= '<option value="' . esc_attr( $current ) . '" selected>Konto ' . esc_html( $current ) . ' (laadi kontod uuesti)</option>';
                            }
                            return $h;
                        };
                        ?>
                        <div class="swi-panel" id="swi-panel-sb-payments">
                            <div class="swi-section-title">Simplebooks – Maksed</div>
                            <div class="swi-section-desc">Makstud tellimuse arvele registreeritakse SimplBooksis kohe laekumine (arve märgitakse tasutuks) — makseviisi järgi valitud pangakontole või kassasse.</div>
                            <div class="swi-card">
                                <p style="margin:0 0 12px;">
                                    <button type="button" id="swi-sb-load-accounts" class="button button-secondary">Lae SimplBooksi pangakontod</button>
                                    <span id="swi-sb-accounts-spinner" style="display:none;margin-left:8px;color:#6b7280;">Laen…</span>
                                    <span style="margin-left:8px;color:#6b7280;font-size:12px;"><?php echo $sb_accounts ? count( $sb_accounts ) . ' kontot laaditud' : 'Kontod laadimata'; ?></span>
                                </p>
                                <table class="widefat" style="margin:0 0 16px;">
                                    <thead><tr><th>WooCommerce makseviis</th><th>SimplBooksi konto</th></tr></thead>
                                    <tbody>
                                    <?php foreach ( $sb_gateways as $gw_id => $gw ) : ?>
                                        <tr>
                                            <td><?php echo esc_html( $gw->get_title() ?: $gw_id ); ?><br><code style="opacity:.55;font-size:.85em"><?php echo esc_html( $gw_id ); ?></code></td>
                                            <td><select name="swi_sb_payment_map[<?php echo esc_attr( $gw_id ); ?>]" style="width:100%;"><?php echo $sb_acc_opts( (string) ( $sb_pay_map[ $gw_id ] ?? '' ), '— ära märgi makstuks —' ); ?></select></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                                <table class="form-table">
                                    <tr>
                                        <th>„Märgi makstuks“ konto</th>
                                        <td>
                                            <select name="swi_sb_payment_account" style="min-width:300px;"><?php echo $sb_acc_opts( $sb_pay_def, '— vali konto —' ); ?></select>
                                            <span class="description">Kasutatakse tellimuse kasti nupul „Märgi makstuks SimplBooksis“, kui makseviis pole ülal seotud.</span>
                                        </td>
                                    </tr>
                                </table>
                            </div>
                            <div class="swi-alert info">ℹ <div>Laekumine luuakse ainult tellimusele, millel on WooCommerce'is makse kuupäev (makstud). Sisse nõudmisega ja ülekandega tellimused jäävad tasumata, kuni märgid need käsitsi makstuks.</div></div>
                        </div>

                        <!-- ── Tarne ── -->
                        <?php
                        $sb_ship_map = (array) get_option( 'swi_sb_shipping_map', [] );
                        $sb_ship_rows = [];
                        if ( class_exists( 'WC_Shipping_Zones' ) ) {
                            $zones   = WC_Shipping_Zones::get_zones();
                            $zones[] = [ 'zone_name' => 'Ülejäänud maailm', 'shipping_methods' => ( new WC_Shipping_Zone( 0 ) )->get_shipping_methods() ];
                            foreach ( $zones as $z ) {
                                foreach ( (array) ( $z['shipping_methods'] ?? [] ) as $m ) {
                                    $sb_ship_rows[ $m->id . ':' . $m->instance_id ] = [ $z['zone_name'], $m->get_title() ?: $m->id, $m->id ];
                                }
                            }
                        }
                        ?>
                        <div class="swi-panel" id="swi-panel-sb-shipping">
                            <div class="swi-section-title">Simplebooks – Tarne</div>
                            <div class="swi-section-desc">Igale tarneviisile oma SimplBooksi artikkel (teenus). Tühi = ühine artikkel TRANSPORT. Puuduv artikkel luuakse automaatselt.</div>
                            <div class="swi-card">
                                <?php if ( ! $sb_ship_rows ) : ?>
                                <p style="margin:0;color:#6b7280;">Poes pole tarneviise seadistatud (WooCommerce → Settings → Shipping).</p>
                                <?php else : ?>
                                <table class="widefat">
                                    <thead><tr><th>Tsoon</th><th>Tarneviis</th><th>SimplBooksi artikli kood</th></tr></thead>
                                    <tbody>
                                    <?php foreach ( $sb_ship_rows as $key => [ $zone, $title, $mid ] ) : ?>
                                        <tr>
                                            <td><?php echo esc_html( $zone ); ?></td>
                                            <td><?php echo esc_html( $title ); ?><br><code style="opacity:.55;font-size:.85em"><?php echo esc_html( $key ); ?></code></td>
                                            <td><input type="text" name="swi_sb_shipping_map[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $sb_ship_map[ $key ] ?? '' ); ?>" placeholder="TRANSPORT"></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- ── Riigid (KM tüüp) ── -->
                        <?php
                        $sb_vt      = (array) get_option( 'swi_sb_vat_types_cache', [] );
                        $sb_cvm     = (array) get_option( 'swi_sb_country_vat_map', [] );
                        $sb_cc_list = function_exists( 'WC' ) ? WC()->countries->get_countries() : [];
                        $sb_vt_sel  = function ( string $name, string $cur ) use ( $sb_vt ) {
                            $h = '<select name="' . esc_attr( $name ) . '" style="width:100%;"><option value="">— automaatne —</option>';
                            foreach ( $sb_vt as $id => $n ) $h .= '<option value="' . esc_attr( $id ) . '"' . selected( $cur, (string) $id, false ) . '>' . esc_html( $n ) . '</option>';
                            if ( $cur !== '' && ! isset( $sb_vt[ $cur ] ) ) $h .= '<option value="' . esc_attr( $cur ) . '" selected>KM tüüp ' . esc_html( $cur ) . '</option>';
                            return $h . '</select>';
                        };
                        $sb_cc_sel  = function ( string $name, string $cur ) use ( $sb_cc_list ) {
                            $h = '<select name="' . esc_attr( $name ) . '" style="width:100%;"><option value="">— riik —</option>';
                            foreach ( $sb_cc_list as $cc => $cn ) $h .= '<option value="' . esc_attr( $cc ) . '"' . selected( $cur, $cc, false ) . '>' . esc_html( $cn . ' (' . $cc . ')' ) . '</option>';
                            return $h . '</select>';
                        };
                        ?>
                        <div class="swi-panel" id="swi-panel-sb-countries">
                            <div class="swi-section-title">Simplebooks – Riigid</div>
                            <div class="swi-section-desc">Riigi tellimuse ridadele kindel SimplBooksi KM tüüp (nt OSS: „25,5% Soome“ — loo tüüp SimplBooksis). Kaardistamata riigid: KM tüüp valitakse määra järgi automaatselt.</div>
                            <div class="swi-card">
                                <p style="margin:0 0 12px;">
                                    <button type="button" id="swi-sb-load-vat-types" class="button button-secondary">Lae SimplBooksi KM tüübid</button>
                                    <span style="margin-left:8px;color:#6b7280;font-size:12px;"><?php echo $sb_vt ? count( $sb_vt ) . ' KM tüüpi laaditud' : 'KM tüübid laadimata'; ?></span>
                                </p>
                                <table class="widefat">
                                    <thead><tr><th style="width:45%">Riik</th><th>KM tüüp</th></tr></thead>
                                    <tbody>
                                    <?php foreach ( $sb_cvm as $cc => $vt ) : ?>
                                        <tr><td><?php echo $sb_cc_sel( 'swi_sb_cvm_cc[]', (string) $cc ); ?></td><td><?php echo $sb_vt_sel( 'swi_sb_cvm_vt[]', (string) $vt ); ?></td></tr>
                                    <?php endforeach; ?>
                                    <?php for ( $i = 0; $i < 2; $i++ ) : ?>
                                        <tr><td><?php echo $sb_cc_sel( 'swi_sb_cvm_cc[]', '' ); ?></td><td><?php echo $sb_vt_sel( 'swi_sb_cvm_vt[]', '' ); ?></td></tr>
                                    <?php endfor; ?>
                                    </tbody>
                                </table>
                                <p style="margin:8px 0 0;font-size:12px;color:#6b7280;">Rea eemaldamiseks vali riigiks „— riik —“ ja salvesta. Pärast salvestamist tuleb juurde kaks tühja rida.</p>
                            </div>
                        </div>

                        <!-- ── Projektid ── -->
                        <?php
                        $sb_cats    = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false ] );
                        $sb_cpm     = (array) get_option( 'swi_sb_category_project_map', [] );
                        $sb_cwm     = (array) get_option( 'swi_sb_category_warehouse_map', [] );
                        ?>
                        <div class="swi-panel" id="swi-panel-sb-projects">
                            <div class="swi-section-title">Simplebooks – Projektid</div>
                            <div class="swi-section-desc">Arveread seotakse SimplBooksi projektiga (kulukoht). Sisesta projekti kood täpselt nagu SimplBooksis. Tühi = projekti ei lisata.</div>
                            <div class="swi-card">
                                <table class="form-table">
                                    <tr>
                                        <th>Vaikimisi projekt</th>
                                        <td><input type="text" name="swi_sb_project_default" value="<?php echo esc_attr( get_option( 'swi_sb_project_default', '' ) ); ?>" placeholder="nt EPOOD">
                                        <span class="description">Kõigile ridadele (ka transport ja tasud), kui kategoorial pole oma projekti.</span></td>
                                    </tr>
                                </table>
                                <?php if ( ! is_wp_error( $sb_cats ) && $sb_cats ) : ?>
                                <table class="widefat" style="margin-top:12px;">
                                    <thead><tr><th>Kategooria</th><th>Projekti kood</th></tr></thead>
                                    <tbody>
                                    <?php foreach ( $sb_cats as $cat ) : ?>
                                        <tr><td><?php echo esc_html( $cat->parent ? '— ' . $cat->name : $cat->name ); ?></td>
                                            <td><input type="text" name="swi_sb_category_project_map[<?php echo (int) $cat->term_id; ?>]" value="<?php echo esc_attr( $sb_cpm[ $cat->term_id ] ?? '' ); ?>"></td></tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                                <p style="margin:8px 0 0;font-size:12px;color:#6b7280;">Alamkategooria pärib ülemkategooria projekti.</p>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- ── Laod ── -->
                        <?php
                        $sb_wh      = (array) get_option( 'swi_sb_warehouses_cache', [] );
                        $sb_wh_sel  = (string) get_option( 'swi_sb_warehouse_id', '' );
                        $sb_last    = (string) get_option( 'swi_sb_stock_last_sync', '' );
                        ?>
                        <div class="swi-panel" id="swi-panel-sb-stock">
                            <div class="swi-section-title">Simplebooks – Laod</div>
                            <div class="swi-section-desc">Valitud ladu lisatakse laoartiklite arveridadele ja sealt loetakse e-poe laoseis.</div>
                            <div class="swi-card">
                                <p style="margin:0 0 12px;">
                                    <button type="button" id="swi-sb-load-warehouses" class="button button-secondary">Lae SimplBooksi laod</button>
                                    <span style="margin-left:8px;color:#6b7280;font-size:12px;"><?php echo $sb_wh ? count( $sb_wh ) . ' ladu laaditud' : 'Laod laadimata'; ?></span>
                                </p>
                                <table class="form-table">
                                    <tr>
                                        <th>Ladu</th>
                                        <td>
                                            <select name="swi_sb_warehouse_id" style="min-width:300px;">
                                                <option value="">— ära kasuta ladu —</option>
                                                <?php foreach ( $sb_wh as $wid => $wname ) : ?>
                                                <option value="<?php echo esc_attr( $wid ); ?>" <?php selected( $sb_wh_sel, (string) $wid ); ?>><?php echo esc_html( $wname ); ?></option>
                                                <?php endforeach; ?>
                                                <?php if ( $sb_wh_sel !== '' && ! isset( $sb_wh[ $sb_wh_sel ] ) ) : ?>
                                                <option value="<?php echo esc_attr( $sb_wh_sel ); ?>" selected>Ladu <?php echo esc_html( $sb_wh_sel ); ?></option>
                                                <?php endif; ?>
                                            </select>
                                        </td>
                                    </tr>
                                </table>
                            </div>
                            <?php if ( $sb_wh && ! is_wp_error( $sb_cats ) && $sb_cats ) : ?>
                            <div class="swi-card">
                                <p style="margin:0 0 12px;font-weight:600;font-size:12.5px;">Kategooria → ladu</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Toote enda ladu (Toote andmed → Inventory → „SimplBooksi ladu“) on eelisjärjekorras, seejärel kategooria (ka ülemkategooria), siis ülal valitud ladu.</p>
                                <table class="widefat">
                                    <thead><tr><th>Kategooria</th><th>Ladu</th></tr></thead>
                                    <tbody>
                                    <?php foreach ( $sb_cats as $cat ) : $cw = (string) ( $sb_cwm[ $cat->term_id ] ?? '' ); ?>
                                        <tr><td><?php echo esc_html( $cat->parent ? '— ' . $cat->name : $cat->name ); ?></td>
                                            <td><select name="swi_sb_category_warehouse_map[<?php echo (int) $cat->term_id; ?>]" style="width:100%;">
                                                <option value="">— vaikeladu —</option>
                                                <?php foreach ( $sb_wh as $wid => $wname ) : ?><option value="<?php echo esc_attr( $wid ); ?>" <?php selected( $cw, (string) $wid ); ?>><?php echo esc_html( $wname ); ?></option><?php endforeach; ?>
                                            </select></td></tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <?php endif; ?>
                            <div class="swi-card">
                                <?php $this->render_toggle( 'swi_sb_new_inventory', 'Uued artiklid laoartiklitena', get_option( 'swi_sb_new_inventory' ) === 'yes' ); ?>
                                <p style="margin:0;font-size:12px;color:#6b7280;">Kui SimplBooksis artiklit (toote SKU) veel pole, luuakse see laoarvestusega („Manage stock“) tootele <strong>laoartiklina</strong> valitud lattu; muud tooted, transport ja tasud teenusena. Vajab valitud ladu. ⚠ SimplBooks ei luba kasutusel oleva artikli tüüpi hiljem muuta — lülita sisse enne esimesi arveid.</p>
                            </div>
                            <div class="swi-card">
                                <?php $this->render_toggle( 'swi_sb_stock_sync', 'Laoseisu sünkroonimine SimplBooksist', get_option( 'swi_sb_stock_sync' ) === 'yes' ); ?>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Iga tunni järel uuendatakse laoarvestusega („Manage stock“) toodete laoseis valitud lao järgi. Toote SKU = SimplBooksi artikli kood; ainult SimplBooksi laoartiklid. Negatiivne laoseis → 0.</p>
                                <p style="margin:0;">
                                    <button type="button" id="swi-sb-sync-stock" class="button button-secondary">Sünkroniseeri laoseis kohe</button>
                                    <span id="swi-sb-stock-spinner" style="display:none;margin-left:8px;font-size:12px;color:#666;">Laen...</span>
                                    <?php if ( $sb_last ) : ?><span style="margin-left:8px;font-size:12px;color:#6b7280;">Viimati: <?php echo esc_html( $sb_last ); ?></span><?php endif; ?>
                                </p>
                            </div>
                        </div>

                        <!-- ── Tööriistad ── -->
                        <div class="swi-panel" id="swi-panel-sb-tools">
                            <div class="swi-section-title">Simplebooks – Tööriistad</div>
                            <div class="swi-section-desc">Sünkroniseerimise kontroll, käsitsi saatmine, arve eelvaade ja saatmise ajalugu.</div>
                            <div class="swi-card">
                                <p style="margin:0 0 6px;font-weight:600;font-size:12.5px;">Kontrolli sünkroniseerimist</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Võrdleb WooCommerce'i tellimusi SimplBooksi tegelike arvetega — leiab ka arved, mis on märgitud saadetuks, aga SimplBooksis puuduvad. Puuduvaid saad siit ükshaaval või kõik korraga saata.</p>
                                <button type="button" id="swi-sb-sync-btn" class="button button-secondary">Kontrolli sünkroniseerimist</button>
                                <span id="swi-sb-sync-spinner" style="display:none;margin-left:10px;">Laen...</span>
                                <div id="swi-sb-sync-result" style="margin-top:16px;"></div>
                            </div>


                            <div class="swi-card">
                                <p style="margin:0 0 8px;font-weight:600;font-size:12.5px;">Käsitsi saatmine</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Saada tellimus Simplebooks'i, olenemata kas see on juba saadetud.</p>
                                <input type="number" id="swi-sb-manual-id" placeholder="Tellimuse ID (nt 42)" style="width:180px;margin-right:8px;">
                                <button type="button" id="swi-sb-manual-btn" class="button button-secondary">Saada Simplebooks'i</button>
                                <span id="swi-sb-manual-result" style="margin-left:10px;font-size:12px;"></span>
                            </div>

                            <div class="swi-card">
                                <p style="margin:0 0 8px;font-weight:600;font-size:12.5px;">Arve eelvaade</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Kuva mis andmed Simplebooks'i lähevad enne päris saatmist.</p>
                                <input type="number" id="swi-sb-preview-id" placeholder="Tellimuse ID (nt 42)" style="width:180px;margin-right:8px;">
                                <button type="button" id="swi-sb-preview-btn" class="button button-secondary">Näita JSON</button>
                                <pre id="swi-sb-preview-result" style="display:none;margin-top:12px;background:#f3f4f6;padding:12px;border-radius:4px;font-size:11px;overflow:auto;max-height:400px;"></pre>
                            </div>
                        <!-- ── Saatmise ajalugu ── -->
                        <?php $sb_history = (array) get_option('swi_sb_send_history', []); ?>
                            <div class="swi-card">
                                <p style="margin:0 0 6px;font-weight:600;font-size:12.5px;">Saatmise ajalugu</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Viimased 50 Simplebooksi saatmiskatset.</p>
                                <?php if (empty($sb_history)) : ?>
                                <p style="color:#9ca3af;font-size:12.5px;margin:0;">Saatmisi pole veel toimunud.</p>
                                <?php else : ?>
                                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
                                    <button type="button" id="swi-sb-clear-history-btn" class="button button-small" style="color:#b32d2e;">Tühista ajalugu</button>
                                    <span style="font-size:12px;color:#6b7280;"><?php echo count($sb_history); ?> kirjet</span>
                                </div>
                                <table class="widefat striped" id="swi-sb-history-table">
                                    <thead><tr>
                                        <th>Aeg</th><th>Tellimus</th><th>Staatus</th><th>Sõnum</th>
                                    </tr></thead>
                                    <tbody>
                                    <?php foreach ($sb_history as $i => $entry) :
                                        $es = $entry['status'] ?? '';
                                        $col = $es === 'ok' ? '#14532d' : '#991b1b';
                                        $bg  = $es === 'ok' ? '#dcfce7' : '#fee2e2';
                                    ?>
                                    <tr data-row="<?php echo $i; ?>">
                                        <td style="font-size:12px;"><?php echo esc_html($entry['time'] ?? ''); ?></td>
                                        <td><a href="<?php $ho = wc_get_order( intval( $entry['order_id'] ?? 0 ) ); echo esc_url( $ho ? $ho->get_edit_order_url() : '#' ); ?>" target="_blank">#<?php echo intval($entry['order_id']??0); ?></a></td>
                                        <td><span style="padding:2px 8px;border-radius:10px;font-size:11px;background:<?php echo $bg; ?>;color:<?php echo $col; ?>;"><?php echo esc_html($es); ?></span></td>
                                        <td style="font-size:12px;"><?php echo esc_html($entry['message'] ?? ''); ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                                <div id="swi-sb-history-pagination" style="display:flex;align-items:center;gap:4px;margin-top:12px;flex-wrap:wrap;"></div>
                                <script>
                                (function(){
                                    var PER=10, rows=document.querySelectorAll('#swi-sb-history-table tbody tr'), total=rows.length, pages=Math.ceil(total/PER), cur=1;
                                    if(pages<=1) return;
                                    function showPage(p){cur=p;rows.forEach(function(tr,i){tr.style.display=(i>=(p-1)*PER&&i<p*PER)?'':'none';});renderPager();}
                                    function renderPager(){var nav=document.getElementById('swi-sb-history-pagination');nav.innerHTML='';for(var i=1;i<=pages;i++){var btn=document.createElement('button');btn.type='button';btn.textContent=i;btn.style.cssText='min-width:32px;padding:3px 8px;border-radius:4px;border:1px solid #d1d5db;cursor:pointer;font-size:12px;'+(i===cur?'background:#2563eb;color:#fff;border-color:#2563eb;':'background:#fff;color:#374151;');(function(pg){btn.addEventListener('click',function(){showPage(pg);});})(i);nav.appendChild(btn);}}
                                    showPage(1);
                                })();
                                </script>
                                <?php endif; ?>
                            </div>
                        </div>

                    </div>
                </div>

                <!-- ══ TAB: SMART ACCOUNTS ══ -->
                <div class="swi-tabview" id="swi-tab-smartaccounts">
                    <nav class="swi-sidebar">
                        <div class="swi-sidebar-label">Smart Accounts</div>
                        <?php
                        // Sama järjekord mis Merit Aktival (Objektid = Meriti Osakonnad)
                        $sa_nav = [
                            ['key'=>'sa-general',   'icon'=>'⚙',  'label'=>'Üldseaded'],
                            ['key'=>'sa-countries', 'icon'=>'🌍', 'label'=>'Riigid'],
                            ['key'=>'sa-payments',  'icon'=>'💳', 'label'=>'Maksed'],
                            ['key'=>'sa-shipping',  'icon'=>'🚚', 'label'=>'Tarne'],
                            ['key'=>'sa-objects',   'icon'=>'🏢', 'label'=>'Objektid'],
                            ['key'=>'sa-stock',     'icon'=>'📦', 'label'=>'Laod'],
                            ['key'=>'sa-tools',     'icon'=>'🔧', 'label'=>'Tööriistad'],
                        ];
                        foreach ($sa_nav as $i => $item) : ?>
                        <div class="swi-nav-item <?php echo $i===0?'active':''; ?>" data-panel="<?php echo esc_attr($item['key']); ?>" onclick="swiPanel('<?php echo esc_js($item['key']); ?>', this, 'smartaccounts')">
                            <span class="swi-nav-icon"><?php echo $item['icon']; ?></span> <?php echo esc_html($item['label']); ?>
                        </div>
                        <?php endforeach; ?>
                    </nav>
                    <div class="swi-content">

                        <!-- ÜLDSEADED -->
                        <div class="swi-panel active" id="swi-panel-sa-general">
                            <?php if ( isset($_GET['settings-updated']) ) : ?>
                            <div class="swi-alert ok">✓ <div><strong>Seaded on salvestatud.</strong></div></div>
                            <?php endif; ?>
                            <?php if ($this->proxy_error) : ?>
                            <div class="swi-alert err">⚠ <div><strong>Vaheserver ei ole kättesaadav.</strong><br><?php echo esc_html($this->proxy_error); ?></div></div>
                            <?php endif; ?>
                            <div class="swi-section-title">Smart Accounts – Üldseaded</div>
                            <div class="swi-section-desc">Litsents, saatmise staatus, arve eesliide ja maksetähtaeg. Smart Accountsi API võtmed sisestatakse rakenduses: <em>Minu litsentsid → Seadista → Smart Accounts</em>.</div>
                            <div class="swi-card">
                                <?php $this->render_toggle('swi_smartaccounts_enable', 'Luba Smart Accounts', $sa_on); ?>
                                <?php woocommerce_admin_fields($sa_s); ?>
                            </div>
                            <div class="swi-card">
                                <p style="margin:0 0 6px;font-weight:600;font-size:12.5px;">Ühenduse test</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Kontrollib vaheserveri kaudu ühendust Smart Accountsga (rakenduses sisestatud API võtmetega).</p>
                                <button type="button" class="button button-secondary swi-conn-test" id="swi-sa-test-btn" data-action="swi_sa_connection_test">Testi ühendust</button>
                                <span class="swi-conn-test-result" style="margin-left:12px;font-size:12.5px;"></span>
                            </div>
                            <div class="swi-alert info">ℹ <div>Smart Accountsi API võti ja salajane võti sisestatakse rakenduse litsentsi seadetes, mitte siia.</div></div>
                        </div>

                        <input type="hidden" id="swi_sa_nonce" value="<?php echo wp_create_nonce('my_nonce'); ?>">
                        <?php
                        $sa_acc  = (array) get_option( 'swi_sa_accounts_cache', [] );
                        $sa_obj  = (array) get_option( 'swi_sa_objects_cache', [] );
                        $sa_vat  = (array) get_option( 'swi_sa_vatpcs_cache', [] );
                        $sa_sel  = function ( string $name, array $opts, string $cur, string $empty, string $style = 'width:100%;' ) {
                            $h = '<select name="' . esc_attr( $name ) . '" style="' . esc_attr( $style ) . '"><option value="">' . esc_html( $empty ) . '</option>';
                            foreach ( $opts as $v => $l ) $h .= '<option value="' . esc_attr( $v ) . '"' . selected( $cur, (string) $v, false ) . '>' . esc_html( $l ) . '</option>';
                            if ( $cur !== '' && ! isset( $opts[ $cur ] ) ) $h .= '<option value="' . esc_attr( $cur ) . '" selected>' . esc_html( $cur ) . ' (laadi nimekiri uuesti)</option>';
                            return $h . '</select>';
                        };
                        $sa_load = function ( string $what, string $label, array $list, string $unit ) {
                            return '<p style="margin:0 0 12px;"><button type="button" class="button button-secondary swi-sa-load" data-what="' . esc_attr( $what ) . '">' . esc_html( $label ) . '</button>'
                                . '<span style="margin-left:8px;color:#6b7280;font-size:12px;">' . ( $list ? count( $list ) . ' ' . esc_html( $unit ) . ' laaditud' : 'pole veel laaditud' ) . '</span></p>';
                        };
                        $sa_cats = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false ] );
                        ?>

                        <!-- RIIGID -->
                        <div class="swi-panel" id="swi-panel-sa-countries">
                            <div class="swi-section-title">Smart Accounts – Riigid</div>
                            <div class="swi-section-desc">Riigi tellimustele kindel Smart Accountsi KM kood (nt OSS müük). Kaardistamata riikidel valitakse KM kood määra järgi automaatselt.</div>
                            <div class="swi-card">
                                <?php echo $sa_load( 'vatpcs', 'Lae Smart Accountsi KM koodid', $sa_vat, 'koodi' ); ?>
                                <table class="widefat"><thead><tr><th style="width:45%">Riik</th><th>KM kood</th></tr></thead><tbody>
                                <?php
                                $sa_cvm  = (array) get_option( 'swi_sa_country_vat_map', [] );
                                $sa_cc   = function_exists( 'WC' ) ? WC()->countries->get_countries() : [];
                                $sa_rows = [];
                                foreach ( $sa_cvm as $cc => $vt ) $sa_rows[] = [ (string) $cc, (string) $vt ];
                                $sa_rows[] = [ '', '' ]; $sa_rows[] = [ '', '' ];
                                foreach ( $sa_rows as [ $cc, $vt ] ) : ?>
                                    <tr><td><?php echo $sa_sel( 'swi_sa_cvm_cc[]', $sa_cc, $cc, '— vali riik —' ); ?></td>
                                        <td><?php echo $sa_sel( 'swi_sa_cvm_vt[]', $sa_vat, $vt, '— automaatne —' ); ?></td></tr>
                                <?php endforeach; ?>
                                </tbody></table>
                                <p style="margin:8px 0 0;font-size:12px;color:#6b7280;">Uue riigi lisamiseks täida tühi rida ja salvesta. Rea eemaldamiseks vali „— automaatne —“.</p>
                            </div>
                        </div>

                        <!-- MAKSED -->
                        <div class="swi-panel" id="swi-panel-sa-payments">
                            <div class="swi-section-title">Smart Accounts – Maksed</div>
                            <div class="swi-section-desc">Makstud tellimuse arvele registreeritakse Smart Accountsis kohe ka laekumine — makseviisi järgi valitud pangakontole või kassasse.</div>
                            <div class="swi-card">
                                <?php echo $sa_load( 'accounts', 'Lae Smart Accountsi pangakontod ja kassad', $sa_acc, 'kontot' ); ?>
                                <table class="widefat" style="margin:0 0 16px;"><thead><tr><th>WooCommerce makseviis</th><th>Smart Accountsi konto</th></tr></thead><tbody>
                                <?php
                                $sa_pm  = (array) get_option( 'swi_sa_payment_map', [] );
                                $sa_gws = ( function_exists( 'WC' ) && WC()->payment_gateways() ) ? WC()->payment_gateways()->payment_gateways() : [];
                                foreach ( $sa_gws as $gw_id => $gw ) : ?>
                                    <tr><td><?php echo esc_html( $gw->get_title() ?: $gw_id ); ?><br><code style="opacity:.55;font-size:.85em"><?php echo esc_html( $gw_id ); ?></code></td>
                                        <td><?php echo $sa_sel( 'swi_sa_payment_map[' . $gw_id . ']', $sa_acc, (string) ( $sa_pm[ $gw_id ] ?? '' ), '— ära registreeri laekumist —' ); ?></td></tr>
                                <?php endforeach; ?>
                                </tbody></table>
                                <table class="form-table"><tr><th>„Märgi makstuks“ konto</th><td>
                                    <?php echo $sa_sel( 'swi_sa_payment_account', $sa_acc, (string) get_option( 'swi_sa_payment_account', '' ), '— vali konto —', 'min-width:300px;' ); ?>
                                    <p class="description">Tellimuse kasti nupp „Märgi makstuks“ kasutab seda kontot, kui makseviis pole ülal seotud.</p></td></tr></table>
                            </div>
                            <div class="swi-alert info">ℹ <div>Laekumine luuakse ainult tellimusele, millel on WooCommerce'is makse kuupäev (makstud). Sisse nõudmisega ja ülekandega tellimused jäävad tasumata, kuni märgid need käsitsi makstuks.</div></div>
                        </div>

                        <!-- TARNE -->
                        <div class="swi-panel" id="swi-panel-sa-shipping">
                            <div class="swi-section-title">Smart Accounts – Tarne</div>
                            <div class="swi-section-desc">Igale tarneviisile oma Smart Accountsi artikkel (teenus). Tühi = TRANSPORT.</div>
                            <div class="swi-card">
                                <table class="widefat"><thead><tr><th>Tsoon</th><th>Tarneviis</th><th>Artikli kood</th></tr></thead><tbody>
                                <?php
                                $sa_sm = (array) get_option( 'swi_sa_shipping_map', [] );
                                if ( class_exists( 'WC_Shipping_Zones' ) ) :
                                    $sa_zones   = WC_Shipping_Zones::get_zones();
                                    $sa_zones[] = [ 'zone_name' => 'Ülejäänud maailm', 'shipping_methods' => ( new WC_Shipping_Zone( 0 ) )->get_shipping_methods() ];
                                    foreach ( $sa_zones as $z ) : foreach ( (array) $z['shipping_methods'] as $m ) : $k = $m->id . ':' . $m->instance_id; ?>
                                    <tr><td><?php echo esc_html( $z['zone_name'] ); ?></td>
                                        <td><?php echo esc_html( $m->get_title() ?: $m->id ); ?><br><code style="opacity:.55;font-size:.85em"><?php echo esc_html( $k ); ?></code></td>
                                        <td><input type="text" name="swi_sa_shipping_map[<?php echo esc_attr( $k ); ?>]" value="<?php echo esc_attr( $sa_sm[ $k ] ?? '' ); ?>" placeholder="TRANSPORT"></td></tr>
                                <?php endforeach; endforeach; endif; ?>
                                </tbody></table>
                                <p style="margin:8px 0 0;font-size:12px;color:#6b7280;">Puuduv artikkel luuakse Smart Accountsis automaatselt teenusena.</p>
                            </div>
                        </div>

                        <!-- OBJEKTID -->
                        <div class="swi-panel" id="swi-panel-sa-objects">
                            <div class="swi-section-title">Smart Accounts – Objektid</div>
                            <div class="swi-section-desc">Arve ja arveread seotakse Smart Accountsi objektiga (kulukoht, projekt) — sama mis Meriti osakond.</div>
                            <div class="swi-card">
                                <?php echo $sa_load( 'objects', 'Lae Smart Accountsi objektid', $sa_obj, 'objekti' ); ?>
                                <table class="form-table"><tr><th>Vaikimisi objekt</th><td><?php echo $sa_sel( 'swi_sa_object_default', $sa_obj, (string) get_option( 'swi_sa_object_default', '' ), '— objekti pole —', 'min-width:300px;' ); ?></td></tr></table>
                                <?php if ( ! is_wp_error( $sa_cats ) && $sa_cats ) : $sa_com = (array) get_option( 'swi_sa_category_object_map', [] ); ?>
                                <table class="widefat" style="margin-top:12px;"><thead><tr><th>Tootekategooria</th><th>Objekt</th></tr></thead><tbody>
                                <?php foreach ( $sa_cats as $cat ) : ?>
                                    <tr><td><?php echo esc_html( $cat->parent ? '— ' . $cat->name : $cat->name ); ?></td>
                                        <td><?php echo $sa_sel( 'swi_sa_category_object_map[' . (int) $cat->term_id . ']', $sa_obj, (string) ( $sa_com[ $cat->term_id ] ?? '' ), '— vaikimisi —' ); ?></td></tr>
                                <?php endforeach; ?>
                                </tbody></table>
                                <p style="margin:8px 0 0;font-size:12px;color:#6b7280;">Alamkategooria pärib ülemkategooria objekti.</p>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- LAOD -->
                        <div class="swi-panel" id="swi-panel-sa-stock">
                            <div class="swi-section-title">Smart Accounts – Laod</div>
                            <div class="swi-section-desc">Laoseis tuleb Smart Accountsist (toote SKU = artikli kood, ainult laoartiklid).</div>
                            <div class="swi-card">
                                <?php $this->render_toggle( 'swi_sa_stock_sync', 'Laoseisu sünkroonimine Smart Accountsist', get_option( 'swi_sa_stock_sync' ) === 'yes' ); ?>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Kord tunnis uuendatakse laoarvestusega („Manage stock“) toodete laoseis. Negatiivne laoseis → 0.</p>
                                <p style="margin:0;"><button type="button" id="swi-sa-sync-stock" class="button button-secondary">Sünkroniseeri laoseis kohe</button>
                                <?php $sa_last = get_option( 'swi_sa_stock_last_sync' ); if ( $sa_last ) : ?><span style="margin-left:8px;font-size:12px;color:#6b7280;">Viimati: <?php echo esc_html( $sa_last ); ?></span><?php endif; ?></p>
                            </div>
                        </div>

                        <!-- TÖÖRIISTAD -->
                        <div class="swi-panel" id="swi-panel-sa-tools">
                            <div class="swi-section-title">Smart Accounts – Tööriistad</div>
                            <div class="swi-section-desc">Sünkroniseerimise kontroll, käsitsi saatmine, eelvaade ja saatmise ajalugu.</div>
                            <div class="swi-card" style="margin-bottom:20px;">
                                <p style="margin:0 0 6px;font-weight:600;font-size:12.5px;">Kontrolli sünkroniseerimist</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Võrdleb WooCommerce'i tellimusi Smart Accountsi tegelike arvetega. Puuduvaid saad siit saata.</p>
                                <button type="button" class="button button-primary" id="swi-sa-sync-btn">
                                    Kontrolli sünkroniseerimist
                                </button>
                                <span id="swi-sa-sync-spinner" style="display:none;margin-left:10px;">⏳ Kontrollin...</span>
                                <div id="swi-sa-sync-result" style="margin-top:16px;"></div>
                            </div>
                            <script>
                            document.addEventListener('DOMContentLoaded', function() {
                                var saBtn = document.getElementById('swi-sa-sync-btn');
                                if (!saBtn) return;
                                saBtn.addEventListener('click', function() {
                                    var spinner = document.getElementById('swi-sa-sync-spinner');
                                    var result  = document.getElementById('swi-sa-sync-result');
                                    saBtn.disabled = true;
                                    spinner.style.display = 'inline';
                                    result.innerHTML = '';
                                    jQuery.post(ajaxurl, {
                                        action: 'swi_sa_sync_check',
                                        security: jQuery('#swi_sa_nonce').val()
                                    }, function(r) {
                                        saBtn.disabled = false;
                                        spinner.style.display = 'none';
                                        if (!r.success) {
                                            result.innerHTML = '<div class="swi-alert err">⚠ <div>' + (r.data.error||'Viga') + '</div></div>';
                                            return;
                                        }
                                        var rows = r.data.rows || [];
                                        var missing = r.data.missing_count || 0;
                                        var td = 'style="padding:5px 10px;border-bottom:1px solid #f3f4f6;"';
                                        var th = 'style="text-align:left;padding:5px 10px;border-bottom:1px solid #e5e7eb;"';
                                        var html = '<div style="overflow-x:auto;margin-top:10px;"><table class="swi-table" style="width:100%;border-collapse:collapse;font-size:13px;">';
                                        html += '<thead><tr><th '+th+'>WC tellimus</th><th '+th+'>SA arvenr</th><th '+th+'>Summa</th><th '+th+'>Saadetud</th><th '+th+'>Staatus</th><th></th></tr></thead><tbody>';
                                        rows.forEach(function(row) {
                                            var sent = row.in_sa;
                                            var statusColor = sent ? '#16a34a' : '#dc2626';
                                            var statusText  = sent ? '✓ saadetud' : '— puudub';
                                            html += '<tr>';
                                            html += '<td '+td+'>' + row.inv_no + '</td>';
                                            html += '<td '+td+'>' + (row.sa_inv_no || '—') + '</td>';
                                            html += '<td '+td+'>' + row.total_html + '</td>';
                                            html += '<td '+td+'>' + (row.meta_sent||'—') + '</td>';
                                            html += '<td '+td+'><span style="color:'+statusColor+';font-weight:600;">'+statusText+'</span></td>';
                                            html += '<td '+td+'>';
                                            if (!sent) {
                                                html += '<button class="button button-small swi-sa-resend-btn" data-id="' + row.order_id + '">Saada</button>';
                                            } else {
                                                html += '<button class="button button-small swi-sa-unmark-btn" data-id="' + row.order_id + '" style="color:#dc2626;">Tühista</button>';
                                            }
                                            html += '<span id="swi-sa-resend-result-' + row.order_id + '" style="margin-left:6px;font-size:11.5px;"></span>';
                                            html += '</td>';
                                            html += '</tr>';
                                        });
                                        html += '</tbody></table></div>';
                                        if (missing > 0) html = '<div class="swi-alert err">⚠ <div>' + missing + ' arvet puudub <button type="button" class="button button-small" id="swi-sa-send-missing" style="margin-left:8px;">Saada kõik puuduvad</button></div></div>' + html;
                                        else html = '<div class="swi-alert ok">✓ <div>Kõik arved on sünkroniseeritud.</div></div>' + html;
                                        result.innerHTML = html;
                                        var sendAll = document.getElementById('swi-sa-send-missing');
                                        if (sendAll) sendAll.addEventListener('click', function() {
                                            // Ükshaaval, 1,1 s vahega (Smart Accountsi limiit 60 päringut/min)
                                            var q = Array.prototype.slice.call(document.querySelectorAll('.swi-sa-resend-btn:not(:disabled)'));
                                            sendAll.disabled = true;
                                            (function next() { var b = q.shift(); if (!b) { sendAll.textContent = 'Valmis'; return; } b.click(); setTimeout(next, 1100); })();
                                        });
                                        document.querySelectorAll('.swi-sa-resend-btn').forEach(function(btn) {
                                            btn.addEventListener('click', function() {
                                                var id = btn.dataset.id;
                                                btn.disabled = true; btn.textContent = '...';
                                                jQuery.post(ajaxurl, {action: 'swi_sa_sync_resend', security: jQuery('#swi_sa_nonce').val(), order_id: id}, function(r) {
                                                    btn.disabled = false;
                                                    var res = document.getElementById('swi-sa-resend-result-' + id);
                                                    if (r.success) { btn.textContent = 'Saadetud'; res.innerHTML = '<span style="color:#16a34a">✓</span>'; }
                                                    else { btn.textContent = 'Uuesti'; res.innerHTML = '<span style="color:#dc2626">✗ ' + ((r.data&&r.data.error)||'Viga') + '</span>'; }
                                                });
                                            });
                                        });
                                        document.querySelectorAll('.swi-sa-unmark-btn').forEach(function(btn) {
                                            btn.addEventListener('click', function() {
                                                var id = btn.dataset.id;
                                                btn.disabled = true; btn.textContent = '...';
                                                jQuery.post(ajaxurl, {action: 'swi_sa_reset_single', security: jQuery('#swi_sa_nonce').val(), order_id: id}, function(r) {
                                                    var res = document.getElementById('swi-sa-resend-result-' + id);
                                                    if (r.success) {
                                                        btn.textContent = 'Saada';
                                                        btn.classList.remove('swi-sa-unmark-btn');
                                                        btn.classList.add('swi-sa-resend-btn');
                                                        btn.style.color = '';
                                                        btn.disabled = false;
                                                        res.innerHTML = '<span style="color:#6b7280;font-size:11px;">märgitud puuduvaks</span>';
                                                        btn.addEventListener('click', arguments.callee);
                                                    } else {
                                                        btn.disabled = false; btn.textContent = 'Tühista';
                                                        res.innerHTML = '<span style="color:#dc2626">✗ Viga</span>';
                                                    }
                                                });
                                            });
                                        });
                                    }).fail(function() {
                                        saBtn.disabled = false;
                                        spinner.style.display = 'none';
                                        result.innerHTML = '<div class="swi-alert err">⚠ <div>AJAX päring ebaõnnestus.</div></div>';
                                    });
                                });
                            });
                            </script>

                            <div class="swi-card" style="margin-bottom:20px;">
                                <h3 style="margin:0 0 8px;font-size:14px;">Tühista saatmise märgid</h3>
                                <p style="margin:0 0 12px;color:#6b7280;font-size:13px;">Eemaldab kõigilt tellimustelt Smart Accountsi saatmise märke — kasulik, kui kustutasid arved Smart Accountsis ja soovid need uuesti saata.</p>
                                <button type="button" class="button" id="swi-sa-reset-btn" onclick="if(!confirm('Kustutad kõik saatmise märgid. Jätka?')) return; this.disabled=true; jQuery.post(ajaxurl, {action:'swi_sa_reset_sent', security:document.getElementById('swi_sa_nonce').value}, function(r){ document.getElementById('swi-sa-reset-btn').disabled=false; document.getElementById('swi-sa-reset-result').innerHTML = r.success ? '<span style=color:#16a34a>✓ '+r.data.message+'</span>' : '<span style=color:#dc2626>✗ Viga</span>'; });">
                                    Tühista kõik saatmise märgid
                                </button>
                                <span id="swi-sa-reset-result" style="margin-left:10px;font-size:13px;"></span>
                            </div>

                            <div class="swi-card" style="margin-bottom:20px;">
                                <h3 style="margin:0 0 8px;font-size:14px;">Käsitsi saatmine</h3>
                                <p style="margin:0 0 12px;color:#6b7280;font-size:13px;">Saada üks konkreetne tellimus tellimuse ID järgi.</p>
                                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                                    <input type="number" id="swi-sa-manual-id" placeholder="Tellimuse ID" style="width:150px;" class="regular-text">
                                    <button type="button" class="button" id="swi-sa-manual-btn">Saada</button>
                                    <button type="button" class="button" id="swi-sa-preview-btn">Eelvaade (JSON)</button>
                                </div>
                                <div id="swi-sa-manual-result" style="margin-top:10px;font-size:13px;"></div>
                                <pre id="swi-sa-preview-result" style="display:none;margin-top:10px;background:#f9fafb;border:1px solid #e5e7eb;padding:10px;border-radius:4px;font-size:11px;overflow:auto;max-height:300px;"></pre>
                            </div>

                            <script>
                            document.addEventListener('DOMContentLoaded', function() {
                                // Manual send
                                var saManBtn = document.getElementById('swi-sa-manual-btn');
                                var saPrvBtn = document.getElementById('swi-sa-preview-btn');
                                function saSendManual(preview) {
                                    var id = document.getElementById('swi-sa-manual-id').value;
                                    if (!id) { alert('Sisesta tellimuse ID'); return; }
                                    var result = document.getElementById('swi-sa-manual-result');
                                    var pre    = document.getElementById('swi-sa-preview-result');
                                    result.innerHTML = '⏳ Saadan...';
                                    pre.style.display = 'none';
                                    var data = {action:'swi_sa_manual_send', security:document.getElementById('swi_sa_nonce').value, order_id:id};
                                    if (preview) data.preview_only = 1;
                                    jQuery.post(ajaxurl, data, function(r) {
                                        if (preview && r.success) {
                                            result.innerHTML = '';
                                            pre.textContent = JSON.stringify(r.data.payload, null, 2);
                                            pre.style.display = 'block';
                                        } else if (r.success) {
                                            result.innerHTML = '<span style="color:#16a34a">✓ ' + r.data.message + '</span>';
                                        } else {
                                            result.innerHTML = '<span style="color:#dc2626">⚠ ' + ((r.data&&r.data.error)||'Viga') + '</span>';
                                        }
                                    });
                                }
                                if (saManBtn) saManBtn.addEventListener('click', function() { saSendManual(false); });
                                if (saPrvBtn) saPrvBtn.addEventListener('click', function() { saSendManual(true); });
                            });
                            </script>
                            <div class="swi-card" style="margin-top:20px;">
                                <p style="margin:0 0 6px;font-weight:600;font-size:12.5px;">Saatmise ajalugu</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Viimased 50 Smart Accountsi saatmiskatset (uusim üleval).</p>
                                <?php
                                $sa_hist = get_option('swi_sa_send_history', []);
                                if (empty($sa_hist)) : ?>
                                <p style="color:#6b7280;margin:0;">Ühtegi saatmiskatset veel pole.</p>
                                <?php else : ?>
                                <div style="overflow-x:auto;">
                                <table class="swi-table" style="width:100%;border-collapse:collapse;font-size:13px;">
                                    <thead><tr>
                                        <th style="text-align:left;padding:6px 10px;border-bottom:1px solid #e5e7eb;">Aeg</th>
                                        <th style="text-align:left;padding:6px 10px;border-bottom:1px solid #e5e7eb;">Order</th>
                                        <th style="text-align:left;padding:6px 10px;border-bottom:1px solid #e5e7eb;">Staatus</th>
                                        <th style="text-align:left;padding:6px 10px;border-bottom:1px solid #e5e7eb;">Teade</th>
                                    </tr></thead>
                                    <tbody id="swi-sa-history-tbody">
                                    <?php
                                    $sa_page     = 1;
                                    $sa_per_page = 10;
                                    $sa_pages    = ceil(count($sa_hist) / $sa_per_page);
                                    $sa_slice    = array_slice($sa_hist, 0, $sa_per_page);
                                    foreach ($sa_slice as $row) :
                                        $ok = ($row['status'] === 'ok');
                                    ?>
                                    <tr>
                                        <td style="padding:5px 10px;border-bottom:1px solid #f3f4f6;"><?php echo esc_html($row['time']); ?></td>
                                        <td style="padding:5px 10px;border-bottom:1px solid #f3f4f6;">#<?php echo esc_html($row['order_id']); ?></td>
                                        <td style="padding:5px 10px;border-bottom:1px solid #f3f4f6;">
                                            <span style="color:<?php echo $ok ? '#16a34a' : '#dc2626'; ?>;font-weight:600;">
                                                <?php echo $ok ? '✓ OK' : '✗ Viga'; ?>
                                            </span>
                                        </td>
                                        <td style="padding:5px 10px;border-bottom:1px solid #f3f4f6;"><?php echo esc_html($row['message']); ?></td>
                                    </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                                </div>
                                <?php if ($sa_pages > 1) : ?>
                                <div style="margin-top:12px;display:flex;gap:8px;align-items:center;">
                                    <button type="button" class="button" id="swi-sa-hist-prev" disabled onclick="swiSaHistPage(-1)">‹ Eelmine</button>
                                    <span id="swi-sa-hist-page">1 / <?php echo $sa_pages; ?></span>
                                    <button type="button" class="button" id="swi-sa-hist-next" onclick="swiSaHistPage(1)">Järgmine ›</button>
                                </div>
                                <script>
                                var swiSaHist = <?php echo json_encode($sa_hist); ?>;
                                var swiSaHistCur = 1, swiSaHistPer = 10;
                                var swiSaHistPages = <?php echo $sa_pages; ?>;
                                function swiSaHistPage(dir) {
                                    swiSaHistCur = Math.max(1, Math.min(swiSaHistPages, swiSaHistCur + dir));
                                    var slice = swiSaHist.slice((swiSaHistCur-1)*swiSaHistPer, swiSaHistCur*swiSaHistPer);
                                    var tbody = document.getElementById('swi-sa-history-tbody');
                                    tbody.innerHTML = slice.map(function(r){
                                        var ok = r.status === 'ok';
                                        return '<tr><td style="padding:5px 10px;border-bottom:1px solid #f3f4f6;">' + r.time +
                                            '</td><td style="padding:5px 10px;border-bottom:1px solid #f3f4f6;">#' + r.order_id +
                                            '</td><td style="padding:5px 10px;border-bottom:1px solid #f3f4f6;"><span style="color:' + (ok?'#16a34a':'#dc2626') + ';font-weight:600;">' + (ok?'✓ OK':'✗ Viga') + '</span>' +
                                            '</td><td style="padding:5px 10px;border-bottom:1px solid #f3f4f6;">' + r.message + '</td></tr>';
                                    }).join('');
                                    document.getElementById('swi-sa-hist-page').textContent = swiSaHistCur + ' / ' + swiSaHistPages;
                                    document.getElementById('swi-sa-hist-prev').disabled = swiSaHistCur <= 1;
                                    document.getElementById('swi-sa-hist-next').disabled = swiSaHistCur >= swiSaHistPages;
                                }
                                </script>
                                <?php endif; ?>
                                <div style="margin-top:14px;text-align:right;">
                                    <button type="button" class="button" id="swi-sa-clear-hist-btn"
                                        onclick="if(confirm('Kustuta kogu ajalugu?')) jQuery.post(ajaxurl, {action:'swi_sa_clear_history', security: jQuery('#swi_sa_nonce').val()}, function(r){ if(r.success) { document.getElementById('swi-sa-history-tbody').innerHTML='<tr><td colspan=4 style=padding:10px;color:#6b7280;>Ajalugu kustutatud.</td></tr>'; } });">
                                        Kustuta ajalugu
                                    </button>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>

                    </div>
                </div>

                <!-- ══ TAB: ERPLY ══ -->
                <div class="swi-tabview" id="swi-tab-erply">
                    <nav class="swi-sidebar">
                        <div class="swi-sidebar-label">Erply</div>
                        <?php
                        // Sama järjekord mis Merit Aktival
                        $er_nav = [
                            ['key'=>'erply-general',   'icon'=>'⚙',  'label'=>'Üldseaded'],
                            ['key'=>'erply-countries', 'icon'=>'🌍', 'label'=>'Riigid'],
                            ['key'=>'erply-payments',  'icon'=>'💳', 'label'=>'Maksed'],
                            ['key'=>'erply-shipping',  'icon'=>'🚚', 'label'=>'Tarne'],
                            ['key'=>'erply-projects',  'icon'=>'🏢', 'label'=>'Projektid'],
                            ['key'=>'erply-stock',     'icon'=>'📦', 'label'=>'Laod'],
                            ['key'=>'erply-tools',    'icon'=>'🔧', 'label'=>'Tööriistad'],
                        ];
                        foreach ($er_nav as $i => $item) : ?>
                        <div class="swi-nav-item <?php echo $i===0?'active':''; ?>" data-panel="<?php echo esc_attr($item['key']); ?>" onclick="swiPanel('<?php echo esc_js($item['key']); ?>', this, 'erply')">
                            <span class="swi-nav-icon"><?php echo $item['icon']; ?></span> <?php echo esc_html($item['label']); ?>
                        </div>
                        <?php endforeach; ?>
                    </nav>
                    <div class="swi-content">
                        <input type="hidden" id="swi_erply_nonce" value="<?php echo wp_create_nonce('my_nonce'); ?>">
                        <?php
                        $er_types = (array) get_option( 'swi_erply_payment_types_cache', [] );
                        // Välja lülitatud moodul: nupud ei tööta (käsitlejad pole laetud) — näita seda selgelt
                        $er_off   = $erply_on ? '' : ' disabled title="Lülita Erply sisse ja salvesta"';
                        $er_hint  = $erply_on ? '' : '<span style="margin-left:8px;font-size:12px;color:#b45309;">Lülita Erply sisse ja salvesta.</span>';
                        $er_sel   = function ( string $name, array $opts, string $cur, string $empty, string $style = 'width:100%;' ) {
                            $h = '<select name="' . esc_attr( $name ) . '" style="' . esc_attr( $style ) . '"><option value="">' . esc_html( $empty ) . '</option>';
                            foreach ( $opts as $v => $l ) $h .= '<option value="' . esc_attr( $v ) . '"' . selected( $cur, (string) $v, false ) . '>' . esc_html( $l ) . '</option>';
                            if ( $cur !== '' && ! isset( $opts[ $cur ] ) ) $h .= '<option value="' . esc_attr( $cur ) . '" selected>#' . esc_html( $cur ) . ' (laadi nimekiri uuesti)</option>';
                            return $h . '</select>';
                        };
                        ?>

                        <!-- ÜLDSEADED -->
                        <div class="swi-panel active" id="swi-panel-erply-general">
                            <div class="swi-section-title">Erply – Üldseaded</div>
                            <div class="swi-section-desc">Litsents, saatmise staatus ja maksetähtaeg. Erply API URL, kasutajanimi ja parool sisestatakse rakenduses: <em>Minu litsentsid → Seadista → Erply</em>.</div>
                            <div class="swi-card">
                                <?php $this->render_toggle('swi_erply_enable', 'Luba Erply', $erply_on); ?>
                                <?php woocommerce_admin_fields($erply_s); ?>
                                <table class="form-table"><tr><th>Lisatekst arvele</th><td>
                                    <textarea name="swi_erply_additional_info" rows="2" style="width:100%;max-width:520px;" placeholder="nt Täname ostu eest!"><?php echo esc_textarea( (string) get_option( 'swi_erply_additional_info', '' ) ); ?></textarea>
                                    <p class="description">Lisatakse Erply arve märkustesse tellimuse numbri järele.</p></td></tr></table>
                                <?php $this->render_toggle( 'swi_erply_email_notify', 'E-mail teavitus ebaõnnestumisel', get_option( 'swi_erply_email_notify' ) === 'yes' ); ?>
                            </div>
                            <div class="swi-card">
                                <p style="margin:0 0 6px;font-weight:600;font-size:12.5px;">Ühenduse test</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Logib vaheserveri kaudu Erplysse sisse ja annab tulemuse.</p>
                                <button type="button" id="swi-erply-test-btn" class="button button-secondary"<?php echo $er_off; ?>>Testi ühendust</button><?php echo $er_hint; ?>
                                <span id="swi-erply-test-result" style="margin-left:12px;font-size:12.5px;"></span>
                            </div>
                        </div>

                        <!-- MAKSED -->
                        <div class="swi-panel" id="swi-panel-erply-payments">
                            <div class="swi-section-title">Erply – Maksed</div>
                            <div class="swi-section-desc">Makstud tellimuse arvele registreeritakse Erplys kohe ka laekumine — makseviisi järgi valitud Erply makseviisiga.</div>
                            <div class="swi-card">
                                <p style="margin:0 0 12px;"><button type="button" class="button button-secondary swi-erply-load" data-what="payment_types" id="swi-erply-load-types"<?php echo $er_off; ?>>Lae Erply makseviisid</button>
                                    <span style="margin-left:8px;color:#6b7280;font-size:12px;"><?php echo $er_types ? count( $er_types ) . ' makseviisi laaditud' : 'pole veel laaditud'; ?></span></p>
                                <table class="widefat" style="margin:0 0 16px;"><thead><tr><th>WooCommerce makseviis</th><th>Erply makseviis</th></tr></thead><tbody>
                                <?php
                                $er_pm  = (array) get_option( 'swi_erply_payment_map', [] );
                                $er_gws = ( function_exists( 'WC' ) && WC()->payment_gateways() ) ? WC()->payment_gateways()->payment_gateways() : [];
                                foreach ( $er_gws as $gw_id => $gw ) : ?>
                                    <tr><td><?php echo esc_html( $gw->get_title() ?: $gw_id ); ?><br><code style="opacity:.55;font-size:.85em"><?php echo esc_html( $gw_id ); ?></code></td>
                                        <td><?php echo $er_sel( 'swi_erply_payment_map[' . $gw_id . ']', $er_types, (string) ( $er_pm[ $gw_id ] ?? '' ), '— ära registreeri laekumist —' ); ?></td></tr>
                                <?php endforeach; ?>
                                </tbody></table>
                                <table class="form-table"><tr><th>„Märgi makstuks“ makseviis</th><td>
                                    <?php echo $er_sel( 'swi_erply_payment_type', $er_types, (string) get_option( 'swi_erply_payment_type', '' ), '— vali makseviis —', 'min-width:300px;' ); ?>
                                    <p class="description">Tellimuse kasti nupp „Märgi makstuks Erplys“ kasutab seda, kui makseviis pole ülal seotud.</p></td></tr></table>
                            </div>
                            <div class="swi-alert info">ℹ <div>Laekumine luuakse ainult tellimusele, millel on WooCommerce'is makse kuupäev (makstud). Sisse nõudmisega ja ülekandega tellimused jäävad tasumata, kuni märgid need käsitsi makstuks.</div></div>
                        </div>

                        <!-- TARNE -->
                        <div class="swi-panel" id="swi-panel-erply-shipping">
                            <div class="swi-section-title">Erply – Tarne</div>
                            <div class="swi-section-desc">Tarneviisile Erply toote kood (teenus). Tühi = transport läheb arvele tekstireana „Transport“.</div>
                            <div class="swi-card">
                                <table class="widefat"><thead><tr><th>Tsoon</th><th>Tarneviis</th><th>Erply toote kood</th></tr></thead><tbody>
                                <?php
                                $er_sm = (array) get_option( 'swi_erply_shipping_map', [] );
                                if ( class_exists( 'WC_Shipping_Zones' ) ) :
                                    $er_zones   = WC_Shipping_Zones::get_zones();
                                    $er_zones[] = [ 'zone_name' => 'Ülejäänud maailm', 'shipping_methods' => ( new WC_Shipping_Zone( 0 ) )->get_shipping_methods() ];
                                    foreach ( $er_zones as $z ) : foreach ( (array) $z['shipping_methods'] as $m ) : $k = $m->id . ':' . $m->instance_id; ?>
                                    <tr><td><?php echo esc_html( $z['zone_name'] ); ?></td>
                                        <td><?php echo esc_html( $m->get_title() ?: $m->id ); ?><br><code style="opacity:.55;font-size:.85em"><?php echo esc_html( $k ); ?></code></td>
                                        <td><input type="text" name="swi_erply_shipping_map[<?php echo esc_attr( $k ); ?>]" value="<?php echo esc_attr( $er_sm[ $k ] ?? '' ); ?>" placeholder="tekstirida"></td></tr>
                                <?php endforeach; endforeach; endif; ?>
                                </tbody></table>
                                <p style="margin:8px 0 0;font-size:12px;color:#6b7280;">Toode peab Erplys selle koodiga olemas olema; muidu läheb rida tekstireana. Tooted seotakse samamoodi: WooCommerce'i SKU = Erply toote kood.</p>
                            </div>
                        </div>

                        <?php
                        $er_vat  = (array) get_option( 'swi_erply_vatrates_cache', [] );
                        $er_proj = (array) get_option( 'swi_erply_projects_cache', [] );
                        $er_wh   = (array) get_option( 'swi_erply_warehouses_cache', [] );
                        $er_load = function ( string $what, string $label, array $list, string $unit ) use ( $er_off ) {
                            return '<p style="margin:0 0 12px;"><button type="button" class="button button-secondary swi-erply-load" data-what="' . esc_attr( $what ) . '"' . $er_off . '>' . esc_html( $label ) . '</button>'
                                . '<span style="margin-left:8px;color:#6b7280;font-size:12px;">' . ( $list ? count( $list ) . ' ' . esc_html( $unit ) . ' laaditud' : 'pole veel laaditud' ) . '</span></p>';
                        };
                        $er_cats = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false ] );
                        ?>

                        <!-- RIIGID -->
                        <div class="swi-panel" id="swi-panel-erply-countries">
                            <div class="swi-section-title">Erply – Riigid</div>
                            <div class="swi-section-desc">Riigi tellimustele kindel Erply KM määr (nt OSS müük või pöördmaks). Kaardistamata riikidel valitakse KM määr rea protsendi järgi automaatselt.</div>
                            <div class="swi-card">
                                <?php echo $er_load( 'vatrates', 'Lae Erply KM määrad', $er_vat, 'määra' ); ?>
                                <table class="widefat"><thead><tr><th style="width:45%">Riik</th><th>Erply KM määr</th></tr></thead><tbody>
                                <?php
                                $er_cvm  = (array) get_option( 'swi_erply_country_vat_map', [] );
                                $er_cc   = function_exists( 'WC' ) ? WC()->countries->get_countries() : [];
                                $er_rows = [];
                                foreach ( $er_cvm as $cc => $vt ) $er_rows[] = [ (string) $cc, (string) $vt ];
                                $er_rows[] = [ '', '' ]; $er_rows[] = [ '', '' ];
                                foreach ( $er_rows as [ $cc, $vt ] ) : ?>
                                    <tr><td><?php echo $er_sel( 'swi_erply_cvm_cc[]', $er_cc, $cc, '— vali riik —' ); ?></td>
                                        <td><?php echo $er_sel( 'swi_erply_cvm_vt[]', $er_vat, $vt, '— automaatne —' ); ?></td></tr>
                                <?php endforeach; ?>
                                </tbody></table>
                                <p style="margin:8px 0 0;font-size:12px;color:#6b7280;">Uue riigi lisamiseks täida tühi rida ja salvesta. Rea eemaldamiseks vali „— automaatne —“.</p>
                            </div>
                        </div>

                        <!-- PROJEKTID -->
                        <div class="swi-panel" id="swi-panel-erply-projects">
                            <div class="swi-section-title">Erply – Projektid</div>
                            <div class="swi-section-desc">Arve seotakse Erply projektiga — vaikimisi projekt või tellimuse toodete kategooria järgi (sama mis Meriti osakond).</div>
                            <div class="swi-card">
                                <?php echo $er_load( 'projects', 'Lae Erply projektid', $er_proj, 'projekti' ); ?>
                                <table class="form-table"><tr><th>Vaikimisi projekt</th><td><?php echo $er_sel( 'swi_erply_project_default', $er_proj, (string) get_option( 'swi_erply_project_default', '' ), '— projekti pole —', 'min-width:300px;' ); ?></td></tr></table>
                                <?php if ( ! is_wp_error( $er_cats ) && $er_cats ) : $er_cpm = (array) get_option( 'swi_erply_category_project_map', [] ); ?>
                                <table class="widefat" style="margin-top:12px;"><thead><tr><th>Tootekategooria</th><th>Projekt</th></tr></thead><tbody>
                                <?php foreach ( $er_cats as $cat ) : ?>
                                    <tr><td><?php echo esc_html( $cat->parent ? '— ' . $cat->name : $cat->name ); ?></td>
                                        <td><?php echo $er_sel( 'swi_erply_category_project_map[' . (int) $cat->term_id . ']', $er_proj, (string) ( $er_cpm[ $cat->term_id ] ?? '' ), '— vaikimisi —' ); ?></td></tr>
                                <?php endforeach; ?>
                                </tbody></table>
                                <p style="margin:8px 0 0;font-size:12px;color:#6b7280;">Kasutatakse esimese kategooriaga seotud toote projekti; alamkategooria pärib ülemkategooria projekti.</p>
                                <?php endif; ?>
                            </div>
                        </div>

                        <!-- LAOD -->
                        <div class="swi-panel" id="swi-panel-erply-stock">
                            <div class="swi-section-title">Erply – Laod</div>
                            <div class="swi-section-desc">Ladu, kust arve kaup väljastatakse, ja laoseisu sünkroonimine Erplyst (toote SKU = Erply toote kood).</div>
                            <div class="swi-card">
                                <?php echo $er_load( 'warehouses', 'Lae Erply laod', $er_wh, 'ladu' ); ?>
                                <table class="form-table"><tr><th>Ladu</th><td><?php echo $er_sel( 'swi_erply_warehouse_id', $er_wh, (string) get_option( 'swi_erply_warehouse_id', '' ), '— Erply vaikimisi ladu —', 'min-width:300px;' ); ?></td></tr></table>
                                <?php $this->render_toggle( 'swi_erply_stock_sync', 'Laoseisu sünkroonimine Erplyst', get_option( 'swi_erply_stock_sync' ) === 'yes' ); ?>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Kord tunnis uuendatakse laoarvestusega („Manage stock“) toodete laoseis valitud lao vaba koguse järgi (lao valimata: kõigi ladude kokku). Negatiivne → 0.</p>
                                <p style="margin:0;"><button type="button" id="swi-erply-sync-stock" class="button button-secondary"<?php echo $er_off; ?>>Sünkroniseeri laoseis kohe</button>
                                <?php $er_last = get_option( 'swi_erply_stock_last_sync' ); if ( $er_last ) : ?><span style="margin-left:8px;font-size:12px;color:#6b7280;">Viimati: <?php echo esc_html( $er_last ); ?></span><?php endif; ?></p>
                            </div>
                        </div>

                        <!-- TÖÖRIISTAD -->
                        <div class="swi-panel" id="swi-panel-erply-tools">
                            <div class="swi-section-title">Erply – Tööriistad</div>
                            <div class="swi-section-desc">Sünkroniseerimise kontroll, käsitsi saatmine, eelvaade ja saatmise ajalugu.</div>
                            <?php if ( ! $erply_on ) : ?><div class="swi-alert info">ℹ <div>Erply on välja lülitatud — tööriistad töötavad, kui lülitad Erply Üldseadetes sisse ja salvestad.</div></div><?php endif; ?>

                            <div class="swi-card" style="margin-bottom:20px;">
                                <p style="margin:0 0 6px;font-weight:600;font-size:12.5px;">Kontrolli sünkroniseerimist</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Võrdleb WooCommerce'i tellimusi Erply tegelike arvetega. Puuduvaid saad siit saata.</p>
                                <button type="button" class="button button-primary" id="swi-erply-sync-btn"<?php echo $er_off; ?>>Kontrolli sünkroniseerimist</button>
                                <span id="swi-erply-sync-spinner" style="display:none;margin-left:10px;">⏳ Kontrollin...</span>
                                <div id="swi-erply-sync-result" style="margin-top:16px;"></div>
                            </div>

                            <div class="swi-card" style="margin-bottom:20px;">
                                <h3 style="margin:0 0 8px;font-size:14px;">Käsitsi saatmine</h3>
                                <p style="margin:0 0 12px;color:#6b7280;font-size:13px;">Saada üks tellimus tellimuse ID järgi või vaata enne arve andmeid.</p>
                                <div style="display:flex;gap:8px;align-items:center;">
                                    <input type="number" id="swi-erply-manual-id" placeholder="Tellimuse ID" style="width:150px;">
                                    <button type="button" class="button" id="swi-erply-manual-btn"<?php echo $er_off; ?>>Saada</button>
                                    <button type="button" class="button" id="swi-erply-preview-btn"<?php echo $er_off; ?>>Eelvaade (JSON)</button>
                                </div>
                                <div id="swi-erply-manual-result" style="margin-top:10px;font-size:13px;"></div>
                                <pre id="swi-erply-preview-result" style="display:none;margin-top:10px;background:#f9fafb;border:1px solid #e5e7eb;padding:10px;border-radius:4px;font-size:11px;overflow:auto;max-height:300px;"></pre>
                            </div>

                            <div class="swi-card" style="margin-bottom:20px;">
                                <h3 style="margin:0 0 8px;font-size:14px;">Tühista saatmise märgid</h3>
                                <p style="margin:0 0 12px;color:#6b7280;font-size:13px;">Eemaldab kõigilt tellimustelt Erply saatmise märke — kasulik, kui kustutasid arved Erplys ja soovid need uuesti saata.</p>
                                <button type="button" class="button" id="swi-erply-reset-btn"<?php echo $er_off; ?>>Tühista kõik saatmise märgid</button>
                                <span id="swi-erply-reset-result" style="margin-left:10px;font-size:13px;"></span>
                            </div>

                            <?php $erply_hist = (array) get_option('swi_erply_send_history', []); ?>
                            <div class="swi-card">
                                <p style="margin:0 0 6px;font-weight:600;font-size:12.5px;">Saatmise ajalugu</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Viimased 50 Erply saatmiskatset (uusim üleval).</p>
                                <?php if (empty($erply_hist)) : ?>
                                <p style="color:#9ca3af;font-size:13px;margin:0;">Ajalugu puudub.</p>
                                <?php else : ?>
                                <table class="widefat" style="font-size:12.5px;"><thead><tr><th style="width:150px;">Aeg</th><th style="width:70px;">Tellimus</th><th style="width:70px;">Staatus</th><th>Teade</th></tr></thead><tbody>
                                <?php foreach (array_slice($erply_hist, 0, 50) as $row) : $ok = ($row['status'] ?? '') === 'ok'; ?>
                                    <tr><td><?php echo esc_html($row['time'] ?? ''); ?></td><td>#<?php echo (int) ($row['order_id'] ?? 0); ?></td>
                                        <td><span style="color:<?php echo $ok ? '#16a34a' : '#dc2626'; ?>;font-weight:600;"><?php echo $ok ? '✓ OK' : '✗ Viga'; ?></span></td>
                                        <td><?php echo esc_html($row['message'] ?? ''); ?></td></tr>
                                <?php endforeach; ?>
                                </tbody></table>
                                <div style="margin-top:12px;text-align:right;"><button type="button" class="button" id="swi-erply-clear-hist-btn">Kustuta ajalugu</button></div>
                                <?php endif; ?>
                            </div>
                        </div>

                        <script>
                        document.addEventListener('DOMContentLoaded', function() {
                            var $ = jQuery, nonce = function(){ return $('#swi_erply_nonce').val(); };
                            var note = function(el, ok, msg) { $(el).html('<span style="color:' + (ok ? '#16a34a' : '#dc2626') + ';font-weight:600;">' + (ok ? '✓ ' : '✗ ') + $('<div>').text(msg).html() + '</span>'); };
                            var err = function(r, d) { return (r && r.data && (r.data.error || r.data.message)) || d; };

                            $('#swi-erply-test-btn').on('click', function() {
                                var b = $(this).prop('disabled', true); $('#swi-erply-test-result').text('Kontrollin...');
                                $.post(ajaxurl, {action:'swi_erply_connection_test', security:nonce()}, function(r) {
                                    b.prop('disabled', false); note('#swi-erply-test-result', r.success, r.success ? r.data.message : err(r, 'Viga'));
                                }).fail(function(){ b.prop('disabled', false); note('#swi-erply-test-result', false, 'Serveri viga.'); });
                            });

                            $('.swi-erply-load').on('click', function() {
                                var b = $(this).prop('disabled', true);
                                $.post(ajaxurl, {action:'swi_erply_load_list', what:b.data('what'), security:nonce()}, function(r) {
                                    b.prop('disabled', false);
                                    if (!r.success) { swiNotify(err(r, 'Laadimine ebaõnnestus'), 'error'); return; }
                                    swiNotify(r.data.count + ' kirjet laaditud. Leht laeb uuesti…', 'ok');
                                    setTimeout(function(){ window.location.reload(); }, 900);
                                }).fail(function(){ b.prop('disabled', false); swiNotify('Serveri viga laadimisel.', 'error'); });
                            });
                            $('#swi-erply-sync-stock').on('click', function() {
                                var b = $(this).prop('disabled', true);
                                $.post(ajaxurl, {action:'swi_erply_sync_stock', security:nonce()}, function(r) {
                                    b.prop('disabled', false);
                                    if (!r.success) { swiNotify(err(r, 'Laoseisu sünk ebaõnnestus'), 'error'); return; }
                                    var d = r.data; swiNotify('Erplys ' + d.in_warehouse + ' toodet, kontrollitud ' + d.checked + ', uuendatud ' + d.updated + '.', 'ok');
                                }).fail(function(){ b.prop('disabled', false); swiNotify('Serveri viga.', 'error'); });
                            });

                            $('#swi-erply-sync-btn').on('click', function() {
                                var b = $(this).prop('disabled', true), out = $('#swi-erply-sync-result').empty();
                                $('#swi-erply-sync-spinner').show();
                                $.post(ajaxurl, {action:'swi_erply_sync_check', security:nonce()}, function(r) {
                                    b.prop('disabled', false); $('#swi-erply-sync-spinner').hide();
                                    if (!r.success) { out.html('<div class="swi-alert err">⚠ <div>' + $('<div>').text(err(r, 'Viga')).html() + '</div></div>'); return; }
                                    var d = r.data, td = 'style="padding:5px 10px;border-bottom:1px solid #f3f4f6;"', th = 'style="text-align:left;padding:5px 10px;border-bottom:1px solid #e5e7eb;"';
                                    var html = d.missing_count > 0
                                        ? '<div class="swi-alert err">⚠ <div>' + d.missing_count + ' arvet puudub Erplys <button type="button" class="button button-small" id="swi-erply-send-missing" style="margin-left:8px;">Saada kõik puuduvad</button></div></div>'
                                        : '<div class="swi-alert ok">✓ <div>Kõik arved on Erplys.</div></div>';
                                    if (!d.verified) html += '<p style="font-size:12px;color:#b45309;">Erplyga ei saanud ühendust — seis näidatud plugina märgete järgi.</p>';
                                    html += '<div style="overflow-x:auto;"><table class="swi-table" style="width:100%;border-collapse:collapse;font-size:13px;"><thead><tr><th '+th+'>Tellimus</th><th '+th+'>Erply arve</th><th '+th+'>Summa</th><th '+th+'>Saadetud</th><th '+th+'>Staatus</th><th '+th+'></th></tr></thead><tbody>';
                                    d.rows.forEach(function(row) {
                                        var st = row.in_erply ? '<span style="color:#16a34a;font-weight:600;">✓ Erplys</span>'
                                               : row.deleted ? '<span style="color:#6b7280;">kustutatud</span>'
                                               : '<span style="color:#dc2626;font-weight:600;">— puudub</span>';
                                        if (!row.in_erply && row.error) st += '<br><span style="font-size:11px;color:#dc2626;">' + $('<div>').text(row.error).html() + '</span>';
                                        var act = row.in_erply
                                            ? '<button type="button" class="button button-small swi-erply-unmark" data-id="' + row.order_id + '" style="color:#dc2626;">Tühista</button>'
                                            : '<button type="button" class="button button-small swi-erply-resend" data-id="' + row.order_id + '">Saada</button>';
                                        html += '<tr><td '+td+'><a href="' + row.edit_url + '">#' + row.number + '</a></td><td '+td+'>' + (row.erply_no || '—') + '</td><td '+td+'>' + row.total_html + '</td><td '+td+'>' + (row.meta_sent || '—') + '</td><td '+td+'>' + st + '</td><td '+td+'>' + act + ' <span class="swi-erply-row-res" style="font-size:11.5px;"></span></td></tr>';
                                    });
                                    out.html(html + '</tbody></table></div>');
                                }).fail(function(){ b.prop('disabled', false); $('#swi-erply-sync-spinner').hide(); out.html('<div class="swi-alert err">⚠ <div>Serveri viga.</div></div>'); });
                            });
                            $(document).on('click', '.swi-erply-resend', function() {
                                var b = $(this).prop('disabled', true).text('…'), res = b.siblings('.swi-erply-row-res');
                                $.post(ajaxurl, {action:'swi_erply_sync_resend', security:nonce(), order_id:b.data('id')}, function(r) {
                                    if (r.success) { b.text('Saadetud'); res.html('<span style="color:#16a34a">✓</span>'); }
                                    else { b.prop('disabled', false).text('Uuesti'); res.html('<span style="color:#dc2626">✗ ' + $('<div>').text(err(r, 'Viga')).html() + '</span>'); }
                                });
                            });
                            $(document).on('click', '#swi-erply-send-missing', function() {
                                var q = $('.swi-erply-resend:not(:disabled)').toArray(), b = $(this).prop('disabled', true);
                                (function next(){ var x = q.shift(); if (!x) { b.text('Valmis'); return; } $(x).trigger('click'); setTimeout(next, 1200); })();
                            });
                            $(document).on('click', '.swi-erply-unmark', function() {
                                if (!confirm('Eemaldad selle tellimuse Erply saatmise märke (arve jääb Erplysse alles). Jätka?')) return;
                                var b = $(this).prop('disabled', true), res = b.siblings('.swi-erply-row-res');
                                $.post(ajaxurl, {action:'swi_erply_reset_single', security:nonce(), order_id:b.data('id')}, function(r) {
                                    r.success ? res.html('<span style="color:#6b7280;">märgitud puuduvaks</span>') : (b.prop('disabled', false), res.html('<span style="color:#dc2626">✗ ' + $('<div>').text(err(r, 'Viga')).html() + '</span>'));
                                });
                            });

                            function manual(preview) {
                                var id = $('#swi-erply-manual-id').val(); if (!id) return;
                                $('#swi-erply-manual-result').text('…'); $('#swi-erply-preview-result').hide();
                                $.post(ajaxurl, {action:'swi_erply_manual_send', security:nonce(), order_id:id, preview_only: preview ? 1 : ''}, function(r) {
                                    if (preview && r.success) { $('#swi-erply-manual-result').empty(); $('#swi-erply-preview-result').text(JSON.stringify(r.data.payload, null, 2)).show(); return; }
                                    note('#swi-erply-manual-result', r.success, r.success ? r.data.message : err(r, 'Viga'));
                                }).fail(function(){ note('#swi-erply-manual-result', false, 'Serveri viga.'); });
                            }
                            $('#swi-erply-manual-btn').on('click', function(){ manual(false); });
                            $('#swi-erply-preview-btn').on('click', function(){ manual(true); });

                            $('#swi-erply-reset-btn').on('click', function() {
                                if (!confirm('Kustutad kõik Erply saatmise märgid. Jätka?')) return;
                                var b = $(this).prop('disabled', true);
                                $.post(ajaxurl, {action:'swi_erply_reset_sent', security:nonce()}, function(r) { b.prop('disabled', false); note('#swi-erply-reset-result', r.success, r.success ? r.data.message : err(r, 'Viga')); });
                            });
                            $('#swi-erply-clear-hist-btn').on('click', function() {
                                if (!confirm('Kustuta kogu Erply saatmise ajalugu?')) return;
                                $.post(ajaxurl, {action:'swi_erply_clear_history', security:nonce()}, function(r) { if (r.success) window.location.reload(); });
                            });
                        });
                        </script>
                    </div>
                </div>

                <?php
                // Välja lülitatud moodul on passiivne: tema nupud (AJAX) hallid + teade. Seadeid saab muuta ja salvestada.
                $swi_off = array_filter( [
                    'merit'         => [ ! $merit_on, 'Merit Aktiva', [ '#swi-merit-test-btn', '#swi-sync-btn', '#swi-preview-btn', '#swi-load-paytypes-btn', '#swi-load-vatcodes-btn', '#swi-load-locations-btn', '#swi-sync-stock-btn', '#swi-clear-history-btn' ] ],
                    'simplebooks'   => [ ! $sb_on, 'Simplebooks', [ '#swi-sb-test-btn', '#swi-sb-load-accounts', '#swi-sb-load-vat-types', '#swi-sb-load-warehouses', '#swi-sb-sync-stock', '#swi-sb-sync-btn', '#swi-sb-manual-btn', '#swi-sb-preview-btn', '#swi-sb-clear-history-btn' ] ],
                    'smartaccounts' => [ ! $sa_on, 'Smart Accounts', [ '#swi-sa-test-btn', '.swi-sa-load', '#swi-sa-sync-stock', '#swi-sa-sync-btn', '#swi-sa-reset-btn', '#swi-sa-manual-btn', '#swi-sa-preview-btn', '#swi-sa-clear-hist-btn' ] ],
                ], fn( $m ) => $m[0] );
                if ( $swi_off ) : ?>
                <script>
                document.addEventListener('DOMContentLoaded', function() {
                    <?php foreach ( $swi_off as $tab => [ , $label, $sels ] ) : ?>
                    (function(tab, label, sels) {
                        var view = document.getElementById('swi-tab-' + tab); if (!view) return;
                        var hint = 'Lülita ' + label + ' sisse ja salvesta';
                        view.querySelectorAll(sels.join(',')).forEach(function(b) { b.disabled = true; b.title = hint; });
                        view.querySelectorAll('.swi-panel').forEach(function(p) {
                            var t = p.querySelector('.swi-section-desc') || p.querySelector('.swi-section-title'); if (!t) return;
                            var n = document.createElement('div'); n.className = 'swi-alert info';
                            n.innerHTML = 'ℹ <div>' + label + ' on välja lülitatud — selle mooduli nupud (laadimine, kontroll, saatmine) töötavad, kui lülitad ' + label + ' Üldseadetes sisse ja salvestad.</div>';
                            t.insertAdjacentElement('afterend', n);
                        });
                    })(<?php echo wp_json_encode( $tab ); ?>, <?php echo wp_json_encode( $label ); ?>, <?php echo wp_json_encode( $sels ); ?>);
                    <?php endforeach; ?>
                });
                </script>
                <?php endif; ?>

                <script>
                // Ühine „Testi ühendust“ (Merit, Simplebooks, Smart Accounts, Smartpost, Smartpost kuller)
                jQuery(document).on('click', '.swi-conn-test', function() {
                    var b = jQuery(this), r = b.nextAll('.swi-conn-test-result').first();
                    var show = function(ok, msg) { r.html('<span style="color:' + (ok ? '#16a34a' : '#dc2626') + ';font-weight:600;">' + (ok ? '✓ ' : '✗ ') + jQuery('<div>').text(msg).html() + '</span>'); };
                    b.prop('disabled', true); r.text('Kontrollin...');
                    jQuery.post(ajaxurl, { action: b.data('action'), security: '<?php echo esc_js( wp_create_nonce( 'my_nonce' ) ); ?>' }, function(x) {
                        b.prop('disabled', false);
                        if (x === 0 || x === '0') { show(false, 'Moodul on välja lülitatud — lülita sisse ja salvesta.'); return; }
                        show(!!x.success, x.success ? x.data.message : ((x.data && x.data.error) || 'Ühenduse test ebaõnnestus.'));
                    }).fail(function() { b.prop('disabled', false); show(false, 'Serveri viga.'); });
                });
                </script>

                <!-- ══ TAB: STANDARD BOOKS ══ -->
                <div class="swi-tabview" id="swi-tab-stdb">
                    <nav class="swi-sidebar">
                        <div class="swi-sidebar-label">Standard Books</div>
                        <div class="swi-nav-item active" data-panel="stdb-general" onclick="swiPanel('stdb-general', this, 'stdb')">
                            <span class="swi-nav-icon">⚙</span> Üldseaded
                        </div>
                        <div class="swi-nav-item" data-panel="stdb-history" onclick="swiPanel('stdb-history', this, 'stdb')">
                            <span class="swi-nav-icon">📋</span> Saatmise ajalugu
                        </div>
                        <div class="swi-nav-item" data-panel="stdb-sync" onclick="swiPanel('stdb-sync', this, 'stdb')">
                            <span class="swi-nav-icon">🔄</span> Sünkroniseerimise kontroll
                        </div>
                        <div class="swi-nav-item" data-panel="stdb-tools" onclick="swiPanel('stdb-tools', this, 'stdb')">
                            <span class="swi-nav-icon">🔧</span> Tööriistad
                        </div>
                    </nav>
                    <div class="swi-content">

                        <!-- ÜLDSEADED -->
                        <div class="swi-panel active" id="swi-panel-stdb-general">
                            <div class="swi-section-title">Standard Books – Üldseaded</div>
                            <div class="swi-card" style="margin-bottom:20px;">
                                <input type="hidden" id="swi_stdb_tools_nonce" value="<?php echo wp_create_nonce('my_nonce'); ?>">
                                <?php $this->render_toggle('swi_stdb_enable', 'Luba Standard Books', $stdb_on); ?>
                                <?php woocommerce_admin_fields( $stdb_s ); ?>
                            </div>
                            <div class="swi-card">
                                <p style="margin:0 0 8px;font-weight:600;font-size:12.5px;">🔌 Ühenduse test</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Kontrollib kas Standard Books API on kättesaadav ja autentimine töötab.</p>
                                <button type="button" id="swi-stdb-test-btn" class="button button-secondary">🔌 Testi ühendust</button>
                                <span id="swi-stdb-test-result" style="margin-left:12px;font-size:13px;"></span>
                                <script>
                                document.addEventListener('DOMContentLoaded', function() {
                                    var btn = document.getElementById('swi-stdb-test-btn');
                                    if (!btn) return;
                                    btn.addEventListener('click', function() {
                                        btn.disabled = true; btn.textContent = '⏳ Kontrollin...';
                                        var result = document.getElementById('swi-stdb-test-result');
                                        jQuery.post(ajaxurl, {action:'swi_stdb_connection_test', security:document.getElementById('swi_stdb_tools_nonce').value}, function(r) {
                                            btn.disabled = false; btn.textContent = '🔌 Testi ühendust';
                                            if (r.success) {
                                                result.innerHTML = '<span style="color:#16a34a;font-weight:600;">✓ ' + r.data.message + '</span>';
                                            } else {
                                                result.innerHTML = '<span style="color:#dc2626;font-weight:600;">✗ ' + (r.data&&r.data.error||'Viga') + '</span>';
                                            }
                                        }).fail(function(){ btn.disabled=false; btn.textContent='🔌 Testi ühendust'; });
                                    });
                                });
                                </script>
                            </div>
                        </div>

                        <!-- SAATMISE AJALUGU -->
                        <?php $stdb_hist = (array) get_option('swi_stdb_send_history', []); ?>
                        <div class="swi-panel" id="swi-panel-stdb-history">
                            <div class="swi-section-title">Standard Books – Saatmise ajalugu</div>
                            <div class="swi-section-desc">Viimased 50 Standard Books saatmiskatset (uusim üleval).</div>
                            <div class="swi-card">
                                <?php if (empty($stdb_hist)) : ?>
                                <p style="color:#9ca3af;font-size:12.5px;margin:0;">Saatmisi pole veel toimunud.</p>
                                <?php else : ?>
                                <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:12px;">
                                    <button type="button" id="swi-stdb-clear-history-btn" class="button button-small" style="color:#b32d2e;">Tühista ajalugu</button>
                                    <span id="swi-stdb-clear-history-result" style="font-size:12px;color:#6b7280;"></span>
                                </div>
                                <table class="widefat" id="swi-stdb-history-table">
                                    <thead><tr><th>Aeg</th><th>Tellimus</th><th>Staatus</th><th>Sõnum</th></tr></thead>
                                    <tbody>
                                    <?php foreach ($stdb_hist as $h) : ?>
                                        <tr>
                                            <td style="white-space:nowrap;"><?php echo esc_html($h['time']); ?></td>
                                            <td>#<?php echo esc_html($h['order_id']); ?></td>
                                            <td><?php echo $h['status'] === 'ok' ? '<span style="color:#16a34a;font-weight:600;">✓ ok</span>' : '<span style="color:#dc2626;font-weight:600;">✗ viga</span>'; ?></td>
                                            <td style="font-size:12px;"><?php echo esc_html($h['message']); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                                <?php endif; ?>
                                <script>
                                document.addEventListener('DOMContentLoaded', function() {
                                    var clrBtn = document.getElementById('swi-stdb-clear-history-btn');
                                    if (!clrBtn) return;
                                    clrBtn.addEventListener('click', function() {
                                        clrBtn.disabled = true;
                                        jQuery.post(ajaxurl, {action:'swi_stdb_clear_history', security:document.getElementById('swi_stdb_tools_nonce').value}, function(r) {
                                            clrBtn.disabled = false;
                                            if (r.success) { document.querySelector('#swi-panel-stdb-history .swi-card').innerHTML = '<p style="color:#9ca3af;font-size:12.5px;margin:0;">Saatmisi pole veel toimunud.</p>'; }
                                        });
                                    });
                                });
                                </script>
                            </div>
                        </div>

                        <!-- SÜNKRONISEERIMINE -->
                        <div class="swi-panel" id="swi-panel-stdb-sync">
                            <div class="swi-section-title">Sünkroniseerimise kontroll</div>
                            <div class="swi-section-desc">Kontrolli millised tellimused on Standard Booksi saadetud.</div>
                            <div class="swi-card">
                                <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
                                    <button class="button button-secondary" id="swi-stdb-sync-btn">🔄 Kontrolli</button>
                                    <button class="button button-primary" id="swi-stdb-syncall-btn">⬆ Sync kõik</button>
                                    <span id="swi-stdb-sync-spinner" style="display:none;margin-left:2px;">⏳</span>
                                    <span id="swi-stdb-syncall-result" style="font-size:13px;"></span>
                                </div>
                                <div id="swi-stdb-sync-result" style="margin-top:14px;"></div>
                            </div>
                            <script>
                            document.addEventListener('DOMContentLoaded', function() {
                                var nonce = function(){ return document.getElementById('swi_stdb_tools_nonce').value; };
                                var btn = document.getElementById('swi-stdb-sync-btn');
                                if (!btn) return;
                                btn.addEventListener('click', function() {
                                    btn.disabled = true;
                                    document.getElementById('swi-stdb-sync-spinner').style.display = 'inline';
                                    document.getElementById('swi-stdb-sync-result').innerHTML = '';
                                    jQuery.post(ajaxurl, {action:'swi_stdb_sync_check', security:nonce()}, function(r) {
                                        btn.disabled = false;
                                        document.getElementById('swi-stdb-sync-spinner').style.display = 'none';
                                        if (!r.success) { document.getElementById('swi-stdb-sync-result').innerHTML = '<span style="color:#dc2626">⚠ ' + (r.data&&r.data.error||'Viga') + '</span>'; return; }
                                        var d = r.data;
                                        var html = '<p style="margin:0 0 10px;font-size:13px;color:#374151;">Leitud: <strong>' + d.rows.length + '</strong> tellimust, puudub SB-s: <strong style="color:#dc2626">' + d.missing_count + '</strong></p>';
                                        html += '<div style="overflow-x:auto;"><table class="swi-table" style="width:100%;border-collapse:collapse;font-size:13px;">';
                                        html += '<thead><tr><th style="text-align:left;padding:6px 10px;background:#f3f4f6;border-bottom:1px solid #e5e7eb;">WC tellimus</th><th style="text-align:left;padding:6px 10px;background:#f3f4f6;border-bottom:1px solid #e5e7eb;">SB arve ID</th><th style="text-align:left;padding:6px 10px;background:#f3f4f6;border-bottom:1px solid #e5e7eb;">Summa</th><th style="text-align:left;padding:6px 10px;background:#f3f4f6;border-bottom:1px solid #e5e7eb;">Saadetud</th><th style="text-align:left;padding:6px 10px;background:#f3f4f6;border-bottom:1px solid #e5e7eb;">Staatus</th><th style="padding:6px 10px;background:#f3f4f6;border-bottom:1px solid #e5e7eb;"></th></tr></thead><tbody>';
                                        d.rows.forEach(function(row) {
                                            var status = row.in_stdb
                                                ? '<span style="color:#16a34a;font-weight:600;">✓ saadetud</span>'
                                                : '<span style="color:#dc2626;font-weight:600;">— puudub</span>';
                                            var btn_html = row.in_stdb
                                                ? '<button class="button button-small swi-stdb-unmark-btn" data-id="'+row.order_id+'" style="color:#dc2626;border-color:#dc2626;">Tühista</button>'
                                                : '<button class="button button-small swi-stdb-row-send-btn" data-id="'+row.order_id+'">Saada</button>';
                                            html += '<tr style="border-bottom:1px solid #f3f4f6;">'
                                                + '<td style="padding:6px 10px;">#'+row.order_id+'</td>'
                                                + '<td style="padding:6px 10px;font-size:12px;color:#6b7280;">'+(row.inv_id||'—')+'</td>'
                                                + '<td style="padding:6px 10px;">'+row.total_html+'</td>'
                                                + '<td style="padding:6px 10px;font-size:12px;color:#6b7280;">'+(row.meta_sent||'—')+'</td>'
                                                + '<td style="padding:6px 10px;">'+status+'</td>'
                                                + '<td style="padding:6px 10px;">'+btn_html+'</td>'
                                                + '</tr>';
                                        });
                                        html += '</tbody></table></div>';
                                        document.getElementById('swi-stdb-sync-result').innerHTML = html;
                                    }).fail(function(){ btn.disabled=false; document.getElementById('swi-stdb-sync-spinner').style.display='none'; document.getElementById('swi-stdb-sync-result').innerHTML='<span style="color:#dc2626">AJAX viga.</span>'; });
                                });
                                // Sync kõik
                                var syncallBtn = document.getElementById('swi-stdb-syncall-btn');
                                if (syncallBtn) {
                                    syncallBtn.addEventListener('click', function() {
                                        var res = document.getElementById('swi-stdb-syncall-result');
                                        syncallBtn.disabled = true;
                                        res.innerHTML = '<span style="color:#6b7280">⏳ Saadan...</span>';
                                        jQuery.post(ajaxurl, {action:'swi_stdb_bulk_send', security:nonce()}, function(r) {
                                            syncallBtn.disabled = false;
                                            if (r.success) {
                                                var d = r.data;
                                                res.innerHTML = '<span style="color:'+(d.failed>0?'#d97706':'#16a34a')+';font-weight:600;">'+d.message+'</span>';
                                                if (d.errors && d.errors.length) res.innerHTML += '<div style="margin-top:6px;font-size:12px;color:#dc2626;">'+d.errors.join('<br>')+'</div>';
                                            } else {
                                                res.innerHTML = '<span style="color:#dc2626;font-weight:600;">✗ '+(r.data&&r.data.error||'Viga')+'</span>';
                                            }
                                        }).fail(function(){ syncallBtn.disabled=false; res.innerHTML='<span style="color:#dc2626">AJAX viga.</span>'; });
                                    });
                                }
                                jQuery(document).on('click', '.swi-stdb-unmark-btn', function() {
                                    var b = jQuery(this), id = b.data('id');
                                    b.prop('disabled', true).text('...');
                                    jQuery.post(ajaxurl, {action:'swi_stdb_reset_single', security:nonce(), order_id:id}, function(r) {
                                        if (r.success) { b.closest('tr').find('td:nth-child(5)').html('<span style="color:#dc2626;font-weight:600;">— puudub</span>'); b.replaceWith('<button class="button button-small swi-stdb-row-send-btn" data-id="'+id+'">Saada</button>'); }
                                        else { b.prop('disabled', false).text('Tühista'); alert(r.data&&r.data.error||'Viga'); }
                                    });
                                });
                                jQuery(document).on('click', '.swi-stdb-row-send-btn', function() {
                                    var b = jQuery(this), id = b.data('id');
                                    b.prop('disabled', true).text('...');
                                    jQuery.post(ajaxurl, {action:'swi_stdb_order_send', security:nonce(), order_id:id}, function(r) {
                                        if (r.success) { b.closest('tr').find('td:nth-child(5)').html('<span style="color:#16a34a;font-weight:600;">✓ saadetud</span>'); b.replaceWith('<button class="button button-small swi-stdb-unmark-btn" data-id="'+id+'" style="color:#dc2626;border-color:#dc2626;">Tühista</button>'); }
                                        else { b.prop('disabled', false).text('Saada'); alert(r.data&&r.data.error||'Viga'); }
                                    });
                                });
                            });
                            </script>
                        </div>

                        <!-- TÖÖRIISTAD -->
                        <div class="swi-panel" id="swi-panel-stdb-tools">
                            <div class="swi-section-title">Standard Books – Tööriistad</div>
                            <div class="swi-card" style="margin-bottom:20px;">
                                <p style="margin:0 0 8px;font-weight:600;font-size:12.5px;">Käsitsi saatmine</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Saada üksik tellimus Standard Booksi.</p>
                                <input type="number" id="swi-stdb-manual-id" placeholder="Tellimuse ID" style="width:140px;margin-right:8px;" class="regular-text">
                                <button class="button" id="swi-stdb-manual-btn">Saada SB-sse</button>
                                <span id="swi-stdb-manual-result" style="margin-left:10px;font-size:13px;"></span>
                            </div>
                            <div class="swi-card" style="margin-bottom:20px;">
                                <p style="margin:0 0 8px;font-weight:600;font-size:12.5px;">JSON eelvaade</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Näita mis payload saadetaks ilma päriselt saatmata.</p>
                                <input type="number" id="swi-stdb-preview-id" placeholder="Tellimuse ID" style="width:140px;margin-right:8px;" class="regular-text">
                                <button type="button" id="swi-stdb-preview-btn" class="button button-secondary">Näita JSON</button>
                                <pre id="swi-stdb-preview-result" style="display:none;margin-top:12px;background:#f3f4f6;padding:12px;border-radius:4px;font-size:11px;overflow:auto;max-height:400px;"></pre>
                            </div>
                            <div class="swi-card">
                                <p style="margin:0 0 8px;font-weight:600;font-size:12.5px;">Tühista kõik saatmise märgid</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Eemaldab kõik "_swi_sent_stdb" märgid — kasulik kui Standard Booksist kustutati arved ja soovid uuesti saata.</p>
                                <button class="button" id="swi-stdb-reset-btn" style="color:#dc2626;border-color:#dc2626;">⚠ Tühista saatmise märgid</button>
                                <div id="swi-stdb-reset-result" style="margin-top:8px;font-size:13px;"></div>
                            </div>
                            <script>
                            document.addEventListener('DOMContentLoaded', function() {
                                var nonce = function(){ return document.getElementById('swi_stdb_tools_nonce').value; };
                                var manBtn = document.getElementById('swi-stdb-manual-btn');
                                if (manBtn) manBtn.addEventListener('click', function() {
                                    var id = document.getElementById('swi-stdb-manual-id').value;
                                    var res = document.getElementById('swi-stdb-manual-result');
                                    if (!id) { res.innerHTML = '<span style="color:#dc2626">Sisesta tellimuse ID.</span>'; return; }
                                    manBtn.disabled = true; manBtn.textContent = '...';
                                    jQuery.post(ajaxurl, {action:'swi_stdb_order_send', security:nonce(), order_id:id}, function(r) {
                                        manBtn.disabled = false; manBtn.textContent = 'Saada SB-sse';
                                        res.innerHTML = r.success
                                            ? '<span style="color:#16a34a;font-weight:600;">✓ ' + r.data.message + '</span>'
                                            : '<span style="color:#dc2626;font-weight:600;">✗ ' + (r.data&&r.data.error||'Viga') + '</span>';
                                    }).fail(function(){ manBtn.disabled=false; manBtn.textContent='Saada SB-sse'; });
                                });
                                var prvBtn = document.getElementById('swi-stdb-preview-btn');
                                if (prvBtn) prvBtn.addEventListener('click', function() {
                                    var id = document.getElementById('swi-stdb-preview-id').value;
                                    var pre = document.getElementById('swi-stdb-preview-result');
                                    if (!id) { pre.style.display='block'; pre.textContent='Sisesta tellimuse ID.'; return; }
                                    prvBtn.disabled = true; prvBtn.textContent = 'Laen...';
                                    jQuery.post(ajaxurl, {action:'swi_stdb_preview', security:nonce(), order_id:id}, function(r) {
                                        prvBtn.disabled = false; prvBtn.textContent = 'Näita JSON';
                                        pre.style.display = 'block';
                                        pre.textContent = r.success ? JSON.stringify(r.data.payload, null, 2) : '✗ ' + (r.data&&r.data.error||'Viga');
                                    }).fail(function(){ prvBtn.disabled=false; prvBtn.textContent='Näita JSON'; });
                                });
                                var rstBtn = document.getElementById('swi-stdb-reset-btn');
                                if (rstBtn) rstBtn.addEventListener('click', function() {
                                    if (!confirm('Oled kindel? Kõik Standard Books saatmise märgid eemaldatakse.')) return;
                                    rstBtn.disabled = true;
                                    jQuery.post(ajaxurl, {action:'swi_stdb_reset_sent', security:nonce()}, function(r) {
                                        rstBtn.disabled = false;
                                        document.getElementById('swi-stdb-reset-result').innerHTML = r.success
                                            ? '<span style="color:#16a34a;">✓ ' + r.data.message + '</span>'
                                            : '<span style="color:#dc2626;">✗ ' + (r.data&&r.data.error||'Viga') + '</span>';
                                    }).fail(function(){ rstBtn.disabled=false; });
                                });
                            });
                            </script>
                        </div>

                    </div>
                </div>

                <!-- ══ TAB: ÄRIREGISTRI MOODUL ══ -->
                <div class="swi-tabview" id="swi-tab-rik">
                    <nav class="swi-sidebar">
                        <div class="swi-sidebar-label">Äriregistri moodul</div>
                        <div class="swi-nav-item active" data-panel="rik-general" onclick="swiPanel('rik-general', this, 'rik')">
                            <span class="swi-nav-icon">⚙</span> Üldseaded
                        </div>
                        <div class="swi-nav-item" data-panel="rik-fields" onclick="swiPanel('rik-fields', this, 'rik')">
                            <span class="swi-nav-icon">📋</span> Kassaväljad
                        </div>
                    </nav>
                    <div class="swi-content">

                        <!-- ── Üldseaded ── -->
                        <div class="swi-panel active" id="swi-panel-rik-general">
                            <div class="swi-section-title">Äriregistri moodul – Üldseaded</div>
                            <div class="swi-section-desc">
                                Lisab kassasse registrikoodi välja. Kui ostja sisestab registrikoodi, täidetakse automaatselt ettevõtte nimi, KMKR nr ja aadress Eesti äriregistrist.
                            </div>
                            <input type="hidden" id="swi_rik_nonce" value="<?php echo wp_create_nonce('my_nonce'); ?>">
                            <div class="swi-card" style="margin-bottom:20px;">
                                <?php $this->render_toggle('swi_rik_enable', 'Luba Äriregistri moodul', $rik_on); ?>
                                <table class="form-table" style="margin-top:16px;">
                                    <tr>
                                        <th style="width:200px;"><label for="swi_rik_license_key">Litsentsi võti</label></th>
                                        <td>
                                            <input type="text" id="swi_rik_license_key" name="swi_rik_license_key"
                                                   class="regular-text"
                                                   value="<?php echo esc_attr( get_option('swi_rik_license_key', '') ); ?>"
                                                   placeholder="Kopeeri rakenduse litsentsi lehelt">
                                            <p class="description">Äriregistri mooduli litsentsi võti Smart WP rakendusest.</p>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_rik_crypto_key">Krüptovõti (HEX)</label></th>
                                        <td>
                                            <input type="text" id="swi_rik_crypto_key" name="swi_rik_crypto_key"
                                                   class="regular-text"
                                                   value="<?php echo esc_attr( get_option('swi_rik_crypto_key', '') ); ?>"
                                                   placeholder="64-märgiline HEX">
                                            <p class="description">64-märgiline HEX — kopeeri rakenduse litsentsi lehelt.</p>
                                        </td>
                                    </tr>
                                </table>
                                <div style="margin-top:12px;">
                                    <button type="button" id="swi-rik-test-btn" class="button button-secondary">🔌 Testi ühendust</button>
                                    <span id="swi-rik-test-result" style="margin-left:10px;font-size:13px;"></span>
                                </div>
                                <script>
                                document.getElementById('swi-rik-test-btn').addEventListener('click', function() {
                                    var btn = this;
                                    var res = document.getElementById('swi-rik-test-result');
                                    btn.disabled = true;
                                    res.textContent = 'Kontrollin...';
                                    res.style.color = '#6b7280';
                                    jQuery.post(ajaxurl, {
                                        action:   'swi_rik_test',
                                        security: document.getElementById('swi_rik_nonce').value,
                                    }, function(r) {
                                        btn.disabled = false;
                                        if (r.success) {
                                            res.textContent = '✓ Ühendus töötab — leitud: ' + (r.data.name || '');
                                            res.style.color = '#16a34a';
                                        } else {
                                            res.textContent = '✗ ' + (r.data.error || 'Viga');
                                            res.style.color = '#dc2626';
                                        }
                                    }).fail(function() {
                                        btn.disabled = false;
                                        res.textContent = '✗ Serveri viga';
                                        res.style.color = '#dc2626';
                                    });
                                });
                                </script>
                            </div>
                            <div class="swi-alert info" style="max-width:680px;">
                                ℹ <div>
                                    <strong>Kuidas töötab:</strong><br>
                                    Kassas ilmub "Registrikood" väli. Kui ostja sisestab ettevõtte registrikoodi (7–8 numbrit), päritakse automaatselt Eesti äriregistrist:<br>
                                    <ul style="margin:8px 0 0 16px;">
                                        <li>Ettevõtte nimi → täidab "Ettevõte" välja</li>
                                        <li>KMKR number → täidab "KMKR nr" välja</li>
                                        <li>Registreeritud aadress → täidab "Aadress" välja</li>
                                    </ul>
                                </div>
                            </div>
                        </div>

                        <!-- ── Kassaväljad ── -->
                        <div class="swi-panel" id="swi-panel-rik-fields">
                            <div class="swi-section-title">Äriregistri moodul – Kassaväljad</div>
                            <div class="swi-section-desc">Seadista kuidas registrikoodi ja KMKR väljad kassas käituvad.</div>
                            <div class="swi-card">
                                <table class="form-table">
                                    <tr>
                                        <th style="width:200px;"><label for="swi_rik_reg_label">Registrikoodi välja silt</label></th>
                                        <td>
                                            <input type="text" id="swi_rik_reg_label" name="swi_rik_reg_label"
                                                   class="regular-text"
                                                   value="<?php echo esc_attr( get_option('swi_rik_reg_label', 'Registrikood') ); ?>"
                                                   placeholder="Registrikood">
                                            <p class="description">Vaikimisi "Registrikood". Kuvatakse kassas välja pealkirjana.</p>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_rik_vat_label">KMKR nr välja silt</label></th>
                                        <td>
                                            <input type="text" id="swi_rik_vat_label" name="swi_rik_vat_label"
                                                   class="regular-text"
                                                   value="<?php echo esc_attr( get_option('swi_rik_vat_label', 'KMKR nr') ); ?>"
                                                   placeholder="KMKR nr">
                                            <p class="description">Vaikimisi "KMKR nr".</p>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th>Kuva KMKR nr väli</th>
                                        <td>
                                            <?php $this->render_toggle('swi_rik_show_vat', 'Näita KMKR nr välja kassas', get_option('swi_rik_show_vat', 'yes') === 'yes'); ?>
                                            <p class="description" style="margin-top:6px;">Lülita välja kui e-pood müüb ainult eraisikutele.</p>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th>Registrikood kohustuslik B2B korral</th>
                                        <td>
                                            <?php $this->render_toggle('swi_rik_reg_required', 'Nõua registrikoodi kui "Ettevõte" väli on täidetud', get_option('swi_rik_reg_required', 'no') === 'yes'); ?>
                                            <p class="description" style="margin-top:6px;">Kui sisse lülitatud, on registrikood kohustuslik äriklientidele.</p>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th>Täida aadress automaatselt</th>
                                        <td>
                                            <?php $this->render_toggle('swi_rik_autofill_address', 'Täida arvelduaadress äriregistrist automaatselt', get_option('swi_rik_autofill_address', 'yes') === 'yes'); ?>
                                            <p class="description" style="margin-top:6px;">Lülita välja kui kliendid tahavad aadressi ise sisestada.</p>
                                        </td>
                                    </tr>
                                </table>
                            </div>
                        </div>

                    </div>
                </div>


                <!-- ══ TAB: SMARTPOST ══ -->
                <div class="swi-tabview" id="swi-tab-smartpost">
                    <nav class="swi-sidebar">
                        <div class="swi-sidebar-label">Smartpost</div>
                        <div class="swi-nav-item active" data-panel="sp-general" onclick="swiPanel('sp-general', this, 'smartpost')">
                            <span class="swi-nav-icon">⚙</span> Üldseaded
                        </div>
                        <div class="swi-nav-item" data-panel="sp-tools" onclick="swiPanel('sp-tools', this, 'smartpost')">
                            <span class="swi-nav-icon">🔧</span> Tööriistad
                        </div>
                    </nav>
                    <div class="swi-content">

                        <div class="swi-panel active" id="swi-panel-sp-general">
                            <div class="swi-section-title">Smartpost – Üldseaded</div>
                            <div class="swi-section-desc">Itella Smartpost pakiautomaadid WooCommerce kassas.</div>
                            <input type="hidden" id="swi_sp_nonce" value="<?php echo wp_create_nonce('my_nonce'); ?>">
                            <?php
                            $sp_countries = (array) get_option('swi_smartpost_countries', ['EE']);
                            $sp_prices    = json_decode( get_option('swi_smartpost_prices', '{}'), true ) ?: [];
                            $sp_cc_list   = ['EE' => 'Eesti', 'FI' => 'Soome', 'LV' => 'Läti', 'LT' => 'Leedu', 'SE' => 'Rootsi'];
                            $sp_sizes     = ['xs' => 'XS', 's' => 'S', 'm' => 'M', 'l' => 'L', 'xl' => 'XL'];
                            $wc_statuses  = wc_get_order_statuses();
                            ?>
                            <!-- Üldseaded -->
                            <div class="swi-card" style="margin-bottom:20px;">
                                <?php $this->render_toggle('swi_smartpost_enable', 'Luba Smartpost pakiautomaadid', $smartpost_on); ?>
                                <table class="form-table" style="margin-top:16px;">
                                    <tr>
                                        <th style="width:200px;"><label for="swi_smartpost_license_key">Litsentsi võti</label></th>
                                        <td><input type="text" id="swi_smartpost_license_key" name="swi_smartpost_license_key" class="regular-text" value="<?php echo esc_attr( get_option('swi_smartpost_license_key', '') ); ?>" placeholder="Kopeeri rakenduse litsentsi lehelt"></td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_smartpost_crypto_key">Krüptovõti (HEX)</label></th>
                                        <td><input type="text" id="swi_smartpost_crypto_key" name="swi_smartpost_crypto_key" class="regular-text" value="<?php echo esc_attr( get_option('swi_smartpost_crypto_key', '') ); ?>" placeholder="64-märgiline HEX"></td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_smartpost_title">Kuvatav nimi kassas</label></th>
                                        <td><input type="text" id="swi_smartpost_title" name="swi_smartpost_title" class="regular-text" value="<?php echo esc_attr( get_option('swi_smartpost_title', 'Smartpost pakiautomaat') ); ?>"></td>
                                    </tr>
                                </table>
                            </div>
                            <div class="swi-card">
                                <p style="margin:0 0 6px;font-weight:600;font-size:12.5px;">Ühenduse test</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Kontrollib vaheserveri kaudu ühendust Smartpostiga (rakenduses sisestatud API võtmetega).</p>
                                <button type="button" class="button button-secondary swi-conn-test" id="swi-sp-test-btn" data-action="swi_sp_connection_test"<?php echo $smartpost_on ? '' : ' disabled title="Lülita Smartpost sisse ja salvesta"'; ?>>Testi ühendust</button>
                                <span class="swi-conn-test-result" style="margin-left:12px;font-size:12.5px;"></span>
                            </div>

                            <!-- Saatja info -->
                            <div class="swi-card" style="margin-bottom:20px;">
                                <p style="margin:0 0 12px;font-weight:600;font-size:13px;">Saatja andmed</p>
                                <table class="form-table">
                                    <tr>
                                        <th style="width:200px;"><label for="swi_smartpost_sender_name">Saatja nimi</label></th>
                                        <td><input type="text" id="swi_smartpost_sender_name" name="swi_smartpost_sender_name" class="regular-text" value="<?php echo esc_attr( get_option('swi_smartpost_sender_name', '') ); ?>"></td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_smartpost_sender_phone">Saatja telefon</label></th>
                                        <td><input type="text" id="swi_smartpost_sender_phone" name="swi_smartpost_sender_phone" class="regular-text" value="<?php echo esc_attr( get_option('swi_smartpost_sender_phone', '') ); ?>"></td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_smartpost_sender_email">Saatja email</label></th>
                                        <td><input type="email" id="swi_smartpost_sender_email" name="swi_smartpost_sender_email" class="regular-text" value="<?php echo esc_attr( get_option('swi_smartpost_sender_email', '') ); ?>"></td>
                                    </tr>
                                </table>
                            </div>

                            <!-- Pakisildi seaded -->
                            <div class="swi-card" style="margin-bottom:20px;">
                                <p style="margin:0 0 4px;font-weight:600;font-size:13px;">Pakisildi seaded</p>
                                <?php $this->render_toggle('swi_smartpost_auto_send',      'Paki andmed saadetakse automaatselt',               get_option('swi_smartpost_auto_send')      === 'yes'); ?>
                                <?php $this->render_toggle('swi_smartpost_add_tracking',   'Lisa jälgimiskood täidetud tellimuse e-mailile',    get_option('swi_smartpost_add_tracking')   === 'yes'); ?>
                                <?php $this->render_toggle('swi_smartpost_send_label_copy','Saada pakisildi koopia e-mailile',                  get_option('swi_smartpost_send_label_copy') === 'yes'); ?>
                                <?php $this->render_toggle('swi_smartpost_mobile_classic', 'Kuva telefonis klassikalist pakiautomaadi valikut', get_option('swi_smartpost_mobile_classic')  === 'yes'); ?>
                                <table class="form-table" style="margin-top:8px;">
                                    <tr>
                                        <th style="width:230px;"><label for="swi_smartpost_label_size">Pakisildi mõõt</label></th>
                                        <td>
                                            <select id="swi_smartpost_label_size" name="swi_smartpost_label_size">
                                                <?php foreach (['A4' => 'A4', 'A5' => 'A5', 'A6' => 'A6', 'THERMAL' => 'Thermal (102×210)'] as $v => $l) : ?>
                                                <option value="<?php echo $v; ?>" <?php selected( get_option('swi_smartpost_label_size', 'A4'), $v ); ?>><?php echo $l; ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_smartpost_status_after_label">Olek peale printimist</label></th>
                                        <td>
                                            <select id="swi_smartpost_status_after_label" name="swi_smartpost_status_after_label">
                                                <option value="">— Ära muuda —</option>
                                                <?php foreach ( $wc_statuses as $slug => $label ) : ?>
                                                <option value="<?php echo esc_attr($slug); ?>" <?php selected( get_option('swi_smartpost_status_after_label', ''), $slug ); ?>><?php echo esc_html($label); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_smartpost_label_email">Koopia e-mail aadress</label></th>
                                        <td><input type="email" id="swi_smartpost_label_email" name="swi_smartpost_label_email" class="regular-text" value="<?php echo esc_attr( get_option('swi_smartpost_label_email', '') ); ?>" placeholder="email@näide.ee"></td>
                                    </tr>
                                </table>
                            </div>

                            <!-- Lubatud riigid + hinnad -->
                            <div class="swi-card" style="margin-bottom:20px;">
                                <p style="margin:0 0 12px;font-weight:600;font-size:13px;">Lubatud riigid ja hinnad</p>
                                <p style="margin:0 0 16px;font-size:12.5px;color:#6b7280;">Märgi riik aktiivseks ja sisesta hinnad (€, km-ta). Tasuta alates: ostukorvi summa millest alates saatmine on tasuta.</p>
                                <table style="border-collapse:collapse;width:100%;font-size:13px;">
                                    <thead>
                                        <tr style="background:#f9f9f9;">
                                            <th style="padding:8px 10px;text-align:left;border:1px solid #e5e7eb;width:100px;">Riik</th>
                                            <?php foreach ($sp_sizes as $sk => $sl) : ?>
                                            <th style="padding:8px 10px;text-align:center;border:1px solid #e5e7eb;"><?php echo $sl; ?></th>
                                            <?php endforeach; ?>
                                            <th style="padding:8px 10px;text-align:center;border:1px solid #e5e7eb;">Tasuta alates</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($sp_cc_list as $cc => $ccname) :
                                        $active = in_array($cc, $sp_countries, true);
                                        $prices = $sp_prices[$cc] ?? [];
                                    ?>
                                        <tr>
                                            <td style="padding:8px 10px;border:1px solid #e5e7eb;">
                                                <label><input type="checkbox" name="swi_smartpost_countries[]" value="<?php echo $cc; ?>" <?php checked($active); ?>> <?php echo $ccname; ?></label>
                                            </td>
                                            <?php foreach ($sp_sizes as $sk => $sl) : ?>
                                            <td style="padding:6px 8px;border:1px solid #e5e7eb;text-align:center;">
                                                <input type="text" name="swi_sp_price[<?php echo $cc; ?>][<?php echo $sk; ?>]"
                                                       value="<?php echo esc_attr( $prices[$sk] ?? '' ); ?>"
                                                       style="width:64px;text-align:center;" placeholder="—">
                                            </td>
                                            <?php endforeach; ?>
                                            <td style="padding:6px 8px;border:1px solid #e5e7eb;text-align:center;">
                                                <input type="text" name="swi_sp_price[<?php echo $cc; ?>][free]"
                                                       value="<?php echo esc_attr( $prices['free'] ?? '' ); ?>"
                                                       style="width:64px;text-align:center;" placeholder="—">
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                                <p style="margin:10px 0 0;font-size:12px;color:#9ca3af;">XS ≤ 2 kg &nbsp;|&nbsp; S ≤ 5 kg &nbsp;|&nbsp; M ≤ 10 kg &nbsp;|&nbsp; L ≤ 20 kg &nbsp;|&nbsp; XL ≤ 35 kg</p>
                            </div>
                        </div>

                        <div class="swi-panel" id="swi-panel-sp-tools">
                            <div class="swi-section-title">Smartpost – Tööriistad</div>
                            <div class="swi-section-desc">Pakiautomaatide nimekiri laetakse Itella serverist ja salvestatakse 12 tunniks vahemällu.</div>
                            <div class="swi-card">
                                <p style="margin:0 0 8px;font-weight:600;font-size:12.5px;">Tühjenda pakiautomaatide cache</p>
                                <button type="button" id="swi-sp-flush-btn" class="button button-secondary">🔄 Tühjenda cache</button>
                                <span id="swi-sp-flush-result" style="margin-left:10px;font-size:13px;"></span>
                                <script>
                                document.getElementById('swi-sp-flush-btn').addEventListener('click', function(){
                                    var btn = this, res = document.getElementById('swi-sp-flush-result');
                                    btn.disabled = true; res.textContent = 'Tühjendab...'; res.style.color = '#6b7280';
                                    jQuery.post(ajaxurl, {action:'swi_smartpost_flush_cache', security:document.getElementById('swi_sp_nonce').value}, function(r){
                                        btn.disabled = false;
                                        if(r.success){ res.textContent = '✓ ' + r.data.message; res.style.color = '#16a34a'; }
                                        else { res.textContent = '✗ Viga'; res.style.color = '#dc2626'; }
                                    }).fail(function(){ btn.disabled = false; res.textContent = '✗ Serveri viga'; res.style.color = '#dc2626'; });
                                });
                                </script>
                            </div>
                        </div>

                    </div>
                </div>


                <!-- ══ TAB: SMARTPOST KULLER ══ -->
                <div class="swi-tabview" id="swi-tab-spc">
                    <nav class="swi-sidebar">
                        <div class="swi-sidebar-label">Smartpost Kuller</div>
                        <div class="swi-nav-item active" data-panel="spc-general" onclick="swiPanel('spc-general', this, 'spc')">
                            <span class="swi-nav-icon">⚙</span> Üldseaded
                        </div>
                    </nav>
                    <div class="swi-content">

                        <div class="swi-panel active" id="swi-panel-spc-general">
                            <div class="swi-section-title">Smartpost Kuller – Üldseaded</div>
                            <div class="swi-section-desc">Itella Smartpost kullerteenus (kohaletoimetamine aadressile) WooCommerce kassas.</div>
                            <?php
                            $spc_on        = get_option('swi_spc_enable') === 'yes';
                            $spc_countries = (array) get_option('swi_spc_countries', ['EE']);
                            $spc_prices    = json_decode( get_option('swi_spc_prices', '{}'), true ) ?: [];
                            $spc_cc_list   = ['EE' => 'Eesti'];
                            $spc_sizes     = ['xs' => 'XS', 's' => 'S', 'm' => 'M', 'l' => 'L', 'xl' => 'XL'];
                            $wc_statuses   = wc_get_order_statuses();
                            ?>

                            <!-- Üldseaded -->
                            <div class="swi-card" style="margin-bottom:20px;">
                                <?php $this->render_toggle('swi_spc_enable', 'Luba Smartpost kuller', $spc_on); ?>
                                <table class="form-table" style="margin-top:16px;">
                                    <tr>
                                        <th style="width:200px;"><label for="swi_spc_license_key">Litsentsi võti</label></th>
                                        <td><input type="text" id="swi_spc_license_key" name="swi_spc_license_key" class="regular-text" value="<?php echo esc_attr( get_option('swi_spc_license_key', '') ); ?>" placeholder="Kopeeri rakenduse litsentsi lehelt"></td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_spc_crypto_key">Krüptovõti (HEX)</label></th>
                                        <td><input type="text" id="swi_spc_crypto_key" name="swi_spc_crypto_key" class="regular-text" value="<?php echo esc_attr( get_option('swi_spc_crypto_key', '') ); ?>" placeholder="64-märgiline HEX"></td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_spc_title">Kuvatav nimi kassas</label></th>
                                        <td><input type="text" id="swi_spc_title" name="swi_spc_title" class="regular-text" value="<?php echo esc_attr( get_option('swi_spc_title', 'Smartpost kuller') ); ?>"></td>
                                    </tr>
                                </table>
                            </div>
                            <div class="swi-card">
                                <p style="margin:0 0 6px;font-weight:600;font-size:12.5px;">Ühenduse test</p>
                                <p style="margin:0 0 12px;font-size:12px;color:#6b7280;">Kontrollib vaheserveri kaudu ühendust Smartpostiga (rakenduses sisestatud API võtmetega).</p>
                                <button type="button" class="button button-secondary swi-conn-test" id="swi-spc-test-btn" data-action="swi_spc_connection_test"<?php echo $spc_on ? '' : ' disabled title="Lülita Smartpost kuller sisse ja salvesta"'; ?>>Testi ühendust</button>
                                <span class="swi-conn-test-result" style="margin-left:12px;font-size:12.5px;"></span>
                            </div>

                            <!-- Saatja info -->
                            <div class="swi-card" style="margin-bottom:20px;">
                                <p style="margin:0 0 12px;font-weight:600;font-size:13px;">Saatja andmed</p>
                                <table class="form-table">
                                    <tr>
                                        <th style="width:200px;"><label for="swi_spc_sender_name">Saatja nimi</label></th>
                                        <td><input type="text" id="swi_spc_sender_name" name="swi_spc_sender_name" class="regular-text" value="<?php echo esc_attr( get_option('swi_spc_sender_name', '') ); ?>"></td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_spc_sender_phone">Saatja telefon</label></th>
                                        <td><input type="text" id="swi_spc_sender_phone" name="swi_spc_sender_phone" class="regular-text" value="<?php echo esc_attr( get_option('swi_spc_sender_phone', '') ); ?>"></td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_spc_sender_email">Saatja email</label></th>
                                        <td><input type="email" id="swi_spc_sender_email" name="swi_spc_sender_email" class="regular-text" value="<?php echo esc_attr( get_option('swi_spc_sender_email', '') ); ?>"></td>
                                    </tr>
                                </table>
                            </div>

                            <!-- Pakisildi seaded -->
                            <div class="swi-card" style="margin-bottom:20px;">
                                <p style="margin:0 0 4px;font-weight:600;font-size:13px;">Pakisildi seaded</p>
                                <?php $this->render_toggle('swi_spc_auto_send',       'Paki andmed saadetakse automaatselt',            get_option('swi_spc_auto_send')       === 'yes'); ?>
                                <?php $this->render_toggle('swi_spc_add_tracking',    'Lisa jälgimiskood täidetud tellimuse e-mailile', get_option('swi_spc_add_tracking')    === 'yes'); ?>
                                <?php $this->render_toggle('swi_spc_send_label_copy', 'Saada pakisildi koopia e-mailile',               get_option('swi_spc_send_label_copy')  === 'yes'); ?>
                                <table class="form-table" style="margin-top:8px;">
                                    <tr>
                                        <th style="width:230px;"><label for="swi_spc_label_size">Pakisildi mõõt</label></th>
                                        <td>
                                            <select id="swi_spc_label_size" name="swi_spc_label_size">
                                                <?php foreach (['A4' => 'A4', 'A5' => 'A5', 'A6' => 'A6', 'THERMAL' => 'Thermal (102×210)'] as $v => $l) : ?>
                                                <option value="<?php echo esc_attr($v); ?>" <?php selected( get_option('swi_spc_label_size', 'A4'), $v ); ?>><?php echo esc_html($l); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_spc_status_after_label">Olek peale printimist</label></th>
                                        <td>
                                            <select id="swi_spc_status_after_label" name="swi_spc_status_after_label">
                                                <option value="">— Ära muuda —</option>
                                                <?php foreach ( $wc_statuses as $slug => $label ) : ?>
                                                <option value="<?php echo esc_attr($slug); ?>" <?php selected( get_option('swi_spc_status_after_label', ''), $slug ); ?>><?php echo esc_html($label); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_spc_label_email">Koopia e-mail aadress</label></th>
                                        <td><input type="email" id="swi_spc_label_email" name="swi_spc_label_email" class="regular-text" value="<?php echo esc_attr( get_option('swi_spc_label_email', '') ); ?>" placeholder="email@näide.ee"></td>
                                    </tr>
                                </table>
                            </div>

                            <!-- Lubatud riigid + hinnad -->
                            <div class="swi-card" style="margin-bottom:20px;">
                                <p style="margin:0 0 12px;font-weight:600;font-size:13px;">Lubatud riigid ja hinnad</p>
                                <p style="margin:0 0 16px;font-size:12.5px;color:#6b7280;">Märgi riik aktiivseks ja sisesta hinnad (€, km-ta). Tasuta alates: ostukorvi summa millest alates saatmine on tasuta.</p>
                                <table style="border-collapse:collapse;width:100%;font-size:13px;">
                                    <thead>
                                        <tr style="background:#f9f9f9;">
                                            <th style="padding:8px 10px;text-align:left;border:1px solid #e5e7eb;width:100px;">Riik</th>
                                            <?php foreach ($spc_sizes as $sk => $sl) : ?>
                                            <th style="padding:8px 10px;text-align:center;border:1px solid #e5e7eb;"><?php echo esc_html($sl); ?></th>
                                            <?php endforeach; ?>
                                            <th style="padding:8px 10px;text-align:center;border:1px solid #e5e7eb;">Tasuta alates</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    <?php foreach ($spc_cc_list as $cc => $ccname) :
                                        $active = in_array($cc, $spc_countries, true);
                                        $prices = $spc_prices[$cc] ?? [];
                                    ?>
                                        <tr>
                                            <td style="padding:8px 10px;border:1px solid #e5e7eb;">
                                                <label><input type="checkbox" name="swi_spc_countries[]" value="<?php echo esc_attr($cc); ?>" <?php checked($active); ?>> <?php echo esc_html($ccname); ?></label>
                                            </td>
                                            <?php foreach ($spc_sizes as $sk => $sl) : ?>
                                            <td style="padding:6px 8px;border:1px solid #e5e7eb;text-align:center;">
                                                <input type="text" name="swi_spc_price[<?php echo esc_attr($cc); ?>][<?php echo esc_attr($sk); ?>]"
                                                       value="<?php echo esc_attr( $prices[$sk] ?? '' ); ?>"
                                                       style="width:64px;text-align:center;" placeholder="—">
                                            </td>
                                            <?php endforeach; ?>
                                            <td style="padding:6px 8px;border:1px solid #e5e7eb;text-align:center;">
                                                <input type="text" name="swi_spc_price[<?php echo esc_attr($cc); ?>][free]"
                                                       value="<?php echo esc_attr( $prices['free'] ?? '' ); ?>"
                                                       style="width:64px;text-align:center;" placeholder="—">
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                                <p style="margin:10px 0 0;font-size:12px;color:#9ca3af;">XS ≤ 2 kg &nbsp;|&nbsp; S ≤ 5 kg &nbsp;|&nbsp; M ≤ 10 kg &nbsp;|&nbsp; L ≤ 20 kg &nbsp;|&nbsp; XL ≤ 35 kg</p>
                            </div>
                        </div>

                    </div>
                </div><!-- #swi-tab-spc -->

                <div class="swi-tabview" id="swi-tab-iec">
                    <nav class="swi-sidebar">
                        <div class="swi-sidebar-label">Itella kuller EU</div>
                        <div class="swi-nav-item active" data-panel="iec-general" onclick="swiPanel('iec-general', this, 'iec')">
                            <span class="swi-nav-icon">⚙</span> Üldseaded
                        </div>
                    </nav>
                    <div class="swi-content">

                        <div class="swi-panel active" id="swi-panel-iec-general">
                            <div class="swi-section-title">Itella kuller EU – Üldseaded</div>
                            <div class="swi-section-desc">Itella kullerteenus Euroopa riikidesse. Kohaletoimetamine aadressile.</div>
                            <?php
                            $iec_on      = get_option('swi_iec_enable') === 'yes';
                            $iec_prices  = json_decode( get_option('swi_iec_prices', '{}'), true ) ?: [];
                            $iec_sizes   = ['xs' => 'XS', 's' => 'S', 'm' => 'M', 'l' => 'L', 'xl' => 'XL'];
                            $wc_statuses = wc_get_order_statuses();
                            $all_countries = WC()->countries ? WC()->countries->get_countries() : [];
                            ?>

                            <div class="swi-card" style="margin-bottom:20px;">
                                <?php $this->render_toggle('swi_iec_enable', 'Luba Itella kuller EU', $iec_on); ?>
                                <table class="form-table" style="margin-top:16px;">
                                    <tr>
                                        <th style="width:200px;"><label for="swi_iec_license_key">Litsentsi võti</label></th>
                                        <td><input type="text" id="swi_iec_license_key" name="swi_iec_license_key" class="regular-text" value="<?php echo esc_attr( get_option('swi_iec_license_key', '') ); ?>" placeholder="Kopeeri rakenduse litsentsi lehelt"></td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_iec_crypto_key">Krüptovõti (HEX)</label></th>
                                        <td><input type="text" id="swi_iec_crypto_key" name="swi_iec_crypto_key" class="regular-text" value="<?php echo esc_attr( get_option('swi_iec_crypto_key', '') ); ?>" placeholder="64-märgiline HEX"></td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_iec_title">Kuvatav nimi kassas</label></th>
                                        <td><input type="text" id="swi_iec_title" name="swi_iec_title" class="regular-text" value="<?php echo esc_attr( get_option('swi_iec_title', 'Itella kuller EU') ); ?>"></td>
                                    </tr>
                                </table>
                            </div>

                            <div class="swi-card" style="margin-bottom:20px;">
                                <p style="margin:0 0 12px;font-weight:600;font-size:13px;">Saatja andmed</p>
                                <table class="form-table">
                                    <tr>
                                        <th style="width:200px;"><label for="swi_iec_sender_name">Saatja nimi</label></th>
                                        <td><input type="text" id="swi_iec_sender_name" name="swi_iec_sender_name" class="regular-text" value="<?php echo esc_attr( get_option('swi_iec_sender_name', '') ); ?>"></td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_iec_sender_phone">Saatja telefon</label></th>
                                        <td><input type="text" id="swi_iec_sender_phone" name="swi_iec_sender_phone" class="regular-text" value="<?php echo esc_attr( get_option('swi_iec_sender_phone', '') ); ?>"></td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_iec_sender_email">Saatja email</label></th>
                                        <td><input type="email" id="swi_iec_sender_email" name="swi_iec_sender_email" class="regular-text" value="<?php echo esc_attr( get_option('swi_iec_sender_email', '') ); ?>"></td>
                                    </tr>
                                </table>
                            </div>

                            <div class="swi-card" style="margin-bottom:20px;">
                                <p style="margin:0 0 4px;font-weight:600;font-size:13px;">Pakisildi seaded</p>
                                <?php $this->render_toggle('swi_iec_auto_send',       'Paki andmed saadetakse automaatselt',            get_option('swi_iec_auto_send')       === 'yes'); ?>
                                <?php $this->render_toggle('swi_iec_add_tracking',    'Lisa jälgimiskood täidetud tellimuse e-mailile', get_option('swi_iec_add_tracking')    === 'yes'); ?>
                                <?php $this->render_toggle('swi_iec_send_label_copy', 'Saada pakisildi koopia e-mailile',               get_option('swi_iec_send_label_copy') === 'yes'); ?>
                                <table class="form-table" style="margin-top:8px;">
                                    <tr>
                                        <th style="width:230px;"><label for="swi_iec_label_size">Pakisildi mõõt</label></th>
                                        <td>
                                            <select id="swi_iec_label_size" name="swi_iec_label_size">
                                                <?php foreach (['A4' => 'A4', 'A5' => 'A5', 'A6' => 'A6', 'THERMAL' => 'Thermal (102×210)'] as $v => $l) : ?>
                                                <option value="<?php echo esc_attr($v); ?>" <?php selected( get_option('swi_iec_label_size', 'A4'), $v ); ?>><?php echo esc_html($l); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_iec_status_after_label">Olek peale printimist</label></th>
                                        <td>
                                            <select id="swi_iec_status_after_label" name="swi_iec_status_after_label">
                                                <option value="">— Ära muuda —</option>
                                                <?php foreach ( $wc_statuses as $slug => $label ) : ?>
                                                <option value="<?php echo esc_attr($slug); ?>" <?php selected( get_option('swi_iec_status_after_label', ''), $slug ); ?>><?php echo esc_html($label); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_iec_label_email">Koopia e-mail aadress</label></th>
                                        <td><input type="email" id="swi_iec_label_email" name="swi_iec_label_email" class="regular-text" value="<?php echo esc_attr( get_option('swi_iec_label_email', '') ); ?>" placeholder="email@näide.ee"></td>
                                    </tr>
                                </table>
                            </div>

                            <div class="swi-card" style="margin-bottom:20px;">
                                <p style="margin:0 0 4px;font-weight:600;font-size:13px;">Hinnad</p>
                                <p style="margin:0 0 14px;font-size:12.5px;color:#6b7280;">Sisesta hinnad (€, km-ta). Konkreetne riigi rida on tähtsam kui "Kõik ülejäänud riigid". Tasuta alates: ostukorvi summa.</p>
                                <?php
                                $iec_th = 'padding:8px 10px;text-align:center;border:1px solid #e5e7eb;';
                                $iec_td = 'padding:6px 8px;border:1px solid #e5e7eb;text-align:center;';
                                ?>
                                <table style="border-collapse:collapse;width:100%;font-size:13px;" id="swi-iec-price-table">
                                    <thead>
                                        <tr style="background:#f9f9f9;">
                                            <th style="padding:8px 10px;text-align:left;border:1px solid #e5e7eb;min-width:160px;">Riik</th>
                                            <?php foreach ($iec_sizes as $sk => $sl) : ?>
                                            <th style="<?php echo $iec_th; ?>"><?php echo esc_html($sl); ?></th>
                                            <?php endforeach; ?>
                                            <th style="<?php echo $iec_th; ?>">Tasuta alates</th>
                                            <th style="<?php echo $iec_th; ?>width:30px;"></th>
                                        </tr>
                                    </thead>
                                    <tbody id="swi-iec-price-rows">

                                    <?php
                                    // DEFAULT rida — alati esimene, eemaldatav ei ole
                                    $def = $iec_prices['DEFAULT'] ?? [];
                                    $def_on = ($def['enabled'] ?? 'yes') === 'yes';
                                    ?>
                                    <tr data-cc="DEFAULT">
                                        <td style="padding:8px 10px;border:1px solid #e5e7eb;">
                                            <label style="font-weight:600;">
                                                <input type="checkbox" name="swi_iec_price[DEFAULT][enabled]" value="yes" <?php checked($def_on); ?>>
                                                Kõik ülejäänud riigid
                                            </label>
                                        </td>
                                        <?php foreach ($iec_sizes as $sk => $sl) : ?>
                                        <td style="<?php echo $iec_td; ?>">
                                            <input type="text" name="swi_iec_price[DEFAULT][<?php echo esc_attr($sk); ?>]"
                                                   value="<?php echo esc_attr( $def[$sk] ?? '' ); ?>"
                                                   style="width:64px;text-align:center;" placeholder="—">
                                        </td>
                                        <?php endforeach; ?>
                                        <td style="<?php echo $iec_td; ?>">
                                            <input type="text" name="swi_iec_price[DEFAULT][free]"
                                                   value="<?php echo esc_attr( $def['free'] ?? '' ); ?>"
                                                   style="width:64px;text-align:center;" placeholder="—">
                                        </td>
                                        <td style="<?php echo $iec_td; ?>"></td>
                                    </tr>

                                    <?php foreach ($iec_prices as $cc => $row) :
                                        if ($cc === 'DEFAULT') continue;
                                        $cc      = strtoupper($cc);
                                        $ccname  = $all_countries[$cc] ?? $cc;
                                        $row_on  = ($row['enabled'] ?? 'yes') === 'yes';
                                    ?>
                                    <tr data-cc="<?php echo esc_attr($cc); ?>">
                                        <td style="padding:8px 10px;border:1px solid #e5e7eb;">
                                            <label>
                                                <input type="checkbox" name="swi_iec_price[<?php echo esc_attr($cc); ?>][enabled]" value="yes" <?php checked($row_on); ?>>
                                                <?php echo esc_html($ccname); ?>
                                            </label>
                                        </td>
                                        <?php foreach ($iec_sizes as $sk => $sl) : ?>
                                        <td style="<?php echo $iec_td; ?>">
                                            <input type="text" name="swi_iec_price[<?php echo esc_attr($cc); ?>][<?php echo esc_attr($sk); ?>]"
                                                   value="<?php echo esc_attr( $row[$sk] ?? '' ); ?>"
                                                   style="width:64px;text-align:center;" placeholder="—">
                                        </td>
                                        <?php endforeach; ?>
                                        <td style="<?php echo $iec_td; ?>">
                                            <input type="text" name="swi_iec_price[<?php echo esc_attr($cc); ?>][free]"
                                                   value="<?php echo esc_attr( $row['free'] ?? '' ); ?>"
                                                   style="width:64px;text-align:center;" placeholder="—">
                                        </td>
                                        <td style="<?php echo $iec_td; ?>">
                                            <button type="button" onclick="this.closest('tr').remove()"
                                                    style="background:none;border:none;color:#dc2626;font-size:16px;cursor:pointer;padding:2px 6px;" title="Eemalda">×</button>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>

                                    </tbody>
                                </table>

                                <!-- Lisa riik -->
                                <div style="margin-top:10px;display:flex;gap:8px;align-items:center;">
                                    <select id="swi-iec-new-cc" style="max-width:220px;">
                                        <option value="">— Vali riik —</option>
                                        <?php foreach ($all_countries as $c_cc => $c_name) : ?>
                                        <option value="<?php echo esc_attr($c_cc); ?>"><?php echo esc_html($c_name); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="button" class="button button-secondary" onclick="swiIecAddRow()">+ Lisa riik</button>
                                </div>
                                <p style="margin:10px 0 0;font-size:12px;color:#9ca3af;">XS ≤ 2 kg &nbsp;|&nbsp; S ≤ 5 kg &nbsp;|&nbsp; M ≤ 10 kg &nbsp;|&nbsp; L ≤ 20 kg &nbsp;|&nbsp; XL ≤ 35 kg</p>

                                <script>
                                function swiIecAddRow() {
                                    var sel  = document.getElementById('swi-iec-new-cc');
                                    var cc   = sel.value;
                                    var name = sel.options[sel.selectedIndex] ? sel.options[sel.selectedIndex].text : cc;
                                    if (!cc) return;
                                    if (document.querySelector('#swi-iec-price-rows tr[data-cc="' + cc + '"]')) {
                                        alert(name + ' on juba lisatud.');
                                        return;
                                    }
                                    var td   = 'padding:6px 8px;border:1px solid #e5e7eb;text-align:center;';
                                    var sizes = ['xs','s','m','l','xl'];
                                    var html = '<tr data-cc="' + cc + '">';
                                    html += '<td style="padding:8px 10px;border:1px solid #e5e7eb;">';
                                    html += '<label><input type="checkbox" name="swi_iec_price[' + cc + '][enabled]" value="yes" checked> ' + name + '</label>';
                                    html += '</td>';
                                    sizes.forEach(function(sz) {
                                        html += '<td style="' + td + '"><input type="text" name="swi_iec_price[' + cc + '][' + sz + ']" style="width:64px;text-align:center;" placeholder="—"></td>';
                                    });
                                    html += '<td style="' + td + '"><input type="text" name="swi_iec_price[' + cc + '][free]" style="width:64px;text-align:center;" placeholder="—"></td>';
                                    html += '<td style="' + td + '"><button type="button" onclick="this.closest(\'tr\').remove()" style="background:none;border:none;color:#dc2626;font-size:16px;cursor:pointer;padding:2px 6px;" title="Eemalda">×</button></td>';
                                    html += '</tr>';
                                    document.getElementById('swi-iec-price-rows').insertAdjacentHTML('beforeend', html);
                                    sel.value = '';
                                }
                                </script>
                            </div>
                        </div>

                    </div>
                </div><!-- #swi-tab-iec -->

                <!-- ══ TAB: OMNIVA KULLER ══ -->
                <div class="swi-tabview" id="swi-tab-omniva">
                    <nav class="swi-sidebar">
                        <div class="swi-sidebar-label">Omniva kuller</div>
                        <div class="swi-nav-item active" data-panel="omniva-general" onclick="swiPanel('omniva-general', this, 'omniva')">
                            <span class="swi-nav-icon">⚙</span> Üldseaded
                        </div>
                    </nav>
                    <div class="swi-content">

                        <div class="swi-panel active" id="swi-panel-omniva-general">
                            <div class="swi-section-title">Omniva kuller – Üldseaded</div>
                            <div class="swi-section-desc">Omniva kullerteenus. Kohaletoimetamine aadressile.</div>
                            <?php
                            $omniva_on      = get_option('swi_omniva_enable') === 'yes';
                            $omniva_prices  = json_decode( get_option('swi_omniva_prices', '{}'), true ) ?: [];
                            $omniva_sizes   = ['xs' => 'XS', 's' => 'S', 'm' => 'M', 'l' => 'L', 'xl' => 'XL'];
                            $wc_statuses_om = wc_get_order_statuses();
                            $all_countries_om = WC()->countries ? WC()->countries->get_countries() : [];
                            ?>

                            <div class="swi-card" style="margin-bottom:20px;">
                                <?php $this->render_toggle('swi_omniva_enable', 'Luba Omniva kuller', $omniva_on); ?>
                                <table class="form-table" style="margin-top:16px;">
                                    <tr>
                                        <th style="width:200px;"><label for="swi_omniva_license_key">Litsentsi võti</label></th>
                                        <td><input type="text" id="swi_omniva_license_key" name="swi_omniva_license_key" class="regular-text" value="<?php echo esc_attr( get_option('swi_omniva_license_key', '') ); ?>" placeholder="Kopeeri rakenduse litsentsi lehelt"></td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_omniva_crypto_key">Krüptovõti (HEX)</label></th>
                                        <td><input type="text" id="swi_omniva_crypto_key" name="swi_omniva_crypto_key" class="regular-text" value="<?php echo esc_attr( get_option('swi_omniva_crypto_key', '') ); ?>" placeholder="64-märgiline HEX"></td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_omniva_title">Kuvatav nimi kassas</label></th>
                                        <td><input type="text" id="swi_omniva_title" name="swi_omniva_title" class="regular-text" value="<?php echo esc_attr( get_option('swi_omniva_title', 'Omniva kuller') ); ?>"></td>
                                    </tr>
                                </table>
                            </div>

                            <div class="swi-card" style="margin-bottom:20px;">
                                <p style="margin:0 0 12px;font-weight:600;font-size:13px;">Saatja andmed</p>
                                <table class="form-table">
                                    <tr>
                                        <th style="width:200px;"><label for="swi_omniva_sender_name">Saatja nimi</label></th>
                                        <td><input type="text" id="swi_omniva_sender_name" name="swi_omniva_sender_name" class="regular-text" value="<?php echo esc_attr( get_option('swi_omniva_sender_name', '') ); ?>"></td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_omniva_sender_phone">Saatja telefon</label></th>
                                        <td><input type="text" id="swi_omniva_sender_phone" name="swi_omniva_sender_phone" class="regular-text" value="<?php echo esc_attr( get_option('swi_omniva_sender_phone', '') ); ?>"></td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_omniva_sender_email">Saatja email</label></th>
                                        <td><input type="email" id="swi_omniva_sender_email" name="swi_omniva_sender_email" class="regular-text" value="<?php echo esc_attr( get_option('swi_omniva_sender_email', '') ); ?>"></td>
                                    </tr>
                                </table>
                            </div>

                            <div class="swi-card" style="margin-bottom:20px;">
                                <p style="margin:0 0 4px;font-weight:600;font-size:13px;">Pakisildi seaded</p>
                                <?php $this->render_toggle('swi_omniva_auto_send',       'Paki andmed saadetakse automaatselt',            get_option('swi_omniva_auto_send')       === 'yes'); ?>
                                <?php $this->render_toggle('swi_omniva_add_tracking',    'Lisa jälgimiskood täidetud tellimuse e-mailile', get_option('swi_omniva_add_tracking')    === 'yes'); ?>
                                <?php $this->render_toggle('swi_omniva_send_label_copy', 'Saada pakisildi koopia e-mailile',               get_option('swi_omniva_send_label_copy') === 'yes'); ?>
                                <table class="form-table" style="margin-top:8px;">
                                    <tr>
                                        <th style="width:230px;"><label for="swi_omniva_label_size">Pakisildi mõõt</label></th>
                                        <td>
                                            <select id="swi_omniva_label_size" name="swi_omniva_label_size">
                                                <?php foreach (['A4' => 'A4', 'A5' => 'A5', 'A6' => 'A6', 'THERMAL' => 'Thermal (102×210)'] as $v => $l) : ?>
                                                <option value="<?php echo esc_attr($v); ?>" <?php selected( get_option('swi_omniva_label_size', 'A4'), $v ); ?>><?php echo esc_html($l); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_omniva_status_after_label">Olek peale printimist</label></th>
                                        <td>
                                            <select id="swi_omniva_status_after_label" name="swi_omniva_status_after_label">
                                                <option value="">— Ära muuda —</option>
                                                <?php foreach ( $wc_statuses_om as $slug => $label ) : ?>
                                                <option value="<?php echo esc_attr($slug); ?>" <?php selected( get_option('swi_omniva_status_after_label', ''), $slug ); ?>><?php echo esc_html($label); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                    </tr>
                                    <tr>
                                        <th><label for="swi_omniva_label_email">Koopia e-mail aadress</label></th>
                                        <td><input type="email" id="swi_omniva_label_email" name="swi_omniva_label_email" class="regular-text" value="<?php echo esc_attr( get_option('swi_omniva_label_email', '') ); ?>" placeholder="email@näide.ee"></td>
                                    </tr>
                                </table>
                            </div>

                            <div class="swi-card" style="margin-bottom:20px;">
                                <p style="margin:0 0 4px;font-weight:600;font-size:13px;">Hinnad</p>
                                <p style="margin:0 0 14px;font-size:12.5px;color:#6b7280;">Sisesta hinnad (€, km-ta). Konkreetne riigi rida on tähtsam kui "Kõik ülejäänud riigid". Tasuta alates: ostukorvi summa.</p>
                                <?php
                                $omniva_th = 'padding:8px 10px;text-align:center;border:1px solid #e5e7eb;';
                                $omniva_td = 'padding:6px 8px;border:1px solid #e5e7eb;text-align:center;';
                                ?>
                                <table style="border-collapse:collapse;width:100%;font-size:13px;" id="swi-omniva-price-table">
                                    <thead>
                                        <tr style="background:#f9f9f9;">
                                            <th style="padding:8px 10px;text-align:left;border:1px solid #e5e7eb;min-width:160px;">Riik</th>
                                            <?php foreach ($omniva_sizes as $sk => $sl) : ?>
                                            <th style="<?php echo $omniva_th; ?>"><?php echo esc_html($sl); ?></th>
                                            <?php endforeach; ?>
                                            <th style="<?php echo $omniva_th; ?>">Tasuta alates</th>
                                            <th style="<?php echo $omniva_th; ?>width:30px;"></th>
                                        </tr>
                                    </thead>
                                    <tbody id="swi-omniva-price-rows">

                                    <?php
                                    $om_def    = $omniva_prices['DEFAULT'] ?? [];
                                    $om_def_on = ($om_def['enabled'] ?? 'yes') === 'yes';
                                    ?>
                                    <tr data-cc="DEFAULT">
                                        <td style="padding:8px 10px;border:1px solid #e5e7eb;">
                                            <label style="font-weight:600;">
                                                <input type="checkbox" name="swi_omniva_price[DEFAULT][enabled]" value="yes" <?php checked($om_def_on); ?>>
                                                Kõik ülejäänud riigid
                                            </label>
                                        </td>
                                        <?php foreach ($omniva_sizes as $sk => $sl) : ?>
                                        <td style="<?php echo $omniva_td; ?>">
                                            <input type="text" name="swi_omniva_price[DEFAULT][<?php echo esc_attr($sk); ?>]"
                                                   value="<?php echo esc_attr( $om_def[$sk] ?? '' ); ?>"
                                                   style="width:64px;text-align:center;" placeholder="—">
                                        </td>
                                        <?php endforeach; ?>
                                        <td style="<?php echo $omniva_td; ?>">
                                            <input type="text" name="swi_omniva_price[DEFAULT][free]"
                                                   value="<?php echo esc_attr( $om_def['free'] ?? '' ); ?>"
                                                   style="width:64px;text-align:center;" placeholder="—">
                                        </td>
                                        <td style="<?php echo $omniva_td; ?>"></td>
                                    </tr>

                                    <?php foreach ($omniva_prices as $cc => $row) :
                                        if ($cc === 'DEFAULT') continue;
                                        $cc      = strtoupper($cc);
                                        $ccname  = $all_countries_om[$cc] ?? $cc;
                                        $row_on  = ($row['enabled'] ?? 'yes') === 'yes';
                                    ?>
                                    <tr data-cc="<?php echo esc_attr($cc); ?>">
                                        <td style="padding:8px 10px;border:1px solid #e5e7eb;">
                                            <label>
                                                <input type="checkbox" name="swi_omniva_price[<?php echo esc_attr($cc); ?>][enabled]" value="yes" <?php checked($row_on); ?>>
                                                <?php echo esc_html($ccname); ?>
                                            </label>
                                        </td>
                                        <?php foreach ($omniva_sizes as $sk => $sl) : ?>
                                        <td style="<?php echo $omniva_td; ?>">
                                            <input type="text" name="swi_omniva_price[<?php echo esc_attr($cc); ?>][<?php echo esc_attr($sk); ?>]"
                                                   value="<?php echo esc_attr( $row[$sk] ?? '' ); ?>"
                                                   style="width:64px;text-align:center;" placeholder="—">
                                        </td>
                                        <?php endforeach; ?>
                                        <td style="<?php echo $omniva_td; ?>">
                                            <input type="text" name="swi_omniva_price[<?php echo esc_attr($cc); ?>][free]"
                                                   value="<?php echo esc_attr( $row['free'] ?? '' ); ?>"
                                                   style="width:64px;text-align:center;" placeholder="—">
                                        </td>
                                        <td style="<?php echo $omniva_td; ?>">
                                            <button type="button" onclick="this.closest('tr').remove()"
                                                    style="background:none;border:none;color:#dc2626;font-size:16px;cursor:pointer;padding:2px 6px;" title="Eemalda">×</button>
                                        </td>
                                    </tr>
                                    <?php endforeach; ?>

                                    </tbody>
                                </table>

                                <div style="margin-top:10px;display:flex;gap:8px;align-items:center;">
                                    <select id="swi-omniva-new-cc" style="max-width:220px;">
                                        <option value="">— Vali riik —</option>
                                        <?php foreach ($all_countries_om as $c_cc => $c_name) : ?>
                                        <option value="<?php echo esc_attr($c_cc); ?>"><?php echo esc_html($c_name); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button type="button" class="button button-secondary" onclick="swiOmnivaAddRow()">+ Lisa riik</button>
                                </div>
                                <p style="margin:10px 0 0;font-size:12px;color:#9ca3af;">XS ≤ 2 kg &nbsp;|&nbsp; S ≤ 5 kg &nbsp;|&nbsp; M ≤ 10 kg &nbsp;|&nbsp; L ≤ 20 kg &nbsp;|&nbsp; XL ≤ 35 kg</p>

                                <script>
                                function swiOmnivaAddRow() {
                                    var sel  = document.getElementById('swi-omniva-new-cc');
                                    var cc   = sel.value;
                                    var name = sel.options[sel.selectedIndex] ? sel.options[sel.selectedIndex].text : cc;
                                    if (!cc) return;
                                    if (document.querySelector('#swi-omniva-price-rows tr[data-cc="' + cc + '"]')) {
                                        alert(name + ' on juba lisatud.');
                                        return;
                                    }
                                    var td   = 'padding:6px 8px;border:1px solid #e5e7eb;text-align:center;';
                                    var sizes = ['xs','s','m','l','xl'];
                                    var html = '<tr data-cc="' + cc + '">';
                                    html += '<td style="padding:8px 10px;border:1px solid #e5e7eb;">';
                                    html += '<label><input type="checkbox" name="swi_omniva_price[' + cc + '][enabled]" value="yes" checked> ' + name + '</label>';
                                    html += '</td>';
                                    sizes.forEach(function(sz) {
                                        html += '<td style="' + td + '"><input type="text" name="swi_omniva_price[' + cc + '][' + sz + ']" style="width:64px;text-align:center;" placeholder="—"></td>';
                                    });
                                    html += '<td style="' + td + '"><input type="text" name="swi_omniva_price[' + cc + '][free]" style="width:64px;text-align:center;" placeholder="—"></td>';
                                    html += '<td style="' + td + '"><button type="button" onclick="this.closest(\'tr\').remove()" style="background:none;border:none;color:#dc2626;font-size:16px;cursor:pointer;padding:2px 6px;" title="Eemalda">×</button></td>';
                                    html += '</tr>';
                                    document.getElementById('swi-omniva-price-rows').insertAdjacentHTML('beforeend', html);
                                    sel.value = '';
                                }
                                </script>
                            </div>
                        </div>

                    </div>
                </div><!-- #swi-tab-omniva -->

            </div><!-- .swi-frame -->

            <script>
            function swiTab(tab, el) {
                document.querySelectorAll('.swi-tab').forEach(function(t){ t.classList.remove('active'); });
                document.querySelectorAll('.swi-tabview').forEach(function(v){ v.classList.remove('active'); });
                el.classList.add('active');
                var view = document.getElementById('swi-tab-' + tab);
                if (view) view.classList.add('active');
            }
            function swiPanel(key, el, tab) {
                var view = document.getElementById('swi-tab-' + tab);
                if (!view) return;
                view.querySelectorAll('.swi-nav-item').forEach(function(n){ n.classList.remove('active'); });
                view.querySelectorAll('.swi-panel').forEach(function(p){ p.classList.remove('active'); });
                el.classList.add('active');
                var panel = document.getElementById('swi-panel-' + key);
                if (panel) panel.classList.add('active');
            }
            function swiNotify(msg, type) {
                var n = document.createElement('div');
                n.textContent = msg;
                n.style.cssText = 'position:fixed;top:32px;right:24px;z-index:99999;padding:12px 18px;border-radius:4px;font-size:13px;font-weight:500;max-width:360px;box-shadow:0 2px 8px rgba(0,0,0,.2);'
                    + (type === 'error' ? 'background:#b32d2e;color:#fff;' : 'background:#0a6b23;color:#fff;');
                document.body.appendChild(n);
                setTimeout(function(){ n.style.transition='opacity .4s'; n.style.opacity='0'; setTimeout(function(){ n.remove(); }, 400); }, 5000);
            }

            // WooCommerce seab window.onbeforeunload kui vorm on "dirty".
            // Clearime KÕIK beforeunload handlerid iga kord kui meie vorm submitib.
            jQuery('#mainform').on('submit', function() {
                window.onbeforeunload = null;
                jQuery(window).off('beforeunload beforeunload.admin_settings beforeunload.wc_settings');
            });

            document.addEventListener('DOMContentLoaded', function() {
                var btn = document.getElementById('swi-sync-btn');
                if (!btn) return;
                btn.addEventListener('click', function() {
                    var spinner = document.getElementById('swi-sync-spinner');
                    var result  = document.getElementById('swi-sync-result');
                    btn.disabled = true;
                    spinner.style.display = 'inline';
                    result.innerHTML = '';
                    jQuery.post(ajaxurl, {
                        action: 'swi_merit_sync_check',
                        security: MyAjax.nonce
                    }, function(resp) {
                        btn.disabled = false;
                        spinner.style.display = 'none';
                        if (!resp.success) {
                            result.innerHTML = '<div class="swi-alert err">⚠ ' + (resp.data && resp.data.error ? resp.data.error : 'Viga') + '</div>';
                            return;
                        }
                        var rows = resp.data.rows;
                        var missing = rows.filter(function(r){ return !r.in_merit; });

                        if (missing.length === 0) {
                            result.innerHTML = '';
                            swiNotify('Kõik arved on Merit Aktivaga sünkroniseeritud ✓', 'ok');
                            return;
                        }

                        var html = '<p style="margin:0 0 8px;display:flex;gap:10px;align-items:center;flex-wrap:wrap;">'
                            + '<span style="color:#b32d2e"><strong>' + missing.length + ' arvet</strong> puudub Meritist</span>'
                            + '<button type="button" class="button button-primary button-small" id="swi-resend-all">Saada kõik puuduvad (' + missing.length + ')</button>'
                            + '<span id="swi-resend-progress" style="font-size:12px;color:#6b7280;"></span></p>';
                        html += '<table class="widefat striped" style="max-width:860px;">'
                            + '<thead><tr><th>Arve nr</th><th>Kuupäev</th><th>Summa</th><th>Saadetud</th><th></th></tr></thead><tbody>';
                        missing.forEach(function(r) {
                            html += '<tr>'
                                + '<td><a href="admin.php?page=wc-orders&action=edit&id=' + r.order_id + '" target="_blank">' + r.invoice_no + '</a></td>'
                                + '<td>' + r.date + '</td>'
                                + '<td>' + r.total + '</td>'
                                + '<td style="font-size:11px;color:#666">' + (r.meta_sent || '—') + '</td>'
                                + '<td><button type="button" class="button button-small swi-resend-btn" data-id="' + r.order_id + '">Saada uuesti</button></td>'
                                + '</tr>';
                        });
                        html += '</tbody></table>';
                        result.innerHTML = html;

                        var meritErrors = {
                            'Korduv arve number': 'See arve on Meriti juba olemas. Kui soovid uuesti saata, kustuta arve esmalt Merit Aktivas.',
                            'Ridade summa ei võrdu arve summaga': 'Arve ridade kogusumma ei klapi arvele märgitud summaga. Kontrolli toodete hindu WooCommerce-is.',
                            'Periood liiga pikk': 'Päringus valitud ajaperiood on liiga pikk — Merit lubab korraga max 3 kuud.',
                            'kaubakoodi liiga pikk': 'Toote SKU kood on liiga pikk (max 20 tähemärki). Lühenda SKU-d WooCommerce toote seadetes.'
                        };
                        function swiFriendlyError(d) {
                            d = d || {};
                            var raw = (d.response && d.response.result && d.response.result.merit_message)
                                || (d.response && d.response.result && d.response.result.body)
                                || d.merit_message || d.message || d.error || '';
                            var friendly = '';
                            Object.keys(meritErrors).forEach(function(key) { if (raw.indexOf(key) !== -1) friendly = meritErrors[key]; });
                            return friendly || ('Merit Aktiva tagastas vea: ' + (raw || 'tundmatu viga'));
                        }

                        // Üks saatmine (rea nupp ja "Saada kõik" kasutavad sama) — tagastab Promise<bool>
                        function swiResend(b) {
                            return new Promise(function(resolve) {
                                var orderId = b.getAttribute('data-id');
                                var row = b.closest('tr');
                                b.disabled = true;
                                b.textContent = 'Saadan...';
                                jQuery.post(ajaxurl, {
                                    action: 'swi_merit_sync_resend',
                                    security: MyAjax.nonce,
                                    order_id: orderId
                                }, function(r2) {
                                    if (r2.success) {
                                        row.cells[3].innerHTML = '<span style="color:#0a6b23">✓ Saadetud</span>';
                                        row.cells[4].innerHTML = '';
                                        resolve(true);
                                    } else {
                                        b.textContent = 'Saada uuesti';
                                        b.disabled = false;
                                        row.cells[3].innerHTML = '<span style="color:#b32d2e">✗ ' + jQuery('<div>').text(swiFriendlyError(r2.data)).html() + '</span>';
                                        resolve(false);
                                    }
                                }).fail(function() {
                                    b.textContent = 'Saada uuesti';
                                    b.disabled = false;
                                    row.cells[3].innerHTML = '<span style="color:#b32d2e">✗ Serveri viga</span>';
                                    resolve(false);
                                });
                            });
                        }

                        result.querySelectorAll('.swi-resend-btn').forEach(function(b) {
                            b.addEventListener('click', function() {
                                var orderId = b.getAttribute('data-id');
                                swiResend(b).then(function(ok) {
                                    swiNotify(ok ? 'Arve ' + orderId + ' edastatud Merit Aktivasse.' : 'Arve ' + orderId + ' saatmine ebaõnnestus — põhjus on tabelis.', ok ? 'ok' : 'error');
                                });
                            });
                        });

                        // Saada kõik puuduvad: ükshaaval (Meriti päringulimiit), edenemine ja kokkuvõte
                        var allBtn = document.getElementById('swi-resend-all');
                        allBtn.addEventListener('click', function() {
                            var queue = Array.prototype.slice.call(result.querySelectorAll('.swi-resend-btn')).filter(function(b) { return !b.disabled; });
                            if (!queue.length) return;
                            var progress = document.getElementById('swi-resend-progress');
                            var ok = 0, fail = 0, i = 0;
                            allBtn.disabled = true;
                            (function next() {
                                if (i >= queue.length) {
                                    progress.textContent = 'Valmis: saadetud ' + ok + ', ebaõnnestus ' + fail + '.';
                                    allBtn.disabled = fail === 0;
                                    if (fail) allBtn.textContent = 'Proovi ebaõnnestunuid uuesti (' + fail + ')';
                                    swiNotify('Saadetud ' + ok + ', ebaõnnestus ' + fail + '.', fail ? 'error' : 'ok');
                                    return;
                                }
                                progress.textContent = 'Saadan ' + (i + 1) + '/' + queue.length + '…';
                                swiResend(queue[i++]).then(function(res) {
                                    if (res) ok++; else fail++;
                                    setTimeout(next, 300);
                                });
                            })();
                        });
                    });
                });
            });

            function swiToggle(id) {
                var h = document.getElementById('swi_h_' + id);
                var t = document.getElementById('swi_t_' + id);
                var l = document.getElementById('swi_l_' + id);
                var on = h.value !== 'yes';
                h.value = on ? 'yes' : 'no';
                t.classList.toggle('on', on);
                l.textContent = on ? 'Lubatud' : 'Keelatud';
            }

            // Raami kõrgus = aknast allesjäänud ala miinus WP jalus (üleval on WP admin riba + WooCommerce'i
            // päis, mida fikseeritud 100vh - 32px ei arvesta — raam ulatus jaluse alla)
            (function() {
                function swiFitFrame() {
                    var f = document.querySelector('.swi-frame');
                    if (!f) return;
                    var footer  = document.getElementById('wpfooter');
                    var footerH = footer ? footer.offsetHeight : 0;
                    document.documentElement.style.setProperty('--swi-footer-h', footerH + 'px');
                    // Mobiilis kõrgus loomulik (CSS), sisu kerib koos lehega
                    if (window.matchMedia('(max-width: 782px)').matches) { f.style.height = ''; return; }
                    var top = f.getBoundingClientRect().top + window.scrollY;
                    f.style.height = Math.max(400, window.innerHeight - top - footerH) + 'px';
                }
                document.addEventListener('DOMContentLoaded', swiFitFrame);
                window.addEventListener('load', swiFitFrame);
                window.addEventListener('resize', swiFitFrame);
            })();

            // Meriti makseviiside laadimine ja laoseisu sünkroonimine (sama muster mis ladudel)
            document.addEventListener('DOMContentLoaded', function() {
                function swiAjaxBtn(btnId, spinnerId, action, onOk) {
                    var btn = document.getElementById(btnId);
                    if (!btn) return;
                    btn.addEventListener('click', function() {
                        var spinner = document.getElementById(spinnerId);
                        btn.disabled = true;
                        if (spinner) spinner.style.display = 'inline';
                        jQuery.post(ajaxurl, { action: action, security: MyAjax.nonce }, function(resp) {
                            btn.disabled = false;
                            if (spinner) spinner.style.display = 'none';
                            if (!resp.success) {
                                swiNotify((resp.data && resp.data.error) ? resp.data.error : 'Päring ebaõnnestus', 'error');
                                return;
                            }
                            onOk(resp.data);
                        }).fail(function() {
                            btn.disabled = false;
                            if (spinner) spinner.style.display = 'none';
                            swiNotify('Serveri viga', 'error');
                        });
                    });
                }
                swiAjaxBtn('swi-load-paytypes-btn', 'swi-paytypes-spinner', 'swi_merit_load_payment_types', function(d) {
                    swiNotify(d.payment_types.length + ' makseviisi laaditud.', 'ok');
                    setTimeout(function() { window.location.reload(); }, 800);
                });
                swiAjaxBtn('swi-sync-stock-btn', 'swi-stock-spinner', 'swi_merit_sync_stock', function(d) {
                    swiNotify('Laoseis: kontrollitud ' + d.checked + ', uuendatud ' + d.updated + '.', 'ok');
                });
            });

            // Meriti ladude laadimine — valikud joonistatakse vahemälust, seega laadime lehe uuesti
            document.addEventListener('DOMContentLoaded', function() {
                var locBtn = document.getElementById('swi-load-locations-btn');
                if (!locBtn) return;
                locBtn.addEventListener('click', function() {
                    var spinner = document.getElementById('swi-locations-spinner');
                    locBtn.disabled = true;
                    if (spinner) spinner.style.display = 'inline';
                    jQuery.post(ajaxurl, { action: 'swi_merit_load_locations', security: MyAjax.nonce }, function(resp) {
                        locBtn.disabled = false;
                        if (spinner) spinner.style.display = 'none';
                        if (!resp.success) {
                            swiNotify((resp.data && resp.data.error) ? resp.data.error : 'Ladude laadimine ebaõnnestus', 'error');
                            return;
                        }
                        swiNotify(resp.data.locations.length + ' ladu laaditud.', 'ok');
                        setTimeout(function() { window.location.reload(); }, 800);
                    }).fail(function() {
                        locBtn.disabled = false;
                        if (spinner) spinner.style.display = 'none';
                        swiNotify('Ladude laadimine ebaõnnestus', 'error');
                    });
                });
            });

            // Feature 1: Merit VAT koodide laadimine
            document.addEventListener('DOMContentLoaded', function() {
                var vatBtn = document.getElementById('swi-load-vatcodes-btn');
                if (vatBtn) {
                    vatBtn.addEventListener('click', function() {
                        var spinner = document.getElementById('swi-vatcodes-spinner');
                        vatBtn.disabled = true;
                        if (spinner) spinner.style.display = 'inline';
                        jQuery.post(ajaxurl, {
                            action: 'swi_merit_load_vatcodes',
                            security: MyAjax.nonce
                        }, function(resp) {
                            vatBtn.disabled = false;
                            if (spinner) spinner.style.display = 'none';
                            if (!resp.success) {
                                swiNotify((resp.data && resp.data.error) ? resp.data.error : 'VAT koodide laadimine ebaõnnestus', 'error');
                                return;
                            }
                            var vatcodes = resp.data.vatcodes;
                            if (!vatcodes || vatcodes.length === 0) {
                                swiNotify('Ühtegi VAT koodi ei leitud.', 'error');
                                return;
                            }
                            // Lisa iga VAT koodi jaoks rida maksukaardistuse tabelisse
                            var taxKey = '<?php echo esc_js($this->opt_tax_map); ?>';
                            var tbody = document.querySelector('#swi-panel-merit-taxes table.widefat tbody');
                            if (!tbody) { swiNotify('Maksude tabelit ei leitud.', 'error'); return; }
                            // Eemalda vigased read (varasem laadimine pani UUID asemele maksu koodi, nt "24%")
                            var guidRe = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
                            var haveRates = {};
                            tbody.querySelectorAll('tr').forEach(function(tr) {
                                var u = tr.querySelector('[name$="[uuid]"]');
                                var r = tr.querySelector('input[name$="[rate]"]');
                                if (!u || !u.value) return;
                                if (!guidRe.test(u.value)) { tr.remove(); return; }
                                if (r && r.value !== '') haveRates[parseFloat(r.value)] = true;
                            });
                            // Üks rida määra kohta: ainult kohalikud aktiivsed maksud, eelistades standardkoodi ("24%")
                            var added = 0;
                            var all = vatcodes.filter(function(vc) { return vc.Id && !vc.NonActive; });
                            // Standardmaks eelistatud: kood "24%" ja nimi "24% käibemaks" (nt 0% puhul mitte "Kauba eksport…")
                            var score = function(vc) { var p = vc.TaxPct + '%'; return (vc.Code === p ? 1 : 0) + ((vc.Name || '').toLowerCase().indexOf(p + ' käibemaks') === 0 ? 2 : 0); };
                            vatcodes = all.filter(function(vc) { return !vc.CountryId; })
                                .sort(function(a, b) { return score(b) - score(a); });
                            var esc = function(t) { return String(t).replace(/[&<>"]/g, function(c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]; }); };
                            var optionsHtml = function(selId) {
                                var h = '<option value="">— vali Meriti maks —</option>';
                                all.slice().sort(function(a, b) { return (a.TaxPct - b.TaxPct) || String(a.Name).localeCompare(String(b.Name)); })
                                    .forEach(function(vc) {
                                        var label = (vc.Name || vc.Code || vc.Id) + ' — ' + parseFloat(vc.TaxPct) + '%';
                                        h += '<option value="' + esc(vc.Id) + '" data-pct="' + esc(parseFloat(vc.TaxPct)) + '"' + (vc.Id === selId ? ' selected' : '') + '>' + esc(label) + '</option>';
                                    });
                                return h;
                            };
                            vatcodes.forEach(function(vc) {
                                var rate = parseFloat(vc.TaxPct);
                                if (isNaN(rate) || haveRates[rate]) return;
                                haveRates[rate] = true; added++;
                                var uid = 'vat_' + Date.now() + '_' + Math.random().toString(36).substr(2, 5);
                                var uuid = vc.Id;
                                var tr = document.createElement('tr');
                                tr.innerHTML =
                                    '<td><input type="number" name="'+taxKey+'['+uid+'][rate]" value="'+rate+'" style="width:70px" min="0" max="100"></td>'
                                    + '<td><select name="'+taxKey+'['+uid+'][uuid]" class="swi-tax-uuid" style="width:100%">'+optionsHtml(uuid)+'</select></td>'
                                    + '<td><select name="'+taxKey+'['+uid+'][is_default]"><option value="">Ei</option><option value="yes">Jah</option></select></td>'
                                    + '<td><button type="button" onclick="this.closest(\'tr\').remove()" style="background:none;border:none;cursor:pointer;color:#b32d2e;font-size:16px" title="Kustuta">✕</button></td>';
                                tbody.appendChild(tr);
                            });
                            swiNotify(added + ' maksumäära lisatud tabelisse. Märgi üks vaikimisi ja salvesta seaded.', 'ok');
                        }).fail(function() {
                            vatBtn.disabled = false;
                            if (spinner) spinner.style.display = 'none';
                            swiNotify('Serveri viga VAT koodide laadimisel.', 'error');
                        });
                    });
                }

                // Simplebooks: pangakontode laadimine (Maksed paneel)
                var sbAccBtn = document.getElementById('swi-sb-load-accounts');
                if (sbAccBtn) {
                    sbAccBtn.addEventListener('click', function() {
                        var sp = document.getElementById('swi-sb-accounts-spinner');
                        sbAccBtn.disabled = true; if (sp) sp.style.display = 'inline';
                        jQuery.post(ajaxurl, { action: 'swi_sb_load_accounts', security: MyAjax.nonce }, function(resp) {
                            sbAccBtn.disabled = false; if (sp) sp.style.display = 'none';
                            if (!resp.success) { swiNotify((resp.data && resp.data.error) || 'Kontode laadimine ebaõnnestus', 'error'); return; }
                            swiNotify(resp.data.count + ' kontot laaditud.', 'ok');
                            setTimeout(function() { window.location.reload(); }, 800);
                        }).fail(function() {
                            sbAccBtn.disabled = false; if (sp) sp.style.display = 'none';
                            swiNotify('Serveri viga kontode laadimisel.', 'error');
                        });
                    });
                }

                // Simplebooks: ladude laadimine ja laoseisu sünk (Laod paneel)
                var sbWhBtn = document.getElementById('swi-sb-load-warehouses');
                if (sbWhBtn) {
                    sbWhBtn.addEventListener('click', function() {
                        sbWhBtn.disabled = true;
                        jQuery.post(ajaxurl, { action: 'swi_sb_load_warehouses', security: MyAjax.nonce }, function(resp) {
                            sbWhBtn.disabled = false;
                            if (!resp.success) { swiNotify((resp.data && resp.data.error) || 'Ladude laadimine ebaõnnestus', 'error'); return; }
                            swiNotify(resp.data.count + ' ladu laaditud.', 'ok');
                            setTimeout(function() { window.location.reload(); }, 800);
                        }).fail(function() { sbWhBtn.disabled = false; swiNotify('Serveri viga ladude laadimisel.', 'error'); });
                    });
                }
                var sbVtBtn = document.getElementById('swi-sb-load-vat-types');
                if (sbVtBtn) {
                    sbVtBtn.addEventListener('click', function() {
                        sbVtBtn.disabled = true;
                        jQuery.post(ajaxurl, { action: 'swi_sb_load_vat_types', security: MyAjax.nonce }, function(resp) {
                            sbVtBtn.disabled = false;
                            if (!resp.success) { swiNotify((resp.data && resp.data.error) || 'KM tüüpide laadimine ebaõnnestus', 'error'); return; }
                            swiNotify(resp.data.count + ' KM tüüpi laaditud.', 'ok');
                            setTimeout(function() { window.location.reload(); }, 800);
                        }).fail(function() { sbVtBtn.disabled = false; swiNotify('Serveri viga KM tüüpide laadimisel.', 'error'); });
                    });
                }
                // Smart Accounts: nimekirjade laadimine + laoseisu sünk
                document.querySelectorAll('.swi-sa-load').forEach(function(b) {
                    b.addEventListener('click', function() {
                        b.disabled = true;
                        jQuery.post(ajaxurl, { action: 'swi_sa_load_list', what: b.getAttribute('data-what'), security: jQuery('#swi_sa_nonce').val() }, function(resp) {
                            b.disabled = false;
                            if (!resp.success) { swiNotify((resp.data && resp.data.error) || 'Laadimine ebaõnnestus', 'error'); return; }
                            swiNotify(resp.data.count + ' kirjet laaditud. Leht laeb uuesti…', 'ok');
                            setTimeout(function() { window.location.reload(); }, 900);
                        }).fail(function() { b.disabled = false; swiNotify('Serveri viga laadimisel.', 'error'); });
                    });
                });
                var saStockBtn = document.getElementById('swi-sa-sync-stock');
                if (saStockBtn) {
                    saStockBtn.addEventListener('click', function() {
                        saStockBtn.disabled = true;
                        jQuery.post(ajaxurl, { action: 'swi_sa_sync_stock', security: jQuery('#swi_sa_nonce').val() }, function(resp) {
                            saStockBtn.disabled = false;
                            if (!resp.success) { swiNotify((resp.data && resp.data.error) || 'Laoseisu sünk ebaõnnestus', 'error'); return; }
                            var d = resp.data;
                            swiNotify('Laos ' + d.in_warehouse + ' artiklit, kontrollitud ' + d.checked + ', uuendatud ' + d.updated + '.', 'ok');
                        }).fail(function() { saStockBtn.disabled = false; swiNotify('Serveri viga laoseisu sünkil.', 'error'); });
                    });
                }
                var sbStockBtn = document.getElementById('swi-sb-sync-stock');
                if (sbStockBtn) {
                    sbStockBtn.addEventListener('click', function() {
                        var sp = document.getElementById('swi-sb-stock-spinner');
                        sbStockBtn.disabled = true; if (sp) sp.style.display = 'inline';
                        jQuery.post(ajaxurl, { action: 'swi_sb_sync_stock', security: MyAjax.nonce }, function(resp) {
                            sbStockBtn.disabled = false; if (sp) sp.style.display = 'none';
                            if (!resp.success) { swiNotify((resp.data && resp.data.error) || 'Laoseisu sünk ebaõnnestus', 'error'); return; }
                            var d = resp.data;
                            swiNotify('Laos ' + d.in_warehouse + ' artiklit, kontrollitud ' + d.checked + ', uuendatud ' + d.updated + '.', 'ok');
                        }).fail(function() { sbStockBtn.disabled = false; if (sp) sp.style.display = 'none'; swiNotify('Serveri viga laoseisu sünkil.', 'error'); });
                    });
                }

                // Feature 6: Arve eelvaade
                var previewBtn = document.getElementById('swi-preview-btn');
                if (previewBtn) {
                    previewBtn.addEventListener('click', function() {
                        var orderId = document.getElementById('swi-preview-order-id').value;
                        var pre = document.getElementById('swi-preview-result');
                        if (!orderId) { swiNotify('Sisesta tellimuse ID.', 'error'); return; }
                        previewBtn.disabled = true;
                        previewBtn.textContent = 'Laen...';
                        jQuery.post(ajaxurl, {
                            action: 'swi_merit_preview_invoice',
                            security: MyAjax.nonce,
                            order_id: orderId
                        }, function(resp) {
                            previewBtn.disabled = false;
                            previewBtn.textContent = 'Näita JSON';
                            if (!resp.success) {
                                swiNotify((resp.data && resp.data.error) ? resp.data.error : 'Eelvaade ebaõnnestus.', 'error');
                                return;
                            }
                            pre.style.display = 'block';
                            pre.textContent = JSON.stringify(resp.data.payload, null, 2);
                        }).fail(function() {
                            previewBtn.disabled = false;
                            previewBtn.textContent = 'Näita JSON';
                            swiNotify('Serveri viga eelvaate laadimisel.', 'error');
                        });
                    });
                }

                // Feature 5: Eksport
                var exportBtn = document.getElementById('swi-export-btn');
                if (exportBtn) {
                    exportBtn.addEventListener('click', function() {
                        exportBtn.disabled = true;
                        jQuery.post(ajaxurl, {
                            action: 'swi_export_settings',
                            security: MyAjax.nonce
                        }, function(resp) {
                            exportBtn.disabled = false;
                            if (!resp.success) {
                                swiNotify((resp.data && resp.data.error) ? resp.data.error : 'Eksport ebaõnnestus.', 'error');
                                return;
                            }
                            var blob = new Blob([resp.data.json], {type: 'application/json'});
                            var url = URL.createObjectURL(blob);
                            var a = document.createElement('a');
                            a.href = url;
                            a.download = resp.data.filename;
                            document.body.appendChild(a);
                            a.click();
                            setTimeout(function(){ URL.revokeObjectURL(url); a.remove(); }, 1000);
                            swiNotify('Seaded eksporditud.', 'ok');
                        }).fail(function() {
                            exportBtn.disabled = false;
                            swiNotify('Serveri viga ekspordil.', 'error');
                        });
                    });
                }

                // Feature 5: Import
                var importBtn = document.getElementById('swi-import-btn');
                if (importBtn) {
                    importBtn.addEventListener('click', function() {
                        var fileInput = document.getElementById('swi-import-file');
                        var statusEl  = document.getElementById('swi-import-status');
                        if (!fileInput.files || !fileInput.files[0]) {
                            swiNotify('Vali esmalt JSON fail.', 'error');
                            return;
                        }
                        var reader = new FileReader();
                        reader.onload = function(e) {
                            var json = e.target.result;
                            importBtn.disabled = true;
                            if (statusEl) statusEl.textContent = 'Impordin...';
                            jQuery.post(ajaxurl, {
                                action: 'swi_import_settings',
                                security: MyAjax.nonce,
                                json: json
                            }, function(resp) {
                                importBtn.disabled = false;
                                if (resp.success) {
                                    if (statusEl) statusEl.textContent = resp.data.message || 'Seaded imporditud.';
                                    swiNotify('Seaded imporditud. Leht laetakse uuesti...', 'ok');
                                    setTimeout(function(){ window.location.reload(); }, 2000);
                                } else {
                                    if (statusEl) statusEl.textContent = '';
                                    swiNotify((resp.data && resp.data.error) ? resp.data.error : 'Import ebaõnnestus.', 'error');
                                }
                            }).fail(function() {
                                importBtn.disabled = false;
                                if (statusEl) statusEl.textContent = '';
                                swiNotify('Serveri viga impordil.', 'error');
                            });
                        };
                        reader.readAsText(fileInput.files[0]);
                    });
                }

                // Feature 7: Kustuta ajalugu (Merit)
                var clearHistBtn = document.getElementById('swi-clear-history-btn');
                if (clearHistBtn) {
                    clearHistBtn.addEventListener('click', function() {
                        if (!confirm('Kustuta kogu saatmise ajalugu?')) return;
                        clearHistBtn.disabled = true;
                        jQuery.post(ajaxurl, {
                            action: 'swi_clear_history',
                            security: MyAjax.nonce
                        }, function(resp) {
                            if (resp.success) {
                                swiNotify('Ajalugu kustutatud.', 'ok');
                                setTimeout(function(){ window.location.reload(); }, 1000);
                            } else {
                                clearHistBtn.disabled = false;
                                swiNotify('Kustutamine ebaõnnestus.', 'error');
                            }
                        }).fail(function() {
                            clearHistBtn.disabled = false;
                            swiNotify('Serveri viga kustutamisel.', 'error');
                        });
                    });
                }

                // ══ SIMPLEBOOKS JS ══

                // SB: Kustuta ajalugu
                var sbClearBtn = document.getElementById('swi-sb-clear-history-btn');
                if (sbClearBtn) {
                    sbClearBtn.addEventListener('click', function() {
                        if (!confirm('Kustuta Simplebooks saatmise ajalugu?')) return;
                        sbClearBtn.disabled = true;
                        jQuery.post(ajaxurl, {
                            action: 'swi_sb_clear_history',
                            security: MyAjax.nonce
                        }, function(resp) {
                            if (resp.success) {
                                swiNotify('Simplebooks ajalugu kustutatud.', 'ok');
                                setTimeout(function(){ window.location.reload(); }, 1000);
                            } else {
                                sbClearBtn.disabled = false;
                                swiNotify('Kustutamine ebaõnnestus.', 'error');
                            }
                        });
                    });
                }

                // SB: Sünkroniseerimise kontroll
                var sbSyncBtn = document.getElementById('swi-sb-sync-btn');
                if (sbSyncBtn) {
                    sbSyncBtn.addEventListener('click', function() {
                        var spinner = document.getElementById('swi-sb-sync-spinner');
                        var result  = document.getElementById('swi-sb-sync-result');
                        sbSyncBtn.disabled = true;
                        spinner.style.display = 'inline';
                        result.innerHTML = '';
                        jQuery.post(ajaxurl, {
                            action: 'swi_sb_sync_check',
                            security: MyAjax.nonce
                        }, function(resp) {
                            sbSyncBtn.disabled = false;
                            spinner.style.display = 'none';
                            if (!resp.success) {
                                result.innerHTML = '<div class="swi-alert err">⚠ ' + (resp.data && resp.data.error ? resp.data.error : 'Viga') + '</div>';
                                return;
                            }
                            var rows = resp.data.rows;
                            var missing = rows.filter(function(r){ return !r.in_sb; });
                            if (missing.length === 0) {
                                result.innerHTML = '';
                                swiNotify('Kõik arved on Simplebooksiga sünkroniseeritud ✓', 'ok');
                                return;
                            }
                            var esc = function(t) { return String(t == null ? '' : t).replace(/[&<>"']/g, function(c) { return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); };
                            var html = '<p style="margin:0 0 8px;display:flex;flex-wrap:wrap;gap:8px 12px;align-items:center;">'
                                + '<span style="color:#b32d2e"><strong>' + missing.length + ' arvet</strong> puudub Simplebooksist</span>'
                                + '<button type="button" class="button button-primary button-small" id="swi-sb-resend-all">Saada kõik puuduvad (' + missing.length + ')</button>'
                                + '<span id="swi-sb-resend-progress" style="font-size:12px;color:#6b7280;"></span></p>';
                            html += '<div style="overflow-x:auto;"><table class="widefat striped" style="max-width:860px;"><thead><tr><th>Arve nr</th><th>Kuupäev</th><th>Summa</th><th>Saadetud</th><th></th></tr></thead><tbody>';
                            missing.forEach(function(r) {
                                html += '<tr><td><a href="' + esc(r.edit_url) + '" target="_blank">' + esc(r.invoice_no) + '</a></td>'
                                    + '<td>' + esc(r.date) + '</td>'
                                    + '<td>' + r.total + '</td>'
                                    + '<td style="font-size:11px;color:#666">' + esc(r.meta_sent || '—') + '</td>'
                                    + '<td><button type="button" class="button button-small swi-sb-resend-btn" data-id="' + esc(r.order_id) + '">Saada uuesti</button></td></tr>';
                            });
                            html += '</tbody></table></div>';
                            result.innerHTML = html;

                            // Ühe rea saatmine → Promise(true|false); tulemus/põhjus rea sees
                            function sbResend(b) {
                                return new Promise(function(done) {
                                    var orderId = b.getAttribute('data-id');
                                    var row = b.closest('tr');
                                    b.disabled = true; b.textContent = 'Saadan...';
                                    jQuery.post(ajaxurl, { action: 'swi_sb_sync_resend', security: MyAjax.nonce, order_id: orderId }, function(r2) {
                                        if (r2.success) {
                                            row.cells[3].innerHTML = '<span style="color:#0a6b23">✓ Saadetud</span>';
                                            row.cells[4].innerHTML = '';
                                            done(true);
                                        } else {
                                            b.textContent = 'Saada uuesti'; b.disabled = false;
                                            row.cells[3].innerHTML = '<span style="color:#b32d2e">' + esc((r2.data && (r2.data.error || r2.data.message)) || 'Tundmatu viga') + '</span>';
                                            done(false);
                                        }
                                    }).fail(function() {
                                        b.textContent = 'Saada uuesti'; b.disabled = false;
                                        row.cells[3].innerHTML = '<span style="color:#b32d2e">Ühenduse viga</span>';
                                        done(false);
                                    });
                                });
                            }
                            result.querySelectorAll('.swi-sb-resend-btn').forEach(function(b) {
                                b.addEventListener('click', function() {
                                    sbResend(b).then(function(ok) {
                                        swiNotify(ok ? 'Arve edastatud Simplebooks\'i.' : 'Saatmine ebaõnnestus — põhjus on tabelis.', ok ? 'ok' : 'error');
                                    });
                                });
                            });
                            // Saada kõik puuduvad: ükshaaval (SimplBooksi limiit 60/min), edenemine ja kokkuvõte
                            var allBtn = document.getElementById('swi-sb-resend-all');
                            allBtn.addEventListener('click', function() {
                                var btns = Array.prototype.slice.call(result.querySelectorAll('.swi-sb-resend-btn:not([disabled])'));
                                if (!btns.length) return;
                                allBtn.disabled = true;
                                var prog = document.getElementById('swi-sb-resend-progress');
                                var ok = 0, fail = 0, i = 0;
                                (function next() {
                                    if (i >= btns.length) {
                                        prog.textContent = 'Valmis: saadetud ' + ok + ', ebaõnnestus ' + fail + '.';
                                        allBtn.disabled = fail === 0;
                                        if (fail) allBtn.textContent = 'Proovi ebaõnnestunuid uuesti (' + fail + ')';
                                        swiNotify('Simplebooks: saadetud ' + ok + ', ebaõnnestus ' + fail + '.', fail ? 'error' : 'ok');
                                        return;
                                    }
                                    prog.textContent = 'Saadan ' + (i + 1) + ' / ' + btns.length + '…';
                                    sbResend(btns[i++]).then(function(r) { r ? ok++ : fail++; setTimeout(next, 300); });
                                })();
                            });
                        }).fail(function() {
                            sbSyncBtn.disabled = false;
                            spinner.style.display = 'none';
                            result.innerHTML = '<div class="swi-alert err">⚠ Serveri ühendus katkes.</div>';
                        });
                    });
                }

                // SB: Käsitsi saatmine
                var sbManualBtn = document.getElementById('swi-sb-manual-btn');
                if (sbManualBtn) {
                    sbManualBtn.addEventListener('click', function() {
                        var orderId = document.getElementById('swi-sb-manual-id').value;
                        var resultEl = document.getElementById('swi-sb-manual-result');
                        if (!orderId) { resultEl.textContent = 'Sisesta tellimuse ID.'; return; }
                        sbManualBtn.disabled = true;
                        resultEl.textContent = 'Saadan...';
                        jQuery.post(ajaxurl, {
                            action: 'swi_sb_manual_send',
                            security: MyAjax.nonce,
                            order_id: orderId
                        }, function(resp) {
                            sbManualBtn.disabled = false;
                            if (resp.success) {
                                resultEl.innerHTML = '<span style="color:#0a6b23">✓ ' + (resp.data.message || 'Edastatud.') + '</span>';
                                swiNotify(resp.data.message || 'Arve edastatud.', 'ok');
                            } else {
                                var msg = (resp.data && resp.data.error) ? resp.data.error : 'Tundmatu viga';
                                resultEl.innerHTML = '<span style="color:#b32d2e">⚠ ' + msg + '</span>';
                            }
                        }).fail(function() {
                            sbManualBtn.disabled = false;
                            resultEl.textContent = 'Serveri ühendus katkes.';
                        });
                    });
                }

                // SB: Arve eelvaade (JSON)
                var sbPreviewBtn = document.getElementById('swi-sb-preview-btn');
                if (sbPreviewBtn) {
                    sbPreviewBtn.addEventListener('click', function() {
                        var orderId = document.getElementById('swi-sb-preview-id').value;
                        var pre = document.getElementById('swi-sb-preview-result');
                        if (!orderId) { pre.style.display='block'; pre.textContent = 'Sisesta tellimuse ID.'; return; }
                        sbPreviewBtn.disabled = true;
                        jQuery.post(ajaxurl, {
                            action: 'swi_sb_manual_send',
                            security: MyAjax.nonce,
                            order_id: orderId,
                            preview_only: '1'
                        }, function(resp) {
                            sbPreviewBtn.disabled = false;
                            pre.style.display = 'block';
                            if (resp.success && resp.data.payload) {
                                pre.textContent = JSON.stringify(resp.data.payload, null, 2);
                            } else if (resp.data && resp.data.error) {
                                pre.textContent = 'Viga: ' + resp.data.error;
                            } else {
                                pre.textContent = JSON.stringify(resp, null, 2);
                            }
                        }).fail(function() {
                            sbPreviewBtn.disabled = false;
                            pre.style.display = 'block';
                            pre.textContent = 'Serveri ühendus katkes.';
                        });
                    });
                }

            });
            </script>
            <?php
        }

        /* ─── SAVE ─── */
        public function save() {
            // Text / URL fields
            foreach ( [
                'smart_wp_integtaion_license_text',
                'smart_wp_integtaion_crypto_text',
                'smart_wp_integtaion_arve_eesliides',
                'smart_wp_integtaion_maksetahtaeg',
                'swi_simplebooks_license_key',
                'swi_simplebooks_crypto_key',
                'swi_simplebooks_prefix',
                'swi_simplebooks_payment_days',
                'swi_smartaccounts_license_key',
                'swi_smartaccounts_crypto_key',
                'swi_smartaccounts_prefix',
                'swi_smartaccounts_payment_days',
                'swi_erply_payment_days',
                'swi_erply_payment_type',
                'swi_erply_project_default',
                'swi_erply_warehouse_id',
                'swi_erply_license_key',
                'swi_erply_crypto_key',
                'swi_stdb_license_key',
                'swi_stdb_crypto_key',
                'swi_rik_license_key',
                'swi_rik_crypto_key',
                'swi_rik_reg_label',
                'swi_rik_vat_label',
                'swi_smartpost_license_key',
                'swi_smartpost_crypto_key',
                'swi_smartpost_title',
                'swi_smartpost_sender_name',
                'swi_smartpost_sender_phone',
                'swi_smartpost_sender_email',
                'swi_smartpost_label_email',
            ] as $field ) {
                if ( isset( $_POST[ $field ] ) ) {
                    update_option( $field, sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) );
                }
            }

            // Smartpost toggles
            foreach ( [ 'swi_smartpost_auto_send', 'swi_smartpost_add_tracking', 'swi_smartpost_send_label_copy', 'swi_smartpost_mobile_classic' ] as $tog ) {
                update_option( $tog, isset( $_POST[ $tog ] ) && $_POST[ $tog ] === 'yes' ? 'yes' : 'no' );
            }

            // Smartpost select fields
            foreach ( [ 'swi_smartpost_label_size', 'swi_smartpost_status_after_label' ] as $sel ) {
                if ( isset( $_POST[ $sel ] ) ) {
                    update_option( $sel, sanitize_text_field( wp_unslash( $_POST[ $sel ] ) ) );
                }
            }

            // Smartpost countries (checkboxes → array)
            $sp_countries = isset( $_POST['swi_smartpost_countries'] ) ? array_map( 'sanitize_text_field', (array) $_POST['swi_smartpost_countries'] ) : [];
            update_option( 'swi_smartpost_countries', $sp_countries );

            // Smartpost hinnad (per country per size)
            $sp_price_raw = $_POST['swi_sp_price'] ?? [];
            $sp_prices    = [];
            $sp_cc_list   = ['EE', 'FI', 'LV', 'LT', 'SE'];
            $sp_sizes     = ['xs', 's', 'm', 'l', 'xl', 'free'];
            foreach ( $sp_cc_list as $cc ) {
                foreach ( $sp_sizes as $sz ) {
                    $val = $sp_price_raw[$cc][$sz] ?? '';
                    $sp_prices[$cc][$sz] = sanitize_text_field( $val );
                }
            }
            update_option( 'swi_smartpost_prices', wp_json_encode( $sp_prices ) );

            // Smartpost Kuller — tekst- ja emailiväljad
            foreach ( [
                'swi_spc_license_key',
                'swi_spc_crypto_key',
                'swi_spc_title',
                'swi_spc_sender_name',
                'swi_spc_sender_phone',
                'swi_spc_sender_email',
                'swi_spc_label_email',
            ] as $field ) {
                if ( isset( $_POST[ $field ] ) ) {
                    update_option( $field, sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) );
                }
            }

            // Smartpost Kuller — toggles
            foreach ( [ 'swi_spc_auto_send', 'swi_spc_add_tracking', 'swi_spc_send_label_copy' ] as $tog ) {
                update_option( $tog, isset( $_POST[ $tog ] ) && $_POST[ $tog ] === 'yes' ? 'yes' : 'no' );
            }

            // Smartpost Kuller — select väljad
            foreach ( [ 'swi_spc_label_size', 'swi_spc_status_after_label' ] as $sel ) {
                if ( isset( $_POST[ $sel ] ) ) {
                    update_option( $sel, sanitize_text_field( wp_unslash( $_POST[ $sel ] ) ) );
                }
            }

            // Smartpost Kuller — riigid
            $spc_countries = isset( $_POST['swi_spc_countries'] ) ? array_map( 'sanitize_text_field', (array) $_POST['swi_spc_countries'] ) : [];
            update_option( 'swi_spc_countries', $spc_countries );

            // Smartpost Kuller — hinnad
            $spc_price_raw = $_POST['swi_spc_price'] ?? [];
            $spc_prices    = [];
            $spc_cc_list   = ['EE'];
            foreach ( $spc_cc_list as $cc ) {
                foreach ( $sp_sizes as $sz ) {
                    $val = $spc_price_raw[$cc][$sz] ?? '';
                    $spc_prices[$cc][$sz] = sanitize_text_field( $val );
                }
            }
            update_option( 'swi_spc_prices', wp_json_encode( $spc_prices ) );

            // Omniva kuller — tekst- ja emailiväljad
            foreach ( [
                'swi_omniva_license_key',
                'swi_omniva_crypto_key',
                'swi_omniva_title',
                'swi_omniva_sender_name',
                'swi_omniva_sender_phone',
                'swi_omniva_sender_email',
                'swi_omniva_label_email',
            ] as $field ) {
                if ( isset( $_POST[ $field ] ) ) {
                    update_option( $field, sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) );
                }
            }

            // Omniva kuller — toggles
            foreach ( [ 'swi_omniva_auto_send', 'swi_omniva_add_tracking', 'swi_omniva_send_label_copy' ] as $tog ) {
                update_option( $tog, isset( $_POST[ $tog ] ) && $_POST[ $tog ] === 'yes' ? 'yes' : 'no' );
            }

            // Omniva kuller — select väljad
            foreach ( [ 'swi_omniva_label_size', 'swi_omniva_status_after_label' ] as $sel ) {
                if ( isset( $_POST[ $sel ] ) ) {
                    update_option( $sel, sanitize_text_field( wp_unslash( $_POST[ $sel ] ) ) );
                }
            }

            // Omniva kuller — hinnad
            $omniva_price_raw   = $_POST['swi_omniva_price'] ?? [];
            $omniva_prices_save = [];
            $omniva_sizes_save  = ['xs', 's', 'm', 'l', 'xl', 'free'];
            foreach ( $omniva_price_raw as $cc => $data ) {
                $cc = strtoupper( sanitize_key( $cc ) );
                if ( empty( $cc ) ) continue;
                $omniva_prices_save[$cc]['enabled'] = ( isset( $data['enabled'] ) && $data['enabled'] === 'yes' ) ? 'yes' : 'no';
                foreach ( $omniva_sizes_save as $sz ) {
                    $omniva_prices_save[$cc][$sz] = sanitize_text_field( $data[$sz] ?? '' );
                }
            }
            update_option( 'swi_omniva_prices', wp_json_encode( $omniva_prices_save ) );

            // Itella kuller EU — tekst- ja emailiväljad
            foreach ( [
                'swi_iec_license_key',
                'swi_iec_crypto_key',
                'swi_iec_title',
                'swi_iec_sender_name',
                'swi_iec_sender_phone',
                'swi_iec_sender_email',
                'swi_iec_label_email',
            ] as $field ) {
                if ( isset( $_POST[ $field ] ) ) {
                    update_option( $field, sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) );
                }
            }

            // Itella kuller EU — toggles
            foreach ( [ 'swi_iec_auto_send', 'swi_iec_add_tracking', 'swi_iec_send_label_copy' ] as $tog ) {
                update_option( $tog, isset( $_POST[ $tog ] ) && $_POST[ $tog ] === 'yes' ? 'yes' : 'no' );
            }

            // Itella kuller EU — select väljad
            foreach ( [ 'swi_iec_label_size', 'swi_iec_status_after_label' ] as $sel ) {
                if ( isset( $_POST[ $sel ] ) ) {
                    update_option( $sel, sanitize_text_field( wp_unslash( $_POST[ $sel ] ) ) );
                }
            }

            // Itella kuller EU — hinnad (dünaamiline riikide nimekiri)
            $iec_price_raw = $_POST['swi_iec_price'] ?? [];
            $iec_prices    = [];
            $iec_sizes_save = ['xs', 's', 'm', 'l', 'xl', 'free'];
            foreach ( $iec_price_raw as $cc => $data ) {
                $cc = strtoupper( sanitize_key( $cc ) );
                if ( empty( $cc ) ) continue;
                $iec_prices[$cc]['enabled'] = ( isset( $data['enabled'] ) && $data['enabled'] === 'yes' ) ? 'yes' : 'no';
                foreach ( $iec_sizes_save as $sz ) {
                    $iec_prices[$cc][$sz] = sanitize_text_field( $data[$sz] ?? '' );
                }
            }
            update_option( 'swi_iec_prices', wp_json_encode( $iec_prices ) );

            // Select fields
            foreach ( [
                'smart_wp_integtaion_invoice_status',
                'smart_wp_integtaion_maksumaar',
                'smart_wp_integtaion_arve_ridade_tyyp',
                'smart_wp_integtaion_deparment',
                'swi_merit_payment_bank_id',
                'swi_merit_location_code',
                'swi_merit_shipping_maksumaar',
                'swi_merit_tax_zero',
                'swi_merit_tax_eu_reverse',
                'swi_simplebooks_order_status',
                'swi_sb_payment_account',
                'swi_sb_warehouse_id',
                'swi_sb_project_default',
                'swi_smartaccounts_order_status',
                'swi_sa_payment_account',
                'swi_sa_object_default',
                'swi_erply_order_status',
            ] as $field ) {
                if ( isset( $_POST[ $field ] ) ) {
                    update_option( $field, sanitize_text_field( wp_unslash( $_POST[ $field ] ) ) );
                }
            }

            // Toggles — hidden input sends 'yes' or 'no' explicitly
            foreach ( [
                'smart_wp_integtaion_enable',
                'swi_simplebooks_enable',
                'swi_smartaccounts_enable',
                'swi_erply_enable',
                'swi_stdb_enable',
                'swi_rik_enable',
                'swi_rik_show_vat',
                'swi_rik_reg_required',
                'swi_rik_autofill_address',
                'swi_smartpost_enable',
                'swi_spc_enable',
                'swi_iec_enable',
                'swi_omniva_enable',
                'swi_merit_email_notify',
                'swi_merit_pdf_email',
                'swi_merit_stock_sync',
                'swi_sb_pdf_email',
                'swi_sb_stock_sync',
                'swi_sb_new_inventory',
                'swi_sb_email_notify',
                'swi_sa_stock_sync',
                'swi_erply_email_notify',
                'swi_erply_stock_sync',
            ] as $field ) {
                $val = sanitize_text_field( wp_unslash( $_POST[ $field ] ?? 'no' ) );
                update_option( $field, $val === 'yes' ? 'yes' : 'no' );
            }

            // Simplebooks: makseviis → SimplBooksi pangakonto/kassa
            if ( isset( $_POST['swi_sb_payment_map'] ) && is_array( $_POST['swi_sb_payment_map'] ) ) {
                $sb_map = [];
                foreach ( wp_unslash( $_POST['swi_sb_payment_map'] ) as $gw => $acc ) {
                    $gw = sanitize_key( $gw );
                    if ( $gw !== '' && (int) $acc > 0 ) $sb_map[ $gw ] = (int) $acc;
                }
                update_option( 'swi_sb_payment_map', $sb_map );
            }

            // Simplebooks: lisatekst, tarne-, riigi-, projekti- ja laokaardistused
            if ( isset( $_POST['swi_sb_additional_info'] ) ) {
                update_option( 'swi_sb_additional_info', sanitize_textarea_field( wp_unslash( $_POST['swi_sb_additional_info'] ) ) );
            }
            if ( isset( $_POST['swi_sb_shipping_map'] ) && is_array( $_POST['swi_sb_shipping_map'] ) ) {
                $m = [];
                foreach ( wp_unslash( $_POST['swi_sb_shipping_map'] ) as $k => $v ) {
                    $k = sanitize_text_field( $k ); $v = trim( sanitize_text_field( $v ) );
                    if ( $k !== '' && $v !== '' ) $m[ $k ] = $v;
                }
                update_option( 'swi_sb_shipping_map', $m );
            }
            if ( isset( $_POST['swi_sb_cvm_cc'] ) && is_array( $_POST['swi_sb_cvm_cc'] ) ) {
                $m  = [];
                $vt = (array) ( $_POST['swi_sb_cvm_vt'] ?? [] );
                foreach ( array_values( (array) $_POST['swi_sb_cvm_cc'] ) as $i => $cc ) {
                    $cc = strtoupper( sanitize_key( $cc ) ); $id = absint( array_values( $vt )[ $i ] ?? 0 );
                    if ( $cc !== '' && $id ) $m[ $cc ] = $id;
                }
                update_option( 'swi_sb_country_vat_map', $m );
            }
            foreach ( [ 'swi_sb_category_project_map' => 'text', 'swi_sb_category_warehouse_map' => 'int' ] as $opt => $type ) {
                if ( isset( $_POST[ $opt ] ) && is_array( $_POST[ $opt ] ) ) {
                    $m = [];
                    foreach ( wp_unslash( $_POST[ $opt ] ) as $tid => $v ) {
                        $v = $type === 'int' ? absint( $v ) : trim( sanitize_text_field( $v ) );
                        if ( absint( $tid ) && $v ) $m[ absint( $tid ) ] = $v;
                    }
                    update_option( $opt, $m );
                }
            }

            // Erply: makseviis → Erply makseviisi ID, tarneviis → toote kood
            if ( isset( $_POST['swi_erply_additional_info'] ) ) {
                update_option( 'swi_erply_additional_info', sanitize_textarea_field( wp_unslash( $_POST['swi_erply_additional_info'] ) ) );
            }
            if ( isset( $_POST['swi_erply_cvm_cc'] ) && is_array( $_POST['swi_erply_cvm_cc'] ) ) {
                $m  = [];
                $vt = array_values( (array) wp_unslash( $_POST['swi_erply_cvm_vt'] ?? [] ) );
                foreach ( array_values( (array) wp_unslash( $_POST['swi_erply_cvm_cc'] ) ) as $i => $cc ) {
                    $cc = strtoupper( sanitize_key( (string) $cc ) );
                    $v  = absint( $vt[ $i ] ?? 0 );
                    if ( $cc !== '' && $v ) $m[ $cc ] = $v;
                }
                update_option( 'swi_erply_country_vat_map', $m );
            }
            if ( isset( $_POST['swi_erply_category_project_map'] ) && is_array( $_POST['swi_erply_category_project_map'] ) ) {
                $m = [];
                foreach ( wp_unslash( $_POST['swi_erply_category_project_map'] ) as $k => $v ) { if ( absint( $k ) && absint( $v ) ) $m[ absint( $k ) ] = absint( $v ); }
                update_option( 'swi_erply_category_project_map', $m );
            }
            foreach ( [ 'swi_erply_payment_map' => 'int', 'swi_erply_shipping_map' => 'text' ] as $opt => $vt ) {
                if ( isset( $_POST[ $opt ] ) && is_array( $_POST[ $opt ] ) ) {
                    $m = [];
                    foreach ( wp_unslash( $_POST[ $opt ] ) as $k => $v ) {
                        $k = $vt === 'int' ? sanitize_key( $k ) : sanitize_text_field( $k );
                        $v = $vt === 'int' ? absint( $v ) : trim( sanitize_text_field( (string) $v ) );
                        if ( $k !== '' && $v ) $m[ $k ] = $v;
                    }
                    update_option( $opt, $m );
                }
            }

            // Smart Accounts: makseviis → konto, tarneviis → artikkel, kategooria → objekt
            foreach ( [ 'swi_sa_payment_map' => 'key', 'swi_sa_shipping_map' => 'text', 'swi_sa_category_object_map' => 'int' ] as $opt => $kt ) {
                if ( isset( $_POST[ $opt ] ) && is_array( $_POST[ $opt ] ) ) {
                    $m = [];
                    foreach ( wp_unslash( $_POST[ $opt ] ) as $k => $v ) {
                        $k = $kt === 'int' ? absint( $k ) : ( $kt === 'key' ? sanitize_key( $k ) : sanitize_text_field( $k ) );
                        $v = trim( sanitize_text_field( (string) $v ) );
                        if ( $k && $v !== '' ) $m[ $k ] = $v;
                    }
                    update_option( $opt, $m );
                }
            }
            // Smart Accounts: riik → KM kood
            if ( isset( $_POST['swi_sa_cvm_cc'] ) && is_array( $_POST['swi_sa_cvm_cc'] ) ) {
                $m  = [];
                $vt = array_values( (array) wp_unslash( $_POST['swi_sa_cvm_vt'] ?? [] ) );
                foreach ( array_values( (array) wp_unslash( $_POST['swi_sa_cvm_cc'] ) ) as $i => $cc ) {
                    $cc = strtoupper( sanitize_key( (string) $cc ) );
                    $v  = trim( sanitize_text_field( (string) ( $vt[ $i ] ?? '' ) ) );
                    if ( $cc !== '' && $v !== '' ) $m[ $cc ] = $v;
                }
                update_option( 'swi_sa_country_vat_map', $m );
            }

            // Feature 9: Kategooria → osakond kaardistus
            $map_cats  = array_values(isset($_POST['swi_dept_map_cat'])  ? (array)$_POST['swi_dept_map_cat']  : []);
            $map_depts = array_values(isset($_POST['swi_dept_map_dept']) ? (array)$_POST['swi_dept_map_dept'] : []);
            $dept_map_clean = [];
            foreach ($map_cats as $i => $cat_slug) {
                $k = sanitize_text_field(wp_unslash((string)$cat_slug));
                $v = sanitize_text_field(wp_unslash((string)($map_depts[$i] ?? '')));
                if ($k !== '' && $v !== '') {
                    $dept_map_clean[$k] = $v;
                }
            }
            update_option('swi_category_dept_map', $dept_map_clean, false);

            // Meriti laod: kategooria → ladu (ainult Meriti vormi postitusel)
            if ( isset( $_POST['swi_merit_location_code'] ) ) {
                $loc_map_clean = [];
                foreach ( (array) ( $_POST['swi_loc_map'] ?? [] ) as $cat_slug => $loc_code ) {
                    $k = sanitize_title( wp_unslash( (string) $cat_slug ) );
                    $v = sanitize_text_field( wp_unslash( (string) $loc_code ) );
                    if ( $k !== '' && $v !== '' ) {
                        $loc_map_clean[ $k ] = $v;
                    }
                }
                update_option( 'swi_category_location_map', $loc_map_clean, false );
            }

            // Maps (country, payment, tax, shipping)
            foreach ( [
                $this->opt_payment_map  => isset($_POST[$this->opt_payment_map])  ? (array)$_POST[$this->opt_payment_map]  : [],
                $this->opt_shipping_map => isset($_POST[$this->opt_shipping_map]) ? (array)$_POST[$this->opt_shipping_map] : [],
                $this->opt_tax_map      => isset($_POST[$this->opt_tax_map])      ? (array)$_POST[$this->opt_tax_map]      : [],
                $this->opt_country_map  => isset($_POST[$this->opt_country_map])  ? (array)$_POST[$this->opt_country_map]  : [],
            ] as $key => $val ) {
                $clean = $this->deep_sanitize( $val );
                $clean = array_filter( $clean, function( $row ) {
                    if ( is_array( $row ) ) { foreach ( $row as $v ) { if ( (string)$v !== '' ) return true; } return false; }
                    return (string)$row !== '';
                } );
                update_option( $key, $clean, false );
            }
        }

        /* ─── FEATURE 5: EXPORT/IMPORT ─── */

        /**
         * Kõik plugina option keyd mida eksportida/importida.
         */
        private function all_option_keys(): array {
            return [
                'smart_wp_integtaion_license_text',
                'smart_wp_integtaion_crypto_text',
                'smart_wp_integtaion_arve_eesliides',
                'smart_wp_integtaion_maksetahtaeg',
                'smart_wp_integtaion_invoice_status',
                'smart_wp_integtaion_maksumaar',
                'smart_wp_integtaion_arve_ridade_tyyp',
                'smart_wp_integtaion_deparment',
                'swi_merit_payment_bank_id',
                'smart_wp_integtaion_enable',
                'smart_wp_integtaion_payment_map',
                'smart_wp_integtaion_shipping_map',
                'smart_wp_integtaion_tax_map',
                'smart_wp_integtaion_country_map',
                'swi_simplebooks_enable',
                'swi_simplebooks_license_key',
                'swi_simplebooks_crypto_key',
                'swi_simplebooks_order_status',
                'swi_simplebooks_prefix',
                'swi_simplebooks_payment_days',
                'swi_sb_payment_map',
                'swi_sb_payment_account',
                'swi_sb_pdf_email',
                'swi_sb_warehouse_id',
                'swi_sb_stock_sync',
                'swi_sb_new_inventory',
                'swi_sb_email_notify',
                'swi_sb_additional_info',
                'swi_sb_shipping_map',
                'swi_sb_country_vat_map',
                'swi_sb_project_default',
                'swi_sb_category_project_map',
                'swi_sb_category_warehouse_map',
                'swi_smartaccounts_enable',
                'swi_smartaccounts_license_key',
                'swi_smartaccounts_crypto_key',
                'swi_smartaccounts_order_status',
                'swi_smartaccounts_prefix',
                'swi_smartaccounts_payment_days',
                'swi_sa_payment_map',
                'swi_sa_payment_account',
                'swi_sa_shipping_map',
                'swi_sa_country_vat_map',
                'swi_sa_object_default',
                'swi_sa_category_object_map',
                'swi_sa_stock_sync',
                'swi_erply_enable',
                'swi_erply_license_key',
                'swi_erply_crypto_key',
                'swi_erply_order_status',
                'swi_erply_payment_days',
                'swi_erply_payment_map',
                'swi_erply_payment_type',
                'swi_erply_shipping_map',
                'swi_erply_additional_info',
                'swi_erply_email_notify',
                'swi_erply_country_vat_map',
                'swi_erply_project_default',
                'swi_erply_category_project_map',
                'swi_erply_warehouse_id',
                'swi_erply_stock_sync',
                'swi_stdb_enable',
                'swi_stdb_license_key',
                'swi_stdb_crypto_key',
                'swi_stdb_order_status',
                'swi_rik_enable',
                'swi_rik_license_key',
                'swi_rik_crypto_key',
                'swi_rik_show_vat',
                'swi_rik_reg_required',
                'swi_rik_autofill_address',
                'swi_smartpost_license_key',
                'swi_smartpost_crypto_key',
                'swi_smartpost_title',
                'swi_smartpost_sender_name',
                'swi_smartpost_sender_phone',
                'swi_smartpost_sender_email',
                'swi_smartpost_label_size',
                'swi_smartpost_auto_send',
                'swi_smartpost_status_after_label',
                'swi_smartpost_add_tracking',
                'swi_smartpost_send_label_copy',
                'swi_smartpost_label_email',
                'swi_smartpost_mobile_classic',
                'swi_smartpost_prices',
                'swi_merit_email_notify',
                'swi_category_dept_map',
                'swi_merit_location_code',
                'swi_merit_shipping_maksumaar',
                'swi_category_location_map',
                'swi_merit_tax_zero',
                'swi_merit_tax_eu_reverse',
                'swi_merit_pdf_email',
                'swi_merit_stock_sync',
            ];
        }

        public function handle_export_settings(): void {
            check_ajax_referer( 'my_nonce', 'security' );
            if ( ! current_user_can( 'manage_woocommerce' ) ) {
                wp_send_json_error( [ 'error' => 'Puuduvad õigused.' ] );
            }
            $data = [];
            foreach ( $this->all_option_keys() as $key ) {
                $data[ $key ] = get_option( $key );
            }
            $json = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE );
            wp_send_json_success( [
                'json'     => $json,
                'filename' => 'swi-settings-' . gmdate( 'Y-m-d' ) . '.json',
            ] );
        }

        public function handle_import_settings(): void {
            check_ajax_referer( 'my_nonce', 'security' );
            if ( ! current_user_can( 'manage_woocommerce' ) ) {
                wp_send_json_error( [ 'error' => 'Puuduvad õigused.' ] );
            }
            $json = isset( $_POST['json'] ) ? wp_unslash( $_POST['json'] ) : '';
            if ( empty( $json ) ) {
                wp_send_json_error( [ 'error' => 'JSON puudub.' ] );
            }
            $data = json_decode( $json, true );
            if ( json_last_error() !== JSON_ERROR_NONE || ! is_array( $data ) ) {
                wp_send_json_error( [ 'error' => 'Vigane JSON formaat.' ] );
            }
            $allowed = array_flip( $this->all_option_keys() );
            foreach ( $data as $key => $value ) {
                if ( isset( $allowed[ $key ] ) ) {
                    update_option( $key, $value );
                }
            }
            wp_send_json_success( [ 'message' => 'Seaded imporditud.' ] );
        }

        /**
         * Meriti maksude valikud [TaxId => silt] Meritist laaditud vahemälust. Kui maksumäärasid pole
         * veel laaditud, näidatakse Meriti standardmaksude ID-sid, et olemasolev seadistus ei kaoks.
         */
        private function merit_tax_options( string $current = '', array $prepend = [] ): array {
            $opts = $prepend;
            foreach ( (array) get_option( 'swi_merit_taxes_cache', [] ) as $t ) {
                if ( empty( $t['Id'] ) ) continue;
                $label = $t['Name'] !== '' ? $t['Name'] : $t['Code'];
                if ( ! empty( $t['CountryCode'] ) ) $label .= ' (' . $t['CountryCode'] . ')';
                $opts[ $t['Id'] ] = $label;
            }
            if ( count( $opts ) === count( $prepend ) ) {
                $opts += [
                    '973a4395-665f-47a6-a5b6-5384dd24f8d0' => '0%',
                    '6b618baa-680b-4606-9ad9-eff0beb27344' => '9%',
                    'fd050f9b-f376-40fb-aee5-af2d1f04970f' => '13%',
                    'b9b25735-6a15-4d4e-8720-25b254ae3d21' => '20%',
                    '307000b4-f1f2-4bc7-a110-24cb18d77212' => '22%',
                    '1e420e04-3dd7-46a5-b71f-0490779c2638' => '24%',
                ];
            }
            if ( $current !== '' && ! isset( $opts[ $current ] ) ) {
                $opts[ $current ] = $current;
            }
            return $opts;
        }

        private function render_toggle( string $name, string $label, bool $on ): void {
            $id = esc_attr( $name );
            ?>
            <table class="form-table" style="margin-bottom:4px;">
                <tr>
                    <th style="width:230px;padding:10px 0;font-size:12.5px;font-weight:600;color:#374151;"><?php echo esc_html($label); ?></th>
                    <td style="padding:8px 0;">
                        <input type="hidden" name="<?php echo $id; ?>" id="swi_h_<?php echo $id; ?>" value="<?php echo $on ? 'yes' : 'no'; ?>">
                        <div class="swi-toggle-wrap" onclick="swiToggle('<?php echo $id; ?>')" style="cursor:pointer;">
                            <div id="swi_t_<?php echo $id; ?>" class="swi-toggle-track<?php echo $on ? ' on' : ''; ?>">
                                <div class="swi-toggle-thumb"></div>
                            </div>
                            <span id="swi_l_<?php echo $id; ?>" class="swi-toggle-label"><?php echo $on ? 'Lubatud' : 'Keelatud'; ?></span>
                        </div>
                    </td>
                </tr>
            </table>
            <?php
        }

        private function deep_sanitize( $arr ): array {
            $out = [];
            foreach ( (array)$arr as $k => $v ) {
                $key = is_scalar($k) ? sanitize_key(wp_unslash($k)) : '';
                $out[$key] = is_array($v) ? $this->deep_sanitize($v) : (is_scalar($v) ? sanitize_text_field(wp_unslash($v)) : '');
            }
            return $out;
        }

        /* ─── FIELD RENDERERS ─── */
        public function field_country_map( $value ) {
            $key = $value['id']; $stored = (array)get_option($key,[]);
            $countries = new WC_Countries();
            // VAT kood = Meriti maks rippmenüüst (Meritist laaditud maksud), mitte käsitsi kleebitud GUID
            $vat_select = function ($name, $current) {
                $html = '<select name="' . esc_attr($name) . '" style="max-width:260px;">';
                foreach ($this->merit_tax_options((string) $current, ['' => '— rea määra järgi —']) as $id => $label) {
                    $html .= '<option value="' . esc_attr($id) . '" ' . selected((string) $current, (string) $id, false) . '>' . esc_html($label) . '</option>';
                }
                return $html . '</select>';
            };
            echo '<table class="widefat" style="margin:0;"><thead><tr><th>Riik</th><th>Meriti maks</th><th>Nimetus</th><th>Vaikimisi?</th></tr></thead><tbody>';
            if (empty($stored)) $stored = [uniqid('r_')=>['country'=>'','vat_code'=>'','name'=>'','default'=>'']];
            foreach ($stored as $rk => $row) {
                echo '<tr><td><select name="'.esc_attr($key).'['.esc_attr($rk).'][country]"><option value="">— riik —</option>';
                foreach ($countries->get_countries() as $code => $label)
                    printf('<option value="%s" %s>%s</option>',esc_attr($code),selected(($row['country']??'')===$code,true,false),esc_html($label));
                echo '</select></td>';
                echo '<td>' . $vat_select($key . '[' . $rk . '][vat_code]', $row['vat_code'] ?? '') . '</td>';
                printf('<td><input type="text" name="%1$s[%2$s][name]" value="%3$s"></td>',esc_attr($key),esc_attr($rk),esc_attr($row['name']??''));
                echo '<td><select name="'.esc_attr($key).'['.esc_attr($rk).'][default]"><option value="">Ei</option><option value="yes" '.selected(($row['default']??'')==='yes',true,false).'>Jah</option></select></td></tr>';
            }
            $new = uniqid('n_');
            echo '<tr><td><select name="'.esc_attr($key).'['.esc_attr($new).'][country]"><option value="">— lisa uus —</option>';
            foreach ($countries->get_countries() as $code => $label) printf('<option value="%s">%s</option>',esc_attr($code),esc_html($label));
            echo '</select></td>';
            echo '<td>' . $vat_select($key . '[' . $new . '][vat_code]', '') . '</td>';
            printf('<td><input type="text" name="%1$s[%2$s][name]" value=""></td>',esc_attr($key),esc_attr($new));
            echo '<td><select name="'.esc_attr($key).'['.esc_attr($new).'][default]"><option value="">Ei</option><option value="yes">Jah</option></select></td></tr>';
            echo '</tbody></table>';
        }

        public function field_payment_map( $value ) {
            $key = $value['id']; $stored = (array)get_option($key,[]);
            $methods = [];
            if (function_exists('WC') && WC()->payment_gateways())
                foreach ((array)WC()->payment_gateways()->get_available_payment_gateways() as $id => $g) $methods[$id] = $g->get_title();
            foreach (['bacs'=>'Pangaülekanne','cheque'=>'Tšekk','cod'=>'Sularaha','montonio_bank'=>'Montonio – pank','card_payment'=>'Kaardimakse'] as $k=>$v)
                if (!isset($methods[$k])) $methods[$k] = $v;
            $types = array_column((array) get_option('swi_merit_payment_types_cache', []), 'Name');
            echo '<table class="widefat" style="margin:0;"><thead><tr><th>Maksemeetod</th><th>Meriti makseviis</th></tr></thead><tbody>';
            foreach ($methods as $id=>$title) {
                $cur = (string) ($stored[$id] ?? '');
                printf('<tr><td>%s <code style="opacity:.6;font-size:.85em">(%s)</code></td><td><select name="%s[%s]" style="min-width:260px;">',
                    esc_html($title),esc_html($id),esc_attr($key),esc_attr($id));
                echo '<option value="">— ära märgi makstuks —</option>';
                foreach ($types as $tname) printf('<option value="%s" %s>%s</option>', esc_attr($tname), selected($cur, $tname, false), esc_html($tname));
                if ($cur !== '' && !in_array($cur, $types, true)) printf('<option value="%s" selected>%s</option>', esc_attr($cur), esc_html($cur . ' — Meritist ei leitud'));
                echo '</select></td></tr>';
            }
            echo '</tbody></table>';
            if (!$types) echo '<p style="margin:8px 0 0;font-size:11px;color:#6b7280;">Makseviise pole veel laaditud — vajuta "Lae Meriti makseviisid".</p>';
        }

        public function field_tax_map( $value ) {
            $key    = $value['id'];
            $stored = (array) get_option( $key, [
                'r24' => [ 'rate' => '24', 'uuid' => '1e420e04-3dd7-46a5-b71f-0490779c2638', 'is_default' => '' ],
                'r9'  => [ 'rate' => '9',  'uuid' => '6b618baa-680b-4606-9ad9-eff0beb27344', 'is_default' => '' ],
                'r0'  => [ 'rate' => '0',  'uuid' => '973a4395-665f-47a6-a5b6-5384dd24f8d0', 'is_default' => 'yes' ],
            ] );
            echo '<p style="margin:0 0 8px;color:#666;font-size:12px;">Seo WooCommerce käibemaksumäär (%) Meriti maksuga. Vaikimisi kasutatakse kui toote määr kaardistusest puudub. Maksude nimekiri tuleb Meritist ("Lae Merit maksumäärad").</p>';
            echo '<table class="widefat" style="margin:0;"><thead><tr><th style="width:80px">Määr (%)</th><th>Meriti maks</th><th style="width:90px">Vaikimisi?</th><th style="width:40px"></th></tr></thead><tbody>';
            foreach ( $stored as $k => $row ) {
                if ( str_starts_with( (string) $k, '_' ) ) continue;
                $rk = esc_attr( $k );
                printf(
                    '<tr><td><input type="number" name="%1$s[%2$s][rate]" value="%3$s" style="width:70px" min="0" max="100" step="0.1"></td>'
                    . '<td><select name="%1$s[%2$s][uuid]" class="swi-tax-uuid" style="width:100%%">%4$s</select></td>'
                    . '<td><select name="%1$s[%2$s][is_default]"><option value="">Ei</option><option value="yes" %5$s>Jah</option></select></td>'
                    . '<td><button type="button" onclick="this.closest(\'tr\').remove()" style="background:none;border:none;cursor:pointer;color:#b32d2e;font-size:16px" title="Kustuta">✕</button></td></tr>',
                    esc_attr( $key ), $rk,
                    esc_attr( $row['rate'] ?? '' ),
                    $this->merit_tax_select_options( (string) ( $row['uuid'] ?? '' ) ),
                    selected( ( $row['is_default'] ?? '' ) === 'yes', true, false )
                );
            }
            $new = uniqid( 'r_' );
            printf(
                '<tr><td><input type="number" name="%1$s[%2$s][rate]" value="" style="width:70px" min="0" max="100" step="0.1" placeholder="nt 24"></td>'
                . '<td><select name="%1$s[%2$s][uuid]" class="swi-tax-uuid" style="width:100%%">%3$s</select></td>'
                . '<td><select name="%1$s[%2$s][is_default]"><option value="">Ei</option><option value="yes">Jah</option></select></td>'
                . '<td></td></tr>',
                esc_attr( $key ), esc_attr( $new ), $this->merit_tax_select_options( '' )
            );
            echo '</tbody></table>';
            // Maksu valimisel täidetakse tühi määra lahter Meriti maksu protsendiga
            echo '<script>document.addEventListener("change",function(e){var s=e.target;if(!s.classList||!s.classList.contains("swi-tax-uuid"))return;'
                . 'var o=s.options[s.selectedIndex],r=s.closest("tr").querySelector("input[name$=\\"[rate]\\"]");'
                . 'if(r&&r.value===""&&o&&o.dataset.pct!==undefined&&o.dataset.pct!=="")r.value=o.dataset.pct;});</script>';
        }

        /**
         * Maksude kaardistuse rippmenüü valikud Meriti maksude vahemälust: "Nimi — 24%".
         * Salvestatud UUID, mida nimekirjas pole, jääb alles märkega "(Meritist ei leitud)".
         */
        private function merit_tax_select_options( string $current ): string {
            $html  = '<option value="">— vali Meriti maks —</option>';
            $found = false;
            $taxes = (array) get_option( 'swi_merit_taxes_cache', [] );
            usort( $taxes, fn( $a, $b ) => [ (float) ( $a['TaxPct'] ?? 0 ), (string) ( $a['Name'] ?? '' ) ] <=> [ (float) ( $b['TaxPct'] ?? 0 ), (string) ( $b['Name'] ?? '' ) ] );
            foreach ( $taxes as $t ) {
                if ( empty( $t['Id'] ) ) continue;
                $pct   = isset( $t['TaxPct'] ) ? rtrim( rtrim( number_format( (float) $t['TaxPct'], 2, '.', '' ), '0' ), '.' ) : '';
                $label = ( $t['Name'] ?? '' ) !== '' ? $t['Name'] : ( $t['Code'] ?? $t['Id'] );
                if ( ! empty( $t['CountryCode'] ) ) $label .= ' (' . $t['CountryCode'] . ')';
                if ( $pct !== '' ) $label .= ' — ' . $pct . '%';
                $sel    = strcasecmp( $t['Id'], $current ) === 0;
                $found  = $found || $sel;
                $html  .= '<option value="' . esc_attr( $t['Id'] ) . '" data-pct="' . esc_attr( $pct ) . '"' . ( $sel ? ' selected' : '' ) . '>' . esc_html( $label ) . '</option>';
            }
            if ( $current !== '' && ! $found ) {
                $html .= '<option value="' . esc_attr( $current ) . '" selected>' . esc_html( $current ) . ' (Meritist ei leitud — vajuta "Lae Merit maksumäärad")</option>';
            }
            return $html;
        }

        public function field_shipping_map( $value ) {
            $key = $value['id']; $stored = (array)get_option($key,[]);
            $services = [
                'montonio_smartpost_parcel_machines'=>'Montonio – Smartpost pakiautomaat',
                'montonio_omniva_parcel_machines'  =>'Montonio – Omniva pakiautomaat',
                'montonio_omniva_courier'          =>'Montonio – Omniva kuller',
                'montonio_dpd_parcel_machines'     =>'Montonio – DPD pakiautomaat',
                'montonio_dpd_courier'             =>'Montonio – DPD kuller',
                'montonio_venipak_courier'         =>'Montonio – Venipak kuller',
                'itella_smartpost'                 =>'Smartpost',
                'itella_omniva_parcel'             =>'Omniva pakk',
                'itella_omniva'                    =>'Omniva',
                'itella_venipak'                   =>'Venipak',
                'itella_dpd_parcel'                =>'DPD pakk',
                'pickup_location'                  =>'Kohapeal järeletulek',
            ];
            echo '<table class="widefat" style="margin:0;"><thead><tr><th>Teenus</th><th>Merit artikli kood</th></tr></thead><tbody>';
            foreach ($services as $slug=>$title)
                printf('<tr><td>%s<br><code style="opacity:.55;font-size:.85em">%s</code></td><td><input type="text" name="%s[%s]" value="%s" placeholder="nt TRANSPORT_01"></td></tr>',
                    esc_html($title),esc_html($slug),esc_attr($key),esc_attr($slug),esc_attr($stored[$slug]??''));
            echo '</tbody></table>';
        }
    }

    $settings[] = new WC_Settings_Smart_WP_Integration();
    return $settings;
});

// Seadistuste eksport/import (Tööriistad). Seadete lehe klass luuakse ainult WooCommerce'i seadete lehel,
// mitte admin-ajax päringus — seepärast registreeritakse käsitlejad siin ja klassi objekt küsitakse WooCommerce'ilt.
function swi_settings_page_instance() {
    if ( ! class_exists( 'WC_Admin_Settings' ) ) {
        $file = WC_ABSPATH . 'includes/admin/class-wc-admin-settings.php';
        if ( file_exists( $file ) ) include_once $file;
    }
    if ( class_exists( 'WC_Admin_Settings' ) ) {
        foreach ( (array) WC_Admin_Settings::get_settings_pages() as $page ) {
            if ( $page instanceof WC_Settings_Smart_WP_Integration ) return $page;
        }
    }
    return null;
}
foreach ( [ 'swi_export_settings' => 'handle_export_settings', 'swi_import_settings' => 'handle_import_settings' ] as $swi_action => $swi_method ) {
    add_action( 'wp_ajax_' . $swi_action, function () use ( $swi_method ) {
        $page = swi_settings_page_instance();
        if ( ! $page ) {
            wp_send_json_error( [ 'error' => 'Seadete lehte ei leitud (WooCommerce puudub?).' ] );
        }
        $page->$swi_method();
    } );
}
