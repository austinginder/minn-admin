/**
 * A plugin surface that sets detail.page opens its records as full pages.
 *
 * Fixture `minn_test_record_page` (minn-dev-fixtures.php) registers a
 * surface of dense records: per-book kv-tables, long links, code rows with
 * copy buttons, a note edit field, a `when`-gated action and a DELETE. The
 * row click goes to /{surface}/{id} instead of the modal; the page draws the
 * sectionsRoute model across the width (the kv-tables side by side, each
 * link on one line), saves the note, fills the edit form from the sections
 * route's `item` when reached by a link with no list loaded, steps through
 * the list, runs actions, returns to the list after a delete, and works for
 * an id that is not a number.
 */
const { execSync } = require( 'child_process' );
const fs = require( 'fs' );
const os = require( 'os' );
const path = require( 'path' );
const { BASE, WP, launch, login, reporter } = require( './helpers' );

const wp = ( args ) => execSync( `wp --path=${ WP } ${ args }`, { stdio: [ 'ignore', 'pipe', 'ignore' ], timeout: 60000 } ).toString().trim();
const SID = 'minn-record-fixture';

const rest = ( page, route, method = 'GET', body = null ) => page.evaluate( async ( { route, method, body } ) => {
	const r = await fetch( window.MINN.restUrl + route, {
		method,
		headers: { 'X-WP-Nonce': window.MINN.nonce, 'Content-Type': 'application/json' },
		body: body ? JSON.stringify( body ) : undefined,
	} );
	let json = null;
	try { json = await r.json(); } catch ( e ) { /* empty */ }
	return { status: r.status, json };
}, { route, method, body } );

const pageReady = ( page ) => page.waitForFunction(
	() => document.querySelector( '.minn-record-page' ) && ! document.querySelector( '.minn-record-page .minn-loading' ),
	null, { timeout: 20000 } );

( async () => {
	const { browser, page, errors } = await launch();
	const t = reporter( 'surface-record-page' );
	try {
		wp( 'option delete minn_test_record_rows' );
		wp( 'option update minn_test_record_page 1' );
		await page.setViewportSize( { width: 1440, height: 900 } );
		await login( page );

		/* ===== Row click opens the page, not the modal ===== */
		await page.goto( `${ BASE }/minn-admin/${ SID }`, { waitUntil: 'domcontentloaded' } );
		await page.waitForFunction( () => ( document.querySelector( '.minn-table' )?.textContent || '' ).includes( 'Tuesday group' ), null, { timeout: 20000 } );
		await page.evaluate( () => {
			const row = [ ...document.querySelectorAll( '.minn-table-row' ) ].find( ( r ) => r.textContent.includes( 'Tuesday group' ) );
			if ( row ) row.click();
		} );
		await pageReady( page );
		t.check( 'row click goes to /{surface}/{id}', page.url().endsWith( `/minn-admin/${ SID }/7` ), page.url() );
		t.check( 'no detail modal opened', ! ( await page.$( '#minn-modal-overlay' ) ) );

		const shape = await page.evaluate( () => {
			const root = document.querySelector( '.minn-record-page' );
			const tables = [ ...root.querySelectorAll( '.minn-record-kv-grid table' ) ].map( ( x ) => x.getBoundingClientRect() );
			const links = [ ...root.querySelectorAll( 'a.minn-surface-val' ) ].map( ( a ) => a.getClientRects().length );
			return {
				width: Math.round( root.getBoundingClientRect().width ),
				title: root.querySelector( '.minn-modal-title' )?.textContent || '',
				pill: !! root.querySelector( '.minn-order-page-head .minn-status' ),
				cards: root.querySelectorAll( '.minn-record-body > .minn-order-sec' ).length,
				tables: tables.length,
				tablesInRow: tables.length > 1 && Math.abs( tables[ 0 ].top - tables[ 1 ].top ) < 2,
				links,
				copies: root.querySelectorAll( '[data-scopy]' ).length,
				note: root.querySelector( '[data-editfield="note"]' )?.value,
				actions: [ ...root.querySelectorAll( '.minn-order-head-actions [data-saction]' ) ].map( ( b ) => b.textContent.trim() ),
				step: root.querySelector( '.minn-modal-count' )?.textContent || '',
			};
		} );
		t.check( 'page runs wider than the wide modal', shape.width > 1000, String( shape.width ) );
		t.check( 'head carries the record title and status', 'Tuesday group' === shape.title && shape.pill, shape.title );
		t.check( 'one card per section plus the edit form', 5 === shape.cards, String( shape.cards ) );
		t.check( 'kv-tables sit side by side', 3 === shape.tables && shape.tablesInRow, JSON.stringify( shape ) );
		t.check( 'each long link fits on one line', 3 === shape.links.length && shape.links.every( ( n ) => 1 === n ), JSON.stringify( shape.links ) );
		t.check( 'code rows keep their copy buttons', 3 === shape.copies, String( shape.copies ) );
		t.check( 'edit field shows the stored note', 'Tuesday evening group' === shape.note, String( shape.note ) );
		t.check( 'actions in the head, when-gate honored', JSON.stringify( shape.actions ) === JSON.stringify( [ 'Mark reviewed', 'Delete' ] ), JSON.stringify( shape.actions ) );
		t.check( 'prev/next over the list', '1 / 2' === shape.step, shape.step );

		/* ===== Save the note ===== */
		await page.fill( '[data-editfield="note"]', 'Moved to Wednesdays' );
		await page.click( '#minn-rp-save' );
		await page.waitForFunction( () => document.querySelector( '[data-editfield="note"]' )?.value === 'Moved to Wednesdays' && ! document.querySelector( '#minn-rp-save[disabled]' ), null, { timeout: 15000 } );
		const stored = await rest( page, 'minn-admin/v1/minn-test/records/7/detail' );
		t.check( 'save writes the note', stored.json && stored.json.item && 'Moved to Wednesdays' === stored.json.item.note, JSON.stringify( stored.json && stored.json.item ) );
		t.check( 'still on the page after save', page.url().endsWith( `/${ SID }/7` ), page.url() );

		/* ===== Leave guard on an unsaved edit ===== */
		await page.fill( '[data-editfield="note"]', 'unsaved change' );
		const dirty = await page.evaluate( () => {
			document.querySelector( '#minn-rp-back' ).click();
			return location.pathname;
		} );
		await page.waitForSelector( '.minn-confirm-overlay', { timeout: 5000 } );
		t.check( 'an unsaved edit holds Back', dirty.endsWith( `/${ SID }/7` ) && page.url().endsWith( `/${ SID }/7` ), page.url() );
		// Stay, then put the note back so nothing is pending.
		await page.keyboard.press( 'Escape' );
		await page.waitForFunction( () => ! document.querySelector( '.minn-confirm-overlay' ), null, { timeout: 5000 } );
		await page.fill( '[data-editfield="note"]', 'Moved to Wednesdays' );

		/* ===== Next steps to the string id ===== */
		await page.click( '#minn-rp-next' );
		await page.waitForFunction( () => location.pathname.endsWith( '/K9X' ), null, { timeout: 10000 } );
		await pageReady( page );
		const second = await page.evaluate( () => ( {
			title: document.querySelector( '.minn-record-page .minn-modal-title' )?.textContent || '',
			note: document.querySelector( '[data-editfield="note"]' )?.value,
		} ) );
		t.check( 'next opens the record with a string id', 'Thursday group' === second.title && 'Thursday lunch' === second.note, JSON.stringify( second ) );

		/* ===== Reached by a link, no list loaded ===== */
		await page.goto( `${ BASE }/minn-admin/${ SID }/7`, { waitUntil: 'domcontentloaded' } );
		await pageReady( page );
		const cold = await page.evaluate( () => ( {
			note: document.querySelector( '[data-editfield="note"]' )?.value,
			reviewBtn: [ ...document.querySelectorAll( '.minn-order-head-actions [data-saction]' ) ].some( ( b ) => 'Mark reviewed' === b.textContent.trim() ),
		} ) );
		t.check( 'a cold load fills the edit form from the sections item', 'Moved to Wednesdays' === cold.note, String( cold.note ) );
		t.check( 'a cold load still decides when-gated actions', cold.reviewBtn );

		/* ===== A plain action reloads the page in place ===== */
		await page.evaluate( () => [ ...document.querySelectorAll( '.minn-order-head-actions [data-saction]' ) ].find( ( b ) => 'Mark reviewed' === b.textContent.trim() ).click() );
		await page.waitForFunction( () => ! [ ...document.querySelectorAll( '.minn-order-head-actions [data-saction]' ) ].some( ( b ) => 'Mark reviewed' === b.textContent.trim() ) && document.querySelector( '.minn-record-page' ) && ! document.querySelector( '.minn-record-page .minn-loading' ), null, { timeout: 15000 } );
		const reviewed = await page.evaluate( () => document.querySelector( '.minn-record-page' ).textContent.includes( 'Yes' ) );
		t.check( 'action ran and the page reloaded in place', reviewed && page.url().endsWith( `/${ SID }/7` ), page.url() );

		/* ===== Back returns to the list ===== */
		await page.click( '#minn-rp-back' );
		await page.waitForFunction( ( sid ) => location.pathname.endsWith( '/' + sid ) && document.querySelector( '.minn-table' ), SID, { timeout: 15000 } );
		t.check( 'Back returns to the list', true );

		/* ===== Row menu Open goes to the page too ===== */
		await page.evaluate( () => {
			const row = [ ...document.querySelectorAll( '.minn-table-row' ) ].find( ( r ) => r.textContent.includes( 'Thursday group' ) );
			row.dispatchEvent( new MouseEvent( 'contextmenu', { bubbles: true, clientX: 400, clientY: 300 } ) );
		} );
		await page.waitForFunction( () => [ ...document.querySelectorAll( 'button, [role="menuitem"]' ) ].some( ( b ) => 'Open' === b.textContent.trim() && b.offsetParent ), null, { timeout: 5000 } );
		await page.evaluate( () => [ ...document.querySelectorAll( 'button, [role="menuitem"]' ) ].find( ( b ) => 'Open' === b.textContent.trim() && b.offsetParent ).click() );
		await page.waitForFunction( () => location.pathname.endsWith( '/K9X' ), null, { timeout: 10000 } );
		await pageReady( page );
		t.check( 'row menu Open goes to the page', ! ( await page.$( '#minn-modal-overlay' ) ) );

		/* ===== Delete returns to the list ===== */
		page.once( 'dialog', ( d ) => d.accept() );
		await page.evaluate( () => [ ...document.querySelectorAll( '.minn-order-head-actions [data-saction]' ) ].find( ( b ) => 'Delete' === b.textContent.trim() ).click() );
		await page.waitForFunction( ( sid ) => location.pathname.endsWith( '/' + sid ) && ( document.querySelector( '.minn-table' )?.textContent || '' ).includes( 'Tuesday group' ), SID, { timeout: 15000 } );
		const left = await page.evaluate( () => document.querySelector( '.minn-table' ).textContent.includes( 'Thursday group' ) );
		t.check( 'a DELETE action returns to the list without the record', ! left );

		/* ===== Without sectionsRoute the descriptor problem is named ===== */
		const tmp = path.join( os.tmpdir(), 'minn-record-page-' + process.pid + '.php' );
		fs.writeFileSync( tmp, `<?php
$m = new ReflectionMethod( 'Minn_Admin_Surfaces', 'surface_problems' );
$m->setAccessible( true );
echo wp_json_encode( $m->invoke( null, array( 'label' => 'X', 'collection' => array( 'route' => 'a/b', 'detail' => array( 'page' => true ) ) ) ) );
` );
		let problems = '';
		try { problems = wp( `eval-file ${ tmp }` ); } finally { fs.unlinkSync( tmp ); }
		t.check( 'validator names detail.page without a sectionsRoute', problems.includes( 'detail.page without a sectionsRoute' ), problems.slice( 0, 300 ) );
	} catch ( e ) {
		t.check( 'suite ran without throwing', false, e.message );
	} finally {
		try { wp( 'option delete minn_test_record_page' ); } catch ( e ) { /* best-effort */ }
		try { wp( 'option delete minn_test_record_rows' ); } catch ( e ) { /* best-effort */ }
		await t.done( browser, errors );
	}
} )();
