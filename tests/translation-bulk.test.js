/**
 * Language-pack batch — Update translations runs every pending pack in ONE
 * request with the same panel the plugin batch uses (packages fetched side
 * by side, then installed one after another, each row moving Queued →
 * fetched → Extracting → Installing → Updated). The mu-fixture
 * minn_test_translation_pack offers three fake-locale packs for Hello Dolly
 * whose zips this suite serves from a Node server on 127.0.0.1 (never a
 * loopback into the site), so three rows are deterministic and their order
 * provable (each zip carries a padding comment that takes it past the
 * prefetch's 1 KB floor, which refuses smaller bodies as error pages, so the
 * packs are fetched side by side like real ones and the fetched state is
 * reported, not caught by luck during install); whatever real packs the site
 * has pending ride along, so nothing
 * here asserts on their outcome. Cleanup removes the fake locales through
 * the translations/remove route. Not Minn Admin's own packs: those must come
 * from its GitHub release and match the manifest's sha256 pin, so the
 * updater scrubs a fixture offer for them, as it should.
 */
const http = require( 'http' );
const fs = require( 'fs' );
const path = require( 'path' );
const { BASE, launch, login, reporter } = require( './helpers' );

const LOCALES = [ 'xa_XA', 'xb_XB', 'xc_XC' ];
const ZIPS = Object.fromEntries( LOCALES.map( ( l ) => [ l, fs.readFileSync( path.join( __dirname, 'fixtures', `hello-dolly-${ l }.zip` ) ) ] ) );
const ROW = 'Hello Dolly · xa_XA';

const serve = () => new Promise( ( resolve ) => {
	let hits = 0;
	const server = http.createServer( ( req, res ) => {
		hits++;
		const loc = ( new URL( req.url, 'http://x' ).searchParams.get( 'locale' ) ) || LOCALES[ 0 ];
		const zip = ZIPS[ loc ] || ZIPS[ LOCALES[ 0 ] ];
		res.setHeader( 'Content-Type', 'application/zip' );
		res.setHeader( 'Content-Length', zip.length );
		res.end( zip );
	} );
	server.listen( 0, '127.0.0.1', () => resolve( { server, url: `http://127.0.0.1:${ server.address().port }/hello-dolly.zip`, hits: () => hits } ) );
} );

( async () => {
	const { browser, page, errors } = await launch();
	const t = reporter( 'translation-bulk' );
	const fake = await serve();
	await login( page );

	const rest = ( method, p, body ) => page.evaluate( async ( a ) => {
		const r = await fetch( window.MINN.restUrl + a.p + ( a.p.includes( '?' ) ? '&' : '?' ) + '_cb=' + Math.random(), {
			method: a.method, credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': window.MINN.nonce },
			body: a.body ? JSON.stringify( a.body ) : undefined,
		} );
		return { status: r.status, json: await r.json().catch( () => null ) };
	}, { method, p, body } );
	const setOpt = async ( v ) => {
		for ( let attempt = 1; attempt <= 5; attempt++ ) {
			await rest( 'POST', 'wp/v2/settings', { minn_test_translation_pack: v } ).catch( () => null );
			const r = await rest( 'GET', 'wp/v2/settings' ).catch( () => null );
			if ( r && r.json && r.json.minn_test_translation_pack === v ) return true;
			await page.waitForTimeout( 800 );
		}
		return false;
	};
	const panel = () => page.evaluate( ( n ) => {
		const m = document.querySelector( '.minn-bulk-modal' );
		if ( ! m ) return null;
		const rows = [ ...m.querySelectorAll( '.minn-bulk-row' ) ];
		const mine = rows.find( ( r ) => r.textContent.includes( n ) );
		return {
			title: ( m.querySelector( '.minn-modal-title' ) || {} ).textContent || '',
			phase: ( m.querySelector( '.minn-bulk-phase' ) || {} ).textContent || '',
			rows: rows.length,
			mine: mine ? { cls: mine.className, text: mine.textContent.replace( /\s+/g, ' ' ).trim() } : null,
		};
	}, ROW );

	try {
		// A leftover from a crashed run would hide the offer (the fixture
		// stops offering once the .mo exists).
		for ( const l of LOCALES ) await rest( 'POST', 'minn-admin/v1/translations/remove', { locale: l } ).catch( () => {} );
		t.check( 'Fixture on (write verified)', await setOpt( fake.url ), fake.url );

		const before = await rest( 'GET', 'minn-admin/v1/translations' );
		const offered = LOCALES.filter( ( l ) => ( before.json && before.json.groups || [] ).some( ( g ) => g.locale === l && ( g.components || [] ).some( ( c ) => c.slug === 'hello-dolly' ) ) );
		t.check( 'fixture packs are offered for all three locales (Hello Dolly)', offered.length === 3, offered.join( ',' ) );
		const pending = ( before.json && before.json.count ) || 0;

		await page.goto( BASE + '/minn-admin/extensions', { waitUntil: 'domcontentloaded' } );
		await page.waitForSelector( '[data-xtab="translations"]', { timeout: 20000 } );
		await page.click( '[data-xtab="translations"]' );
		await page.waitForSelector( '#minn-update-translations', { timeout: 30000 } );
		await page.click( '#minn-update-translations' );

		await page.waitForSelector( '.minn-bulk-modal', { timeout: 15000 } );
		const opened = await panel();
		// Real packs can land between the count above and the click (the
		// site's own update check runs on cron), so the row count is bounded
		// from below, not matched exactly.
		t.check( 'the batch panel opens with a row per pending pack', opened && opened.rows >= pending && opened.rows >= 3, JSON.stringify( opened && { rows: opened.rows, pending, title: opened.title } ) );
		t.check( 'panel title counts language packs, not plugins', /language pack/i.test( opened.title ), opened.title );
		t.check( 'the fixture row carries its own label (component · language)', !! opened.mine, JSON.stringify( opened.mine ) );

		// Follow the fixture row through the phases the record reports.
		const seen = new Set();
		const finished = await page.waitForFunction( ( n ) => {
			const m = document.querySelector( '.minn-bulk-modal' );
			if ( ! m ) return false;
			const rows = [ ...m.querySelectorAll( '.minn-bulk-row' ) ];
			const mine = rows.find( ( r ) => r.textContent.includes( n ) );
			if ( mine ) {
				const st = ( mine.className.match( /is-([a-z]+)/ ) || [] )[ 1 ];
				window.__minnSeen = window.__minnSeen || [];
				if ( st && ! window.__minnSeen.includes( st ) ) window.__minnSeen.push( st );
			}
			// The index of each row the moment it turns Updated: the
			// sequence must be increasing for the ticks to walk down.
			window.__minnDoneOrder = window.__minnDoneOrder || [];
			rows.forEach( ( r, i ) => {
				if ( /is-done|is-failed/.test( r.className ) && ! window.__minnDoneOrder.includes( i ) ) window.__minnDoneOrder.push( i );
			} );
			return /Updated|failed/.test( ( m.querySelector( '.minn-bulk-phase' ) || {} ).textContent || '' );
		}, ROW, { timeout: 600000, polling: 100 } ).then( () => true ).catch( () => false );
		const states = await page.evaluate( () => window.__minnSeen || [] );
		states.forEach( ( s ) => seen.add( s ) );
		t.check( 'batch reaches its closing line', finished );
		const end = await panel();
		t.check( 'fixture row ends Updated', !! end.mine && /is-done/.test( end.mine.cls ), JSON.stringify( end.mine ) );
		t.check( 'row moved through fetch and install states', seen.has( 'done' ) && ( seen.has( 'fetched' ) || seen.has( 'fetching' ) || seen.has( 'installing' ) || seen.has( 'unpacking' ) ), [ ...seen ].join( ',' ) );
		t.check( 'closing line reports totals and timings', /Updated .* in \d/.test( end.phase ) && /fetched .* installed in/.test( end.phase ), end.phase );
		t.check( 'the fake packs were fetched by the batch, not the browser', fake.hits() >= 3, `hits=${ fake.hits() }` );
		const order = await page.evaluate( () => window.__minnDoneOrder || [] );
		const walks = order.length >= 3 && order.every( ( v, i ) => i === 0 || v > order[ i - 1 ] );
		t.check( 'ticks walk down the list in order', walks, order.join( ',' ) );
		const listed = await page.evaluate( () => [ ...document.querySelectorAll( '.minn-bulk-row .minn-bulk-name' ) ].map( ( n ) => n.textContent.trim() ) );
		const fixtureRows = listed.filter( ( l ) => /Hello Dolly · x/.test( l ) );
		t.check( 'rows are listed by language then component', fixtureRows.join( ',' ) === LOCALES.map( ( l ) => `Hello Dolly · ${ l }` ).join( ',' ), fixtureRows.join( ',' ) );

		await page.click( '#minn-modal-close2' );
		const after = await rest( 'GET', 'minn-admin/v1/translations' );
		const stillPending = LOCALES.filter( ( l ) => ( after.json && after.json.groups || [] ).some( ( g ) => g.locale === l ) );
		t.check( 'fixture locales no longer pending once their .mo files are installed', ! stillPending.length, stillPending.join( ',' ) );
		const installed = await rest( 'GET', 'minn-admin/v1/translations/installed' );
		const has = LOCALES.every( ( l ) => ( installed.json && installed.json.languages || [] ).some( ( x ) => x.locale === l ) );
		t.check( 'fixture locales show in the installed languages list', has );
		// The runner refreshes the plugin list (hundreds of plugins here)
		// before the translations flag clears, so the chip lingers a moment.
		const chipCleared = await page.waitForFunction( () => document.querySelector( '#minn-upd-chip' ).hidden === true, null, { timeout: 60000 } ).then( () => true ).catch( () => false );
		t.check( 'top-bar chip clears when the batch is done', chipCleared );
	} finally {
		for ( const l of LOCALES ) await rest( 'POST', 'minn-admin/v1/translations/remove', { locale: l } ).catch( () => {} );
		await setOpt( '' ).catch( () => {} );
		fake.server.close();
	}

	await t.done( browser, errors );
} )().catch( ( e ) => {
	console.error( e );
	process.exit( 1 );
} );
