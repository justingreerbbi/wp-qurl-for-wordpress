( function ( wp ) {
	var registerBlockType = wp.blocks.registerBlockType;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var PanelBody = wp.components.PanelBody;
	var TextControl = wp.components.TextControl;
	var TextareaControl = wp.components.TextareaControl;
	var ToggleControl = wp.components.ToggleControl;
	var createElement = wp.element.createElement;
	var __ = wp.i18n.__;

	// The block name is stored in post content, so it keeps its original value.
	registerBlockType( 'wp-qurl/mint', {
		edit: function ( props ) {
			var attributes = props.attributes;
			var setAttributes = props.setAttributes;
			var blockProps = useBlockProps( { className: 'wp-qurl-mint-editor' } );
			var allowVisitors = !! attributes.allowVisitors;

			return createElement(
				'div',
				blockProps,
				createElement(
					InspectorControls,
					null,
					createElement(
						PanelBody,
						{ title: __( 'qURL', 'wp-qurl' ), initialOpen: true },
						createElement( TextControl, {
							label: __( 'Target page', 'wp-qurl' ),
							help: __( 'The protected page the qURL opens. Use a path like /private-page/ or a full https:// URL.', 'wp-qurl' ),
							value: attributes.endpoint,
							onChange: function ( value ) {
								setAttributes( { endpoint: value } );
							},
						} ),
						createElement( ToggleControl, {
							label: __( 'Allow visitors', 'wp-qurl' ),
							help: __( 'Let people who are not logged in create a qURL. Anyone who can see this block can then open the page.', 'wp-qurl' ),
							checked: allowVisitors,
							onChange: function ( value ) {
								setAttributes( { allowVisitors: value } );
							},
						} ),
						createElement( TextControl, {
							label: __( 'Button text', 'wp-qurl' ),
							value: attributes.buttonText,
							onChange: function ( value ) {
								setAttributes( { buttonText: value } );
							},
						} ),
						createElement( TextControl, {
							label: __( 'Success message', 'wp-qurl' ),
							value: attributes.successMessage,
							onChange: function ( value ) {
								setAttributes( { successMessage: value } );
							},
						} ),
						! allowVisitors && createElement( TextareaControl, {
							label: __( 'Login message', 'wp-qurl' ),
							value: attributes.loginMessage,
							onChange: function ( value ) {
								setAttributes( { loginMessage: value } );
							},
						} )
					)
				),
				createElement(
					'div',
					{ className: 'wp-qurl-mint-editor__preview' },
					createElement( 'strong', null, __( 'Create qURL', 'wp-qurl' ) ),
					createElement(
						'p',
						null,
						attributes.endpoint
							? __( 'Target page:', 'wp-qurl' ) + ' ' + attributes.endpoint
							: __( 'Choose a target page in the block settings.', 'wp-qurl' )
					),
					allowVisitors && createElement(
						'p',
						{ className: 'description' },
						__( 'People who are not logged in can create a qURL.', 'wp-qurl' )
					),
					createElement(
						'button',
						{ type: 'button', className: 'button button-primary', disabled: true },
						attributes.buttonText || __( 'Create qURL', 'wp-qurl' )
					)
				)
			);
		},
		save: function () {
			return null;
		},
	} );
} )( window.wp );
