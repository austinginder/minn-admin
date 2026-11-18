/**
 * Minn's page token never reaches a saved post.
 *
 * A Custom HTML block is live editable content in its own wrapper, and the
 * image popover opens on an image inside it. Applying a link there wrote
 * Minn's block-attributes marker, which carries this page's token, onto the
 * figure, and the Custom HTML serializer kept it: the token was saved into
 * the post where anyone who can read it could learn how the open tab parks
 * attributes. The popover also took away a marker the writer had put there
 * themselves. The block saves as written now, its own markers intact, and a
 * save that still carries the token is refused.
 *
 * Verified against saved post_content.
 */
const { launch, login, createPost, deletePost, openEditor, reporter } = require( './helpers' );

( async () => {
	const t = reporter( 'raw-block-page-token' );
	const { browser, page, errors } = await launch();
	await login( page );

	const media = await page.evaluate( async () => {
		const r = await fetch( window.MINN.restUrl + 'wp/v2/media?search=gal-red&_fields=id,source_url', {
			headers: { 'X-WP-Nonce': window.MINN.nonce }, credentials: 'same-origin',
		} );
		return ( await r.json() )[ 0 ];
	} );
	const html = `<div class="promo"><figure class="promo-fig" data-minn-attrs="writer-own"><img src="${ media.source_url }" alt="Promo"></figure><p>Promo text.</p></div>`;
	const id = await createPost( page, {
		title: 'Raw block page token',
		content: `<!-- wp:paragraph -->\n<p>Before.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:image {"id":${ media.id },"linkDestination":"none"} -->\n<figure class="wp-block-image"><img src="${ media.source_url }" alt="" class="wp-image-${ media.id }"/></figure>\n<!-- /wp:image -->\n\n<!-- wp:html -->\n${ html }\n<!-- /wp:html -->`,
	} );

	const raw = () => page.evaluate( async ( pid ) => {
		const r = await fetch( window.MINN.restUrl + 'wp/v2/posts/' + pid + '?context=edit&_fields=content&_cb=' + Math.random(), {
			headers: { 'X-WP-Nonce': window.MINN.nonce }, credentials: 'same-origin',
		} );
		return ( await r.json() ).content.raw;
	}, id );
	const save = async () => {
		const wait = page.waitForResponse( ( res ) =>
			res.request().method() === 'POST' && new RegExp( 'wp/v2/posts/' + id ).test( res.url() ), { timeout: 60000 } );
		await page.keyboard.press( 'Meta+s' );
		await wait;
		await page.waitForTimeout( 400 );
	};

	try {
		t.check( 'fixture attachment found', !! ( media && media.id ), JSON.stringify( media ) );
		await openEditor( page, id );
		await page.waitForSelector( '#minn-editor-body .minn-raw-block figure img', { timeout: 60000 } );
		// The token as this tab knows it: an image block's own figure carries
		// its attributes as 'm' + token + ':' + JSON.
		const token = await page.$eval( '#minn-editor-body > figure.wp-block-image[data-minn-attrs]', ( f ) => {
			const v = f.getAttribute( 'data-minn-attrs' ) || '';
			return v.slice( 1, v.indexOf( ':' ) );
		} ).catch( () => '' );
		t.check( 'the page token is known to the suite (premise)', token.length >= 6, token );

		await page.click( '#minn-editor-body .minn-raw-block figure img' );
		await page.waitForSelector( '[data-img-link]', { timeout: 10000 } );
		await page.fill( '[data-img-link]', 'https://example.com/promo' );
		await page.click( '[data-img-apply]' );
		await page.waitForTimeout( 300 );
		const marker = await page.$eval( '#minn-editor-body .minn-raw-block figure', ( f ) => f.getAttribute( 'data-minn-attrs' ) );
		t.check( 'the writer\'s own marker on the figure stays as written', 'writer-own' === marker, String( marker ) );
		await save();
		const content = await raw();
		t.check( 'the link is saved inside the Custom HTML block', /<!-- wp:html -->[\s\S]*<a href="https:\/\/example\.com\/promo"[\s\S]*<!-- \/wp:html -->/.test( content ), content.slice( 0, 500 ) );
		t.check( 'no marker with this page\'s token is saved', ! /data-minn-attrs="m[a-z0-9]+:/.test( content ) && ( ! token || ! content.includes( token ) ), content.slice( 0, 500 ) );
		t.check( 'the writer\'s own marker is saved as written', content.includes( 'data-minn-attrs="writer-own"' ), content.slice( 0, 500 ) );

		// A marker no serializer knows still never leaves: the save is refused.
		const stored = content;
		await page.evaluate( ( tok ) => {
			const p = document.querySelector( '#minn-editor-body .minn-raw-block p' );
			p.setAttribute( 'title', 'leak ' + tok );
			p.textContent = 'Promo text, edited.';
		}, token );
		await page.keyboard.press( 'Meta+s' );
		const told = await page.waitForFunction( () => [ ...document.querySelectorAll( '.minn-toast' ) ].some( ( x ) => /could not be saved/i.test( x.textContent ) ), null, { timeout: 8000 } )
			.then( () => true ).catch( () => false );
		await page.waitForTimeout( 2000 );
		const after = await raw();
		t.check( 'a save still carrying the token is refused, with nothing stored', after === stored, after.slice( 0, 300 ) );
		t.check( 'and the writer is told', told );
		// The editor still has unsaved work: leave without the save prompt.
		await page.evaluate( () => { window.onbeforeunload = null; } );
	} finally {
		await deletePost( page, id );
	}
	await t.done( browser, errors );
} )();
