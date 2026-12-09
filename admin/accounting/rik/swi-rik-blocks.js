/**
 * Äriregistri automaatne täitmine plokk-kassas (WooCommerce Checkout block).
 * Ühised ettevõtte väljad (SWI_Company_Fields): swi/reg_no → swi/company_name.
 * Väljad on aadressi plokis — täidetakse sama aadress (arve või tarne), kuhu registrikood sisestati.
 */
( function () {
    if ( ! window.wp || ! wp.data || ! window.swiRik ) return;
    var STORE = 'wc/store/cart';
    var REG = 'swi/reg_no', NAME = 'swi/company_name';
    var last = { billing: null, shipping: null }, timers = {}, cache = {};

    function note( type, text, ok ) {
        var input = document.getElementById( type + '-swi-reg_no' );
        if ( ! input ) return;
        var wrap = input.closest( '.wc-block-components-text-input' ) || input.parentNode;
        var el = wrap.parentNode.querySelector( '.swi-rik-note[data-type="' + type + '"]' );
        if ( ! el ) {
            el = document.createElement( 'div' );
            el.className = 'swi-rik-note';
            el.setAttribute( 'data-type', type );
            el.style.cssText = 'font-size:12px;margin:2px 0 0;flex:0 0 100%;width:100%;';
            wrap.insertAdjacentElement( 'afterend', el );
        }
        el.style.color = ok ? '#16a34a' : '#b45309';
        el.textContent = text || '';
    }

    function apply( type, name ) {
        var d = wp.data.dispatch( STORE ), patch = {};
        patch[ NAME ] = name;
        if ( type === 'billing' ) d.setBillingAddress( patch ); else d.setShippingAddress( patch );
    }

    function lookup( type, code ) {
        if ( cache[ code ] ) { apply( type, cache[ code ] ); note( type, '✓ Äriregister: ' + cache[ code ], true ); return; }
        note( type, 'Otsin äriregistrist…', true );
        var body = new URLSearchParams( { action: 'swi_rik_lookup', security: swiRik.nonce, reg_code: code } );
        fetch( swiRik.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body } )
            .then( function ( r ) { return r.json(); } )
            .then( function ( r ) {
                if ( last[ type ] !== code ) return;               // vahepeal muudeti
                if ( ! r || ! r.success ) { note( type, ( r && r.data && r.data.error ) || 'Ettevõtet ei leitud.', false ); return; }
                cache[ code ] = r.data.name;
                apply( type, r.data.name );
                note( type, '✓ Äriregister: ' + r.data.name, true );
            } )
            .catch( function () { note( type, 'Äriregistri päring ebaõnnestus — sisesta ettevõtte nimi käsitsi.', false ); } );
    }

    wp.data.subscribe( function () {
        var cart = wp.data.select( STORE );
        if ( ! cart || ! cart.getCustomerData ) return;
        var data = cart.getCustomerData();
        [ 'billing', 'shipping' ].forEach( function ( type ) {
            var addr = data && data[ type + 'Address' ];
            if ( ! addr ) return;
            var code = String( addr[ REG ] || '' ).replace( /\D/g, '' );
            if ( code === last[ type ] ) return;
            var first = last[ type ] === null;                      // lehe avamine: olemasolevat ei kirjuta üle
            last[ type ] = code;
            if ( first ) return;
            clearTimeout( timers[ type ] );
            if ( code.length < 7 || code.length > 8 ) { note( type, '', true ); return; }
            timers[ type ] = setTimeout( function () { lookup( type, code ); }, 600 );
        } );
    } );
} )();
