/**
 * A logged email's preview never reaches the sender when it opens. The
 * sandboxed frame's policy blocks remote content, but not the document
 * navigating itself (a meta refresh, which a sandbox without scripts still
 * follows) or the browser's own lookups (dns-prefetch, preconnect), so a
 * message could tell its sender it was read. Those are taken out of the
 * preview; the message still renders.
 *
 * The strip parses the message, and the frame parses the strip's output
 * again. Parse, serialize, parse is not always the same tree: behind a nested
 * form with a MathML namespace flip, a link that is raw text in the first
 * parse becomes an element in the second. Messages built that way, with a
 * base element to force the re-serialize, come out with no prefetch link in
 * the tree the frame builds, for each raw-text carrier.
 *
 * Seeds one FluentSMTP log row through wp_mail (FluentSMTP is the lab's mail
 * resident) and deletes it after.
 */
const { BASE, launch, login, reporter } = require( './helpers' );
const { execSync } = require( 'child_process' );
const fs = require( 'fs' );
const os = require( 'os' );
const path = require( 'path' );

const WP_PATH = path.resolve( __dirname, '../../../..' );
const TAG = 'minnselfnav' + Date.now().toString( 36 );
const SUBJECT = 'Minn preview probe ' + TAG;
const BEACON = `${ BASE }/minn-preview-beacon-${ TAG }`;
const BODY = `<!doctype html><html><head><meta http-equiv="refresh" content="0;url=${ BEACON }"><link rel="dns-prefetch" href="//${ TAG }.example"><base href="${ BEACON }/"></head><body><p>Preview body ${ TAG }</p><a href="relative">link</a></body></html>`;

const wpEval = ( php ) => {
	const file = path.join( os.tmpdir(), TAG + '.php' );
	fs.writeFileSync( file, '<?php\n' + php );
	try {
		return execSync( `wp --path=${ JSON.stringify( WP_PATH ) } eval-file ${ JSON.stringify( file ) } 2>/dev/null`, { encoding: 'utf8', timeout: 60000 } ).trim();
	} finally {
		fs.unlinkSync( file );
	}
};

( async () => {
	const { browser, page, errors } = await launch();
	const t = reporter( 'preview-self-nav' );
	const seeded = wpEval( `wp_mail( "preview-probe@example.com", ${ JSON.stringify( SUBJECT ) }, ${ JSON.stringify( BODY ) }, array( "Content-Type: text/html; charset=UTF-8" ) ); global $wpdb; echo (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}fsmpt_email_logs WHERE subject = %s", ${ JSON.stringify( SUBJECT ) } ) );` );
	t.check( 'the probe email is in the log (premise)', '1' === seeded, seeded );
	const CARRIERS = [ 'xmp', 'iframe', 'noembed' ];
	// Their own tag, so the first case's search for TAG finds only its message.
	const FLIP = TAG.replace( 'minnselfnav', 'minnflip' );
	const flipSubject = ( c ) => `Minn preview probe ${ FLIP } ${ c }`;
	const flipBody = ( c ) => `<!doctype html><html><head><base href="${ BEACON }/"></head><body><p>Flip body ${ FLIP } ${ c }</p><form><math><mtext></form><form><mglyph><${ c }></math><link rel="dns-prefetch" href="//${ c }.${ TAG }.example"><link rel="preconnect" href="//pc-${ c }.${ TAG }.example"><meta http-equiv="refresh" content="0;url=${ BEACON }/${ c }"></${ c }></mglyph></form></mtext></math></form></body></html>`;
	for ( const c of CARRIERS ) {
		wpEval( `wp_mail( "preview-probe@example.com", ${ JSON.stringify( flipSubject( c ) ) }, ${ JSON.stringify( flipBody( c ) ) }, array( "Content-Type: text/html; charset=UTF-8" ) );` );
	}

	const hits = [];
	page.on( 'request', ( r ) => {
		if ( r.url().includes( 'minn-preview-beacon-' + TAG ) || r.url().includes( TAG + '.example' ) ) hits.push( r.url() );
	} );
	try {
		await login( page );
		await page.evaluate( () => localStorage.setItem( 'minn-sf-mail', 'fluent-smtp' ) );
		await page.goto( BASE + '/minn-admin/fluent-smtp', { waitUntil: 'domcontentloaded' } );
		await page.waitForSelector( '#minn-surface-search', { timeout: 30000 } );
		await page.fill( '#minn-surface-search', TAG );
		await page.waitForFunction( ( tag ) => [ ...document.querySelectorAll( '.minn-table-row' ) ].some( ( r ) => r.textContent.includes( tag ) ), TAG, { timeout: 30000 } );
		// The search reads bodies too, and the carrier messages name the same
		// beacon: open this one by its subject.
		await page.evaluate( ( subj ) => {
			const row = [ ...document.querySelectorAll( '.minn-table-row' ) ].find( ( r ) => r.textContent.includes( subj ) );
			row.querySelector( '.minn-row-title' ).click();
		}, SUBJECT );
		await page.waitForSelector( '.minn-modal iframe', { timeout: 30000 } );
		await page.waitForTimeout( 3000 );
		const doc = await page.$eval( '.minn-modal iframe', ( f ) => f.getAttribute( 'srcdoc' ) || '' );
		t.check( 'the message still renders in the preview', doc.includes( 'Preview body ' + TAG ), doc.slice( 0, 160 ) );
		t.check( 'its refresh, prefetch and base are taken out', ! /http-equiv="refresh"/i.test( doc ) && ! /rel="?dns-prefetch/i.test( doc ) && ! /<base\b/i.test( doc ), doc.slice( 0, 300 ) );
		t.check( 'opening the preview sends nothing to the sender', 0 === hits.length, JSON.stringify( hits ) );

		for ( const c of CARRIERS ) {
			await page.keyboard.press( 'Escape' );
			await page.waitForTimeout( 400 );
			await page.fill( '#minn-surface-search', `${ FLIP } ${ c }` );
			await page.waitForFunction( ( n ) => [ ...document.querySelectorAll( '.minn-table-row' ) ].some( ( r ) => r.textContent.includes( n ) ), `${ FLIP } ${ c }`, { timeout: 30000 } );
			await page.evaluate( ( n ) => {
				const row = [ ...document.querySelectorAll( '.minn-table-row' ) ].find( ( r ) => r.textContent.includes( n ) );
				row.querySelector( '.minn-row-title' ).click();
			}, `${ FLIP } ${ c }` );
			await page.waitForFunction( ( n ) => {
				const f = document.querySelector( '.minn-modal iframe' );
				return f && ( f.getAttribute( 'srcdoc' ) || '' ).includes( 'Flip body' ) && ( f.getAttribute( 'srcdoc' ) || '' ).includes( n );
			}, `${ FLIP } ${ c }`, { timeout: 30000 } ).catch( () => {} );
			// The tree the frame builds from what Minn handed it.
			const built = await page.$eval( '.minn-modal iframe', ( f ) => {
				const doc = new DOMParser().parseFromString( f.getAttribute( 'srcdoc' ) || '', 'text/html' );
				return {
					links: [ ...doc.querySelectorAll( 'link[rel]' ) ].map( ( l ) => l.getAttribute( 'rel' ) ),
					refresh: doc.querySelectorAll( 'meta[http-equiv="refresh" i]' ).length,
					base: doc.querySelectorAll( 'base' ).length,
					text: doc.body ? doc.body.textContent.slice( 0, 80 ) : '',
				};
			} );
			t.check( `${ c } carrier: the frame builds no prefetch or preconnect link`, ! built.links.some( ( r ) => /prefetch|preconnect|prerender|preload/i.test( r ) ), JSON.stringify( built ) );
			t.check( `${ c } carrier: no refresh and no base either`, ! built.refresh && ! built.base, JSON.stringify( built ) );
			t.check( `${ c } carrier: the message still shows`, built.text.includes( 'Flip body' ), JSON.stringify( built ) );
		}
		t.check( 'none of the messages reached the sender', 0 === hits.length, JSON.stringify( hits ) );
	} finally {
		wpEval( `global $wpdb; $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}fsmpt_email_logs WHERE subject LIKE %s OR subject LIKE %s", ${ JSON.stringify( SUBJECT ) } . "%", ${ JSON.stringify( 'Minn preview probe ' + TAG.replace( 'minnselfnav', 'minnflip' ) ) } . "%" ) );` );
	}
	await t.done( browser, errors );
} )().catch( ( e ) => { console.error( e ); process.exit( 1 ); } );
