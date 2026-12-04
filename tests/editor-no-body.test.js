/**
 * A type registered without 'editor' support has no body: the editor draws
 * its field panels where the body would be, and no fields door sits on the
 * rail. ACF tabs and accordions head sections, a row of links jumps to them,
 * and a section whose fields are all hidden by conditions goes too, link
 * and all. Saves never send `content`, and no request asks for the
 * autosaves route core leaves out for such a type. A page whose editor a
 * theme removed opens the same way, though core still sends its content,
 * and its stored body survives a save. A post keeps its body.
 * With a second fields panel above ACF's, holding a toggle of the same name
 * as the controller of ACF's Extras tab, each panel's conditions read their
 * own panel. The mu-fixture option minn_test_nobody_type arms a minn_nobody
 * type with that ACF group ('two' adds the second panel).
 */
const { BASE, launch, login, reporter, onExit } = require( './helpers' );

( async () => {
	const { browser, page, errors } = await launch();
	const t = reporter( 'editor-no-body' );
	await login( page );
	await page.goto( `${ BASE }/minn-admin/overview`, { waitUntil: 'domcontentloaded' } );
	await page.waitForSelector( '.minn-scroll', { timeout: 15000 } );

	const rest = ( path, method = 'GET', body = null ) => page.evaluate( async ( [ p, m, b ] ) => {
		const r = await fetch( window.MINN.restUrl + p, {
			method: m,
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': window.MINN.nonce },
			credentials: 'same-origin',
			body: b ? JSON.stringify( b ) : undefined,
		} );
		return { status: r.status, body: await r.json().catch( () => null ) };
	}, [ path, method, body ] );

	// Write-then-verify with retries: a settings write can race the app's boot requests.
	const setOpt = async ( v ) => {
		for ( let attempt = 1; attempt <= 5; attempt++ ) {
			await rest( 'wp/v2/settings', 'POST', { minn_test_nobody_type: v } );
			const r = await rest( 'wp/v2/settings?_cb=' + Math.random() );
			if ( r.body && r.body.minn_test_nobody_type === v ) return true;
			await page.waitForTimeout( 800 );
		}
		return false;
	};

	const made = { item: 0, page: 0 };
	const cleanup = async () => {
		if ( made.item ) await rest( `wp/v2/minn-nobody/${ made.item }?force=true`, 'DELETE' ).catch( () => {} );
		if ( made.page ) await rest( `wp/v2/pages/${ made.page }?force=true`, 'DELETE' ).catch( () => {} );
		await setOpt( '' ).catch( () => {} );
	};
	onExit( () => {} );

	const writes = [];
	const missing = [];
	page.on( 'request', ( r ) => {
		if ( /wp\/v2\/minn-nobody\/\d+(\?|$)/.test( r.url() ) && [ 'POST', 'PUT' ].includes( r.method() ) ) writes.push( r.postData() || '' );
	} );
	page.on( 'response', ( r ) => {
		if ( r.status() === 404 && /minn-nobody/.test( r.url() ) ) missing.push( r.url() );
	} );

	const visibleTitles = () => page.$$eval( '#minn-editor-fields .minn-panel-section-title', ( hs ) => hs.filter( ( h ) => ! h.closest( '[hidden]' ) ).map( ( h ) => h.textContent ) );
	const visibleJumps = () => page.$$eval( '#minn-editor-fields [data-pfjump]', ( bs ) => bs.filter( ( b ) => ! b.hidden ).map( ( b ) => b.textContent ) );

	try {
		t.check( 'body-less type fixture armed', await setOpt( '1' ), '' );
		const item = await rest( 'wp/v2/minn-nobody', 'POST', { title: 'Zz body-less programme', status: 'draft' } );
		t.check( 'an item of the type exists', item.status === 201, JSON.stringify( item.body && ( item.body.id || item.body.code ) ) );
		made.item = item.body.id;
		t.check( 'wp/v2 sends no content for the type', ! ( 'content' in ( await rest( `wp/v2/minn-nobody/${ made.item }?context=edit` ) ).body ), '' );

		// A fresh boot, so the app's type list carries the type the option registered.
		await page.goto( `${ BASE }/minn-admin/editor/minn-nobody/${ made.item }`, { waitUntil: 'domcontentloaded' } );
		await page.waitForSelector( '#minn-editor-fields .minn-panel-section', { timeout: 60000 } );
		const chrome = await page.evaluate( () => ( {
			body: !! ( document.querySelector( '#minn-editor-body' ) || {} ).offsetParent,
			toolbar: !! document.querySelector( '.minn-editor-toolbar' ),
			stats: !! document.querySelector( '#minn-editor-stats' ),
			note: !! document.querySelector( '.minn-editor-locked-note' ),
			title: !! document.querySelector( '#minn-editor-title' ),
		} ) );
		t.check( 'no body, toolbar, word count or read-only note; the title stays', ! chrome.body && ! chrome.toolbar && ! chrome.stats && ! chrome.note && chrome.title, JSON.stringify( chrome ) );
		await page.waitForSelector( '#minn-editor-side .minn-side-card', { timeout: 30000 } );
		t.check( 'the rail has no fields door', ! ( await page.textContent( '#minn-editor-side' ) ).includes( 'Custom fields' ), '' );
		t.check( 'a field before the first tab draws outside any section', await page.$eval( '[data-pf$=":minn_nb_lead"]', ( el ) => ! el.closest( '.minn-panel-section' ) ), '' );

		t.check( 'tabs and the accordion head sections, a tab picking up after its accordion, the conditional section hidden', JSON.stringify( await visibleTitles() ) === JSON.stringify( [ 'Basics', 'Story', 'Small print', 'Story' ] ), JSON.stringify( await visibleTitles() ) );
		t.check( 'the jump row links each section once, the hidden one left out', JSON.stringify( await visibleJumps() ) === JSON.stringify( [ 'Basics', 'Story', 'Small print' ] ), JSON.stringify( await visibleJumps() ) );
		t.check( 'the accordion endpoint hands the next field back to its tab', await page.$eval( '[data-pf$=":minn_nb_after"]', ( el ) => el.closest( '.minn-panel-section' ).querySelector( '.minn-panel-section-title' ).textContent ) === 'Story', '' );

		await page.click( '#minn-editor-fields [data-pf$=":minn_nb_extra"]' );
		await page.waitForTimeout( 300 );
		t.check( 'turning the controller on shows the section and its link', ( await visibleTitles() ).includes( 'Extras' ) && ( await visibleJumps() ).includes( 'Extras' ), JSON.stringify( await visibleJumps() ) );

		await page.click( '#minn-editor-fields [data-pfjump]:text("Small print")' );
		await page.waitForTimeout( 400 );
		t.check( 'a jump link focuses its section heading', await page.evaluate( () => document.activeElement && document.activeElement.textContent === 'Small print' && document.activeElement.classList.contains( 'minn-panel-section-title' ) ), '' );

		await page.fill( '#minn-editor-fields [data-pf$=":minn_nb_venue"]', 'Zz Hall' );
		await page.click( '#minn-save-draft-btn' );
		await page.waitForFunction( () => /Saved|Just now|ago/i.test( ( document.querySelector( '#minn-saved-state' ) || {} ).textContent || '' ), null, { timeout: 15000 } ).catch( () => {} );
		await page.waitForTimeout( 800 );
		const bodies = writes.map( ( w ) => { try { return JSON.parse( w ); } catch ( e ) { return {}; } } );
		t.check( 'a save went out', bodies.length > 0, '' );
		t.check( 'no save sends content', bodies.every( ( b ) => ! ( 'content' in b ) ), JSON.stringify( bodies.map( Object.keys ) ) );
		const stored = await rest( `wp/v2/minn-nobody/${ made.item }?context=edit&_fields=minn_acf` );
		const acf = ( stored.body && stored.body.minn_acf ) || {};
		t.check( 'the typed value and the toggle are stored', acf.minn_nb_venue === 'Zz Hall' && !! acf.minn_nb_extra, JSON.stringify( acf ) );

		await page.goto( `${ BASE }/minn-admin/editor/minn-nobody/${ made.item }`, { waitUntil: 'domcontentloaded' } );
		await page.waitForSelector( '#minn-editor-fields [data-pf$=":minn_nb_venue"]', { timeout: 60000 } );
		t.check( 'a reload shows the stored value in the page', await page.inputValue( '#minn-editor-fields [data-pf$=":minn_nb_venue"]' ) === 'Zz Hall', '' );
		t.check( 'nothing asked for a route the type does not have', missing.length === 0, missing.join( ' ' ) );

		// A new item opens the same way.
		await page.goto( `${ BASE }/minn-admin/editor/minn-nobody`, { waitUntil: 'domcontentloaded' } );
		await page.waitForSelector( '#minn-editor-fields .minn-panel-section', { timeout: 60000 } );
		t.check( 'a new item draws its fields in the page', ! ( await page.evaluate( () => !! ( document.querySelector( '#minn-editor-body' ) || {} ).offsetParent ) ), '' );

		// A theme that takes the editor away from pages: core keeps
		// `content` in the page schema, so the boot's body-less list decides,
		// and a save leaves the page's stored body exactly as it was.
		t.check( 'pages mode armed', await setOpt( 'pages' ), '' );
		const kept = '<!-- wp:paragraph -->\n<p>Zz stored body</p>\n<!-- /wp:paragraph -->';
		const pg = await rest( 'wp/v2/pages', 'POST', { title: 'Zz body-less page', status: 'draft', content: kept } );
		made.page = pg.body.id;
		t.check( 'wp/v2 still sends content for a page', 'content' in ( await rest( `wp/v2/pages/${ made.page }?context=edit` ) ).body, '' );
		const pageWrites = [];
		const pageRe = new RegExp( `wp/v2/pages/${ made.page }(\\?|$)` );
		page.on( 'request', ( r ) => {
			if ( pageRe.test( r.url() ) && [ 'POST', 'PUT' ].includes( r.method() ) ) pageWrites.push( r.postData() || '' );
		} );
		await page.goto( `${ BASE }/minn-admin/editor/pages/${ made.page }`, { waitUntil: 'domcontentloaded' } );
		await page.waitForSelector( '#minn-editor-fields', { timeout: 60000 } );
		t.check( 'a page without editor support opens as its fields', ! ( await page.evaluate( () => !! ( document.querySelector( '#minn-editor-body' ) || {} ).offsetParent ) ), '' );
		await page.fill( '#minn-editor-title', 'Zz body-less page renamed' );
		await page.click( '#minn-save-draft-btn' );
		await page.waitForTimeout( 3000 );
		const pageBodies = pageWrites.map( ( w ) => { try { return JSON.parse( w ); } catch ( e ) { return {}; } } );
		t.check( 'the page save sends no content', pageBodies.length > 0 && pageBodies.every( ( b ) => ! ( 'content' in b ) ), JSON.stringify( pageBodies.map( Object.keys ) ) );
		const after = ( await rest( `wp/v2/pages/${ made.page }?context=edit&_fields=title,content` ) ).body;
		t.check( 'the title saved and the stored body is untouched', after.title.raw === 'Zz body-less page renamed' && after.content.raw === kept, JSON.stringify( { t: after.title.raw, c: after.content.raw } ) );
		// Two panels in the page: ACF's Extras tab follows ACF's own toggle
		// (stored on above), never the other panel's switch of the same name.
		t.check( 'second panel armed', await setOpt( 'two' ), '' );
		await page.goto( `${ BASE }/minn-admin/editor/minn-nobody/${ made.item }`, { waitUntil: 'domcontentloaded' } );
		await page.waitForSelector( '#minn-editor-fields [data-pf^="minn-nb-other:"]', { timeout: 60000 } );
		await page.waitForSelector( '#minn-editor-fields .minn-panel-section', { timeout: 60000 } );
		const own = '#minn-editor-fields [data-pf^="acf:"][data-pf$=":minn_nb_extra"]';
		const other = '#minn-editor-fields [data-pf^="minn-nb-other:"]';
		t.check( 'the other panel draws first, its switch of the same name off', await page.evaluate( ( [ o, a ] ) => {
			const x = document.querySelector( o );
			const y = document.querySelector( a );
			return !! x && !! y && !! ( x.compareDocumentPosition( y ) & Node.DOCUMENT_POSITION_FOLLOWING );
		}, [ other, own ] ), '' );
		t.check( 'ACF\'s Extras section follows ACF\'s own toggle, on', ( await visibleTitles() ).includes( 'Extras' ), JSON.stringify( await visibleTitles() ) );
		await page.click( other );
		await page.waitForTimeout( 300 );
		await page.click( other );
		await page.waitForTimeout( 300 );
		t.check( 'the other panel\'s switch leaves ACF\'s section alone', ( await visibleTitles() ).includes( 'Extras' ), JSON.stringify( await visibleTitles() ) );
		await page.click( own );
		await page.waitForTimeout( 300 );
		t.check( 'ACF\'s own toggle still hides its section', ! ( await visibleTitles() ).includes( 'Extras' ), JSON.stringify( await visibleTitles() ) );
		await setOpt( '1' );

		// A type with a body keeps it, and its fields dialog has the sections.
		const post = await rest( 'wp/v2/posts', 'POST', { title: 'Zz body post', status: 'draft' } );
		await page.goto( `${ BASE }/minn-admin/editor/posts/${ post.body.id }`, { waitUntil: 'domcontentloaded' } );
		await page.waitForSelector( '#minn-editor-body', { timeout: 20000 } );
		t.check( 'a post keeps its body and has no in-page fields', await page.evaluate( () => !! document.querySelector( '#minn-editor-body' ).offsetParent && ! document.querySelector( '#minn-editor-fields' ) ), '' );
		await rest( `wp/v2/posts/${ post.body.id }?force=true`, 'DELETE' );
	} catch ( e ) {
		t.check( 'suite ran to the end', false, e.message );
	} finally {
		await cleanup();
		await t.done( browser, errors );
	}
} )();
