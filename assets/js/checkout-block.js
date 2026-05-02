( function () {
	'use strict';

	var el = wp.element.createElement;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var useState = wp.element.useState;
	var registerPlugin = wp.plugins.registerPlugin;
	var dispatch = wp.data.dispatch;
	var getSetting = wc.wcSettings.getSetting;
	var decodeEntities = wp.htmlEntities.decodeEntities;
	var ExperimentalOrderMeta = wc.blocksCheckout.ExperimentalOrderMeta;

	var settings = getSetting( 'wcpr-checkout_data', {} );
	var nextInstanceId = 0;
	var activeInstanceId = 0;

	function setCheckoutExtensionData( accepted ) {
		var checkoutDispatch;
		var legacyDispatch;
		var data = {
			termsAccepted: accepted,
		};

		try {
			checkoutDispatch = dispatch( 'wc/store/checkout' );
		} catch ( error ) {
			checkoutDispatch = null;
		}

		if (
			checkoutDispatch &&
			typeof checkoutDispatch.setExtensionData === 'function'
		) {
			checkoutDispatch.setExtensionData( 'wcpr', data, true );
			return;
		}

		try {
			legacyDispatch = dispatch( 'wc/checkout' );
		} catch ( error ) {
			legacyDispatch = null;
		}

		if (
			legacyDispatch &&
			typeof legacyDispatch.__internalSetExtensionData === 'function'
		) {
			legacyDispatch.__internalSetExtensionData( 'wcpr', data );
		}
	}

	function WcprCheckoutTerms() {
		var hasPreorder = !! settings.hasPreorder;
		var instanceIdRef = useRef( 0 );
		var state = useState( false );
		var accepted = state[0];
		var setAccepted = state[1];

		if ( ! instanceIdRef.current ) {
			instanceIdRef.current = ++nextInstanceId;
		}

		if ( ! activeInstanceId ) {
			activeInstanceId = instanceIdRef.current;
		}

		var isActiveInstance = activeInstanceId === instanceIdRef.current;

		useEffect( function () {
			return function () {
				if ( activeInstanceId === instanceIdRef.current ) {
					activeInstanceId = 0;
				}
			};
		}, [] );

		useEffect( function () {
			if ( ! isActiveInstance ) {
				return;
			}

			setCheckoutExtensionData( accepted );
		}, [ accepted, isActiveInstance ] );

		if ( ! hasPreorder || ! isActiveInstance ) {
			return null;
		}

		return el( ExperimentalOrderMeta, {},
			el( 'div', { className: 'wcpr-block-terms' },
				el( 'h3', null, 'Conditional Preorder Authorization' ),
				el( 'label', { className: 'wc-block-components-checkbox wcpr-block-terms__label' },
					el( 'input', {
						type: 'checkbox',
						checked: accepted,
						onChange: function ( event ) {
							setAccepted( event.target.checked );
						},
					} ),
					el( 'span', null, decodeEntities( settings.termsText || '' ) )
				)
			)
		);
	}

	registerPlugin( 'wcpr-checkout-block', {
		render: WcprCheckoutTerms,
		scope: 'woocommerce-checkout',
	} );
} )();
