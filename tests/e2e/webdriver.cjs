/**
 * Lets browser-pdf.cjs drive a released browser (Firefox, Safari) through the W3C WebDriver protocol. Playwright brings its own
 * builds of Firefox and WebKit; the browsers people use are tested here. Only the calls that the test makes are implemented.
 *
 * One session with several windows, because Safari allows one session only. A visitor page is therefore opened in the signed-in
 * browser, and its status is asked for again without cookies. Requests cannot be intercepted, so only the families run.
 *
 * Safari 27.2 cannot read a file that safaridriver chose: even on an empty page it reports NotReadableError and sends an empty
 * request. For Safari the page therefore builds the same file from its bytes. The file dialog of macOS stays untested.
 * Safari also answers "no" to every question of a page while it is driven, so confirm() is answered in the page.
 */
const { spawn } = require( 'child_process' );
const fs = require( 'fs' ), path = require( 'path' );
const pause = ( ms ) => new Promise( ( ok ) => setTimeout( ok, ms ) );
const ELEMENT = 'element-6066-11e4-a52e-4f735466cecf';

exports.launch = async ( name ) => {
	const port = 4444 + ( process.pid % 1000 ), safari = 'safari' === name;
	const driver = spawn( process.env.WEBDRIVER || ( safari ? 'safaridriver' : 'geckodriver' ), safari ? [ '-p', String( port ) ] : [ '--port', String( port ) ], { stdio: 'ignore' } );
	let failed;
	driver.on( 'error', ( e ) => ( failed = e ) );
	const call = async ( method, route, body ) => {
		const r = await fetch( `http://127.0.0.1:${ port }${ route }`, { method, headers: { 'Content-Type': 'application/json' }, body: 'POST' === method ? JSON.stringify( body || {} ) : undefined } );
		const { value } = await r.json();
		if ( ! r.ok ) {
			throw new Error( `${ value.error }: ${ value.message }`.slice( 0, 400 ) );
		}
		return value;
	};
	for ( let i = 0; i < 50; i++ ) {
		if ( failed ) {
			throw failed;
		}
		if ( await call( 'GET', '/status' ).catch( () => null ) ) {
			break;
		}
		await pause( 200 );
	}
	const firefox = { args: [ '-headless' ], ...( process.env.FIREFOX_PATH && { binary: process.env.FIREFOX_PATH } ) };
	const session = await call( 'POST', '/session', { capabilities: { alwaysMatch: { browserName: name, ...( safari ? {} : { 'moz:firefoxOptions': firefox, unhandledPromptBehavior: 'accept' } ) } } } );
	const at = `/session/${ session.sessionId }`;
	await call( 'POST', `${ at }/timeouts`, { script: 60000, pageLoad: 60000 } );

	// Windows share one session, so each step first selects its window and steps never overlap.
	let queue = Promise.resolve(), selected = null, first = await call( 'GET', `${ at }/window` );
	const step = ( handle, work ) => ( queue = queue.catch( () => {} ).then( async () => {
		if ( selected !== handle ) {
			await call( 'POST', `${ at }/window`, { handle } );
			selected = handle;
		}
		return work();
	} ) );

	const newPage = async () => {
		const handle = first || ( await step( selected, () => call( 'POST', `${ at }/window/new`, { type: 'tab' } ) ) ).handle;
		first = null;
		const seen = { request: [], pageerror: [] };
		const script = async ( code, args ) => {
			const r = await call( 'POST', `${ at }/execute/async`, { script: `const done = arguments[ arguments.length - 1 ]; Promise.resolve().then( () => ( ${ code } )( ...arguments[ 0 ] ) ).then( ( v ) => done( { v } ), ( e ) => done( { e: String( e ) } ) );`, args: [ args ] } );
			if ( r?.e ) {
				throw new Error( r.e );
			}
			return r?.v;
		};
		/** Report what the page loaded and which errors it raised since it was opened. */
		const collect = async () => {
			const got = await script( '() => [ performance.getEntriesByType( "resource" ).map( ( e ) => e.name ), window.tdpErrors || [] ]', [] ).catch( () => [ [], [] ] );
			got[ 0 ].forEach( ( url ) => seen.request.forEach( ( f ) => f( { url: () => url } ) ) );
			got[ 1 ].forEach( ( message ) => seen.pageerror.forEach( ( f ) => f( { message } ) ) );
		};
		const listen = () => script( '() => { performance.setResourceTimingBufferSize( 5000 ); window.tdpErrors = []; addEventListener( "error", ( e ) => e.message && window.tdpErrors.push( e.message ) ); addEventListener( "unhandledrejection", ( e ) => window.tdpErrors.push( String( e.reason ) ) ); }', [] ).then( () => safari && script( '() => { window.confirm = () => true; }', [] ) );
		const page = {
			setDefaultTimeout() {},
			on: ( event, f ) => seen[ event ]?.push( f ),
			evaluate: ( f, arg ) => step( handle, () => ( 'string' === typeof f ? script( '( s ) => { ( 0, eval )( s ); }', [ f ] ) : script( f.toString(), [ arg ] ) ) ),
			goto: ( url ) => step( handle, async () => {
				await collect();
				await call( 'POST', `${ at }/url`, { url } );
				// safaridriver can answer while the page is still arriving.
				for ( const end = Date.now() + 30000; Date.now() < end && ! ( await script( '() => "complete" === document.readyState', [] ).catch( () => false ) ); ) {
					await pause( 100 );
				}
				await listen();
				const status = await script( 'async () => ( await fetch( location.href, { credentials: "omit" } ) ).status', [] );
				return { status: () => status };
			} ),
			url: () => page.address,
			where: () => page.evaluate( () => JSON.stringify( [ location.href, document.readyState, document.title, typeof window.TDPUB, document.getElementById( 'tdp-status' )?.outerHTML, document.body?.innerText.slice( 0, 300 ), window.tdpErrors ] ) ).catch( ( e ) => e.message ),
			async until( f, arg, timeout = 30000 ) {
				for ( const end = Date.now() + timeout; ; await pause( 100 ) ) {
					if ( await page.evaluate( f, arg ).catch( () => false ) ) {
						return true;
					}
					if ( Date.now() > end ) {
						throw new Error( `timeout: ${ JSON.stringify( arg ) || f } on ${ await page.where() }` );
					}
				}
			},
			$: async ( s ) => ( await page.evaluate( ( q ) => !! document.querySelector( q ), s ) ) || null,
			$eval: ( s, f ) => step( handle, () => script( `( q ) => ( ${ f } )( document.querySelector( q ) )`, [ s ] ) ),
			textContent: ( s ) => page.evaluate( ( q ) => document.querySelector( q ).textContent, s ),
			waitForSelector: ( s, { timeout } = {} ) => page.until( ( q ) => !! document.querySelector( q ), s, timeout ),
			waitForFunction: ( f ) => page.until( f ),
			waitForURL: ( pattern ) => page.until( ( q ) => location.href.includes( q ) && 'complete' === document.readyState, pattern.source ),
			async waitForEvent() { // 'load': the page that is open now goes away and the next one is ready
				await page.evaluate( () => { window.tdpLeaving = true; } );
				await page.until( () => ! window.tdpLeaving && 'complete' === document.readyState );
				await step( handle, listen );
			},
			element: async ( s ) => ( await call( 'POST', `${ at }/element`, { using: 'css selector', value: s } ) )[ ELEMENT ],
			click: ( s ) => step( handle, async () => call( 'POST', `${ at }/element/${ await page.element( s ) }/click` ) ),
			fill: ( s, text ) => step( handle, async () => {
				const e = await page.element( s );
				await call( 'POST', `${ at }/element/${ e }/clear` );
				await call( 'POST', `${ at }/element/${ e }/value`, { text } );
			} ),
			setInputFiles: ( s, file ) => step( handle, async () => safari ? script( `( q, name, type, data ) => {
				const input = document.querySelector( q ), list = new DataTransfer();
				list.items.add( new File( [ Uint8Array.from( atob( data ), ( c ) => c.charCodeAt( 0 ) ) ], name, { type } ) );
				input.files = list.files;
				input.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}`, [ s, path.basename( file ), file.endsWith( '.pdf' ) ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', fs.readFileSync( file, 'base64' ) ] ) : call( 'POST', `${ at }/element/${ await page.element( s ) }/value`, { text: file } ) ),
			close: () => step( handle, collect ), // the window stays; closing the session closes all
		};
		const open = page.goto;
		page.goto = async ( url ) => {
			const r = await open( url );
			page.address = await page.evaluate( () => location.href );
			return r;
		};
		return page;
	};
	return {
		version: () => session.capabilities.browserVersion,
		newContext: async () => ( { newPage } ),
		close: async () => { await call( 'DELETE', at ).catch( () => {} ); driver.kill(); },
	};
};
