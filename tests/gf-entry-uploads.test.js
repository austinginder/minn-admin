/**
 * Uploads on the entry page (/gravity-forms/entry/{id}).
 *
 * A multi-file upload answer holds one address per line. It reads as a
 * file list under its own label (not as the message), each photo on this
 * site as a thumbnail that loads, every other file as a link named after
 * the file. A protected Gravity Forms download (index.php?gf-download=…)
 * is named after the file in its parameter, never "index.php". An image
 * address typed into a website field is a plain link: nothing loads from
 * another site when the entry opens. Nor from this site: an address that
 * names an image but runs a script (admin-ajax.php?…&f=a.jpg, a query on
 * the front page) stays a link, so opening an entry can't make staff's
 * browser send a request a visitor wrote. Only files under uploads and the
 * protected download shape show as pictures.
 *
 * Fixtures: the suite adds a disposable form (name, email, a multi-file
 * upload, a website field) and one entry over gf/v2, pointing the upload
 * at an image already in the media library, and force-deletes both in
 * finally.
 */
const { BASE, launch, login, reporter } = require( './helpers' );

( async () => {
	const t = reporter( 'gf-entry-uploads' );
	const { browser, page, errors } = await launch();
	await login( page );

	const api = ( route, opts = {} ) => page.evaluate( async ( a ) => {
		const r = await fetch( window.MINN.restUrl + a.route, {
			method: a.method || 'GET',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': window.MINN.nonce },
			...( a.body ? { body: JSON.stringify( a.body ) } : {} ),
		} );
		return { status: r.status, body: await r.json().catch( () => null ) };
	}, { route, ...opts } );

	// Off-site loads are what the website-field check is about.
	const offsite = [];
	const probes = [];
	page.on( 'request', ( r ) => {
		if ( /example\.net/.test( r.url() ) ) offsite.push( r.url() );
		if ( /minn_suite_probe/.test( r.url() ) ) probes.push( r.url() );
	} );

	const stamp = String( Date.now() ).slice( -6 );
	let formId = 0;
	let entryId = 0;
	try {
		const media = await api( 'wp/v2/media?media_type=image&per_page=1&_fields=source_url' );
		const photo = media.body && media.body[ 0 ] && media.body[ 0 ].source_url;
		t.check( 'the media library has a photo to point at', !! photo, String( photo ) );

		const form = await api( 'gf/v2/forms', { method: 'POST', body: {
			title: 'Uploads suite ' + stamp,
			fields: [
				{ id: 1, type: 'text', label: 'Name' },
				{ id: 2, type: 'email', label: 'Email' },
				{ id: 3, type: 'fileupload', label: 'Photos or plans', multipleFiles: true },
				{ id: 4, type: 'website', label: 'Website' },
				{ id: 5, type: 'website', label: 'Ajax site' },
				{ id: 6, type: 'website', label: 'Front site' },
				{ id: 7, type: 'website', label: 'Path site' },
				{ id: 8, type: 'website', label: 'Invoice site' },
			],
		} } );
		formId = form.body && form.body.id;
		t.check( 'a disposable form', !! formId, JSON.stringify( form.status ) );

		const site = new URL( BASE ).origin;
		const token = `${ site }/index.php?gf-download=2026%2F01%2Fsite-plan.pdf&form-id=${ formId }&field-id=3&hash=suite${ stamp }`;
		const entry = await api( 'gf/v2/entries', { method: 'POST', body: {
			form_id: formId,
			1: 'Uma Suite' + stamp,
			2: 'uma' + stamp + '@example.org',
			// gf/v2 takes a multi-file answer as the list itself; a JSON string
			// would be stored as one file named after the whole string.
			3: [ photo, token ],
			4: 'https://example.net/pixel.png',
			// Same-site addresses that name an image but run a script.
			5: `${ site }/wp-admin/admin-ajax.php?action=minn_suite_probe&f=a.jpg`,
			6: `${ site }/?minn_suite_probe=1&f=a.jpg`,
			7: `${ site }/wp-admin/admin-post.php/a.jpg?action=minn_suite_probe`,
			8: 'https://example.net/dl.php?f=invoice.pdf',
		} } );
		entryId = entry.body && entry.body.id;
		t.check( 'a disposable entry', !! entryId, JSON.stringify( entry.status ) );

		await page.goto( `${ BASE }/minn-admin/gravity-forms/entry/${ entryId }`, { waitUntil: 'domcontentloaded' } );
		await page.waitForSelector( '.minn-entry-page .minn-ep-answers', { timeout: 30000 } );
		await page.waitForFunction( () => [ ...document.querySelectorAll( '.minn-ep-thumb img' ) ].every( ( i ) => i.complete ), null, { timeout: 15000 } ).catch( () => {} );

		const view = await page.$eval( '.minn-entry-page', ( el ) => {
			const row = [ ...el.querySelectorAll( '.minn-ep-answer' ) ].find( ( a ) => a.querySelector( 'dt' ).textContent.trim() === 'Photos or plans' );
			const site = [ ...el.querySelectorAll( '.minn-ep-answer' ) ].find( ( a ) => a.querySelector( 'dt' ).textContent.trim() === 'Website' );
			return {
				inAnswers: !! row,
				asMessage: [ ...el.querySelectorAll( '.minn-ep-message' ) ].some( ( m ) => /https?:\/\//.test( m.textContent ) ),
				thumbs: row ? [ ...row.querySelectorAll( '.minn-ep-thumb img' ) ].map( ( i ) => ( { loaded: i.complete && i.naturalWidth > 0, alt: i.alt } ) ) : [],
				links: row ? [ ...row.querySelectorAll( '.minn-ep-thumb-files a' ) ].map( ( a ) => a.textContent.trim() ) : [],
				siteImg: site ? !! site.querySelector( 'img' ) : null,
				siteLink: site ? ( site.querySelector( 'a' ) || {} ).href : null,
				scriptImgs: [ 'Ajax site', 'Front site', 'Path site' ].map( ( label ) => {
					const a = [ ...el.querySelectorAll( '.minn-ep-answer' ) ].find( ( x ) => x.querySelector( 'dt' ).textContent.trim() === label );
					return a ? ( a.querySelector( 'img' ) ? 'img' : ( a.querySelector( 'a' ) ? 'link' : 'none' ) ) : 'missing';
				} ),
				invoice: ( () => {
					const a = [ ...el.querySelectorAll( '.minn-ep-answer' ) ].find( ( x ) => x.querySelector( 'dt' ).textContent.trim() === 'Invoice site' );
					return a && a.querySelector( 'a' ) ? a.querySelector( 'a' ).textContent.trim() : '';
				} )(),
			};
		} );
		t.check( 'the uploads sit under their label, not as the message', view.inAnswers && ! view.asMessage, JSON.stringify( view ) );
		t.check( 'the photo on this site shows as a thumbnail that loads', 1 === view.thumbs.length && view.thumbs[ 0 ].loaded, JSON.stringify( view.thumbs ) );
		t.check( 'a protected download is named after its file', view.links.includes( 'site-plan.pdf' ) && ! view.links.some( ( l ) => /index\.php/.test( l ) ), JSON.stringify( view.links ) );
		t.check( 'an image address in a website field stays a link', false === view.siteImg && /example\.net/.test( String( view.siteLink ) ), JSON.stringify( view ) );
		t.check( 'nothing loads from another site', 0 === offsite.length, JSON.stringify( offsite ) );
		t.check( 'an image name on a script address stays a link', view.scriptImgs.every( ( k ) => 'link' === k ), JSON.stringify( view.scriptImgs ) );
		t.check( 'opening the entry sends none of those requests', 0 === probes.length, JSON.stringify( probes ) );
		t.check( 'a file on another site is labelled with its site', /^example\.net\//.test( view.invoice ), view.invoice );

	} finally {
		if ( entryId ) await api( `gf/v2/entries/${ entryId }?force=1`, { method: 'DELETE' } ).catch( () => {} );
		if ( formId ) await api( `gf/v2/forms/${ formId }?force=1`, { method: 'DELETE' } ).catch( () => {} );
	}

	await t.done( browser, errors );
} )();
