// No build step: plain JavaScript against the editor's globals. The block is rendered on
// the server (Form::render_block), so the editor shows a live preview of the same HTML.
( function ( blocks, element, blockEditor, components, serverSideRender, i18n ) {
	const el = element.createElement;
	const __ = i18n.__;

	blocks.registerBlockType( 'event-rsvp/form', {
		edit: function ( props ) {
			return el(
				'div',
				blockEditor.useBlockProps(),
				el(
					blockEditor.InspectorControls,
					null,
					el(
						components.PanelBody,
						{ title: __( 'Event', 'event-rsvp' ) },
						el( components.TextControl, {
							label: __( 'Event ID (empty for the current event)', 'event-rsvp' ),
							type: 'number',
							value: props.attributes.eventId || '',
							onChange: function ( value ) {
								props.setAttributes( { eventId: parseInt( value, 10 ) || 0 } );
							},
						} )
					)
				),
				el( serverSideRender, { block: 'event-rsvp/form', attributes: props.attributes } )
			);
		},
		save: function () {
			return null;
		},
	} );
} )( wp.blocks, wp.element, wp.blockEditor, wp.components, wp.serverSideRender, wp.i18n );
