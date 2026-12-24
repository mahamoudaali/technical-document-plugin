/**
 * Takes the screenshots of the editor guides from a running test site, with invented documents only.
 *
 *   BASE=http://127.0.0.1:8080 node docs/guides/source/capture.cjs en|el
 *
 * The site must be empty and have the users editor_en and editor_el (role Editor with the import and publish rights,
 * password in EDITOR_PASS). Numbers and frames are drawn on top of the page just before the picture is taken; the page
 * itself is not changed. Administration bar, account name and WordPress logo are left out of the frame.
 */
const { chromium } = require( 'playwright' );
const fs = require( 'fs' ), path = require( 'path' );
const lang = process.argv[ 2 ], el = lang === 'el', BASE = process.env.BASE;
const root = path.join( __dirname, '../../..' ), out = path.join( __dirname, '../images', lang );
const demo = ( f ) => path.join( root, 'demo/files', f );
const pdf = el ? [ demo( 'bicycle-2.0.pdf' ), demo( 'bicycle-2.1.pdf' ) ] : [ demo( 'rooms-1.0.pdf' ), demo( 'rooms-1.1.pdf' ) ];
const renamed = path.join( __dirname, 'files', el ? 'bicycle-3.0.pdf' : 'rooms-2.0.pdf' ), word = demo( el ? 'garden-1.0.docx' : 'lending-1.0.docx' );
fs.mkdirSync( out, { recursive: true } );

( async () => {
	const browser = await chromium.launch( { channel: 'chromium', args: [ `--lang=${ el ? 'el-GR' : 'en-GB' }` ], env: { ...process.env, LANGUAGE: el ? 'el' : 'en_GB' } } );
	const context = await browser.newContext( { viewport: { width: 1180, height: 1500 }, deviceScaleFactor: 2, locale: el ? 'el-GR' : 'en-GB' } );
	const p = await context.newPage();
	p.setDefaultTimeout( 30000 );
	p.on( 'dialog', ( d ) => ( console.log( 'dialog:', d.message() ), d.accept() ) );
	const visitor = await ( await browser.newContext( { viewport: { width: 1180, height: 1500 }, deviceScaleFactor: 2 } ) ).newPage();

	/** marks: locators, numbered in order. frame: locators the picture must contain, or a box. */
	async function shot( name, frame, marks = [], { page = p, pad = 28, height } = {} ) {
		await page.waitForTimeout( 400 );
		const boxes = [];
		for ( const m of marks ) {
			const b = await m.first().boundingBox();
			if ( ! b ) {
				throw new Error( `${ name }: mark ${ boxes.length + 1 } is not visible` );
			}
			boxes.push( b );
		}
		let clip = frame;
		if ( Array.isArray( frame ) ) {
			const f = [];
			for ( const l of frame ) {
				f.push( await l.first().boundingBox() );
			}
			const x = Math.min( ...f.map( ( b ) => b.x ) ), y = Math.min( ...f.map( ( b ) => b.y ) );
			clip = { x: x - pad, y: y - pad, width: Math.max( ...f.map( ( b ) => b.x + b.width ) ) - x + 2 * pad, height: Math.max( ...f.map( ( b ) => b.y + b.height ) ) - y + 2 * pad };
		}
		clip.x = Math.max( 0, clip.x ); const top = page === p ? 33 : 0; // below the administration bar
		clip.height -= Math.max( 0, top - clip.y ); clip.y = Math.max( top, clip.y );
		const view = page.viewportSize();
		clip.width = Math.min( clip.width, view.width - clip.x ); clip.height = Math.min( height || clip.height, view.height - clip.y );
		await page.evaluate( ( { list, c } ) => {
			const layer = document.body.appendChild( document.createElement( 'div' ) );
			layer.id = 'guide-marks';
			list.forEach( ( b, i ) => {
				const box = layer.appendChild( document.createElement( 'div' ) ), dot = layer.appendChild( document.createElement( 'div' ) );
				box.style.cssText = `position:fixed;z-index:9999998;left:${ b.x - 4 }px;top:${ b.y - 4 }px;width:${ b.width + 8 }px;height:${ b.height + 8 }px;border:2.5px solid #b3261e;border-radius:5px;box-sizing:border-box;pointer-events:none`;
				const left = Math.max( c.x + 1, b.x - 24 ), top = Math.max( c.y + 1, b.y - 22 );
				dot.style.cssText = `position:fixed;z-index:9999999;left:${ left }px;top:${ top }px;width:26px;height:26px;border-radius:50%;background:#b3261e;color:#fff;font:bold 15px/26px sans-serif;text-align:center;box-shadow:0 0 0 2px #fff;pointer-events:none`;
				dot.textContent = i + 1;
			} );
		}, { list: boxes, c: clip } );
		await page.screenshot( { path: path.join( out, name + '.png' ), clip } );
		await page.evaluate( () => document.getElementById( 'guide-marks' ).remove() );
		console.log( 'ok', name );
	}
	const q = ( s ) => p.locator( s );
	const list = () => p.goto( `${ BASE }/wp-admin/edit.php?post_type=document` );
	const form = () => p.goto( `${ BASE }/wp-admin/edit.php?post_type=document&page=tdpub-import` );
	async function send( file ) {
		await p.setInputFiles( '#tdp-file', file );
		await p.click( '#tdp-go' );
		await p.waitForSelector( '#tdp-status.ok, #tdp-status.err' );
	}
	async function openDraft( url ) {
		await p.goto( url );
		await p.waitForFunction( () => window.wp?.data?.select( 'core/block-editor' )?.getBlocks().length > 0 );
		await p.evaluate( () => {
			window.wp.data.dispatch( 'core/preferences' ).set( 'core/edit-post', 'welcomeGuide', false );
			window.wp.data.dispatch( 'core/preferences' ).set( 'core/edit-post', 'fullscreenMode', true );
		} );
		await p.waitForTimeout( 1500 );
		if ( await toggle().count() && ( await toggle().first().getAttribute( 'aria-expanded' ) ) === 'true' ) { // WordPress remembers an open pane
			await toggle().first().evaluate( ( b ) => b.click() );
			await p.waitForTimeout( 500 );
		}
	}
	const toggle = () => q( '.edit-post-meta-boxes-main__presenter button[aria-expanded]' );
	async function openBox() {
		if ( await toggle().count() && ( await toggle().first().getAttribute( 'aria-expanded' ) ) === 'false' ) {
			await toggle().first().evaluate( ( b ) => b.click() );
		}
		await p.waitForTimeout( 700 );
	}
	async function publish() {
		await openBox();
		const reload = p.waitForEvent( 'load' );
		if ( await q( '#tdp-headings' ).count() ) {
			await q( '#tdp-headings' ).check();
		}
		await q( '#tdp-publish' ).click();
		await reload;
		await p.waitForFunction( () => window.wp?.data?.select( 'core/block-editor' )?.getBlocks().length > 0 );
	}

	await p.goto( BASE + '/wp-login.php' );
	await p.fill( '#user_login', 'editor_' + lang );
	await p.fill( '#user_pass', process.env.EDITOR_PASS || 'local-test-only' );
	await p.click( '#wp-submit' );
	await p.waitForURL( /wp-admin/ );

	await form();
	const menu = q( '#menu-posts-document' ), item = menu.locator( 'a[href*="tdpub-import"]' );
	await shot( '01-menu', [ menu ], [ menu.locator( 'a.menu-top' ), item ], { pad: 30 } );
	await p.setInputFiles( '#tdp-file', pdf[ 0 ] );
	await shot( '02-import', [ q( '.tdpub-admin h1' ), q( '#tdp-go' ), q( '#tdpub-import .description' ) ], [ q( '#tdp-drop' ), q( '#tdp-file' ), q( '#tdp-lang' ), q( '#tdp-fam' ), q( '#tdp-category' ), q( '#tdp-classification' ), q( '#tdp-go' ) ], { pad: 30 } );
	await p.selectOption( '#tdp-category', { label: el ? 'Οδηγοί' : 'Guides' } );
	await p.selectOption( '#tdp-classification', { label: el ? 'Δημόσιο' : 'Public' } );
	await p.click( '#tdp-go' );
	await p.waitForSelector( '#tdp-status.ok' );
	await shot( '03-ready', [ q( '#tdp-go' ), q( '#tdp-status' ) ], [ q( '#tdp-status' ), q( '#tdp-status a' ).first(), q( '#tdp-status a' ).nth( 1 ) ], { pad: 30 } );
	const edit = await q( '#tdp-status a' ).first().getAttribute( 'href' ), preview = await q( '#tdp-status a' ).nth( 1 ).getAttribute( 'href' );

	await openDraft( edit );
	const canvas = p.frameLocator( 'iframe[name="editor-canvas"]' ), framed = await q( 'iframe[name="editor-canvas"]' ).count(), inside = ( s ) => ( framed ? canvas.locator( s ) : q( s ) );
	console.log( 'canvas in frame:', framed, 'meta toggle:', await toggle().count() );
	const save = q( '.editor-post-save-draft' );
	await p.setViewportSize( { width: 1180, height: 820 } );
	await shot( '04-editor', { x: 0, y: 33, width: 1180, height: 755 }, [ inside( '.editor-post-title' ), save, q( '.editor-document-tools__document-overview-toggle' ), toggle() ] );
	const tall = () => p.setViewportSize( { width: 1180, height: 2600 } ), normal = () => p.setViewportSize( { width: 1180, height: 820 } );

	// Headings: the toolbar of one heading, then the outline of the whole document.
	const heading = inside( '.wp-block-heading' ).nth( 2 );
	await heading.click();
	await p.waitForTimeout( 500 );
	const levels = q( '.block-editor-block-inspector fieldset, .block-editor-block-inspector [role="group"], .block-editor-block-inspector [role="radiogroup"]' ).filter( { has: p.locator( 'button[aria-label$="6"]' ) } ).last();
	const around = await heading.boundingBox();
	await shot( '05-heading', { x: 60, y: 97, width: 1120, height: Math.min( 640, around.y ) }, [ heading, q( '.editor-sidebar__panel-tabs [role="tab"]' ).nth( 1 ), levels ] );
	await q( '.editor-document-tools__document-overview-toggle' ).click();
	await q( '.editor-list-view-sidebar [role="tab"]' ).nth( 1 ).click();
	await p.waitForTimeout( 500 );
	await shot( '06-outline', { x: 0, y: 96, width: 860, height: 470 }, [ q( '.editor-list-view-sidebar [role="tab"]' ).nth( 1 ), q( '.document-outline' ) ] );
	await q( '.editor-document-tools__document-overview-toggle' ).click();

	// Document details and conversion review.
	await tall();
	await openBox();
	await p.fill( 'input[name=tdpub_pub_date]', el ? '2025-03-03' : '2025-02-12' );
	await p.fill( 'input[name=tdpub_comments]', el ? 'Πρώτη δημοσίευση' : 'First publication' );
	const field = ( n ) => q( `#tdpub [name=${ n }]` );
	await shot( '07-details', [ q( '#tdpub .postbox-header' ), q( '#tdp-publish' ), field( 'tdpub_comments' ) ], [ q( '#tdpub .tdpub-admin > p' ).first(), field( 'tdpub_version' ), field( 'tdpub_pub_date' ), field( 'tdpub_comments' ), field( 'tdpub_description' ), q( '#tdpub code' ).locator( 'xpath=..' ).locator( 'a' ), q( '#tdp-headings' ).locator( 'xpath=..' ), q( '#tdp-publish' ) ], { pad: 30 } );
	const review = q( '#tdpub h3' );
	await shot( '08-review', [ review.first(), q( '#tdpub .tdp-flags, #tdpub details[open]' ).last(), q( '#tdpub details[open]' ).last() ], [ review.first().locator( 'xpath=following-sibling::p[1]' ), q( '#tdpub details[open] table' ), ...( await q( '#tdpub .tdp-flags' ).count() ? [ q( '#tdpub .tdp-flags' ) ] : [] ) ], { pad: 30 } );
	await normal();
	await save.click();
	await p.waitForFunction( () => ! window.wp.data.select( 'core/edit-post' ).isSavingMetaBoxes() && ! window.wp.data.select( 'core/editor' ).isSavingPost() );
	await p.waitForTimeout( 1200 );

	const reader = await context.newPage();
	await reader.setViewportSize( { width: 1180, height: 1500 } );
	const hide = '#wpadminbar{display:none!important}html{margin-top:0!important}';
	const main = ( pg, s ) => pg.locator( '.tdpub ' + s );
	await reader.goto( preview );
	await reader.addStyleTag( { content: hide } );
	await shot( '09-preview', [ main( reader, 'h1' ), main( reader, '.tdpub__toc' ), main( reader, '.tdpub__side' ) ], [ main( reader, 'h1' ), main( reader, '.tdpub__pubtable' ), main( reader, '.tdpub__toc' ) ], { page: reader, pad: 30 } );

	await tall();
	await publish();
	const first = await p.evaluate( () => window.wp.data.select( 'core/editor' ).getPermalink() );
	await visitor.goto( first );
	const canonical = await visitor.locator( 'link[rel=canonical]' ).getAttribute( 'href' );
	await shot( '10-published', [ main( visitor, 'h1' ), main( visitor, '.tdpub__side' ), main( visitor, '.tdpub__toc' ) ], [ main( visitor, 'h1' ), main( visitor, '.tdpub__meta' ), main( visitor, '.tdpub__toc' ), main( visitor, '.tdpub__side' ) ], { page: visitor, pad: 30 } );
	await visitor.locator( '.tdpub__download' ).scrollIntoViewIfNeeded();
	await shot( '11-download', [ main( visitor, '.tdpub__download' ), main( visitor, '.tdpub__body > *:last-child' ), main( visitor, '.tdpub__body' ).locator( '> *' ).nth( -3 ) ], [ main( visitor, '.tdpub__download a' ) ], { page: visitor, pad: 30 } );

	// A revised edition.
	await p.setViewportSize( { width: 1180, height: 1500 } );
	await list();
	await p.addStyleTag( { content: '#wpadminbar{display:none}' } );
	const row = q( '#the-list tr' ).first();
	await row.hover();
	await shot( '12-list', [ q( '.wp-heading-inline' ), row, q( 'table.wp-list-table thead' ) ], [ row.locator( '.row-title' ), row.locator( '.tdpub_update a' ) ], { pad: 30 } );
	await row.locator( '.tdpub_update a' ).click();
	await p.waitForSelector( '#tdp-file' );
	await p.setInputFiles( '#tdp-file', pdf[ 1 ] );
	await shot( '13-new-version', [ q( '#wpbody-content h2' ).first(), q( '#tdp-fam' ), q( '#tdpub-import .description' ), q( '#tdp-drop' ) ], [ q( '#wpbody-content h2' ).first(), q( '#tdp-drop' ), q( '#tdp-fam' ) ], { pad: 30 } );
	await p.selectOption( '#tdp-category', { label: el ? 'Οδηγοί' : 'Guides' } );
	await p.selectOption( '#tdp-classification', { label: el ? 'Δημόσιο' : 'Public' } );
	await p.click( '#tdp-go' );
	await p.waitForSelector( '#tdp-status.ok' );
	await openDraft( await q( '#tdp-status a' ).first().getAttribute( 'href' ) );
	await tall();
	await openBox();
	const para = q( '#tdpub .tdpub-admin > p' );
	await shot( '14-association', [ q( '#tdpub .postbox-header' ), para.nth( 3 ), field( 'tdpub_version' ), field( 'tdpub_pub_date' ) ], [ para.nth( 1 ), para.nth( 2 ), field( 'tdpub_version' ) ], { pad: 30 } );
	await p.fill( 'input[name=tdpub_pub_date]', el ? '2025-10-20' : '2025-11-05' );
	await p.fill( 'input[name=tdpub_comments]', el ? 'Προστέθηκε η ενότητα 4' : 'Section 4 added' );
	await save.click();
	await p.waitForFunction( () => ! window.wp.data.select( 'core/edit-post' ).isSavingMetaBoxes() && ! window.wp.data.select( 'core/editor' ).isSavingPost() );
	await p.waitForTimeout( 1200 );
	await publish();
	await visitor.goto( canonical );
	await shot( '15-history', [ main( visitor, 'h1' ), main( visitor, '.tdpub__side' ), main( visitor, '.tdpub__pubtable' ) ], [ main( visitor, '.tdpub__pubtable' ), main( visitor, '.tdpub__side' ) ], { page: visitor, pad: 30 } );
	await visitor.locator( '.tdpub__side a' ).first().click();
	await visitor.waitForSelector( '.tdpub-superseded' );
	await shot( '16-previous', [ visitor.locator( '.tdpub-archive' ) ], [ visitor.locator( '.tdpub-superseded a' ), visitor.locator( '.tdpub-attachment' ) ], { page: visitor, pad: 30 } );

	// An edition with another title: the plugin asks instead of guessing.
	await p.setViewportSize( { width: 1180, height: 1500 } );
	await form();
	await send( renamed );
	await openDraft( await q( '#tdp-status a' ).first().getAttribute( 'href' ) );
	await tall();
	await openBox();
	await shot( '17-choose', [ q( '#tdpub .postbox-header' ), q( '[name=tdpub_attach]' ).locator( 'xpath=../..' ) ], [ q( '[name=tdpub_attach]' ) ], { pad: 30 } );
	await shot( '18-notes', [ q( '#tdpub .tdp-flags' ), review.first() ], [ q( '#tdpub .tdp-flags li' ).first() ], { pad: 30 } );

	// The same file again.
	await p.setViewportSize( { width: 1180, height: 1500 } );
	await form();
	await send( pdf[ 0 ] );
	await shot( '19-refused', [ q( '#tdp-go' ), q( '#tdp-status' ), q( '#tdp-retry' ) ], [ q( '#tdp-status' ) ], { pad: 30 } );
	await form();
	await p.setInputFiles( '#tdp-file', word );
	await shot( '20-word', [ q( '#tdp-drop' ) ], [ q( '#tdp-picked' ) ], { pad: 30 } );
	await browser.close();
} )().catch( ( e ) => { console.error( e ); process.exit( 1 ); } );
