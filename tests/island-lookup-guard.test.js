/**
 * The editor finds its islands and its own markers by reference, never by
 * what content can wear (no browser, <1 s).
 *
 * Post kses keeps class and data-*, so content can carry an element wearing
 * any of Minn's island classes (.minn-block-island, .minn-details-island,
 * .minn-buttons-island, .minn-cols-island, …), a data-island="K", or any
 * data-minn-* marker. Anything that reaches ed.islands[] must find its
 * island through isRealIsland(), islandOf() or islandByIdx() (an island Minn
 * rendered: contenteditable="false", not inside another island's preview),
 * and Minn's one-shot markers (upload placeholders, paste brackets, a rebuilt
 * table) carry this page's random token. Every other lookup by those classes
 * or markers is listed below with why it cannot steer a write: it only
 * excludes islands (a look-alike then makes Minn do less), a real-island test
 * follows it, or the marker only ever describes its own element.
 *
 * An island's preview is the same: content can wear .minn-island-preview
 * and data-preview="K" ahead of block K, so a render written into a preview
 * found that way lands in the post's text, and the save stores it. A preview
 * is reached through islandPreview() (the direct child of a real island),
 * isMinnPreview() or minnPreviewOf(), and the passes that sweep every preview
 * keep only those.
 *
 * A new bare lookup fails until it uses the helpers or is listed here with
 * its reason; a listed line that no longer exists fails too, so the list
 * stays true.
 */
const fs = require( 'fs' );
const path = require( 'path' );

const src = fs.readFileSync( path.join( __dirname, '..', 'assets', 'js', 'app.js' ), 'utf8' ).split( '\n' );
// Every Minn island class (minn-block-island, minn-details-island, …; not
// minn-island-preview and the other chrome inside an island).
const ISL = "minn-(?:[a-z]+-)*island(?![a-z-])";
// An island's preview, by class or by the index it carries.
const PREVIEW = "minn-island-preview(?![a-z-])";
const LOOKUP = new RegExp( [
	"(closest|querySelector(All)?|matches|\\$\\$?)\\(\\s*['`\"][^'`\"]*\\." + ISL,
	"classList\\.contains\\(\\s*'" + ISL + "'\\s*\\)",
	"\\[data-(island|block|shortcode)[\\]=]",
	"\\[data-minn-[a-z-]+",
	"dataset\\.minn[A-Z][A-Za-z]*",
	"(get|has)Attribute\\(\\s*'data-minn-",
	"(closest|querySelector(All)?|matches|\\$\\$?)\\(\\s*['`\"][^'`\"]*\\." + PREVIEW,
	"classList\\.(contains|add|remove|toggle)\\(\\s*'" + PREVIEW + "'",
	"\\[data-preview[\\]=]",
	"dataset\\.preview(?![A-Za-z])",
	"(get|has|set|remove)Attribute\\(\\s*'data-preview'",
].join( '|' ) );
// A lookup that tests what it found on the same line is the helpers'.
const GUARDED = /isRealIsland|islandOf\(|islandByIdx\(|isUploadPlaceholder|uploadPlaceholder\(|isPasteBracket|isMinnPreview|islandPreview\(|minnPreviewOf\(/;
const HELPER_ITSELF = /^(function |let n = |while \( n |return !! el && 1 === el\.nodeType && el\.classList)/;

// Trimmed source line => why it is safe.
const REVIEWED = {
	// The helpers themselves.
	"return !! el && 1 === el.nodeType && el.classList.contains( 'minn-block-island' )": 'isRealIsland() itself',
	"&& 0 === String( el.getAttribute( 'data-minn-upload' ) || '' ).indexOf( UPLOAD_KEY );": 'isUploadPlaceholder(): only this page\'s token',
	"return host ? $$( 'figure[data-minn-upload]', host ).find( ( f ) => f.getAttribute( 'data-minn-upload' ) === key ) || null : null;": 'uploadPlaceholder(): this page\'s key, under the editor body',
	"if ( ! island || ! island.classList.contains( 'minn-block-island' ) || 'false' !== island.getAttribute( 'contenteditable' ) ) return null;": 'previewIsland(): the same test',
	"return el.closest( '.minn-block-island' ) === island ? island : null;": 'previewIsland(): compares to a real island',
	"&& ! ( el.parentElement && el.parentElement.closest( '.minn-island-preview' ) );": 'isRealIsland(): exclusion',
	"return !! el && 1 === el.nodeType && el.classList.contains( 'minn-island-preview' )": 'isMinnPreview() itself: an island\'s own child or the Styles specimen, checked on the next line',
	"let n = el && el.closest ? el.closest( '.minn-island-preview' ) : null;": 'minnPreviewOf(): tested with isMinnPreview() before use',
	"while ( n && ! isMinnPreview( n ) ) n = n.parentElement ? n.parentElement.closest( '.minn-island-preview' ) : null;": 'minnPreviewOf() itself',
	"const preview = el && el.closest( '.minn-island-preview' );": 'previewIsland(): its parent must be a real island',
	"if ( island.parentElement && island.parentElement.closest( '.minn-island-preview' ) ) return null;": 'previewIsland(): exclusion',

	// Compared with, or asked of, an island already known to be real.
	"const isl = slot.parentElement.closest( '.minn-block-island' );": 'stampSlotDirtyFor: slot came from minnSlotOf(), isl is tested with isRealIsland() on the next line',
	"$$( '[data-minn-attrs]', clone ).forEach( ( el ) => el.removeAttribute( 'data-minn-attrs' ) );": 'classicHtml / copy: strips every marker from a clone (removal only)',
	"$$( '[data-minn-attrs]', root ).forEach( ( el ) => {": 'dropPageMarkers: strips this page\'s tokened marker from a Custom HTML block\'s save copy (removal only)',
	"if ( 0 === String( el.getAttribute( 'data-minn-attrs' ) ).indexOf( MINN_ATTRS_MARK ) ) el.removeAttribute( 'data-minn-attrs' );": 'dropPageMarkers: removes only a value carrying this page\'s token, from a save copy',
	"isl.dataset.minnSlotDirty = '1';": 'stampSlotDirtyFor: read only by flushSlotIsland, which takes real islands only',
	"const slots = $$( '.minn-slot', el ).filter( ( s ) => 'true' === s.getAttribute( 'contenteditable' ) && s.closest( '.minn-slot-island' ) === el );": 'flushSlotIsland: el is real; Minn-rendered slots of that island',
	"if ( el.classList.contains( 'minn-cols-island' ) ) {": 'flushSlotIsland: el is real',
	".filter( ( sl ) => 'true' === sl.getAttribute( 'contenteditable' ) && sl.closest( '.minn-slot-island' ) === island )": 'columnOp: island is real; Minn-rendered slots of that island',
	"if ( ! island || ! island.classList.contains( 'minn-buttons-island' ) ) return;": 'removeButtonsRow: island came from islandOf()',
	"if ( island.classList.contains( 'minn-slot-island' ) ) return;": 'armIslandRuns loop over real islands; exclusion',
	"if ( islandEl.classList.contains( 'minn-slot-island' ) ) flushSlotIsland( islandEl, ed.islands );": 'flushSlotIsland re-checks isRealIsland',
	"if ( ! colsIsland || ! colsIsland.classList.contains( 'minn-cols-island' ) || slot.closest( '.minn-slot-island' ) !== colsIsland ) return { slot: null, slots: [] };": 'islandSiblingSlots: colsIsland came from islandOf()',
	"return { slot, slots: $$( '.minn-slot', colsIsland ).filter( ( s ) => realSlot( s ) && s.closest( '.minn-slot-island' ) === colsIsland ) };": 'islandSiblingSlots: Minn-rendered slots of a real island',
	"if ( n.classList.contains( 'minn-slot-island' ) ) flushSlotIsland( n, islands );": 'flushSlotIsland re-checks isRealIsland',
	"const isSlotIsland = islandEl && islandEl.classList && islandEl.classList.contains( 'minn-slot-island' );": 'content editor: islandEl is the inspected real island',
	"const isSlot = insp.islandEl && insp.islandEl.classList && insp.islandEl.classList.contains( 'minn-slot-island' );": 'inspector: insp.islandEl is real',
	"if ( insp.islandEl && insp.islandEl.classList.contains( 'minn-slot-island' ) ) {": 'inspector: insp.islandEl is real',
	"if ( islandEl && islandEl.classList.contains( 'minn-details-island' ) ) {": 'inspector: islandEl is insp.islandEl or islandByIdx()',
	"if ( slot.closest( '.minn-slot-island' ) !== island ) return;": 'column menu: island came from islandOf()',

	// Exclusions: a look-alike only makes Minn do less.
	"if ( pre.closest( '.minn-block-island' ) ) return; // islands stay verbatim": 'exclusion: leaves code inside islands alone',
	"if ( blk && ! blk.closest( '.minn-block-island' ) && blk.getAttribute( 'contenteditable' ) !== 'false' ) {": 'exclusion',
	"return li && body.contains( li ) && ! li.closest( '.minn-block-island' ) ? li : null;": 'exclusion',
	"if ( ! fc || ! body.contains( fc ) || fc.closest( '.minn-block-island' ) ) return;": 'exclusion',
	"&& ! aEl.closest( '.minn-block-island' ) ) {": 'exclusion',
	"if ( ! code || code.closest( 'pre' ) || code.closest( '.minn-block-island' ) ) return null;": 'exclusion',
	"if ( a && ebody.contains( a ) && ! a.closest( '.minn-block-island' ) ) return openLinkPop( a );": 'exclusion: no link popover inside islands',
	"const inIsland = block.closest( '.minn-block-island' );": 'caret walk out of island chrome, no write',
	"if ( ! next || next.classList.contains( 'minn-block-island' ) ) {": 'landing paragraph check, no write',
	"if ( ! next || next.classList.contains( 'minn-block-island' ) ) return; // keep as the landing paragraph": 'landing paragraph check, no write',
	"|| last.classList.contains( 'minn-block-island' )": 'trailing paragraph check, no write',
	"} else if ( n.classList && n.classList.contains( 'minn-block-island' ) ) {": 'paste: a clipboard island pastes as its visible preview, never as an island',
	"const slotIdx = new Set( $$( '.minn-slot-island', body ).filter( isRealIsland ).map( ( el ) => parseInt( el.dataset.island, 10 ) ) );": 'guarded on the line',
	"if ( a.closest( '#minn-editor-body, .minn-island-preview, .minn-email-frame' ) ) return;": 'exclusion: leaves links in content and previews alone',
	"&& isMinnSlotIsland( s.parentElement && s.parentElement.closest( '.minn-block-island' ) )": 'isMinnSlot(): isMinnSlotIsland() tests it with isRealIsland()',
	"let w = el && el.closest ? el.closest( '.minn-block-island, .minn-slot' ) : null;": 'editWrapOf(): an island found here only makes Minn do less (preview chrome); a slot is taken only through isMinnSlot()',
	"while ( w && ! w.classList.contains( 'minn-block-island' ) && ! isMinnSlot( w ) ) {": 'editWrapOf() itself',
	"w = w.parentElement ? w.parentElement.closest( '.minn-block-island, .minn-slot' ) : null;": 'editWrapOf() itself',
	"if ( carrier && ! carrier.closest( '.minn-island-preview' ) && body.contains( carrier ) ) {": 'exclusion',
	"const prev = n.querySelector( '.minn-island-preview' );": 'paste: a clipboard island pastes as what its preview shows, never as an island',

	// Geometry, hover and preventDefault only.
	"if ( ! body.querySelector( '.minn-block-island .minn-block-island > .minn-island-chip' ) ) return;": 'chip layout early-out; the layout itself takes real islands',
	"for ( let anc = own.parentElement && own.parentElement.closest( '.minn-block-island' ); anc;": 'chip layout geometry only',
	"anc = anc.parentElement && anc.parentElement.closest( '.minn-block-island' ) ) {": 'chip layout geometry only',
	"if ( e.target.closest( '.minn-block-island[data-imgtool] > .minn-island-preview, .minn-block-island[data-cted] > .minn-island-preview' ) ) e.preventDefault();": 'preventDefault only',
	"const prev = e.target.closest( '.minn-block-island[data-imgtool] > .minn-island-preview, .minn-block-island[data-cted] > .minn-island-preview' );": 'preventDefault only',
	": ( ! cbadge0 && e.target.closest && e.target.closest( '.minn-block-island[data-cted] > .minn-island-preview' ) );": 'doorway: isRealIsland( parent ) checked next',
	": ( ! badge0 && e.target.closest && e.target.closest( '.minn-block-island[data-imgtool] > .minn-island-preview' ) );": 'doorway: isRealIsland( parent ) checked next',
	"const preview = e.target.closest && e.target.closest( '.minn-block-island > .minn-island-preview' );": 'context menu: isRealIsland( parent ) checked next',
	"const isl0 = e.target.closest && e.target.closest( '.minn-block-island[data-imgtool]' );": 'hover outline: isRealIsland checked next',
	"const tb = e.target.closest( '.minn-island-preview [data-acf-inline-fields]' );": 'ACF toolbar doorway: openAcfToolbarPop() takes its island through previewIsland()',
	"if ( e.target.closest( '.minn-island-run' ) && e.target.closest( '.minn-island-preview a[href]' ) ) e.preventDefault();": 'preventDefault only',

	// Markers that describe only their own element.
	"const offered = ( state.cache.pluginUpdates || {} )[ file + '.php' ] || btn.dataset.minnOffered || '';": 'plugin card button Minn rendered, not editor content',
	"if ( offered ) btn.dataset.minnOffered = offered;": 'plugin card button Minn rendered, not editor content',
	"const v = el && el.getAttribute ? el.getAttribute( 'data-minn-attrs' ) : null;": 'readMinnAttrs: only a value carrying this page\'s token is read',
	"if ( ! el.hasAttribute || ! el.hasAttribute( 'data-minn-attrs' ) ) return null;": 'takeMinnAttrs: reads through readMinnAttrs(), so a planted marker is dropped, not read',
	"const carrier = anchorEl && anchorEl.closest ? anchorEl.closest( '[data-minn-attrs]' ) : null;": 'Enter split: clears the marker off the empty half of the same block',
	"const stamp = carrier.dataset.minnAttrs;": 'Enter split: same block',
	"if ( sib && sib.dataset && sib.dataset.minnAttrs === stamp": 'Enter split: same block',
	"const mk = runAnchorEl && runAnchorEl.closest ? runAnchorEl.closest( '[data-minn-attrs]' ) : null;": 'island run Enter split: same block',
	"if ( blockEl && blockEl.tagName === 'P' && ! blockEl.dataset.minnAttrs && blockEl.textContent.trim() === '``' && upto.endsWith( '``' ) ) {": 'markdown shortcut: exclusion',
	"if ( ! blockEl || blockEl.tagName !== 'P' || blockEl.dataset.minnAttrs ) return;": 'markdown shortcut: exclusion',
	"if ( blockEl && blockEl.tagName === 'P' && ! blockEl.dataset.minnAttrs && blockEl.textContent.trim() === '--' && upto.endsWith( '--' ) ) {": 'markdown shortcut: exclusion',
	"$$( '[data-minn-acfimg]', clone ).forEach( ( n ) => {": 'clipboard copy: strips the markers',
	"$$( '[data-minn-acfimg]', preview ).forEach( ( n ) => {": 'armAcfImages: clears then re-stamps the markers on that island\'s preview',
	"const acfImg = e.target.closest( '.minn-island-preview [data-minn-acfimg]' );": 'ACF image doorway: opens a field of the island it sits in (previewIsland)',
	"if ( island ) editAcfMediaField( island, img.getAttribute( 'data-minn-acfimg' ), { id: img.getAttribute( 'data-minn-acfimg-id' ) } );": 'ACF image doorway: the island\'s own field',
	"const media = own ? acfMediaField( String( own.dataset.block || '' ), el.getAttribute( 'data-minn-acfimg' ) ) : null;": 'ACF image doorway: the island\'s own field',
	"const el = t && t.closest && t.closest( '.minn-island-preview [data-acf-inline-fields], .minn-island-preview [data-minn-acfimg]' );": 'hover only',
	"const readEl = preview.querySelector( '[data-minn-acf-read]' );": 'island runs: which of the island\'s own fields read inline',
	"const read = new Set( readEl ? readEl.getAttribute( 'data-minn-acf-read' ).split( /\\s+/ ) : [] );": 'island runs: the island\'s own fields',
	"const marked = editorBody.querySelector( `[data-minn-tbl=\"${ marker }\"]` );": 'table rebuild: one-shot marker with this page\'s token',
	"$$( '[data-minn-bkt]', clone ).filter( isPasteBracket ).forEach( ( el ) => el.removeAttribute( 'data-minn-bkt' ) );": 'guarded on the line',
	"const probe = box.querySelector( '[data-minn-slot-probe]' );": 'rtSlotClosers: the probe in an inert parse it just built from stored wrapper bytes and its own probe',
	"$$( '[data-minn-fill]', root ).forEach( ( el ) => {": 'adoptEditorMarkup: only a key carrying this page\'s token and still pending is filled, then the marker comes off',
	"const key = String( el.getAttribute( 'data-minn-fill' ) || '' );": 'adoptEditorMarkup: same',
	"$$( 'div[data-minn-raw]', root ).forEach( ( el ) => {": 'adoptRawBlocks: only a value carrying this page\'s token and a pending key is taken, then the marker comes off',
	"const key = el.getAttribute( 'data-minn-raw' );": 'adoptRawBlocks: same',
};

const results = [];
const check = ( label, ok, detail = '' ) => {
	results.push( ok );
	console.log( `${ ok ? 'PASS' : 'FAIL' }  ${ label }${ detail ? ' — ' + detail : '' }` );
};

const seen = new Set();
const unlisted = [];
src.forEach( ( line, i ) => {
	if ( ! LOOKUP.test( line ) ) return;
	const t = line.trim();
	if ( GUARDED.test( t ) && ! HELPER_ITSELF.test( t ) && ! Object.prototype.hasOwnProperty.call( REVIEWED, t ) ) return;
	if ( Object.prototype.hasOwnProperty.call( REVIEWED, t ) ) {
		seen.add( t );
		return;
	}
	unlisted.push( `app.js:${ i + 1 }  ${ t.slice( 0, 140 ) }` );
} );
check( 'every island-class or Minn-marker lookup goes through the helpers or is reviewed', 0 === unlisted.length, unlisted.length ? '\n      ' + unlisted.join( '\n      ' ) : '' );
const stale = Object.keys( REVIEWED ).filter( ( t ) => ! seen.has( t ) );
check( 'every reviewed line still exists (remove the ones that do not)', 0 === stale.length, stale.join( ' | ' ).slice( 0, 400 ) );

// A container slot is found through minnSlotOf() / isMinnSlot(): content can
// wear the class, and a block moved, pasted or seeded into a look-alike lands
// where the save does not read. A bare lookup is listed here with its reason.
const SLOT_LOOKUP = /(closest|querySelector(All)?|\$\$?)\(\s*'[^']*\.minn-slot(?![a-z-])/;
const SLOT_REVIEWED = {
	"let s = el && el.closest ? el.closest( '.minn-slot' ) : null;": 'minnSlotOf() itself',
	"while ( s && ! isMinnSlot( s ) ) s = s.parentElement ? s.parentElement.closest( '.minn-slot' ) : null;": 'minnSlotOf() itself',
	"let w = el && el.closest ? el.closest( '.minn-block-island, .minn-slot' ) : null;": 'editWrapOf() itself: a slot it returns passed isMinnSlot()',
	"w = w.parentElement ? w.parentElement.closest( '.minn-block-island, .minn-slot' ) : null;": 'editWrapOf() itself',
	"const domCols = $$( '.minn-slot', island )": 'slot island rendering: the island was just built by Minn',
	"stampSlotDirtyFor( holder.querySelector( '.minn-slot' ) );": 'slot island rendering: the holder was just built by Minn; the stamp re-checks',
	"const slot = el.querySelector( '.minn-slot' );": 'slot island rendering: the element was just built by Minn',
	"? nodeEl( range.startContainer ).closest( '.minn-slot, .minn-island-run' ) : null;": 'selection clamp: read only, narrows a selection',
	"? nodeEl( range.endContainer ).closest( '.minn-slot, .minn-island-run' ) : null;": 'selection clamp: read only, narrows a selection',
	"const slot = islandEl.parentElement && islandEl.parentElement.closest( '.minn-slot' );": 'islandSiblingSlots: tested editable and inside a real Columns island on the next lines',
	"if ( e.target.closest && e.target.closest( '.minn-slot' ) ) {": 'input gate: stampSlotDirtyFor() re-checks with minnSlotOf()',
	"const slots = $$( '.minn-slot', el ).filter( ( s ) => 'true' === s.getAttribute( 'contenteditable' ) && s.closest( '.minn-slot-island' ) === el );": "flushSlotIsland: el is real; editable slots of that island only",
	"return { slot, slots: $$( '.minn-slot', colsIsland ).filter( ( s ) => realSlot( s ) && s.closest( '.minn-slot-island' ) === colsIsland ) };": "islandSiblingSlots: editable slots of a real Columns island",
	"const box = e.target.closest ? e.target.closest( '#minn-editor-body > figure.wp-block-table, #minn-editor-body > table, #minn-editor-body > figure.wp-block-image, #minn-editor-body > img, #minn-editor-body > pre:not(.wp-block-verse):not(.wp-block-preformatted), .minn-slot > figure.wp-block-table, .minn-slot > table, .minn-slot > figure.wp-block-image, .minn-slot > img, .minn-slot > pre:not(.wp-block-verse):not(.wp-block-preformatted)' ) : null;": "chip hover target: read only (which block a chip highlights)",
};
const slotSeen = new Set();
const slotUnlisted = [];
src.forEach( ( line, i ) => {
	if ( ! SLOT_LOOKUP.test( line ) ) return;
	const t = line.trim();
	if ( /filter\( isMinnSlot \)/.test( t ) ) return;
	if ( Object.prototype.hasOwnProperty.call( SLOT_REVIEWED, t ) ) {
		slotSeen.add( t );
		return;
	}
	slotUnlisted.push( `app.js:${ i + 1 }  ${ t.slice( 0, 140 ) }` );
} );
check( 'every container-slot lookup goes through minnSlotOf() / isMinnSlot() or is reviewed', 0 === slotUnlisted.length, slotUnlisted.length ? '\n      ' + slotUnlisted.join( '\n      ' ) : '' );
const slotStale = Object.keys( SLOT_REVIEWED ).filter( ( t ) => ! slotSeen.has( t ) );
check( 'every reviewed slot line still exists', 0 === slotStale.length, slotStale.join( ' | ' ).slice( 0, 400 ) );

// A slot is decided by reference. Testing the class alone took a look-alike
// inside an island's preview for writing surface, and the image, link and
// table controls opened on DOM the save never reads; only isMinnSlot() may
// ask the class.
const classSlot = [];
src.forEach( ( line, i ) => {
	if ( /classList\.contains\(\s*'minn-slot'\s*\)/.test( line ) && ! /^return !! s && 1 === s\.nodeType && s\.classList\.contains\( 'minn-slot' \)/.test( line.trim() ) ) classSlot.push( `app.js:${ i + 1 }  ${ line.trim().slice( 0, 140 ) }` );
} );
check( 'no slot is decided by its class alone (isMinnSlot() is the only one that asks)', 0 === classSlot.length, classSlot.join( ' | ' ) );

// The island write paths each prove the island is real themselves, so a
// caller that found it by class cannot hand them a look-alike.
const body = src.join( '\n' );
const fnBody = ( name ) => {
	const at = body.indexOf( `function ${ name }(` );
	if ( at < 0 ) return '';
	const end = body.indexOf( '\n\t}\n', at );
	return body.slice( at, end < 0 ? at + 2000 : end );
};
[ 'commitDetailsIsland', 'commitButtonsIsland', 'addButtonsRow', 'columnOp', 'flushSlotIsland' ].forEach( ( fn ) => {
	check( `${ fn } refuses an island Minn did not render`, /isRealIsland\(/.test( fnBody( fn ) ) );
} );
check( 'removeButtonsRow finds its island through islandOf()', /islandOf\(/.test( fnBody( 'removeButtonsRow' ) ) );
check( 'commitShortcodeInput finds its island through islandOf()', /islandOf\(/.test( fnBody( 'commitShortcodeInput' ) ) );
check( 'the serializer flush commits real Details and Buttons islands only',
	/'\.minn-details-island', root \)\.filter\( isRealIsland \)/.test( body ) && /'\.minn-buttons-island', root \)\.filter\( isRealIsland \)/.test( body ) );
check( 'upload placeholders carry the page token', /const key = UPLOAD_KEY \+/.test( body ) && ! /'u' \+ \( \+\+uploadSeq \)/.test( body ) );
check( 'a Custom HTML or freeform wrapper is known by reference only',
	/const rawRec = RAW_BLOCKS\.get\( n \);/.test( body ) && /0 === String\( key \)\.indexOf\( RAW_BLOCK_KEY \)/.test( body ) && /el\.removeAttribute\( 'data-minn-raw' \);/.test( body ) );
check( 'paste never rebuilds an island from clipboard HTML', ! /islandHtml\( idx, n\.dataset\.block/.test( body ) );
// The edit controls opened by a click on content decide through
// editWrapOf() and isMinnSlot(), and a shortcode token's popover opens only
// on a token Minn made, in a run of the island's own arm.
check( 'a real slot sits in a real slot island and in no island\'s preview',
	/function isMinnSlot\( s \) \{[\s\S]*?isMinnSlotIsland\([\s\S]*?! minnPreviewOf\( s \);/.test( body )
	&& /const isMinnSlotIsland = \( isl \) => isRealIsland\( isl \) && isl\.classList\.contains\( 'minn-slot-island' \);/.test( body ) );
check( 'the image, link and table controls skip look-alike slots',
	( body.match( /const wrap = editWrapOf\( (img|a|table) \);\n\t+if \( wrap && ! isMinnSlot\( wrap \) \) return;/g ) || [] ).length === 3 );
check( 'the shortcode token popover takes Minn\'s own tokens in an armed run only',
	/if \( ! SC_TOKENS\.has\( tok \) \) return;/.test( fnBody( 'openScTokenPop' ) ) && /_minnRuns\.spans\.includes\( run \)/.test( fnBody( 'openScTokenPop' ) ) );
// A server render reaches the island it was asked for, never a look-alike
// carrying its class or index ahead of it in the post.
[ 'renderIslandPreviews', 'applyInspector', 'replaceIsland', 'insertIsland' ].forEach( ( fn ) => {
	const b = fnBody( fn );
	check( `${ fn } writes a render only into the island's own preview`, /islandPreview\(/.test( b ) && ! /data-preview|querySelector\(\s*['`"][^'`"]*minn-island-preview/.test( b ) );
} );
check( 'islandPreview() asks for a real island\'s direct child', /function islandPreview\( island \) \{\s*return isRealIsland\( island \) \? island\.querySelector\( ':scope > \.minn-island-preview' \) : null;/.test( body ) );
// The passes that sweep every preview write inline styles, classes and data-*
// into what they touch; a look-alike in the text would carry them into the save.
check( 'every sweep over previews keeps only the ones Minn rendered', ! /\$\$\( '\.minn-island-preview' \)\.(?!filter\( isMinnPreview \))/.test( body ) );

const failed = results.filter( ( r ) => ! r ).length;
console.log( `\nisland-lookup-guard: ${ results.length - failed }/${ results.length } passed` );
process.exitCode = failed ? 1 : 0;
