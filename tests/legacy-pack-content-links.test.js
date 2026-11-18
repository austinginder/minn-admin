/**
 * A link in stored content is the content's. On Minn Engine with the Legacy
 * Pack inactive, a document-wide click listener turns a link to an editor
 * that needs the pack into Minn's "Install the Minn Legacy Pack" offer, and
 * on confirm installs it and goes where the link said. It took links inside
 * the editor body too, so a post's own link became that control.
 *
 * The boot payload is given the engine's Legacy Pack fields here (the
 * listener reads nothing else), so the suite runs on the WordPress dev site.
 * A link Minn draws outside content is the control: it still offers the
 * pack.
 */
const { launch, login, reporter, createPost, deletePost, openEditor } = require( './helpers' );

( async () => {
	const t = reporter( 'legacy-pack-content-links' );
	const { browser, page, errors } = await launch();
	await login( page );

	await page.addInitScript( () => {
		let boot;
		Object.defineProperty( window, 'MINN', {
			configurable: true,
			get: () => boot,
			set: ( v ) => {
				if ( v && typeof v === 'object' ) {
					v.engine = v.engine || 'minn/0.0.0-test';
					v.legacyPack = { active: false, editors: [ { action: 'elementor', name: 'Elementor' } ], wanted: [] };
				}
				boot = v;
			},
		} );
	} );

	let postId = 0;
	const offerUp = () => page.evaluate( () => [ ...document.querySelectorAll( '.minn-confirm-overlay, .minn-modal-overlay' ) ]
		.some( ( o ) => /Legacy Pack/i.test( o.textContent ) ) );
	const dismiss = () => page.evaluate( () => {
		const c = document.querySelector( '.minn-confirm-overlay [data-cancel]' );
		if ( c ) c.click();
	} );
	try {
		postId = await createPost( page, {
			title: 'Legacy pack link suite',
			content: '<!-- wp:paragraph --><p>Open <a href="/wp-admin/post.php?post=1&amp;action=elementor" id="lp-content-link">the builder</a> here.</p><!-- /wp:paragraph -->',
		} );
		await openEditor( page, postId );
		t.check( 'the boot payload carries the engine\'s Legacy Pack fields (premise)', await page.evaluate( () => !! ( window.MINN.engine && window.MINN.legacyPack ) ) );

		// Control: the same link drawn by Minn, outside any content host.
		await page.evaluate( () => {
			const a = document.createElement( 'a' );
			a.href = '/wp-admin/post.php?post=1&action=elementor';
			a.id = 'lp-chrome-link';
			a.textContent = 'Open in Elementor';
			a.style.cssText = 'position:fixed;top:4px;left:50%;z-index:99999;';
			document.body.appendChild( a );
		} );
		await page.click( '#lp-chrome-link' );
		await page.waitForTimeout( 600 );
		t.check( 'a link in Minn\'s own chrome still offers the Legacy Pack (control)', await offerUp() );
		await dismiss();
		await page.waitForTimeout( 400 );

		const inBody = await page.evaluate( () => {
			const a = [ ...document.querySelectorAll( '#minn-editor-body a' ) ].find( ( x ) => /action=elementor/.test( x.getAttribute( 'href' ) || '' ) );
			if ( a ) a.setAttribute( 'data-lp-test', '1' );
			return !! a;
		} );
		t.check( 'the post\'s link is in the editor body (premise)', inBody );
		const before = page.url();
		await page.click( '#minn-editor-body a[data-lp-test]' );
		await page.waitForTimeout( 800 );
		t.check( 'a link in the post does not open the Legacy Pack offer', ! ( await offerUp() ) );
		t.check( 'and the editor stays where it was', page.url() === before, page.url() );
		await dismiss();
	} finally {
		await deletePost( page, postId );
	}
	await t.done( browser, errors );
} )();
