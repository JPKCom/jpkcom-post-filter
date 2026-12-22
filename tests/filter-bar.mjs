/**
 * Run assets/js/post-filter.js on filter bars rendered from the templates and
 * print one [ name, passed, detail ] per check as JSON.
 *
 * Driven by tests/test-filter-bar.php, which passes the markup on stdin. The
 * part that reads a URL is lifted out of the script (as in
 * tests/filter-url.mjs) and always runs; clicking needs jsdom, which arrives
 * with @wordpress/scripts and is missing in CI.
 */

import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here  = dirname( fileURLToPath( import.meta.url ) );
const src   = readFileSync( join( here, '..', 'assets', 'js', 'post-filter.js' ), 'utf8' );
const input = JSON.parse( readFileSync( 0, 'utf8' ) );
const out   = [];
const chk   = ( name, ok, detail = '' ) => out.push( [ name, !! ok, typeof detail === 'string' ? detail : JSON.stringify( detail ) ] );
const same  = ( a, b ) => JSON.stringify( a ) === JSON.stringify( b );

function slice( name ) {
	const start = src.indexOf( 'function ' + name + '(' );
	if ( start === -1 ) {
		return null;
	}
	let depth = 0;
	for ( let i = src.indexOf( '{', start ); i < src.length; i++ ) {
		depth += src[ i ] === '{' ? 1 : ( src[ i ] === '}' ? -1 : 0 );
		if ( depth === 0 ) {
			return src.slice( start, i + 1 );
		}
	}
	return null;
}

// --- the selection in a URL ----------------------------------------------------------------

const parts = [ slice( 'decodeSlug' ), slice( 'activeFiltersFromPath' ) ];
if ( parts.includes( null ) ) {
	chk( 'the script can read a selection out of a path', false, 'activeFiltersFromPath() is missing' );
} else {
	const { read } = await import( 'data:text/javascript;base64,'
		+ Buffer.from( parts.join( '\n' ) + '\nexport { activeFiltersFromPath as read };', 'utf8' ).toString( 'base64' ) );
	const cfg = { endpoint: 'filter', filterGroupOrder: [ 'category', 'post_tag' ] };
	const cases = [
		[ '/blog/filter/a+b/x/', '/blog/', { category: [ 'a', 'b' ], post_tag: [ 'x' ] } ],
		[ '/blog/filter/_/x/', '/blog/', { post_tag: [ 'x' ] } ],
		[ '/blog/', '/blog/', {} ],
		[ '/filter/a/', '/', { category: [ 'a' ] } ],
		[ '/filter/a%2Bb/', '/', { category: [ 'a', 'b' ] } ],
		[ '/filter/%D0%BD%D0%BE%D0%B2/', '/', { category: [ 'нов' ] } ],
		[ '/filter/%d0%bd%d0%be%d0%b2+a/', '/', { category: [ 'нов', 'a' ] } ],
		[ '/%D0%BD/filter/a/', '/%d0%bd/', { category: [ 'a' ] } ],
		[ '/filter/%E0%A4%A/', '/', { category: [ '%e0%a4%a' ] } ],
		[ '/filterblog/', '/', {} ],
		[ '/other/filter/a/', '/blog/', {} ],
	];
	for ( const [ path, base, want ] of cases ) {
		const got = read( path, base, cfg );
		chk( `path ${ path } on ${ base }`, same( got, want ), got );
	}
}

// --- clicking ------------------------------------------------------------------------------

let JSDOM = null;
try {
	( { JSDOM } = await import( 'jsdom' ) );
} catch ( err ) {
	// reported by the PHP side
}

if ( JSDOM ) {
	const i18n = {
		addTerm: 'Add %s to the selection', removeTerm: 'Remove %s from the selection',
		showMore: '…', showLess: '«', showMoreOf: 'Show more: %s', showLessOf: 'Show fewer: %s',
	};
	const load = async ( html, cfg = {}, path = '/blog/' ) => {
		const dom = new JSDOM( '<!doctype html><body>' + html + '</body>', { url: 'https://example.test' + path, runScripts: 'outside-only', pretendToBeVisual: true } );
		const w   = dom.window;
		w.requested = [];
		w.scrollTo  = () => {};
		w.HTMLElement.prototype.scrollIntoView = () => {};
		w.CSS = w.CSS || { escape: ( s ) => s };
		w.fetch = ( url ) => {
			w.requested.push( String( url ).replace( 'https://example.test', '' ).replace( 'jpkpf-fragment/', '' ) );
			return new Promise( () => {} );
		};
		w.jpkcomPostFilter = { endpoint: 'filter', fragmentSegment: 'jpkpf-fragment', maxFiltersPerGroup: 2, maxFilterCombos: 3, maxTermsTotal: 0, filterGroupOrder: [ 'category', 'post_tag' ], plusMinusMode: false, showMore: { enabled: false, threshold: 10 }, i18n, ...cfg };
		w.eval( src );
		if ( w.document.readyState === 'loading' ) {
			await new Promise( ( r ) => w.document.addEventListener( 'DOMContentLoaded', r ) );
		}
		w.$  = ( s ) => w.document.querySelector( s );
		w.$$ = ( s ) => [ ...w.document.querySelectorAll( s ) ];
		w.active = () => w.$$( '.is-active[data-filter-term]' ).map( ( b ) => b.getAttribute( 'data-filter-term' ) );
		w.term   = ( slug ) => w.$( `[data-filter-term="${ slug }"]` );
		w.toggle = ( slug ) => w.term( slug ).parentElement.querySelector( '.jpkpf-pm-toggle' );
		w.go     = async ( path ) => {
			w.history.replaceState( null, '', path );
			w.dispatchEvent( new w.PopStateEvent( 'popstate', { state: null } ) );
			await new Promise( ( r ) => setTimeout( r, 0 ) );
		};
		return w;
	};

	// Two dropdown bars, both with categories.
	for ( const [ name, html ] of Object.entries( input.dropdowns ) ) {
		const w     = await load( html );
		const ids   = w.$$( '[id]' ).map( ( e ) => e.id );
		const trig  = w.$$( '.jpkpf-filter-dropdown-trigger' );
		const open  = () => w.$$( '.jpkpf-filter-dropdown-panel' ).map( ( p, i ) => ( p.classList.contains( 'is-open' ) ? i : -1 ) ).filter( ( i ) => i > -1 );
		if ( name !== 'theme override' ) {
			chk( `${ name }: every id once, the first one as before`, new Set( ids ).size === ids.length && ids[ 0 ] === 'jpkpf-dp-category', ids );
			chk( `${ name }: aria-controls names the own panel`, trig.every( ( t ) => t.nextElementSibling.id === t.getAttribute( 'aria-controls' ) ) );
		}
		for ( let i = 0; i < trig.length; i++ ) {
			trig[ i ].click();
			chk( `${ name }: trigger ${ i + 1 } opens its own panel`, same( open(), [ i ] ) && trig[ i ].getAttribute( 'aria-expanded' ) === 'true', open() );
		}
		w.document.body.click();
		chk( `${ name }: a click outside closes it`, open().length === 0 );
	}

	// Plus/minus mode without a pointer.
	for ( const [ layout, html ] of Object.entries( input.bars ) ) {
		const w = await load( html, { plusMinusMode: true } );
		await w.go( '/blog/filter/alpha/' );
		const p = `plus/minus, ${ layout }`;
		const t = w.toggle( 'beta' );
		chk( `${ p }: a button of its own next to each term`, t && t.tagName === 'BUTTON' && t.type === 'button' && ! t.hasAttribute( 'data-filter-term' ) && ! w.term( 'beta' ).contains( t ) );
		if ( ! t ) {
			continue;
		}
		chk( `${ p }: named after the term, without the count`, t.getAttribute( 'aria-label' ) === 'Add Beta $& Co to the selection', t.getAttribute( 'aria-label' ) );
		chk( `${ p }: the selected one says it removes`, w.toggle( 'alpha' ).getAttribute( 'aria-label' ) === 'Remove Alpha from the selection' && w.toggle( 'alpha' ).textContent === '\u2212' && t.textContent === '+' );
		t.click();
		chk( `${ p }: it adds the term`, same( w.active(), [ 'alpha', 'beta' ] ) && w.requested.at( -1 ) === '/blog/filter/alpha+beta/', [ w.active(), w.requested ] );
		chk( `${ p }: a full group disables both controls of the others`, w.toggle( 'gamma' ).getAttribute( 'aria-disabled' ) === 'true' && w.term( 'gamma' ).getAttribute( 'aria-disabled' ) === 'true' && ! t.hasAttribute( 'aria-disabled' ) );
		const before = w.requested.length;
		w.toggle( 'gamma' ).click();
		chk( `${ p }: and a disabled one does nothing`, w.requested.length === before && w.active().length === 2 );
		t.click();
		chk( `${ p }: the same button removes it again`, same( w.active(), [ 'alpha' ] ) && t.textContent === '+', w.active() );
		w.term( 'gamma' ).click();
		chk( `${ p }: the label still selects only this term`, same( w.active(), [ 'gamma' ] ), w.active() );
		w.toggle( 'red' ).click();
		w.$( '.jpkpf-filter-reset' ).click();
		chk( `${ p }: reset puts every icon back to +`, w.active().length === 0 && w.$$( '.jpkpf-pm-icon' ).every( ( i ) => i.textContent === '+' ), w.$$( '.jpkpf-pm-icon' ).map( ( i ) => i.textContent ).join( '' ) );
		await w.go( '/blog/filter/beta/red/' );
		chk( `${ p }: back/forward sets icons and names`, w.toggle( 'beta' ).textContent === '\u2212' && w.toggle( 'red' ).classList.contains( 'is-active' ) && w.toggle( 'alpha' ).textContent === '+' );
	}

	// Show more.
	for ( const plusMinusMode of [ false, true ] ) {
		for ( const layout of [ 'bar', 'columns' ] ) {
			const w       = await load( input.bars[ layout ].replace( /( data-filter-term="gamma")/, '$1 data-x' ), { plusMinusMode, showMore: { enabled: true, threshold: 1 } }, '/blog/' );
			const p       = `show more, ${ layout }${ plusMinusMode ? ', plus/minus' : '' }`;
			const more    = w.$( '.jpkpf-show-more-btn' );
			const visible = () => w.$$( '[data-filter-taxonomy="category"][data-filter-term]' ).filter( ( b ) => ! b.closest( '[hidden]' ) ).map( ( b ) => b.getAttribute( 'data-filter-term' ) );
			chk( `${ p }: terms beyond the threshold are hidden`, same( visible(), [ 'alpha' ] ), visible() );
			chk( `${ p }: the button says what it shows`, more.getAttribute( 'aria-label' ) === 'Show more: Category' && more.textContent === '…', more.outerHTML );
			await w.go( '/blog/filter/gamma/' );
			chk( `${ p }: a selected term is visible`, same( visible(), [ 'alpha', 'gamma' ] ), visible() );
			more.click();
			chk( `${ p }: expanded`, same( visible(), [ 'alpha', 'beta', 'gamma' ] ) && more.getAttribute( 'aria-expanded' ) === 'true' && more.getAttribute( 'aria-label' ) === 'Show fewer: Category' && more.textContent === '«' );
			more.click();
			chk( `${ p }: collapsed, the selected one stays`, same( visible(), [ 'alpha', 'gamma' ] ) && more.getAttribute( 'aria-expanded' ) === 'false', visible() );
			w.term( 'gamma' ).click();
			chk( `${ p }: switched off, it does not vanish under the pointer`, same( visible(), [ 'alpha', 'gamma' ] ), visible() );
			await w.go( '/blog/filter/beta+gamma/' );
			chk( `${ p }: nothing left to show, no button`, more.hidden && same( visible(), [ 'alpha', 'beta', 'gamma' ] ) );
			w.$( '.jpkpf-filter-reset' ).click();
			chk( `${ p }: reset hides them again`, same( visible(), [ 'alpha' ] ) && ! more.hidden, visible() );
		}
	}
	{
		const w = await load( input.active, { showMore: { enabled: true, threshold: 1 } }, '/blog/filter/gamma/' );
		chk( 'show more: a term selected in the address is visible after loading', ! w.term( 'gamma' ).closest( '[hidden]' ) && !! w.term( 'beta' ).closest( '[hidden]' ) );
	}

	// Back to an address with upper-case percent-encoding.
	{
		const w = await load( input.cyrillic, {}, '/blog/' );
		await w.go( '/blog/filter/%D0%BD%D0%BE%D0%B2/' );
		chk( 'back to an upper-case address marks the term', same( w.active(), [ '%d0%bd%d0%be%d0%b2' ] ), w.active() );
		w.term( 'red' ).click();
		chk( 'and the next click keeps it', w.requested.at( -1 ) === '/blog/filter/%d0%bd%d0%be%d0%b2/red/', w.requested );
	}
}

console.log( JSON.stringify( { jsdom: !! JSDOM, checks: out } ) );
