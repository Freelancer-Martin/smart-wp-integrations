<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SWI_Order_Metabox {

    private array $services;

    public function __construct() {
        $this->services = $this->enabled_services();
        if ( empty( $this->services ) ) return;

        add_action( 'add_meta_boxes', [ $this, 'register' ] );
        add_action( 'admin_footer',   [ $this, 'render_script' ] );
    }

    private function enabled_services(): array {
        $all = [
            'merit' => [
                'label'       => 'Merit Aktiva',
                'option'      => 'smart_wp_integtaion_enable',
                'meta_sent'   => '_swi_sent_merit',
                'ajax'        => 'swi_merit_order_send',
                'nonce_act'   => 'swi_merit_order_send',
                'nonce_field' => 'nonce',
            ],
            'simplebooks' => [
                'label'       => 'Simplebooks',
                'option'      => 'swi_simplebooks_enable',
                'meta_sent'   => '_swi_sent_simplebooks',
                'ajax'        => 'swi_sb_order_send',
                'nonce_act'   => 'my_nonce',
                'nonce_field' => 'security',
            ],
            'smartaccounts' => [
                'label'       => 'Smart Accounts',
                'option'      => 'swi_smartaccounts_enable',
                'meta_sent'   => '_swi_sent_smartaccounts',
                'ajax'        => 'swi_sa_order_send',
                'nonce_act'   => 'my_nonce',
                'nonce_field' => 'security',
            ],
            'erply' => [
                'label'       => 'Erply',
                'option'      => 'swi_erply_enable',
                'meta_sent'   => '_swi_sent_erply',
                'ajax'        => 'swi_erply_order_send',
                'nonce_act'   => 'my_nonce',
                'nonce_field' => 'security',
            ],
        ];
        return array_filter( $all, fn( $s ) => get_option( $s['option'] ) === 'yes' );
    }

    public function register(): void {
        foreach ( [ 'shop_order', 'wc-order', 'woocommerce_page_wc-orders' ] as $screen ) {
            add_meta_box(
                'swi_integrations',
                __( 'Integrations', 'smart-wp-integrations' ),
                [ $this, 'render' ],
                $screen,
                'side',
                'default'
            );
        }
    }

    public function render( $post_or_order ): void {
        if ( $post_or_order instanceof WC_Order ) {
            $order = $post_or_order;
        } elseif ( is_object( $post_or_order ) && isset( $post_or_order->ID ) ) {
            $order = wc_get_order( $post_or_order->ID );
        } else {
            $order = wc_get_order( (int) $post_or_order );
        }
        if ( ! $order ) return;

        $order_id = $order->get_id();
        ?>
        <div id="swi-mb-wrap" style="font-size:13px;">

            <?php foreach ( $this->services as $key => $svc ) :
                $sent = $order->get_meta( $svc['meta_sent'] );
            ?>
            <div class="swi-mb-row" style="display:flex;align-items:center;justify-content:space-between;padding:3px 0;border-bottom:1px solid #f0f0f0;">
                <span style="color:<?php echo $sent ? '#16a34a' : '#6b7280'; ?>;">
                    <?php echo $sent ? '✓' : '–'; ?>
                </span>
                <span style="flex:1;margin:0 6px;"><?php echo esc_html( $svc['label'] ); ?></span>
                <?php if ( $sent ) : ?>
                    <span style="color:#9ca3af;font-size:11px;"><?php echo esc_html( date( 'd.m.y', strtotime( $sent ) ) ); ?></span>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>

            <div style="margin-top:10px;display:flex;gap:6px;align-items:center;">
                <select id="swi-mb-service" style="flex:1;height:28px;font-size:12px;">
                    <?php foreach ( $this->services as $key => $svc ) : ?>
                        <option value="<?php echo esc_attr( $key ); ?>"
                            data-ajax="<?php echo esc_attr( $svc['ajax'] ); ?>"
                            data-nonce="<?php echo esc_attr( wp_create_nonce( $svc['nonce_act'] ) ); ?>"
                            data-nonce-field="<?php echo esc_attr( $svc['nonce_field'] ); ?>">
                            <?php echo esc_html( $svc['label'] ); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
                <button id="swi-mb-send" class="button button-primary" style="height:28px;padding:0 10px;font-size:12px;" data-id="<?php echo esc_attr( $order_id ); ?>">
                    <?php esc_html_e( 'Send', 'smart-wp-integrations' ); ?>
                </button>
            </div>

            <?php
            $sa_sent = $order->get_meta( '_swi_sent_smartaccounts' );
            if ( $sa_sent && isset( $this->services['smartaccounts'] ) ) :
                $sa_btns  = apply_filters( 'swi_sa_metabox_buttons', [], $order );
                $sa_nonce = wp_create_nonce( 'my_nonce' );
            ?>
            <div id="swi-mb-sa-actions" style="margin-top:8px;padding-top:8px;border-top:1px solid #f0f0f0;">
                <div style="font-size:11px;color:#9ca3af;margin-bottom:4px;">Smart Accounts<?php echo $order->get_meta( '_swi_sa_invoice_number' ) ? ' · ' . esc_html( $order->get_meta( '_swi_sa_invoice_number' ) ) : ''; ?></div>
                <div style="display:flex;flex-direction:column;gap:4px;">
                    <?php foreach ( $sa_btns as [ $action, $label, $kind ] ) : ?>
                    <button type="button" class="button swi-mb-sb-btn" style="height:26px;font-size:11px;<?php echo $kind === 'danger' ? 'color:#dc2626;' : ''; ?>"
                            data-action="<?php echo esc_attr( $action ); ?>" data-kind="<?php echo esc_attr( $kind ); ?>"
                            data-label="<?php echo esc_attr( $label ); ?>"
                            data-id="<?php echo esc_attr( $order_id ); ?>" data-nonce="<?php echo esc_attr( $sa_nonce ); ?>">
                        <?php echo esc_html( $label ); ?>
                    </button>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <?php
            if ( $order->get_meta( '_swi_erply_invoice_id' ) && isset( $this->services['erply'] ) ) :
                $er_btns  = apply_filters( 'swi_erply_metabox_buttons', [], $order );
                $er_nonce = wp_create_nonce( 'my_nonce' );
            ?>
            <div id="swi-mb-erply-actions" style="margin-top:8px;padding-top:8px;border-top:1px solid #f0f0f0;">
                <div style="font-size:11px;color:#9ca3af;margin-bottom:4px;">Erply<?php echo $order->get_meta( '_swi_erply_invoice_no' ) ? ' · ' . esc_html( $order->get_meta( '_swi_erply_invoice_no' ) ) : ''; ?></div>
                <div style="display:flex;flex-direction:column;gap:4px;">
                    <?php foreach ( $er_btns as [ $action, $label, $kind ] ) : ?>
                    <button type="button" class="button swi-mb-sb-btn" style="height:26px;font-size:11px;<?php echo $kind === 'danger' ? 'color:#dc2626;' : ''; ?>"
                            data-action="<?php echo esc_attr( $action ); ?>" data-kind="<?php echo esc_attr( $kind ); ?>"
                            data-label="<?php echo esc_attr( $label ); ?>"
                            data-id="<?php echo esc_attr( $order_id ); ?>" data-nonce="<?php echo esc_attr( $er_nonce ); ?>">
                        <?php echo esc_html( $label ); ?>
                    </button>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <?php
            $merit_sent = $order->get_meta( '_swi_sent_merit' );
            if ( $merit_sent && isset( $this->services['merit'] ) ) :
                $payment_sent    = $order->get_meta( '_swi_merit_payment_sent' );
                $has_open_refund = false;
                foreach ( $order->get_refunds() as $refund ) {
                    if ( ! $refund->get_meta( '_swi_merit_credit_sent' ) ) { $has_open_refund = true; break; }
                }
            ?>
            <div id="swi-mb-merit-actions" style="margin-top:8px;padding-top:8px;border-top:1px solid #f0f0f0;">
                <div style="font-size:11px;color:#9ca3af;margin-bottom:4px;">Merit Aktiva</div>
                <div style="display:flex;flex-direction:column;gap:4px;">
                    <button id="swi-mb-merit-status-btn" class="button" style="height:26px;font-size:11px;"
                            data-id="<?php echo esc_attr( $order_id ); ?>"
                            data-nonce="<?php echo esc_attr( wp_create_nonce( 'swi_merit_invoice_status' ) ); ?>">
                        <?php esc_html_e( 'Check Merit status', 'smart-wp-integrations' ); ?>
                    </button>
                    <button id="swi-mb-merit-payment-btn" class="button" style="height:26px;font-size:11px;"
                            data-id="<?php echo esc_attr( $order_id ); ?>"
                            data-nonce="<?php echo esc_attr( wp_create_nonce( 'swi_merit_send_payment' ) ); ?>">
                        <?php echo $payment_sent ? __( '✓ Payment sent (', 'smart-wp-integrations' ) . esc_html( date( 'd.m.y', strtotime( $payment_sent ) ) ) . __( ') — send again', 'smart-wp-integrations' ) : __( 'Mark as paid in Merit', 'smart-wp-integrations' ); ?>
                    </button>
                    <?php if ( $has_open_refund ) : ?>
                    <button id="swi-mb-merit-credit-btn" class="button" style="height:26px;font-size:11px;"
                            data-id="<?php echo esc_attr( $order_id ); ?>"
                            data-nonce="<?php echo esc_attr( wp_create_nonce( 'swi_merit_create_credit' ) ); ?>">
                        <?php esc_html_e( 'Create credit invoice', 'smart-wp-integrations' ); ?>
                    </button>
                    <?php endif; ?>
                    <button id="swi-mb-merit-delete-btn" class="button" style="height:26px;font-size:11px;color:#dc2626;"
                            data-id="<?php echo esc_attr( $order_id ); ?>"
                            data-nonce="<?php echo esc_attr( wp_create_nonce( 'swi_merit_delete_invoice' ) ); ?>">
                        <?php esc_html_e( 'Delete Merit invoice', 'smart-wp-integrations' ); ?>
                    </button>
                </div>
            </div>
            <?php endif; ?>

            <?php
            $sb_sent = $order->get_meta( '_swi_sent_simplebooks' );
            if ( $sb_sent && isset( $this->services['simplebooks'] ) ) :
                $sb_paid  = $order->get_meta( '_swi_simplebooks_payment_sent' );
                $sb_nonce = wp_create_nonce( 'my_nonce' );
                $sb_btns  = [
                    [ 'swi_sb_mark_paid', $sb_paid ? __( '✓ Payment registered (', 'smart-wp-integrations' ) . date( 'd.m.y', strtotime( $sb_paid ) ) . __( ') — check again', 'smart-wp-integrations' ) : __( 'Mark as paid in SimplBooks', 'smart-wp-integrations' ), '' ],
                ];
                $sb_btns = apply_filters( 'swi_sb_metabox_buttons', $sb_btns, $order );
            ?>
            <div id="swi-mb-sb-actions" style="margin-top:8px;padding-top:8px;border-top:1px solid #f0f0f0;">
                <div style="font-size:11px;color:#9ca3af;margin-bottom:4px;">Simplebooks<?php echo $order->get_meta( '_swi_simplebooks_invoice_no' ) ? ' · ' . esc_html( $order->get_meta( '_swi_simplebooks_invoice_no' ) ) : ''; ?></div>
                <div style="display:flex;flex-direction:column;gap:4px;">
                    <?php foreach ( $sb_btns as [ $action, $label, $kind ] ) : ?>
                    <button type="button" class="button swi-mb-sb-btn" style="height:26px;font-size:11px;<?php echo $kind === 'danger' ? 'color:#dc2626;' : ''; ?>"
                            data-action="<?php echo esc_attr( $action ); ?>" data-kind="<?php echo esc_attr( $kind ); ?>"
                            data-label="<?php echo esc_attr( $label ); ?>"
                            data-id="<?php echo esc_attr( $order_id ); ?>" data-nonce="<?php echo esc_attr( $sb_nonce ); ?>">
                        <?php echo esc_html( $label ); ?>
                    </button>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <div id="swi-mb-msg" style="margin-top:6px;font-size:12px;min-height:16px;"></div>
        </div>
        <?php
    }

    public function render_script(): void {
        $screen = get_current_screen();
        if ( ! $screen ) return;
        $valid = [ 'shop_order', 'wc-order', 'woocommerce_page_wc-orders' ];
        if ( ! in_array( $screen->id, $valid, true ) ) return;
        if ( $screen->id === 'woocommerce_page_wc-orders' && empty( $_GET['id'] ) ) return;
        ?>
        <script>
        jQuery(function($){
            // Merit-spetsiifilised nupud (staatus/makse/kreediitarve/kustutus) käivad ainult
            // kui ülal valitud integratsioon on 'merit' — vastasel juhul on need eksitavad
            // (nt Smart Accounts valitud, aga näed Meriti nuppe).
            function swiToggleMeritActions() {
                var selected = $('#swi-mb-service').val();
                $('#swi-mb-merit-actions').toggle(selected === 'merit');
                $('#swi-mb-sb-actions').toggle(selected === 'simplebooks');
                $('#swi-mb-sa-actions').toggle(selected === 'smartaccounts');
                $('#swi-mb-erply-actions').toggle(selected === 'erply');
            }
            swiToggleMeritActions();
            $('#swi-mb-service').on('change', swiToggleMeritActions);

            $('#swi-mb-send').on('click', function(){
                var btn    = $(this);
                var sel    = $('#swi-mb-service');
                var opt    = sel.find(':selected');
                var id     = btn.data('id');
                var ajax        = opt.data('ajax');
                var nonce       = opt.data('nonce');
                var nonceField  = opt.data('nonce-field') || 'nonce';
                var label       = opt.text().trim();
                var msg         = $('#swi-mb-msg');
                var postData    = {action: ajax, order_id: id};
                postData[nonceField] = nonce;

                btn.prop('disabled', true).text('…');
                msg.css('color','#6b7280').text(<?php echo wp_json_encode( __( 'Sending ', 'smart-wp-integrations' ) ); ?> + label + '…');

                $.post(ajaxurl, postData, function(r){
                    btn.prop('disabled', false).text(<?php echo wp_json_encode( __( 'Send', 'smart-wp-integrations' ) ); ?>);
                    if (r.success) {
                        msg.css('color','#16a34a').text('✓ ' + label + <?php echo wp_json_encode( __( ' sent', 'smart-wp-integrations' ) ); ?>);
                        // uuenda staatuse rida
                        var today = new Date().toLocaleDateString('et-EE',{day:'2-digit',month:'2-digit',year:'2-digit'});
                        var rows  = $('#swi-mb-wrap .swi-mb-row');
                        var idx   = sel[0].selectedIndex;
                        var row   = rows.eq(idx);
                        row.find('span:first').css('color','#16a34a').text('✓');
                        var dateSpan = row.find('span').last();
                        if (dateSpan.length && dateSpan[0] !== row.find('span:first')[0] && dateSpan[0] !== row.find('span').eq(1)[0]) {
                            dateSpan.text(today);
                        } else {
                            row.append('<span style="color:#9ca3af;font-size:11px;">' + today + '</span>');
                        }
                    } else {
                        var err = (r.data && (r.data.message || r.data.error)) || <?php echo wp_json_encode( __( 'Sending failed', 'smart-wp-integrations' ) ); ?>;
                        msg.css('color','#dc2626').text('✗ ' + err);
                    }
                }).fail(function(xhr){
                    btn.prop('disabled', false).text(<?php echo wp_json_encode( __( 'Send', 'smart-wp-integrations' ) ); ?>);
                    msg.css('color','#dc2626').text(<?php echo wp_json_encode( __( '✗ HTTP ', 'smart-wp-integrations' ) ); ?> + xhr.status + ': ' + (xhr.responseText || <?php echo wp_json_encode( __( 'Connection error', 'smart-wp-integrations' ) ); ?>).substring(0,120));
                });
            });

            // Simplebooksi nupud (makse, kreeditarve, PDF): ühine käsitleja; kind=pdf → fail alla
            $('.swi-mb-sb-btn').on('click', function(){
                var btn = $(this), msg = $('#swi-mb-msg'), label = btn.data('label');
                if (btn.data('kind') === 'confirm' && !window.confirm(label + '?')) return;
                if (btn.data('kind') === 'danger' && !window.confirm(label + <?php echo wp_json_encode( __( '? This cannot be undone.', 'smart-wp-integrations' ) ); ?>)) return;
                btn.prop('disabled', true).text('…');
                msg.css('color','#6b7280').text('');
                $.post(ajaxurl, { action: btn.data('action'), security: btn.data('nonce'), order_id: btn.data('id') }, function(r){
                    btn.prop('disabled', false).text(label);
                    if (!r.success) {
                        msg.css('color','#dc2626').text('✗ ' + ((r.data && (r.data.error || r.data.message)) || <?php echo wp_json_encode( __( 'Error', 'smart-wp-integrations' ) ); ?>));
                        return;
                    }
                    if (btn.data('kind') === 'pdf' && r.data.pdf_base64) {
                        var bin = atob(r.data.pdf_base64), arr = new Uint8Array(bin.length);
                        for (var i = 0; i < bin.length; i++) arr[i] = bin.charCodeAt(i);
                        var url = URL.createObjectURL(new Blob([arr], {type:'application/pdf'}));
                        var a = document.createElement('a'); a.href = url; a.download = r.data.filename || <?php echo wp_json_encode( sanitize_file_name( __( 'invoice', 'smart-wp-integrations' ) ) . '.pdf' ); ?>;
                        document.body.appendChild(a); a.click(); a.remove(); URL.revokeObjectURL(url);
                        msg.css('color','#16a34a').text(<?php echo wp_json_encode( __( '✓ PDF downloaded', 'smart-wp-integrations' ) ); ?>);
                        return;
                    }
                    msg.css('color','#16a34a').text('✓ ' + (r.data.message || <?php echo wp_json_encode( __( 'Done', 'smart-wp-integrations' ) ); ?>));
                }).fail(function(xhr){
                    btn.prop('disabled', false).text(label);
                    msg.css('color','#dc2626').text(<?php echo wp_json_encode( __( '✗ Connection error (HTTP ', 'smart-wp-integrations' ) ); ?> + xhr.status + ')');
                });
            });

            $('#swi-mb-merit-status-btn').on('click', function(){
                var btn = $(this), msg = $('#swi-mb-msg');
                btn.prop('disabled', true);
                msg.css('color','#6b7280').text(<?php echo wp_json_encode( __( 'Querying Merit…', 'smart-wp-integrations' ) ); ?>);
                $.post(ajaxurl, {
                    action: 'swi_merit_invoice_status',
                    nonce:  btn.data('nonce'),
                    order_id: btn.data('id')
                }, function(r){
                    btn.prop('disabled', false);
                    if (r.success) {
                        var d = r.data;
                        var status = d.paid ? <?php echo wp_json_encode( __( '✓ Paid', 'smart-wp-integrations' ) ); ?> : <?php echo wp_json_encode( __( '– No payment registered in Merit', 'smart-wp-integrations' ) ); ?>;
                        msg.css('color', d.paid ? '#16a34a' : '#b45309')
                           .text(<?php echo wp_json_encode( __( 'Invoice ', 'smart-wp-integrations' ) ); ?> + (d.invoice_no || '') + <?php echo wp_json_encode( __( ' found in Merit | ', 'smart-wp-integrations' ) ); ?> + status + <?php echo wp_json_encode( __( ' | Amount: ', 'smart-wp-integrations' ) ); ?> + d.total + <?php echo wp_json_encode( __( ' (paid: ', 'smart-wp-integrations' ) ); ?> + (d.paidAmount ?? 0) + ')');
                    } else {
                        msg.css('color','#dc2626').text('✗ ' + ((r.data && r.data.message) || <?php echo wp_json_encode( __( 'Error', 'smart-wp-integrations' ) ); ?>));
                    }
                }).fail(function(){
                    btn.prop('disabled', false);
                    msg.css('color','#dc2626').text(<?php echo wp_json_encode( __( '✗ Connection error', 'smart-wp-integrations' ) ); ?>);
                });
            });

            $('#swi-mb-merit-payment-btn').on('click', function(){
                var btn = $(this), msg = $('#swi-mb-msg');
                btn.prop('disabled', true).text(<?php echo wp_json_encode( __( 'Sending…', 'smart-wp-integrations' ) ); ?>);
                $.post(ajaxurl, {
                    action: 'swi_merit_send_payment',
                    nonce:  btn.data('nonce'),
                    order_id: btn.data('id')
                }, function(r){
                    btn.prop('disabled', false);
                    if (r.success) {
                        msg.css('color','#16a34a').text('✓ ' + r.data.message);
                        btn.text(<?php echo wp_json_encode( __( '✓ Payment sent — send again', 'smart-wp-integrations' ) ); ?>);
                    } else {
                        btn.text(<?php echo wp_json_encode( __( 'Mark as paid in Merit', 'smart-wp-integrations' ) ); ?>);
                        msg.css('color','#dc2626').text('✗ ' + ((r.data && r.data.message) || <?php echo wp_json_encode( __( 'Error', 'smart-wp-integrations' ) ); ?>));
                    }
                }).fail(function(){
                    btn.prop('disabled', false).text(<?php echo wp_json_encode( __( 'Mark as paid in Merit', 'smart-wp-integrations' ) ); ?>);
                    msg.css('color','#dc2626').text(<?php echo wp_json_encode( __( '✗ Connection error', 'smart-wp-integrations' ) ); ?>);
                });
            });

            $('#swi-mb-merit-credit-btn').on('click', function(){
                var btn = $(this), msg = $('#swi-mb-msg');
                btn.prop('disabled', true).text(<?php echo wp_json_encode( __( 'Creating…', 'smart-wp-integrations' ) ); ?>);
                $.post(ajaxurl, {
                    action: 'swi_merit_create_credit',
                    nonce:  btn.data('nonce'),
                    order_id: btn.data('id')
                }, function(r){
                    btn.prop('disabled', false).text(<?php echo wp_json_encode( __( 'Create credit invoice', 'smart-wp-integrations' ) ); ?>);
                    if (r.success) {
                        msg.css('color','#16a34a').text('✓ ' + r.data.message);
                        btn.prop('disabled', true);
                    } else {
                        msg.css('color','#dc2626').text('✗ ' + ((r.data && r.data.message) || <?php echo wp_json_encode( __( 'Error', 'smart-wp-integrations' ) ); ?>));
                    }
                }).fail(function(){
                    btn.prop('disabled', false).text(<?php echo wp_json_encode( __( 'Create credit invoice', 'smart-wp-integrations' ) ); ?>);
                    msg.css('color','#dc2626').text(<?php echo wp_json_encode( __( '✗ Connection error', 'smart-wp-integrations' ) ); ?>);
                });
            });

            $('#swi-mb-merit-delete-btn').on('click', function(){
                if (!window.confirm(<?php echo wp_json_encode( __( 'Really delete this invoice from Merit Aktiva? This cannot be undone.', 'smart-wp-integrations' ) ); ?>)) {
                    return;
                }
                var btn = $(this), msg = $('#swi-mb-msg');
                btn.prop('disabled', true).text(<?php echo wp_json_encode( __( 'Deleting…', 'smart-wp-integrations' ) ); ?>);
                $.post(ajaxurl, {
                    action: 'swi_merit_delete_invoice',
                    nonce:  btn.data('nonce'),
                    order_id: btn.data('id')
                }, function(r){
                    btn.prop('disabled', false).text(<?php echo wp_json_encode( __( 'Delete Merit invoice', 'smart-wp-integrations' ) ); ?>);
                    if (r.success) {
                        msg.css('color','#16a34a').text('✓ ' + r.data.message);
                    } else {
                        msg.css('color','#dc2626').text('✗ ' + ((r.data && r.data.message) || <?php echo wp_json_encode( __( 'Error', 'smart-wp-integrations' ) ); ?>));
                    }
                }).fail(function(){
                    btn.prop('disabled', false).text(<?php echo wp_json_encode( __( 'Delete Merit invoice', 'smart-wp-integrations' ) ); ?>);
                    msg.css('color','#dc2626').text(<?php echo wp_json_encode( __( '✗ Connection error', 'smart-wp-integrations' ) ); ?>);
                });
            });
        });
        </script>
        <?php
    }
}
