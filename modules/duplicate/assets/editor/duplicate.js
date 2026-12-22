// Il pulsante Duplica nel pannello dello stato dell'editor a blocchi (modules/duplicate/src/Module.php), senza
// build. Copia il contenuto salvato: prima di lasciare modifiche non salvate il browser chiede conferma.
( ( { components, data, editor, element, plugins } ) => {
	const { id, url, label, notice } = window.barrioDuplicate;

	if ( notice ) {
		data.dispatch( 'core/notices' ).createWarningNotice( notice );
	}

	plugins.registerPlugin( 'barrio-duplicate', {
		render() {
			// Un contenuto mai salvato non ha niente da copiare. Il template aperto dalla pagina non è quello di url.
			const saved = data.useSelect( ( select ) => {
				const post = select( editor.store );
				return (
					post.getCurrentPostId() === id &&
					post.getCurrentPostAttribute( 'status' ) !== 'auto-draft'
				);
			}, [] );
			return (
				saved &&
				element.createElement(
					editor.PluginPostStatusInfo,
					null,
					element.createElement(
						components.Button,
						{
							variant: 'secondary',
							href: url,
							__next40pxDefaultSize: true,
						},
						label
					)
				)
			);
		},
	} );
} )( window.wp );
