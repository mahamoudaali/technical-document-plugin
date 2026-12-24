/**
 * End-to-end test of document import in a real browser against a real, EMPTY WordPress test site.
 *
 *   BASE=http://127.0.0.1:8080 ADMIN_PASS=… node tests/e2e/browser-pdf.cjs [--set set.json] [--out report.json]
 *
 * A first editions are imported and published, B newer editions join them, C older and duplicate files, D formatting,
 * E files and situations that must fail clearly, F accessibility and side effects. The default set is demo/files. A set file
 * is a list of { name, old, new, oldVersion, newVersion } with absolute paths; it lets private documents stay private.
 * The import screen does all work; nothing is prepared or converted beforehand.
 *
 * BROWSER chooses chromium (default), firefox or webkit as Playwright builds them, or the released firefox-release or safari
 * through webdriver.cjs (families only).
 */
const playwright = require( 'playwright' );
const fs = require( 'fs' ), path = require( 'path' ), os = require( 'os' ), crypto = require( 'crypto' );
const axe = require( 'axe-core' ).source;

const BASE = process.env.BASE || 'http://127.0.0.1:8080';
const USER = process.env.ADMIN_USER || 'admin', PASS = process.env.ADMIN_PASS || 'admin-pass-123';
const arg = ( name ) => ( process.argv.includes( name ) ? process.argv[ process.argv.indexOf( name ) + 1 ] : null );
const root = path.join( __dirname, '../..' );
const BROWSER = process.env.BROWSER || 'chromium', released = { 'firefox-release': 'firefox', safari: 'safari' }[ BROWSER ];
const fixture = ( name ) => path.join( root, 'tests/fixtures/pdf', name );
const demo = () => JSON.parse( fs.readFileSync( path.join( root, 'demo/content.json' ) ) ).documents.map( ( d ) => ( {
	name: d.id, oldVersion: d.old[ 0 ], newVersion: d.new[ 0 ], old: `${ root }/demo/files/${ d.id }-${ d.old[ 0 ] }.${ d.format }`, new: `${ root }/demo/files/${ d.id }-${ d.new[ 0 ] }.${ d.format }`,
} ) );
const set = arg( '--set' ) ? JSON.parse( fs.readFileSync( arg( '--set' ) ) ) : demo();
const sha = ( file ) => crypto.createHash( 'sha256' ).update( fs.readFileSync( file ) ).digest( 'hex' );

const report = { started: new Date().toISOString(), node: process.version, cpu: os.cpus()[ 0 ].model, cores: os.cpus().length, tests: [], documents: [] };
const problems = [], external = new Set();
function check( id, name, ok, detail = '' ) {
	report.tests.push( { id, name, ok: !! ok, detail: ok ? '' : detail } );
	console.log( `${ ok ? 'PASS' : 'FAIL' } ${ id } ${ name }${ ok ? '' : ' :: ' + JSON.stringify( detail ).slice( 0, 500 ) }` );
	return ok;
}

async function tab( context ) {
	const p = await context.newPage();
	p.setDefaultTimeout( 30000 );
	p.on( 'pageerror', ( e ) => problems.push( e.message ) );
	// WordPress itself asks gravatar.com and s.w.org for pictures in its admin screens. That is not part of an import.
	p.on( 'request', ( r ) => ! /^https:\/\/(secure\.gravatar\.com|s\.w\.org)\//.test( r.url() ) && /^https?:/.test( r.url() ) && ! r.url().startsWith( BASE ) && external.add( r.url() ) );
	p.on( 'dialog', ( d ) => d.accept() );
	return p;
}
const screen = async ( p ) => {
	const answer = await p.goto( `${ BASE }/wp-admin/edit.php?post_type=document&page=tdpub-import` );
	const state = await p.evaluate( () => ( window.TDPUB ? '' : `${ location.href } ${ document.readyState } ${ document.title } ${ document.body.innerText.slice( 0, 300 ) }` ) );
	if ( state ) {
		throw new Error( `the import screen did not load: ${ state }` );
	}
	return answer;
};

/** Import through the screen. */
async function submit( p, file, { before } = {} ) {
	await screen( p );
	await p.evaluate( () => {
		window.stages = [];
		window.longest = 0;
		new MutationObserver( () => window.stages.push( document.getElementById( 'tdp-status' ).textContent ) ).observe( document.getElementById( 'tdp-status' ), { childList: true } );
		new PerformanceObserver( ( l ) => l.getEntries().forEach( ( e ) => ( window.longest = Math.max( window.longest, e.duration ) ) ) ).observe( { entryTypes: [ 'longtask' ] } );
	} );
	if ( before ) {
		await before();
	}
	await p.setInputFiles( '#tdp-file', file );
	if ( await p.$( '#tdp-status.err' ) ) {
		return outcome( p ); // refused as soon as it was chosen
	}
	const t = Date.now();
	await p.click( '#tdp-go' );
	return outcome( p, t );
}
async function outcome( p, t = Date.now() ) {
	await p.waitForSelector( '#tdp-status.ok, #tdp-status.err', { timeout: 60000 } );
	return {
		ms: Date.now() - t, ok: !! ( await p.$( '#tdp-status.ok' ) ), text: ( await p.textContent( '#tdp-status' ) ).trim(),
		edit: await p.$eval( '#tdp-status a', ( a ) => a.href ).catch( () => null ),
		stages: await p.evaluate( () => [ ...new Set( window.stages.filter( ( s ) => s.endsWith( '…' ) ) ) ] ), blocked: await p.evaluate( () => Math.round( window.longest ) ),
	};
}
/** Documents and files that exist on the site; a refused import must change neither. */
const count = ( p ) => p.evaluate( async () => {
	const root = window.TDPUB.rest.replace( /tdpub\/v1\/?$/, '' ), join = root.includes( '?' ) ? '&' : '?';
	const total = async ( type ) => Number( ( await fetch( `${ root }wp/v2/${ type }${ join }status=any&per_page=1&_fields=id`.replace( type === 'media' ? 'status=any&' : '', '' ), { headers: { 'X-WP-Nonce': window.TDPUB.nonce } } ) ).headers.get( 'X-WP-Total' ) );
	return [ await total( 'document' ), await total( 'media' ) ].join( ' documents, ' ) + ' files';
} );

async function reviewAndPublish( p, edit, publish = true ) {
	await p.goto( edit );
	await p.waitForFunction( () => window.wp?.data?.select( 'core/block-editor' )?.getBlocks().length > 0 );
	const editor = await p.evaluate( () => {
		const flat = [], walk = ( list ) => list.forEach( ( b ) => { flat.push( b ); walk( b.innerBlocks ); } );
		walk( window.wp.data.select( 'core/block-editor' ).getBlocks() );
		return { status: window.wp.data.select( 'core/editor' ).getEditedPostAttribute( 'status' ), blocks: flat.length, invalid: flat.filter( ( b ) => ! b.isValid ).map( ( b ) => b.name ), foreign: flat.filter( ( b ) => ! /^core\/(paragraph|heading|list|list-item|table|image|quote|separator)$/.test( b.name ) ).map( ( b ) => b.name ), notes: document.getElementById( 'tdpub' ).innerText };
	} );
	if ( publish ) {
		await p.waitForSelector( '#tdp-publish', { state: 'attached' } );
		const reload = p.waitForEvent( 'load' );
		// Publication of a PDF import needs the confirmation of its headings; a Word import has no such box.
		editor.refused = await p.evaluate( () => {
			const box = document.getElementById( 'tdp-headings' );
			if ( ! box ) {
				return 'no such step';
			}
			document.getElementById( 'tdp-publish' ).click();
			box.checked = true;
			return document.getElementById( 'tdp-publish-status' ).textContent;
		} );
		// On its own: a driver may lose the return value of a call that opens the question "Publish?".
		await p.evaluate( () => document.getElementById( 'tdp-publish' ).click() );
		await reload.catch( () => {} );
	}
	return editor;
}
const postId = ( edit ) => new URL( edit ).searchParams.get( 'post' );

/** What a visitor sees, read without being signed in. */
async function visit( p, url ) {
	const answer = await p.goto( url );
	const page = await p.evaluate( async () => {
		const main = document.querySelector( '.tdpub' ), heads = [ ...main.querySelectorAll( '.wp-block-heading' ) ];
		const link = main.querySelector( 'a[download]' ), links = [ ...main.querySelectorAll( '.tdpub__toc a' ) ];
		// WordPress typesets " - " and straight quotes in the body only.
		const words = ( n ) => n.innerText.replace( /[–—]/g, '-' ).replace( /[«»“”‘’'"]/g, '"' ).replace( /\s+/g, ' ' ).trim();
		const hash = async ( u ) => [ ...new Uint8Array( await crypto.subtle.digest( 'SHA-256', await ( await fetch( u ) ).arrayBuffer() ) ) ].map( ( b ) => b.toString( 16 ).padStart( 2, '0' ) ).join( '' );
		return {
			canonical: document.querySelector( 'link[rel=canonical]' ).href, title: main.querySelector( 'h1' ).textContent.trim(), h1: main.querySelectorAll( 'h1' ).length, headings: heads.length, levels: heads.map( ( h ) => h.tagName ).join( ' ' ),
			toc: links.length, tocOrder: links.map( words ).join( '|' ) === heads.filter( ( h ) => /H[2-4]/.test( h.tagName ) ).map( words ).join( '|' ),
			broken: links.filter( ( a ) => ! document.getElementById( a.getAttribute( 'href' ).slice( 1 ) ) ).length,
			history: [ ...main.querySelectorAll( '.tdpub__side a' ) ].map( ( a ) => ( { text: a.textContent.trim(), url: a.href } ) ),
			sha: link ? await hash( link.href ) : '', frames: main.querySelectorAll( 'iframe,embed,object,script' ).length, tables: main.querySelectorAll( '.wp-block-table' ).length, lists: main.querySelectorAll( '.wp-block-list' ).length, lang: document.querySelector( '.tdpub[lang]' )?.lang || document.documentElement.lang,
		};
	} );
	return { status: answer.status(), url: p.url(), ...page };
}
async function a11y( p, scope ) {
	await p.evaluate( axe );
	const r = await p.evaluate( ( s ) => window.axe.run( s, { runOnly: [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ] } ), scope );
	return r.violations.map( ( v ) => ( { id: v.id, impact: v.impact, nodes: v.nodes.slice( 0, 3 ).map( ( n ) => n.html.slice( 0, 160 ) ) } ) );
}

async function family( admin, visitor, d ) {
	const p = await tab( admin ), v = await tab( visitor ), n = d.name, row = { name: n };
	report.documents.push( row );
	const one = async ( file, version ) => {
		const r = await submit( p, file );
		const e = r.edit && r.ok ? await reviewAndPublish( p, r.edit ) : null;
		check( 'H1', `${ n } ${ version }: publishing a PDF import without confirmed headings is refused; a Word import has no such step`, e && ( /\.pdf$/i.test( file ) ? /compare the headings/.test( e.refused ) : 'no such step' === e.refused ), e?.refused );
		check( `${ version === d.oldVersion ? 'A' : 'B' }1`, `${ n } ${ version }: draft created, opens in the editor without repair, only native blocks`, r.ok && e.status === 'draft' && ! e.invalid.length && ! e.foreign.length, { r, e } );
		return { file: path.basename( file ), version, ms: r.ms, mainThreadBlockedMs: r.blocked, stages: r.stages, blocks: e?.blocks, post: r.edit && postId( r.edit ) };
	};
	row.old = await one( d.old, d.oldVersion );
	const first = await visit( v, `${ BASE }/?p=${ row.old.post }` );
	check( 'A2', `${ n }: public page, one title, contents complete and working, original file unchanged`, first.status === 200 && first.h1 === 1 && ! first.broken && first.tocOrder && first.toc > 0 && first.sha === sha( d.old ) && ! first.frames, first );
	row.new = await one( d.new, d.newVersion );
	const second = await visit( v, first.canonical );
	check( 'B2', `${ n }: same address now shows ${ d.newVersion } with ${ d.oldVersion } in its history`, second.sha === sha( d.new ) && second.history.length === 1 && second.history[ 0 ].text.includes( d.oldVersion ), second );
	check( 'D1', `${ n }: title, contents and heading levels`, second.title === first.title && second.h1 === 1 && ! second.broken && second.tocOrder && second.levels.startsWith( 'H2' ), second );
	Object.assign( row, { url: decodeURI( second.url ), title: second.title, lang: second.lang, headings: [ first.headings, second.headings ], toc: [ first.toc, second.toc ], tables: second.tables, lists: second.lists } );
	const bad = await a11y( v, '.tdpub' );
	row.axe = bad;
	check( 'F1', `${ n }: no accessibility rule violated on the public page`, ! bad.length, bad );
	const old = second.history[ 0 ];
	if ( old ) {
		await v.goto( old.url );
		const got = await v.evaluate( async () => {
			const a = [ ...document.querySelectorAll( '.tdpub a' ) ].find( ( x ) => /\.(pdf|docx)(\?|$)/.test( x.href ) );
			return { sha: [ ...new Uint8Array( await crypto.subtle.digest( 'SHA-256', await ( await fetch( a.href ) ).arrayBuffer() ) ) ].map( ( b ) => b.toString( 16 ).padStart( 2, '0' ) ).join( '' ), back: [ ...document.querySelectorAll( '.tdpub a' ) ].map( ( x ) => x.href ) };
		} );
		check( 'B3', `${ n }: earlier edition has its own page, its own file and a link back`, got.sha === sha( d.old ) && got.back.includes( second.url ), got );
	}
	await p.close();
	await v.close();
}

/** Counts what exists on the whole site, so nothing else may run beside it. */
async function duplicates( admin ) {
	const p = await tab( admin );
	for ( const d of set ) {
		const before = await ( await screen( p ), count( p ) );
		const again = await submit( p, d.old ), after = await count( p );
		check( 'C1', `${ d.name }: the same file again is refused and changes nothing`, ! again.ok && /already imported|ήδη εισαχθεί/.test( again.text ) && before === after, { again, before, after } );
	}
	await p.close();
}

/** An edition that arrives after a newer one. */
async function lateEdition( admin, visitor ) {
	const p = await tab( admin ), v = await tab( visitor );
	const newer = await submit( p, fixture( 'guidelines_el_v2.pdf' ) );
	await reviewAndPublish( p, newer.edit );
	const a = await visit( v, `${ BASE }/?p=${ postId( newer.edit ) }` );
	const older = await submit( p, fixture( 'guidelines_el.pdf' ) );
	const e = await reviewAndPublish( p, older.edit );
	const b = await visit( v, a.canonical );
	check( 'C2', 'an older edition: the editor is told, the current page stays, the edition joins the history', /older edition|παλαιότερη έκδοση/.test( e.notes ) && b.sha === a.sha && b.history.length === 1, { notes: e.notes.slice( 0, 200 ), b } );
	await p.close();
	await v.close();
}

async function refusals( admin, tmp ) {
	const p = await tab( admin );
	const make = ( name, data ) => ( fs.writeFileSync( path.join( tmp, name ), data ), path.join( tmp, name ) );
	await screen( p );
	const before = await count( p );
	const cases = [
		[ 'an empty file', make( 'empty.pdf', '' ), /empty/ ],
		[ 'a file of another type', make( 'notes.txt', 'text' ), /Choose a Word/ ],
		[ 'text renamed to PDF', fixture( 'not_a_pdf.pdf' ), /not a PDF|must match/ ],
		[ 'a damaged PDF', fixture( 'truncated.pdf' ), /damaged/ ],
		[ 'a PDF with a password', fixture( 'encrypted.pdf' ), /password/ ],
		[ 'a scanned PDF', fixture( 'scanned_el.pdf' ), /probably a scan/ ],
		[ 'a PDF with scripts', fixture( 'javascript.pdf' ), /scripts/ ],
		[ 'a PDF with too many pages', fixture( 'guidelines_en.pdf' ), /more pages/, () => p.evaluate( () => { window.TDPUB.pdf.limits.pages = 2; } ) ],
		[ 'a PDF with too much text', fixture( 'guidelines_en.pdf' ), /more text/, () => p.evaluate( () => { window.TDPUB.pdf.limits.chars = 100; } ) ],
		[ 'a file over the size limit', fixture( 'guidelines_en.pdf' ), /larger/, () => p.evaluate( () => { window.TDPUB.maxBytes = 1000; } ) ],
		[ 'a browser without the needed features', fixture( 'guidelines_en.pdf' ), /too old/, () => p.evaluate( () => { delete window.WebAssembly; } ) ],
		[ 'a missing converter file', fixture( 'guidelines_en.pdf' ), /did not start/, () => p.route( /converter\.worker\.js/, ( r ) => r.fulfill( { status: 404, body: '' } ) ) ],
	];
	for ( const [ name, file, words, prepare ] of cases ) {
		const r = await submit( p, file, { before: prepare } );
		await p.unroute( /converter\.worker\.js/ );
		const left = await count( p );
		check( 'E1', `${ name }: plain message, nothing left behind`, ! r.ok && words.test( r.text ) && left === before && ! /\/(var|tmp|home)\/|Stack|Exception/.test( r.text ), { text: r.text, before, left } );
	}
	// The connection drops when the result is sent; then the editor tries again.
	const cut = ( r ) => r.abort();
	let r = await submit( p, fixture( 'guidelines_en_notoc_nohf.pdf' ), { before: () => p.route( /\/result/, cut ) } );
	const kept = ! r.ok && await p.isVisible( '#tdp-retry' );
	await p.unroute( /\/result/, cut );
	await p.click( '#tdp-retry' );
	await p.waitForSelector( '#tdp-status:not(.err)' );
	r = await outcome( p );
	check( 'E2', 'a lost connection, then "Try again", gives one draft', kept && r.ok, { kept, r } );
	// Cancel while the worker is still loading.
	const total = await ( await screen( p ), count( p ) );
	await p.route( /converter\.worker\.js/, async ( route ) => { await new Promise( ( ok ) => setTimeout( ok, 4000 ) ); await route.continue().catch( () => {} ); } );
	await p.setInputFiles( '#tdp-file', fixture( 'guidelines_en_long.pdf' ) );
	await p.evaluate( () => { window.stages = []; window.longest = 0; } );
	await p.click( '#tdp-go' );
	await p.click( '#tdp-cancel' );
	r = await outcome( p );
	check( 'E3', 'cancel stops at once and leaves nothing', ! r.ok && /cancelled/.test( r.text ) && r.ms < 3000 && total === await count( p ), { r, total } );
	await p.unroute( /converter\.worker\.js/ );
	await screen( p );
	const bad = await a11y( p, '.tdpub-admin' );
	check( 'F2', 'no accessibility rule violated on the import screen', ! bad.length, bad );
	await p.close();
}

( async () => {
	const browser = released ? await require( './webdriver.cjs' ).launch( released ) : await playwright[ BROWSER ].launch( process.env.CHROMIUM_PATH ? { executablePath: process.env.CHROMIUM_PATH } : {} );
	report.browser = `${ BROWSER } ${ browser.version() }`;
	console.log( report.browser );
	const admin = await browser.newContext( { viewport: { width: 1360, height: 900 } } ), visitor = await browser.newContext( { viewport: { width: 1360, height: 900 } } );
	const p = await tab( admin );
	await p.goto( `${ BASE }/wp-login.php` );
	await p.waitForFunction( () => document.activeElement?.id === 'user_login' ); // WordPress moves the focus there a moment after loading
	await p.fill( '#user_login', USER );
	await p.fill( '#user_pass', PASS );
	await p.click( '#wp-submit' );
	await p.waitForURL( /wp-admin/ ).catch( async ( e ) => {
		throw new Error( `not signed in: ${ await p.evaluate( () => `${ location.href } ${ document.readyState } ${ document.body.innerText.slice( 0, 300 ) }` ) } :: ${ e.message }` );
	} );
	const tmp = fs.mkdtempSync( path.join( os.tmpdir(), 'tdpub-e2e-' ) );
	const guard = ( id, job ) => job.catch( ( e ) => check( id, 'finished', false, e.message ) );
	const queue = [ ...set ], line = async () => {
		for ( let d; ( d = queue.shift() ); ) {
			await guard( d.name, family( admin, visitor, d ) );
		}
	};
	if ( ! process.argv.includes( '--only-refusals' ) ) {
		await Promise.all( released ? [ line() ] : [ line(), line(), line() ] ); // families do not depend on each other
		await guard( 'C1', duplicates( admin ) );
	}
	if ( ! released && ! process.argv.includes( '--only-families' ) ) {
		await guard( 'C2', lateEdition( admin, visitor ) );
		await guard( 'E', refusals( admin, tmp ) ); // counts what exists, so nothing else may run beside it
	}
	const v = await tab( visitor );
	const assets = [];
	v.on( 'request', ( r ) => /assets\/pdf|assets\/js\/admin/.test( r.url() ) && assets.push( r.url() ) );
	await v.goto( BASE + '/' );
	await v.close();
	check( 'F3', 'public pages load no part of the converter', ! assets.length, assets );
	check( 'F4', 'no request left the site', ! external.size, [ ...external ].slice( 0, 5 ) );
	check( 'F5', 'no unhandled script error', ! problems.length, problems.slice( 0, 5 ) );
	fs.rmSync( tmp, { recursive: true } );
	const failed = report.tests.filter( ( t ) => ! t.ok ).length;
	console.log( `RESULT pass=${ report.tests.length - failed } fail=${ failed }` );
	if ( arg( '--out' ) ) {
		fs.writeFileSync( arg( '--out' ), JSON.stringify( report, null, 1 ) );
	}
	await browser.close();
	process.exit( failed ? 1 : 0 );
} )();
