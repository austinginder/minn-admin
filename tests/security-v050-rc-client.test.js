/**
 * v0.50.0 release-candidate audit, the client half:
 *
 *   F1  The editor's page token never leaves the page. Block markup whose
 *       first tag is not one a serializer branch reads (a paragraph block
 *       holding only a <span>), a "<p" inside a comment ahead of the block's
 *       element, a quote with no paragraphs and an item nested past its list
 *       kept the tokened marker, and the published post's autosave sent it,
 *       where anyone who may edit the post reads it. With the token, parked
 *       markup planted in another post came out live when the same tab
 *       saved it.
 *   F2  The same shapes made the post impossible to save in Minn: the save
 *       guard refused it on every load.
 *   F4  A block comment written without the whitespace core's parser needs
 *       is freeform HTML to core (and kses), and stays freeform here: a save
 *       keeps its bytes instead of turning it into a real block.
 *
 * The F1 and F2 checks fail on the v0.50.0 RC app.js (its autosave stored
 * the token in the revision). On the RC the F4 post opened with nothing
 * editable in the lab, so its checks guard the fixed tokenizer rather than
 * reproduce the RC. Everything the suite creates is deleted by onExit(),
 * however the run ends.
 *
 * Run: cd tests && MINN_TEST_PASS=… node security-v050-rc-client.test.js
 */
const { execFileSync } = require( 'child_process' );
const { launch, login, openEditor: openEditorQuick, reporter, onExit, BASE, WP } = require( './helpers' );

const openEditor = async ( page, id ) => {
	for ( let i = 0; i < 3; i++ ) {
		try {
			await page.goto( `${ BASE }/minn-admin/editor/posts/${ id }`, { waitUntil: 'domcontentloaded', timeout: 120000 } );
			await page.waitForSelector( '#minn-editor-body', { timeout: 120000 } );
			await page.waitForTimeout( 800 );
			return;
		} catch ( e ) {
			if ( 2 === i ) return openEditorQuick( page, id );
			await page.waitForTimeout( 3000 );
		}
	}
};

const wp = ( args ) => {
	try {
		return execFileSync( 'wp', [ ...args, '--path=' + WP, '--skip-themes', '--skip-plugins' ], { encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } );
	} catch ( e ) {
		return ( e && e.stdout ) || '';
	}
};

// What this page's token looks like wherever Minn writes it: a block's
// parked attributes, a parked attribute name, an upload or wrapper key.
const TOKENED = /data-minn-attrs=(?:\\?["']|&quot;)m[a-z0-9]+:|data-minn-inert-p[a-z0-9]+-|data-minn-(?:upload|raw|fill)=(?:\\?["'])[urf]p[a-z0-9]+-/;

( async () => {
	const t = reporter( 'security-v050-rc-client' );
	// Details only on a failure.
	const check = ( label, ok, detail ) => t.check( label, ok, ok ? '' : detail );
	const made = [];
	onExit( () => {
		if ( made.length ) wp( [ 'post', 'delete', ...made.map( String ), '--force' ] );
	} );

	const { browser, page, errors } = await launch();
	await login( page );

	// An editor that could not save asks before it is left.
	page.on( 'dialog', ( d ) => d.accept().catch( () => {} ) );
	// Every body the app sends, from the moment the editor opens.
	const sent = [];
	page.on( 'request', ( req ) => {
		const b = req.postData();
		if ( b ) sent.push( { url: req.url(), body: b } );
	} );

	const create = ( content, status = 'publish' ) => page.evaluate( async ( a ) => {
		const r = await fetch( window.MINN.restUrl + 'wp/v2/posts', {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': window.MINN.nonce },
			body: JSON.stringify( { title: 'Minn v050 rc client', status: a.status, content: a.content } ),
		} );
		return ( await r.json() ).id;
	}, { content, status } );
	const rawOf = ( pid ) => page.evaluate( async ( p ) => {
		const r = await fetch( window.MINN.restUrl + 'wp/v2/posts/' + p + '?context=edit&_fields=content.raw&_cb=' + Math.random(), { headers: { 'X-WP-Nonce': window.MINN.nonce } } );
		return ( await r.json() ).content.raw;
	}, pid );
	const autosavesOf = ( pid ) => page.evaluate( async ( p ) => {
		const r = await fetch( window.MINN.restUrl + 'wp/v2/posts/' + p + '/autosaves?context=edit&_cb=' + Math.random(), { headers: { 'X-WP-Nonce': window.MINN.nonce } } );
		const list = await r.json();
		return Array.isArray( list ) ? list.map( ( a ) => ( a.content && a.content.raw ) || '' ) : [];
	}, pid );
	// Type at the end of the post's last paragraph, through real keys.
	const typeAtTail = async ( text ) => {
		await page.evaluate( () => {
			const ps = document.querySelectorAll( '#minn-editor-body > p' );
			const p = ps[ ps.length - 1 ];
			const r = document.createRange();
			r.selectNodeContents( p );
			r.collapse( false );
			const s = window.getSelection();
			s.removeAllRanges();
			s.addRange( r );
			p.closest( '[contenteditable="true"]' ).focus();
		} );
		await page.keyboard.type( text );
	};
	const save = async ( pid ) => {
		const wait = page.waitForResponse( ( res ) => res.request().method() === 'POST' && res.url().includes( 'wp/v2/posts/' + pid ) && ! res.url().includes( 'autosaves' ), { timeout: 30000 } ).catch( () => null );
		await page.keyboard.press( 'Meta+s' );
		await wait;
		await page.waitForTimeout( 500 );
		return rawOf( pid );
	};

	try {
		/* ===== F1 + F2: shapes that kept the tokened marker ===== */
		const SHAPES = [
			'<!-- wp:paragraph {"className":"minn-v050-span"} -->\n<span>Span only</span>\n<!-- /wp:paragraph -->',
			'<!-- wp:paragraph {"className":"minn-v050-cmt"} -->\n<!-- <p>a comment</p> --><p>After a comment</p>\n<!-- /wp:paragraph -->',
			'<!-- wp:quote {"className":"minn-v050-quote"} -->\n<blockquote class="wp-block-quote"><span class="minn-v050-q">Quoted words</span></blockquote>\n<!-- /wp:quote -->',
			'<!-- wp:list -->\n<ul class="wp-block-list"><!-- wp:list-item -->\n<li>Item a</li>\n<!-- /wp:list-item --></ul><h2><!-- wp:list-item {"className":"minn-v050-li"} -->\n<li>Item in a heading</li>\n<!-- /wp:list-item --></h2>\n<!-- /wp:list -->',
			'<!-- wp:paragraph -->\n<p class="minn-v050-copy">Copy <img src="/minn-v050-missing.png" onerror="window.__minn050=1" alt=""> these words</p>\n<!-- /wp:paragraph -->',
			'<!-- wp:paragraph -->\n<p>Tail paragraph</p>\n<!-- /wp:paragraph -->',
		].join( '\n\n' );
		const pid = await create( SHAPES );
		made.push( pid );
		await openEditor( page, pid );
		const opened = sent.length;
		await typeAtTail( ' edited' );
		// A published post backs up to an autosave revision 15 s after the
		// typing stops.
		await page.waitForTimeout( 22000 );
		const autos = await autosavesOf( pid );
		const leaked = sent.slice( opened ).filter( ( s ) => TOKENED.test( s.body ) ).map( ( s ) => s.url.replace( /^.*\/wp-json\//, '' ).slice( 0, 80 ) );
		check( 'F1 no request body after the editor opened carries the page token', 0 === leaked.length, leaked.join( ', ' ) );
		check( 'F1 no autosave revision of the post carries the page token', autos.every( ( a ) => ! TOKENED.test( a ) ), JSON.stringify( autos.map( ( a ) => ( a.match( TOKENED ) || [ '' ] )[ 0 ] ) ) );
		const saved = await save( pid );
		check( 'F2 the post saves: the edit is stored', saved.includes( 'Tail paragraph edited' ), saved.slice( -200 ) );
		check( 'F1 the stored post carries no page token', ! TOKENED.test( saved ), ( saved.match( TOKENED ) || [ '' ] )[ 0 ] );
		check( 'F1 control: the blocks keep their own class names', /minn-v050-span/.test( saved ) && /minn-v050-quote/.test( saved ), saved.slice( 0, 300 ) );
		check( 'F1 a block whose markup opens with a comment keeps its bytes', saved.includes( '<!-- wp:paragraph {"className":"minn-v050-cmt"} -->\n<!-- <p>a comment</p> --><p>After a comment</p>\n<!-- /wp:paragraph -->' ), saved.slice( 0, 400 ) );

		/* ===== F1: a prose copy carries no token ===== */
		await openEditor( page, pid );
		const copied = await page.evaluate( () => {
			const p = document.querySelector( '#minn-editor-body p.minn-v050-copy' );
			if ( ! p ) return null;
			const r = document.createRange();
			r.selectNodeContents( p );
			const sel = window.getSelection();
			sel.removeAllRanges();
			sel.addRange( r );
			const dt = new DataTransfer();
			p.dispatchEvent( new ClipboardEvent( 'copy', { clipboardData: dt, bubbles: true, cancelable: true } ) );
			return { html: dt.getData( 'text/html' ), text: dt.getData( 'text/plain' ) };
		} );
		check( 'F1 a prose copy is written by the editor, with the words', !! copied && /these words/.test( copied.text ) && /these words/.test( copied.html ), JSON.stringify( copied ) );
		check( 'F1 and its HTML carries no page token or parked name', !! copied && ! TOKENED.test( copied.html ), copied ? copied.html.slice( 0, 300 ) : '' );

		/* ===== F4: delimiters core does not read as a block ===== */
		const LOOSE = '<!--wp:paragraph {"className":"minn-v050-f4"}--><p>Loose comment</p><!--/wp:paragraph-->';
		const pid2 = await create( LOOSE + '\n\n<!-- wp:paragraph -->\n<p>Second tail</p>\n<!-- /wp:paragraph -->' );
		made.push( pid2 );
		await openEditor( page, pid2 );
		await typeAtTail( ' edited' );
		const saved2 = await save( pid2 );
		check( 'F4 control: the edit is stored', saved2.includes( 'Second tail edited' ), saved2.slice( -200 ) );
		check( 'F4 a comment core reads as freeform keeps its bytes', saved2.includes( LOOSE ), saved2.slice( 0, 240 ) );
		check( 'F4 and is not turned into a real block', ! /<!-- wp:paragraph \{"className":"minn-v050-f4"\} -->/.test( saved2 ), saved2.slice( 0, 240 ) );
	} finally {
		if ( made.length ) {
			await page.evaluate( async ( ids ) => {
				for ( const id of ids ) {
					await fetch( window.MINN.restUrl + 'wp/v2/posts/' + id + '?force=true', { method: 'DELETE', headers: { 'X-WP-Nonce': window.MINN.nonce } } ).catch( () => {} );
				}
			}, made ).catch( () => {} );
		}
		await t.done( browser, errors );
	}
} )().catch( ( e ) => { console.error( e ); process.exit( 1 ); } );
