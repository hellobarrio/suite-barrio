// Le briciole dell'intestazione (index.js): Barrio Suite, la pagina, le schede dei due livelli se non sono la prima e
// l'elemento aperto. Ognuna porta al suo posto, tranne l'ultima: quello in cui si è. admin.php anche dalla Bacheca di
// WordPress, dove le Statistiche hanno la stessa intestazione.
export const crumbs = ( page, title, { tab, view, item } = {} ) =>
	[
		{ label: 'Barrio Suite', href: 'admin.php?page=barrio' },
		{ label: title, href: `admin.php?page=${ page }` },
		tab,
		view,
		item,
	]
		.filter( Boolean )
		.map( ( crumb, index, all ) =>
			index < all.length - 1 ? crumb : { label: crumb.label }
		);
