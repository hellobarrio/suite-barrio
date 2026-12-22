// La sidebar SEO dell'editor a blocchi (src/Editor.php), con il punteggio sull'icona: i meta si salvano
// con il contenuto.
import { store as coreStore } from '@wordpress/core-data';
import { useDispatch, useRegistry, useSelect } from '@wordpress/data';
import {
	PluginSidebar,
	PluginSidebarMoreMenuItem,
	store as editorStore,
} from '@wordpress/editor';
import { useEffect, useMemo, useState } from '@wordpress/element';
import { registerPlugin } from '@wordpress/plugins';

import { Badge, Panel, analyze } from './Panel.js';
import './editor.css';

const context = window.barrioSeo;

function Sidebar() {
	const { meta, record, ...fields } = useSelect( ( select ) => {
		const editor = select( editorStore );
		return {
			meta: editor.getEditedPostAttribute( 'meta' ),
			title: editor.getEditedPostAttribute( 'title' ),
			excerpt: editor.getEditedPostAttribute( 'excerpt' ),
			password: editor.getEditedPostAttribute( 'password' ),
			featured: editor.getEditedPostAttribute( 'featured_media' ),
			url: editor.getPermalink(),
			record: select( coreStore ).getEditedEntityRecord(
				'postType',
				editor.getCurrentPostType(),
				editor.getCurrentPostId()
			),
		};
	}, [] );
	const { editPost } = useDispatch( editorStore );
	const { select } = useRegistry();
	// Il testo si ricava dai blocchi e si analizza quando ci si ferma: in un contenuto lungo costa più di un tasto.
	const [ written, setWritten ] = useState( record );
	useEffect( () => {
		const timer = setTimeout( () => setWritten( record ), 300 );
		return () => clearTimeout( timer );
	}, [ record ] );
	const content = useMemo(
		() => select( editorStore ).getEditedPostContent(),
		// eslint-disable-next-line react-hooks/exhaustive-deps -- cambia con il contenuto.
		[ select, written ]
	);
	const page = { ...fields, content };
	const seo = useMemo(
		() => meta && analyze( meta, page, context ),
		// eslint-disable-next-line react-hooks/exhaustive-deps -- page è nuovo a ogni giro, i suoi campi no.
		[ meta, ...Object.values( page ) ]
	);
	// Un template aperto dalla pagina non ha i meta.
	if ( ! meta ) {
		return null;
	}
	const icon = <Badge value={ seo.result.score } />;
	return (
		<>
			<PluginSidebarMoreMenuItem target="barrio-seo" icon={ icon }>
				SEO
			</PluginSidebarMoreMenuItem>
			<PluginSidebar name="barrio-seo" title="SEO" icon={ icon }>
				<Panel
					meta={ meta }
					page={ page }
					context={ context }
					seo={ seo }
					onChange={ ( changes ) => editPost( { meta: changes } ) }
				/>
			</PluginSidebar>
		</>
	);
}

registerPlugin( 'barrio-seo', { render: Sidebar } );
