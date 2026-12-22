// Il banner nel sito (modules/banners/src/Module.php): dopo la sua fine si toglie, perché con la cache di pagina
// l'HTML può essere vecchio; la scritta scorre; la sua altezza va in --barrio-banner-height, per i temi con l'header
// fisso. L'anteprima dell'admin usa start().

// Pixel al secondo.
const SPEED = 50;

/**
 * La scritta che scorre, solo se non sta nella barra: copie del testo, nascoste agli screen reader, fino a riempire la
 * barra più una, e una Web Animation lunga quanto il testo con il suo spazio, così il giro non salta. Si rifà quando
 * cambiano le misure (i font caricati, la finestra). Col mouse, il focus e il tocco rallenta fino a fermarsi, e poi
 * riparte; il bottone di pausa la ferma finché non lo si preme di nuovo. Con prefers-reduced-motion resta ferma
 * (banner.css).
 *
 * @param {HTMLElement} banner
 * @return {() => void} Toglie animazione e copie.
 */
export function start( banner ) {
	if ( window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches ) {
		return () => {};
	}
	const body = banner.querySelector( '.barrio-banner__body' );
	const track = banner.querySelector( '.barrio-banner__track' );
	const text = track.firstElementChild;
	// Manca in una pagina in cache da prima della 1.0.0.
	const pause = banner.querySelector( '.barrio-banner__pause' );
	let animation;
	// Mouse, focus e bottone, ognuno per conto suo: il focus resta anche quando il mouse esce.
	const holds = new Set();
	let rate = 1;
	let frame;
	const ease = () => {
		const target = holds.size ? 0 : 1;
		rate += ( target - rate ) * 0.12;
		if ( Math.abs( target - rate ) < 0.01 ) {
			rate = target;
		}
		if ( animation ) {
			animation.playbackRate = rate;
		}
		frame = rate === target ? null : window.requestAnimationFrame( ease );
	};
	const sync = () => {
		window.cancelAnimationFrame( frame );
		ease();
	};
	const run = () => {
		const { paddingLeft, paddingRight } = window.getComputedStyle( body );
		// Con il bottone nascosto: la larghezza della barra, non quella che lascia lui.
		const room =
			banner.clientWidth -
			parseFloat( paddingLeft ) -
			parseFloat( paddingRight );
		const gap = parseFloat(
			window.getComputedStyle( text ).paddingInlineEnd
		);
		const scrolls = text.offsetWidth - gap > room;
		animation?.cancel();
		animation = null;
		banner.classList.toggle( 'is-scrolling', scrolls );
		pause?.toggleAttribute( 'hidden', ! scrolls );
		if ( ! scrolls ) {
			track.replaceChildren( text );
			return;
		}
		const width = text.offsetWidth;
		const copies = Math.ceil( banner.offsetWidth / width ) + 1;
		while ( track.children.length < copies ) {
			const copy = text.cloneNode( true );
			copy.setAttribute( 'aria-hidden', 'true' );
			track.append( copy );
		}
		while ( track.children.length > copies ) {
			track.lastElementChild.remove();
		}
		const shift =
			'rtl' === window.getComputedStyle( banner ).direction
				? width
				: -width;
		animation = track.animate(
			[
				{ transform: 'translateX(0)' },
				{ transform: `translateX(${ shift }px)` },
			],
			{ duration: ( width / SPEED ) * 1000, iterations: Infinity }
		);
		animation.playbackRate = rate;
	};
	const observer = new window.ResizeObserver( run );
	observer.observe( banner );
	observer.observe( text );
	const hold = ( reason, on ) => () => {
		if ( on ) {
			holds.add( reason );
		} else {
			holds.delete( reason );
		}
		sync();
	};
	// Non sul bottone: premuto Riprendi, la scritta resterebbe ferma finché non lo si lascia.
	body.addEventListener( 'pointerenter', hold( 'pointer', true ) );
	body.addEventListener( 'pointerleave', hold( 'pointer', false ) );
	body.addEventListener( 'focusin', hold( 'focus', true ) );
	body.addEventListener( 'focusout', hold( 'focus', false ) );
	const label = pause?.getAttribute( 'aria-label' );
	pause?.addEventListener( 'click', () => {
		const paused = ! holds.has( 'button' );
		hold( 'button', paused )();
		pause.classList.toggle( 'is-paused', paused );
		pause.setAttribute(
			'aria-label',
			paused ? pause.dataset.resume : label
		);
	} );
	return () => {
		observer.disconnect();
		window.cancelAnimationFrame( frame );
		animation?.cancel();
		track.replaceChildren( text );
	};
}

const banner = document.getElementById( 'barrio-banner' );
if ( banner && Date.now() / 1000 >= Number( banner.dataset.end ?? Infinity ) ) {
	banner.remove();
} else if ( banner ) {
	// Stampato in fondo, da un tema senza wp_body_open().
	if ( 'late' in banner.dataset ) {
		document.body.prepend( banner );
	}
	start( banner );
	new window.ResizeObserver( () =>
		document.documentElement.style.setProperty(
			'--barrio-banner-height',
			`${ banner.offsetHeight }px`
		)
	).observe( banner );
}
