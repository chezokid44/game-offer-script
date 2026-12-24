( function ( wp ) {
	const el = wp.element.createElement;
	const { InspectorControls, useBlockProps } = wp.blockEditor;
	const { Disabled, PanelBody, RangeControl, SelectControl, TextControl, ToggleControl } = wp.components;

	function edit( { attributes, setAttributes } ) {
		const select = ( label, name, options ) =>
			el( SelectControl, {
				label,
				value: attributes[ name ],
				options: options.map( ( [ value, text ] ) => ( { value, label: text } ) ),
				onChange: ( value ) => setAttributes( { [ name ]: value } ),
				__next40pxDefaultSize: true,
				__nextHasNoMarginBottom: true,
			} );

		return el(
			'div',
			useBlockProps(),
			el(
				InspectorControls,
				null,
				el(
					PanelBody,
					{ title: 'Offers' },
					select( 'Store', 'store', [ [ '', 'All stores' ], [ 'steam', 'Steam' ], [ 'gog', 'GOG' ] ] ),
					select( 'Sort by', 'sort', [
						[ '', 'Use the site setting' ],
						[ 'discount', 'Biggest discount' ],
						[ 'price', 'Lowest price' ],
						[ 'name', 'Name' ],
					] ),
					select( 'Layout', 'layout', [ [ '', 'Use the site setting' ], [ 'cards', 'Cards' ], [ 'list', 'List' ] ] ),
					el( TextControl, {
						label: 'Cards on each page',
						help: 'Leave empty to use the site setting. Enter 0 to put every card on one page.',
						type: 'number',
						min: 0,
						max: 200,
						value: attributes.per_page,
						onChange: ( value ) => setAttributes( { per_page: value } ),
						__next40pxDefaultSize: true,
						__nextHasNoMarginBottom: true,
					} ),
					el( RangeControl, {
						label: 'Most games to show (0 for all)',
						value: attributes.limit,
						min: 0,
						max: 50,
						onChange: ( limit ) => setAttributes( { limit: limit || 0 } ),
						__next40pxDefaultSize: true,
						__nextHasNoMarginBottom: true,
					} ),
					el( ToggleControl, {
						label: 'Let visitors filter and sort',
						checked: attributes.filters,
						onChange: ( filters ) => setAttributes( { filters } ),
						__nextHasNoMarginBottom: true,
					} )
				)
			),
			el( Disabled, null, el( wp.serverSideRender, { block: 'game-offers/offers', attributes } ) )
		);
	}

	wp.blocks.registerBlockType( 'game-offers/offers', { edit, save: () => null } );
} )( window.wp );
