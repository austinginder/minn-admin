/**
 * Product categories from the store: the Products toolbar's Categories
 * button and the palette command open the Terms manager already switched
 * to product_cat, where a category can be added and deleted. Checked as
 * an Administrator and as a Shop manager (the role a store hands to the
 * people who run it). Verifies saved state over wc/v3; suite-created
 * categories are suite-deleted.
 */
const { launch, login, loginAs, reporter, BASE, autoConfirm } = require( './helpers' );

( async () => {
	const t = reporter( 'product-categories' );
	const { browser, page, errors } = await launch();
	await login( page );
	await autoConfirm( page );

	const restOn = ( pg, path, opts = {} ) => pg.evaluate( async ( a ) => {
		const r = await fetch( window.MINN.restUrl + a.path, {
			method: a.method || 'GET',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': window.MINN.nonce },
			credentials: 'same-origin',
			...( a.body ? { body: JSON.stringify( a.body ) } : {} ),
		} );
		return { status: r.status, body: await r.json().catch( () => null ) };
	}, { path, method: opts.method, body: opts.body } );

	const made = [];
	const findCat = async ( name ) => {
		const r = await restOn( page, 'wc/v3/products/categories?per_page=100&search=' + encodeURIComponent( name ) );
		return ( r.body || [] ).find( ( c ) => c.name === name ) || null;
	};

	// From the product list to the category manager, the way a person would.
	const openFromProducts = async ( pg ) => {
		await pg.goto( BASE + '/minn-admin/products', { waitUntil: 'domcontentloaded' } );
		await pg.waitForSelector( '#minn-product-cats', { timeout: 60000 } );
		await pg.click( '#minn-product-cats' );
		await pg.waitForSelector( '#minn-terms-table', { timeout: 60000 } );
		return pg.evaluate( () => ( {
			search: document.querySelector( '#minn-term-search' )?.placeholder || '',
			add: document.querySelector( '#minn-add-term' )?.textContent.trim() || '',
		} ) );
	};

	const addCategory = async ( pg, name ) => {
		await pg.click( '#minn-add-term' );
		await pg.waitForSelector( '.minn-term-edit' );
		await pg.type( '.minn-term-edit [data-tf="name"]', name );
		await pg.click( '.minn-term-edit [data-tsave]' );
		await pg.waitForFunction( ( n ) => [ ...document.querySelectorAll( '[data-term] .minn-row-title' ) ]
			.some( ( el ) => el.textContent.includes( n ) ), name, { timeout: 15000 } );
	};

	const deleteCategory = async ( pg, name ) => {
		pg.once( 'dialog', ( d ) => d.accept() );
		await pg.evaluate( ( n ) => {
			const row = [ ...document.querySelectorAll( '[data-term]' ) ]
				.find( ( r ) => r.querySelector( '.minn-row-title' ).textContent.includes( n ) );
			row.querySelector( '.minn-row-more' ).click();
		}, name );
		await pg.waitForTimeout( 200 );
		const clicked = await pg.evaluate( () => {
			const btn = [ ...document.querySelectorAll( 'button' ) ]
				.find( ( b ) => ! b.closest( '#minn-terms-table' ) && b.textContent.trim().startsWith( 'Delete' ) );
			if ( btn ) btn.click();
			return !! btn;
		} );
		if ( clicked ) {
			await pg.waitForFunction( ( n ) => document.body.textContent.includes( `Deleted “${ n }”` ), name, { timeout: 15000 } );
		}
		return clicked;
	};

	try {
		/* ===== Administrator ===== */
		const admin = await openFromProducts( page );
		t.check( 'Categories on the product list opens product categories', /product categor/i.test( admin.search ), JSON.stringify( admin ) );

		await addCategory( page, 'PC Suite Admin Cat' );
		const adminCat = await findCat( 'PC Suite Admin Cat' );
		if ( adminCat ) made.push( adminCat.id );
		t.check( 'an Administrator adds a product category', !! adminCat, adminCat ? '#' + adminCat.id : 'missing' );

		t.check( 'the row menu deletes it', await deleteCategory( page, 'PC Suite Admin Cat' ) );
		t.check( 'WooCommerce no longer has it', ! ( await findCat( 'PC Suite Admin Cat' ) ) );

		// The palette reaches the same place.
		await page.goto( BASE + '/minn-admin/overview', { waitUntil: 'domcontentloaded' } );
		await page.waitForFunction( () => window.MINN && window.MINN.nonce, null, { timeout: 20000 } );
		await page.keyboard.press( process.platform === 'darwin' ? 'Meta+k' : 'Control+k' );
		await page.waitForSelector( '#minn-palette-input, .minn-palette input', { timeout: 10000 } );
		await page.keyboard.type( 'product categories' );
		await page.waitForTimeout( 200 );
		await page.keyboard.press( 'Enter' );
		await page.waitForSelector( '#minn-terms-table', { timeout: 60000 } );
		const viaPalette = await page.evaluate( () => document.querySelector( '#minn-term-search' )?.placeholder || '' );
		t.check( 'the palette opens product categories', /product categor/i.test( viaPalette ), viaPalette );

		/* ===== Shop manager ===== */
		const mgr = await loginAs( browser, 'minn-shopmgr', 'minn-shopmgr-pass-1' );
		await autoConfirm( mgr.page );
		const mgrErrors = [];
		mgr.page.on( 'pageerror', ( e ) => mgrErrors.push( e.message ) );
		const shop = await openFromProducts( mgr.page );
		t.check( 'a Shop manager reaches product categories from Products', /product categor/i.test( shop.search ), JSON.stringify( shop ) );
		await addCategory( mgr.page, 'PC Suite Shop Cat' );
		const shopCat = await findCat( 'PC Suite Shop Cat' );
		if ( shopCat ) made.push( shopCat.id );
		t.check( 'a Shop manager adds a product category', !! shopCat, shopCat ? '#' + shopCat.id : 'missing' );
		t.check( 'a Shop manager deletes it', await deleteCategory( mgr.page, 'PC Suite Shop Cat' ) && ! ( await findCat( 'PC Suite Shop Cat' ) ) );
		t.check( 'no page errors as a Shop manager', ! mgrErrors.length, mgrErrors.join( ' | ' ) );
		await mgr.ctx.close();

		/* ===== Editor: no store, no button ===== */
		const ed = await loginAs( browser, 'minn-editor', 'minn-editor-pass-1' );
		const edCaps = await ed.page.evaluate( () => ( { productTerms: !! window.MINN.caps.productTerms, products: !! window.MINN.caps.products } ) );
		t.check( 'an Editor is not offered product categories', ! edCaps.productTerms, JSON.stringify( edCaps ) );
		await ed.ctx.close();
	} finally {
		for ( const id of made ) {
			await restOn( page, `wc/v3/products/categories/${ id }?force=true`, { method: 'DELETE' } ).catch( () => {} );
		}
	}
	await t.done( browser, errors );
} )();
