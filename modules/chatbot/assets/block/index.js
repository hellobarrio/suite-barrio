// Editor del blocco barrio/chatbot, senza build: il chatbot risponde solo nel sito, qui un segnaposto.
( ( { blocks, element, blockEditor, components, i18n } ) => {
	const el = element.createElement;
	const { __ } = i18n;

	blocks.registerBlockType( 'barrio/chatbot', {
		edit: () =>
			el(
				'div',
				blockEditor.useBlockProps(),
				el(
					components.Placeholder,
					{
						icon: 'admin-comments',
						label: __( 'Chatbot', 'barrio-suite' ),
					},
					__(
						'The chatbot shows up here on the site, when it is on in Barrio → AI → Chatbot.',
						'barrio-suite'
					)
				)
			),
	} );
} )( window.wp );
