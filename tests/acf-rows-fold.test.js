/**
 * A long ACF repeater folds its rows to one summary line each, and a short
 * taxonomy inside a row edits as a select (single) or switches (multi)
 * instead of being left to wp-admin. The summary reads the row's date, its
 * picks and the switches that are on, and follows every kind of edit. A
 * save stores the picked term ids in ACF's own shape and leaves the other
 * rows as they were; a term id that is not one of the taxonomy's is
 * refused. The mu-fixture option minn_test_nobody_type arms a minn_nobody
 * type whose group carries the minn_nb_dates repeater over the
 * minn_nb_slot taxonomy.
 */
const { BASE, launch, login, reporter, onExit } = require( './helpers' );

( async () => {
	const { browser, page, errors } = await launch();
	const t = reporter( 'acf-rows-fold' );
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

	const setOpt = async ( v ) => {
		for ( let attempt = 1; attempt <= 5; attempt++ ) {
			await rest( 'wp/v2/settings', 'POST', { minn_test_nobody_type: v } );
			const r = await rest( 'wp/v2/settings?_cb=' + Math.random() );
			if ( r.body && r.body.minn_test_nobody_type === v ) return true;
			await page.waitForTimeout( 800 );
		}
		return false;
	};

	const made = { item: 0 };
	const cleanup = async () => {
		if ( made.item ) await rest( `wp/v2/minn-nobody/${ made.item }?force=true`, 'DELETE' ).catch( () => {} );
		await setOpt( '' ).catch( () => {} );
	};
	onExit( () => {} );

	const stored = async () => {
		const r = await rest( `wp/v2/minn-nobody/${ made.item }?context=edit&_fields=minn_acf&_cb=${ Math.random() }` );
		return ( ( r.body && r.body.minn_acf ) || {} ).minn_nb_dates || [];
	};

	try {
		t.check( 'fixture armed', await setOpt( '1' ), '' );
		// Fresh boot so the type and its taxonomy are registered for the app.
		await page.goto( `${ BASE }/minn-admin/overview`, { waitUntil: 'domcontentloaded' } );
		await page.waitForSelector( '.minn-scroll', { timeout: 15000 } );
		const slots = await rest( 'wp/v2/minn-nb-slots?per_page=20&_fields=id,name' );
		const byName = Object.fromEntries( ( slots.body || [] ).map( ( s ) => [ s.name, s.id ] ) );
		t.check( 'the slot terms exist', byName.Evening && byName.Matinee && byName.Gala, JSON.stringify( slots.body ) );

		const row = ( date, slot, tags, sold ) => ( { values: { minn_nb_date: date, minn_nb_slot: String( slot ), minn_nb_tags: tags.map( String ), minn_nb_sold: sold, minn_nb_note: '' } } );
		const item = await rest( 'wp/v2/minn-nobody', 'POST', { title: 'Zz folded rows', status: 'draft' } );
		made.item = item.body.id;
		const seeded = await rest( `wp/v2/minn-nobody/${ made.item }`, 'POST', { minn_acf: { minn_nb_dates: [
			row( '2026-11-18', byName.Evening, [ byName.Gala ], false ),
			row( '2026-11-19', byName.Evening, [], false ),
			row( '2026-11-21', byName.Matinee, [], true ),
			row( '2026-11-21', byName.Evening, [], false ),
		] } } );
		t.check( 'four rows stored', seeded.status === 200 && ( await stored() ).length === 4, JSON.stringify( seeded.body && seeded.body.code ) );

		await page.goto( `${ BASE }/minn-admin/editor/minn-nobody/${ made.item }`, { waitUntil: 'domcontentloaded' } );
		const W = '#minn-editor-fields [data-pf$=":minn_nb_dates"]';
		await page.waitForSelector( `${ W } > .minn-rows-card`, { timeout: 60000 } );
		const cards = () => page.$$eval( `${ W } > .minn-rows-card`, ( cs ) => cs.map( ( c ) => ( { fold: c.classList.contains( 'fold' ), open: c.classList.contains( 'open' ), sum: ( c.querySelector( '.minn-rows-preview' ) || {} ).textContent || '' } ) ) );
		const first = await cards();
		t.check( 'more than three rows start folded', first.length === 4 && first.every( ( c ) => c.fold && ! c.open ), JSON.stringify( first ) );
		t.check( 'a folded row reads its date with the weekday, its slot and its picks', /Wed/.test( first[ 0 ].sum ) && /Nov 18, 2026/.test( first[ 0 ].sum ) && first[ 0 ].sum.includes( 'Evening' ) && first[ 0 ].sum.includes( 'Gala' ), first[ 0 ].sum );
		t.check( 'a switch that is on shows by its label', first[ 2 ].sum.includes( 'Matinee' ) && first[ 2 ].sum.includes( 'Sold out' ), first[ 2 ].sum );

		await page.click( `${ W } > .minn-rows-card:nth-child(2) .minn-rows-toggle` );
		await page.waitForSelector( `${ W } [data-rowsub="1:minn_nb_slot"]`, { timeout: 5000 } );
		t.check( 'the taxonomy fields edit in the row', !! ( await page.$( `${ W } [data-rowsub="1:minn_nb_tags"]` ) ), '' );
		await page.click( `${ W } [data-rowsub="1:minn_nb_slot"]` );
		await page.waitForTimeout( 300 );
		const listed = await page.$$eval( '.minn-ac-panel:not([hidden]) .minn-ac-item', ( os ) => os.map( ( o ) => o.textContent.trim() ).filter( Boolean ) );
		t.check( 'the slot select lists the terms by name', listed.join( ',' ).includes( 'Evening,Gala,Matinee' ), JSON.stringify( listed ) );
		await page.locator( '.minn-ac-panel:not([hidden])' ).getByText( 'Matinee', { exact: true } ).first().click();
		await page.waitForTimeout( 300 );
		await page.locator( `${ W } [data-rowsub="1:minn_nb_tags"]` ).getByText( 'Gala', { exact: true } ).first().click();
		await page.waitForTimeout( 300 );
		const after = ( await cards() )[ 1 ].sum;
		t.check( 'the summary follows a select pick and a switch', after.includes( 'Matinee' ) && after.includes( 'Gala' ) && ! after.includes( 'Evening' ), after );

		await page.click( '#minn-save-draft-btn' );
		await page.waitForTimeout( 3500 );
		const rows = await stored();
		const v1 = ( rows[ 1 ] || {} ).values || {};
		const v0 = ( rows[ 0 ] || {} ).values || {};
		t.check( 'the picked slot and tag are stored as term ids', String( v1.minn_nb_slot ) === String( byName.Matinee ) && JSON.stringify( ( v1.minn_nb_tags || [] ).map( String ) ) === JSON.stringify( [ String( byName.Gala ) ] ), JSON.stringify( v1 ) );
		t.check( 'the other rows are as they were', String( v0.minn_nb_slot ) === String( byName.Evening ) && ( rows[ 3 ] || {} ).values && String( rows[ 3 ].values.minn_nb_slot ) === String( byName.Evening ), JSON.stringify( rows.map( ( r ) => r.values && r.values.minn_nb_slot ) ) );

		// A term id the taxonomy does not have is refused, keeping the stored one.
		const bad = await rest( `wp/v2/minn-nobody/${ made.item }`, 'POST', { minn_acf: { minn_nb_dates: rows.map( ( r, i ) => ( i === 0 ? { __idx: r.__idx, values: Object.assign( {}, r.values, { minn_nb_slot: '999999' } ) } : r ) ) } } );
		const kept = ( ( await stored() )[ 0 ] || {} ).values || {};
		t.check( 'a foreign term id is not stored', String( kept.minn_nb_slot ) === String( byName.Evening ), JSON.stringify( { status: bad.status, kept: kept.minn_nb_slot } ) );

		// A new row opens, so there is something to fill in.
		await page.click( `${ W } [data-radd]` );
		await page.waitForTimeout( 300 );
		const grown = await cards();
		t.check( 'an added row opens, the others stay folded', grown.length === 5 && grown[ 4 ].open && ! grown[ 0 ].open, JSON.stringify( grown.map( ( c ) => c.open ) ) );
	} catch ( e ) {
		t.check( 'suite ran to the end', false, e.message );
	} finally {
		await cleanup();
		await t.done( browser, errors );
	}
} )();
