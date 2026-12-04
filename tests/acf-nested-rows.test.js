/**
 * Lists inside rows: an ACF repeater inside a flexible-content section (a
 * section's cards) and one more level down (each card's links) edit as
 * nested copies of the rows control, and rich text in a row opens the
 * rich-text modal. Each copy answers only for its own elements, so typing in
 * a card never writes into the section, and every level merges against the
 * rows it stored: a sub the form can't draw (a post object) follows its card
 * through a reorder, and a structural edit made after a save lands on the
 * right row.
 *
 * The fixture is armed by the minn_test_nested_rows option (the dev
 * fixtures mu-plugin registers the "Nested rows lab" group on pages). It
 * needs ACF Pro; without it, or without the fixture, the suite SKIPs.
 */
const { launch, login, reporter, BASE, onExit } = require( './helpers' );

( async () => {
	const t = reporter( 'acf-nested-rows' );
	const { browser, page, errors } = await launch();
	await login( page );
	await page.goto( BASE + '/minn-admin/', { waitUntil: 'domcontentloaded' } );
	await page.waitForFunction( () => window.MINN, null, { timeout: 20000 } );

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
			await rest( 'wp/v2/settings', 'POST', { minn_test_nested_rows: v } );
			const r = await rest( 'wp/v2/settings?_cb=' + Math.random() );
			if ( r.body && r.body.minn_test_nested_rows === v ) return true;
			await page.waitForTimeout( 800 );
		}
		return false;
	};

	const made = { page: 0, post: 0 };
	const cleanup = async () => {
		if ( made.page ) await rest( `wp/v2/pages/${ made.page }?force=true`, 'DELETE' ).catch( () => {} );
		if ( made.post ) await rest( `wp/v2/posts/${ made.post }?force=true`, 'DELETE' ).catch( () => {} );
		await setOpt( '' ).catch( () => {} );
	};
	onExit( () => {} );

	const F = 'minn_nr_sections';
	try {
		if ( ! await setOpt( '1' ) ) {
			console.log( 'SKIP: the minn_test_nested_rows setting is not registered (dev fixtures mu-plugin)' );
			await browser.close().catch( () => {} );
			process.exit( 0 );
		}
		const fields = await rest( 'minn-admin/v1/acf/fields?post_type=pages&post_id=0' );
		let flex = null;
		for ( const g of ( ( fields.body && fields.body.groups ) || [] ) ) {
			flex = flex || ( g.fields || [] ).find( ( f ) => f.name === F && f.type === 'flex' );
		}
		if ( ! flex ) {
			console.log( 'SKIP: no nested-rows lab on pages (ACF Pro required)' );
			await cleanup();
			await browser.close().catch( () => {} );
			process.exit( 0 );
		}

		// The schema: a list inside the section, and one inside each card.
		const cardsSub = ( flex.layouts.cards.subfields || [] ).find( ( s ) => s.name === 'cards' ) || {};
		const types = Object.fromEntries( ( cardsSub.subfields || [] ).map( ( s ) => [ s.name, s.type ] ) );
		t.check( 'a repeater inside a section ships as a rows sub', cardsSub.type === 'rows', cardsSub.type );
		t.check( 'its rich text, photo and own list ship as subs',
			types.blurb === 'wysiwyg' && types.photo === 'image' && types.links === 'rows', JSON.stringify( types ) );
		t.check( 'the sub it cannot draw is counted', cardsSub.subLocked === 1, String( cardsSub.subLocked ) );
		t.check( 'server-only keys stay off the client',
			! ( 'subs' in cardsSub ) && ! ( '_acf' in cardsSub ) && ! ( 'key' in cardsSub ), Object.keys( cardsSub ).join( ',' ) );

		// Seed through ACF's own REST field, including the post object Minn
		// never renders.
		const rel = await rest( 'wp/v2/posts', 'POST', { title: 'Nested rows related', status: 'draft' } );
		made.post = rel.body.id;
		const seed = await rest( 'wp/v2/pages', 'POST', {
			title: 'Nested rows suite', status: 'draft',
			acf: { [ F ]: [ {
				acf_fc_layout: 'cards',
				heading: 'Seeded heading',
				cards: [
					{ name: 'Alpha', blurb: '<p>Alpha blurb</p>', related: made.post, links: [ { label: 'A1' }, { label: 'A2' } ] },
					{ name: 'Beta', blurb: '<p>Beta blurb</p>', links: [ { label: 'B1' } ] },
				],
			} ] },
		} );
		made.page = seed.body && seed.body.id;
		t.check( 'a page with nested lists exists', seed.status === 201 && !! made.page, String( seed.status ) );

		const readRaw = async () => ( await rest( `wp/v2/pages/${ made.page }?context=edit&_fields=acf` ) ).body.acf[ F ];
		const relatedId = ( v ) => ( v && typeof v === 'object' ? v.ID : parseInt( v, 10 ) ) || 0;
		const save = async () => {
			const wait = page.waitForResponse( ( res ) =>
				res.request().method() === 'POST' && new RegExp( 'wp/v2/pages/' + made.page ).test( res.url() ), { timeout: 20000 } );
			await page.keyboard.press( 'Meta+s' );
			await wait;
			await page.waitForTimeout( 600 );
		};
		const outer = `[data-pf$=":${ F }"][data-ftype="flex"]`;
		const cards = `${ outer } [data-rowsub="0:cards"]`;
		const openPanel = async () => {
			if ( await page.$( outer ) ) return;
			await page.waitForSelector( '[data-side-door="panel:acf"]', { timeout: 30000 } );
			await page.click( '[data-side-door="panel:acf"]' );
			await page.waitForSelector( outer, { timeout: 15000 } );
		};
		const openSection = async () => {
			if ( await page.$( `${ outer } > .minn-rows-card.open` ) ) return;
			await page.click( `${ outer } > .minn-rows-card .minn-rows-toggle` );
			await page.waitForSelector( cards, { timeout: 5000 } );
		};

		for ( let i = 0; i < 4; i++ ) {
			try {
				await page.goto( `${ BASE }/minn-admin/editor/pages/${ made.page }`, { waitUntil: 'domcontentloaded' } );
				await page.waitForSelector( '#minn-editor-body, .minn-editor', { timeout: 20000 } );
				break;
			} catch ( e ) {
				console.log( '  (editor load retry)' );
			}
		}
		await openPanel();
		t.check( 'the section head lists its cards by name',
			/Alpha, Beta/.test( await page.$eval( `${ outer } > .minn-rows-card .minn-rows-preview`, ( e ) => e.textContent ) ) );
		await openSection();
		t.check( 'the cards render as their own row cards',
			( await page.$$( `${ cards } > .minn-rows-card` ) ).length === 2 );
		t.check( 'each card draws its own list of links',
			( await page.$$( `${ cards } [data-rowsub="0:links"] > .minn-rows-card` ) ).length === 2
			&& ( await page.$$( `${ cards } [data-rowsub="1:links"] > .minn-rows-card` ) ).length === 1 );

		// Typing in a card writes the card, never the section's own sub of a
		// colliding key, and the section's summary follows.
		await page.click( `${ cards } [data-rowsub="1:name"]`, { clickCount: 3 } );
		await page.keyboard.type( 'Beta edited' );
		await page.waitForTimeout( 200 );
		t.check( 'the section summary tracks typing in a card',
			/Beta edited/.test( await page.$eval( `${ outer } > .minn-rows-card .minn-rows-preview`, ( e ) => e.textContent ) ) );

		// Reorder the cards, then add a link to Alpha (now second).
		await page.click( `${ cards } > .minn-rows-card:nth-of-type(1) [data-rmv="0:1"]` );
		await page.waitForTimeout( 300 );
		await page.click( `${ cards } [data-rowsub="1:links"] > [data-radd]` );
		await page.waitForTimeout( 200 );
		await page.type( `${ cards } [data-rowsub="1:links"] [data-rowsub="2:label"]`, 'A3' );
		await save();
		let raw = await readRaw();
		let list = raw[ 0 ].cards;
		t.check( 'the cards saved in their new order with the edit',
			list[ 0 ].name === 'Beta edited' && list[ 1 ].name === 'Alpha', list.map( ( c ) => c.name ).join( ',' ) );
		t.check( 'rich text sent back as served stayed with its card',
			/Beta blurb/.test( list[ 0 ].blurb ) && /Alpha blurb/.test( list[ 1 ].blurb ) );
		t.check( 'the sub the form cannot draw followed its card',
			relatedId( list[ 1 ].related ) === made.post && ! relatedId( list[ 0 ].related ), JSON.stringify( [ list[ 0 ].related, list[ 1 ].related ] ) );
		t.check( 'the link added two levels down saved',
			JSON.stringify( list[ 1 ].links.map( ( l ) => l.label ) ) === '["A1","A2","A3"]'
			&& JSON.stringify( list[ 0 ].links.map( ( l ) => l.label ) ) === '["B1"]', JSON.stringify( list.map( ( c ) => c.links.map( ( l ) => l.label ) ) ) );
		t.check( 'the section\'s own text is untouched', raw[ 0 ].heading === 'Seeded heading', raw[ 0 ].heading );

		// After that save, a structural edit two levels down must land on
		// the row it names (the nested lists re-anchor with the save).
		await openPanel();
		await openSection();
		await page.click( `${ cards } [data-rowsub="1:links"] > .minn-rows-card:nth-of-type(1) [data-rdel="0"]` );
		await page.waitForTimeout( 200 );
		await save();
		raw = await readRaw();
		list = raw[ 0 ].cards;
		t.check( 'a delete after a save removes the right link',
			JSON.stringify( list[ 1 ].links.map( ( l ) => l.label ) ) === '["A2","A3"]', JSON.stringify( list[ 1 ].links ) );
		t.check( 'the hidden sub survived the second save', relatedId( list[ 1 ].related ) === made.post );

		// Rich text in a card: the modal edits it, the panel comes back.
		await openPanel();
		await openSection();
		await page.click( `${ cards } [data-rowsub="0:blurb"] [data-rt-edit]` );
		await page.waitForSelector( '.minn-rt [contenteditable]', { timeout: 5000 } );
		await page.click( '.minn-rt [contenteditable]' );
		await page.keyboard.press( 'Meta+ArrowDown' );
		await page.keyboard.type( ' and more' );
		await page.click( '.minn-rt button:has-text("Apply")' );
		await page.waitForTimeout( 500 );
		await openPanel();
		await save();
		raw = await readRaw();
		t.check( 'rich text edited in a card saved to that card',
			/and more/.test( raw[ 0 ].cards[ 0 ].blurb ) && ! /and more/.test( raw[ 0 ].cards[ 1 ].blurb ), raw[ 0 ].cards[ 0 ].blurb );
	} catch ( e ) {
		t.check( 'suite ran to completion', false, e.message );
	} finally {
		await cleanup();
		t.done( browser, errors );
	}
} )();
