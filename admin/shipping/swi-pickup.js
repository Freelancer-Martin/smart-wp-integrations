/**
 * Pakiautomaadi/punkti valik kassas (Omniva, Venipak, DPD …) — plokk-kassa ja tavakassa.
 * swiPickup = { ajaxurl, nonce, carriers: { <method_id>: { key, point, label } } }
 */
( function () {
    if ( ! window.swiPickup ) return;
    var cfg = window.swiPickup, cache = {};

    function post( data ) {
        var b = new URLSearchParams( Object.assign( { nonce: cfg.nonce }, data ) );
        return fetch( cfg.ajaxurl, { method: 'POST', credentials: 'same-origin', body: b } );
    }
    function save( key, code ) { post( { action: 'swi_pickup_set', carrier: key, code: code } ); }
    function points( key, country ) {
        var id = key + '|' + country;
        if ( ! cache[ id ] ) {
            var url = cfg.ajaxurl + '?action=swi_pickup_points&nonce=' + encodeURIComponent( cfg.nonce ) + '&carrier=' + key + '&country=' + country;
            cache[ id ] = fetch( url, { credentials: 'same-origin' } ).then( function ( r ) { return r.json(); } )
                .then( function ( r ) { return r && r.success ? r.data : { points: [], selected: '' }; } )
                .catch( function () { delete cache[ id ]; return { points: [], selected: '' }; } );
        }
        return cache[ id ];
    }
    function filter( sel, q ) {
        q = ( q || '' ).toLowerCase();
        [].forEach.call( sel.options, function ( o, i ) { if ( i ) o.hidden = q !== '' && o.text.toLowerCase().indexOf( q ) === -1; } );
    }

    /* ── Plokk-kassa ── */
    function blockCountry() {
        try {
            var d = wp.data.select( 'wc/store/cart' ).getCustomerData();
            return ( d.shippingAddress && d.shippingAddress.country ) || ( d.billingAddress && d.billingAddress.country ) || 'EE';
        } catch ( e ) { return 'EE'; }
    }
    function buildBox( method, c ) {
        var box = document.createElement( 'div' );
        box.className = 'swi-pickup-box';
        box.setAttribute( 'data-method', method );
        box.style.cssText = 'margin:8px 0 4px;padding:10px;border:1px solid #e5e7eb;border-radius:6px;background:#fafafa;';
        var h = function ( t ) { return String( t ).replace( /[&<>"]/g, function ( ch ) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ ch ]; } ); };
        box.innerHTML = '<label style="display:block;font-weight:600;font-size:13px;margin-bottom:6px;">' + h( c.choose ) + '</label>'
            + '<input type="search" class="swi-pickup-q" placeholder="' + h( c.search ) + '" style="width:100%;padding:7px 9px;margin-bottom:6px;border:1px solid #ccc;border-radius:4px;font-size:14px;">'
            + '<select class="swi-pickup-sel" style="width:100%;padding:7px 9px;border:1px solid #ccc;border-radius:4px;font-size:14px;"><option value="">' + h( swiPickup.loading ) + '</option></select>';
        var sel = box.querySelector( 'select' ), q = box.querySelector( 'input' );
        q.addEventListener( 'input', function () { filter( sel, q.value ); } );
        sel.addEventListener( 'change', function () { save( c.key, sel.value ); } );
        return box;
    }
    function fill( box, c ) {
        var country = blockCountry(), sel = box.querySelector( 'select' );
        if ( box.getAttribute( 'data-country' ) === country ) return;
        box.setAttribute( 'data-country', country );
        points( c.key, country ).then( function ( d ) {
            var keep = sel.value || d.selected || '';
            sel.innerHTML = '';
            var ph = document.createElement( 'option' ); ph.value = ''; ph.text = c.placeholder; sel.appendChild( ph );
            d.points.forEach( function ( p ) {
                var o = document.createElement( 'option' ); o.value = p.code; o.text = p.label;
                if ( p.code === keep ) o.selected = true;
                sel.appendChild( o );
            } );
            if ( ! d.points.length ) sel.innerHTML = '<option value="">' + c.label + ': punkte ei leitud (' + country + ')</option>';
            if ( keep && sel.value !== keep ) save( c.key, '' );    // riik vahetus — vana punkt ei kehti
        } );
    }
    function syncBlock() {
        Object.keys( cfg.carriers ).forEach( function ( method ) {
            var c = cfg.carriers[ method ];
            document.querySelectorAll( 'input[type="radio"][value^="' + method + ':"]' ).forEach( function ( input ) {
                var opt = input.closest( '.wc-block-components-radio-control__option' ) || input.parentElement;
                var box = opt.parentElement.querySelector( '.swi-pickup-box[data-method="' + method + '"]' );
                if ( input.checked ) {
                    if ( ! box ) { box = buildBox( method, c ); opt.insertAdjacentElement( 'afterend', box ); }
                    box.style.display = '';
                    fill( box, c );
                } else if ( box ) {
                    box.style.display = 'none';
                }
            } );
        } );
    }
    if ( document.querySelector( '.wp-block-woocommerce-checkout' ) ) {
        var t;
        new MutationObserver( function () { clearTimeout( t ); t = setTimeout( syncBlock, 80 ); } ).observe( document.body, { childList: true, subtree: true, attributes: true, attributeFilter: [ 'checked' ] } );
        document.addEventListener( 'change', function () { setTimeout( syncBlock, 50 ); } );
        if ( window.wp && wp.data ) wp.data.subscribe( function () { clearTimeout( t ); t = setTimeout( syncBlock, 120 ); } );
        syncBlock();
        return;
    }

    /* ── Tavakassa ── */
    if ( window.jQuery ) {
        jQuery( document.body ).on( 'input', '.swi-pickup-filter', function () {
            var sel = this.parentElement.querySelector( '.swi-pickup-select' );
            if ( sel ) filter( sel, this.value );
        } ).on( 'change', '.swi-pickup-select', function () {
            save( this.getAttribute( 'data-carrier' ), this.value );
        } );
    }
} )();
