<?php
/**
 * Popup Maker's status panel (adapters/popup-maker.php), server side.
 *
 * Regressions for the review of 9261049a:
 *  - M1 A "selected" condition named any post id's title, whatever its type
 *       or status, to whoever can edit popups (a privacy request's email
 *       address, a coupon code). A name now needs the condition's own type
 *       and read_post; a term target names a term of its own taxonomy.
 *  - M2 AND and OR were reversed: every group must match, and a group
 *       matches on any one of its conditions.
 *  - M3 A popup that never stored the enabled flag read "Off", where
 *       Popup Maker treats it as on.
 *  - L  A comma-separated _ID list named only its first id.
 *  - L  A duplicate's settings lost their backslashes (update_post_meta
 *       unslashes), and a draft offered Switch on/off.
 *  - M  (routes) A signed-out GET for any id that is not a popup answered
 *       200, the id was read from the merged params, and a POST without
 *       `enabled` switched the popup off.
 *
 * The panel's functions load whether or not Popup Maker is active, so this
 * runs on any site. Fixture posts are deleted however the run ends. The
 * routes part needs Popup Maker and one published popup, and only reads:
 * every request it sends is refused before the handler runs.
 *
 * Run: wp eval-file <ABSOLUTE path>/tests/popup-maker-status.test.php --user=admin --path=<site>
 *      wp eval-file <ABSOLUTE path>/tests/popup-maker-status.test.php routes --user=<an admin> --path=<a site with Popup Maker>
 *
 * @package minn-admin
 */

$results = array();
$check   = static function ( $label, $ok, $detail = '' ) use ( &$results ) {
	$results[] = (bool) $ok;
	printf( "%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $label, ( $ok || '' === $detail ) ? '' : ' — ' . $detail );
};

if ( ! function_exists( 'minn_admin_pum_condition' ) ) {
	echo "FAIL  the Popup Maker adapter is not loaded\n";
	exit( 1 );
}

$routes_only = in_array( 'routes', (array) ( $args ?? array() ), true );
if ( $routes_only ) {
	$popups = get_posts( array( 'post_type' => 'popup', 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids' ) );
	if ( ! minn_admin_pum_active() || ! $popups ) {
		echo "FAIL  the routes part needs Popup Maker and a published popup\n";
		exit( 1 );
	}
	$pid  = (int) $popups[0];
	$was  = get_current_user_id();
	$send = static function ( $method, $path, $body = array() ) {
		$req = new WP_REST_Request( $method, '/minn-admin/v1' . $path );
		foreach ( $body as $k => $v ) {
			$req->set_param( $k, $v );
		}
		return rest_do_request( $req );
	};
	$other = (int) get_option( 'page_on_front' ) ?: (int) current( get_posts( array( 'post_type' => 'page', 'numberposts' => 1, 'fields' => 'ids' ) ) );

	$check( 'routes: the panel lists popups under Content', in_array( 'popup', Minn_Admin::listed_types(), true ) );
	$res = $send( 'GET', '/popup-maker/' . $pid );
	$check( 'routes control: an admin reads a popup\'s status', 200 === $res->get_status() && ! empty( ( (array) $res->get_data() )['summary'] ), (string) $res->get_status() );
	$res = $send( 'POST', '/popup-maker/' . $pid . '/enabled' );
	$check( 'routes: a switch without `enabled` is refused, not read as off', 400 === $res->get_status(), (string) $res->get_status() );
	$res = $send( 'POST', '/popup-maker/' . $other . '/enabled', array( 'enabled' => true ) );
	$check( 'routes: the switch refuses an id that is not a popup', 403 === $res->get_status(), (string) $res->get_status() );
	$res = $send( 'GET', '/popup-maker/' . $pid, array( 'id' => $other ) );
	$check( 'routes: the id comes from the path, not a query param', 200 === $res->get_status() && ! empty( ( (array) $res->get_data() )['summary'] ), wp_json_encode( $res->get_data() ) );
	wp_set_current_user( 0 );
	$res = $send( 'GET', '/popup-maker/' . $other );
	$check( 'routes: signed out, any id is refused', 401 === $res->get_status(), (string) $res->get_status() );
	$res = $send( 'GET', '/popup-maker/' . $pid );
	$check( 'routes: signed out, a popup is refused', 401 === $res->get_status(), (string) $res->get_status() );
	wp_set_current_user( $was );

	$failed = count( array_filter( $results, static function ( $ok ) {
		return ! $ok;
	} ) );
	printf( "\n%d passed, %d failed\n", count( $results ) - $failed, $failed );
	exit( $failed ? 1 : 0 );
}

$made   = array();
$editor = get_user_by( 'login', 'minn-editor' );
$was    = get_current_user_id();
try {
	$secret  = wp_insert_post( array( 'post_type' => 'user_request', 'post_title' => 'pum-leak@example.com', 'post_status' => 'request-pending', 'post_name' => 'pum-leak' ) );
	$public  = wp_insert_post( array( 'post_type' => 'post', 'post_title' => 'Pum Public Post', 'post_status' => 'publish' ) );
	$public2 = wp_insert_post( array( 'post_type' => 'post', 'post_title' => 'Pum Second Post', 'post_status' => 'publish' ) );
	$popup   = wp_insert_post( array( 'post_type' => 'post', 'post_title' => 'Pum Status Probe', 'post_status' => 'publish' ) );
	$draft   = wp_insert_post( array( 'post_type' => 'post', 'post_title' => 'Pum Draft Probe', 'post_status' => 'draft' ) );
	$copy    = wp_insert_post( array( 'post_type' => 'post', 'post_title' => 'Pum Copy Probe', 'post_status' => 'draft' ) );
	$made    = array_filter( array( $secret, $public, $public2, $popup, $draft, $copy ) );
	$term    = get_term_by( 'slug', 'uncategorized', 'category' );

	if ( $editor ) {
		wp_set_current_user( $editor->ID );
	}

	/* ===== M1: no title for an id of another type ===== */
	$text = minn_admin_pum_condition( array( 'target' => 'post_selected', 'settings' => array( 'selected' => array( $secret ) ) ) );
	$check( 'M1 a post condition never names a privacy request\'s title', false === strpos( $text, 'pum-leak@' ), $text );
	$text = minn_admin_pum_condition( array( 'target' => 'post_selected', 'settings' => array( 'selected' => array( $public ) ) ) );
	$check( 'M1 control: a published post of the condition\'s type is named', 'Pum Public Post' === $text, $text );
	$text = minn_admin_pum_condition( array( 'target' => 'post_selected', 'settings' => array( 'selected' => array( $public, $secret ) ) ) );
	$check( 'M1 an unreadable id counts as one more, unnamed', false === strpos( $text, 'pum-leak@' ) && false !== strpos( $text, 'Pum Public Post' ) && false !== strpos( $text, '1 more' ), $text );
	if ( $term ) {
		$text = minn_admin_pum_condition( array( 'target' => 'tax_category_selected', 'settings' => array( 'selected' => array( $term->term_id ) ) ) );
		$check( 'M1 a category condition (Popup Maker\'s tax_category_selected) names the category, not a post', html_entity_decode( $term->name, ENT_QUOTES ) === $text, $text );
	}

	/* ===== F1: a stored target of a kind Popup Maker never offers ===== */
	// Popup Maker saves any target string it is sent, so an editor can
	// store user_request_ID; editors may read_post a privacy request.
	$text = minn_admin_pum_condition( array( 'target' => 'user_request_ID', 'settings' => array( 'selected' => (string) $secret ) ) );
	$check( 'F1 a forged privacy-request target names no address', false === strpos( $text, 'pum-leak@' ), $text );
	$text = minn_admin_pum_condition( array( 'target' => 'user_request_selected', 'settings' => array( 'selected' => array( $secret ) ) ) );
	$check( 'F1 a forged privacy-request list names no address', false === strpos( $text, 'pum-leak@' ), $text );
	if ( post_type_exists( 'shop_coupon' ) ) {
		$coupon = wp_insert_post( array( 'post_type' => 'shop_coupon', 'post_title' => 'PUMLEAKCODE', 'post_status' => 'publish' ) );
		$made[] = $coupon;
		$text   = minn_admin_pum_condition( array( 'target' => 'shop_coupon_ID', 'settings' => array( 'selected' => (string) $coupon ) ) );
		$check( 'F1 a forged coupon target names no coupon code', false === strpos( $text, 'PUMLEAKCODE' ), $text );
	}
	$hidden_tax = 'minn_pum_hidden';
	register_taxonomy( $hidden_tax, 'post', array( 'public' => false ) );
	$ht = wp_insert_term( 'PumHiddenTerm', $hidden_tax );
	if ( ! is_wp_error( $ht ) ) {
		foreach ( array( 'tax_' . $hidden_tax . '_selected', $hidden_tax . '_selected' ) as $forged ) {
			$text = minn_admin_pum_condition( array( 'target' => $forged, 'settings' => array( 'selected' => array( $ht['term_id'] ) ) ) );
			$check( "F2 a forged {$forged} target names no term of a non-public taxonomy", false === strpos( $text, 'PumHiddenTerm' ), $text );
		}
		wp_delete_term( $ht['term_id'], $hidden_tax );
	}

	/* ===== L: a comma-separated _ID list ===== */
	$text = minn_admin_pum_condition( array( 'target' => 'post_ID', 'settings' => array( 'selected' => $public . ',' . $public2 ) ) );
	$check( 'L an _ID list names every id in it', false !== strpos( $text, 'Pum Public Post' ) && false !== strpos( $text, 'Pum Second Post' ), $text );

	/* ===== M2: every group must match, any condition within one ===== */
	update_post_meta( $popup, 'popup_settings', array(
		'conditions' => array(
			array( array( 'target' => 'is_front_page' ), array( 'target' => 'is_search' ) ),
			array( array( 'target' => 'is_home' ) ),
		),
	) );
	update_post_meta( $popup, 'enabled', 1 );
	$st    = minn_admin_pum_status( $popup );
	$where = '';
	foreach ( $st['rows'] as $row ) {
		if ( 'Where' === $row['label'] ) {
			$where = $row['value'];
		}
	}
	$check( 'M2 conditions in a group read as or, groups as and', 'On the home page, or on search results and on the blog page' === $where, $where );

	/* ===== M3: no stored flag means on, as Popup Maker reads it ===== */
	delete_post_meta( $popup, 'enabled' );
	$st = minn_admin_pum_status( $popup );
	$check( 'M3 a popup that never stored the flag is on', 0 === strpos( $st['summary'], 'On' ), $st['summary'] );
	update_post_meta( $popup, 'enabled', 0 );
	$st = minn_admin_pum_status( $popup );
	$check( 'M3 control: a popup switched off reads Off', 'Off' === $st['summary'], $st['summary'] );
	update_post_meta( $popup, 'enabled', 7 );
	$st = minn_admin_pum_status( $popup );
	$check( 'M3 an odd stored value is on, as Popup Maker reads it', 0 === strpos( $st['summary'], 'On' ), $st['summary'] );

	/* ===== L: a draft has no switch; a published popup has one ===== */
	$check( 'L a draft popup offers no Switch on/off', array() === minn_admin_pum_status( $draft )['actions'] );
	$check( 'L control: a published popup offers one', 1 === count( minn_admin_pum_status( $popup )['actions'] ) );

	/* ===== L: a duplicate keeps its backslashes ===== */
	update_post_meta( $copy, 'popup_settings', wp_slash( array(
		'cookies' => array( array( 'settings' => array( 'name' => 'pum-' . $popup ) ) ),
		'note'    => 'C:\\path',
	) ) );
	do_action( 'minn_admin_post_duplicated', $copy, new WP_Post( (object) array( 'ID' => $popup, 'post_type' => 'popup' ) ) );
	$got = get_post_meta( $copy, 'popup_settings', true );
	$check( 'L a duplicate\'s cookie takes its own name', 'pum-' . $copy === ( $got['cookies'][0]['settings']['name'] ?? '' ), wp_json_encode( $got ) );
	$check( 'L a duplicate keeps the backslashes in its settings', 'C:\\path' === ( $got['note'] ?? '' ), wp_json_encode( $got ) );
} finally {
	wp_set_current_user( $was );
	foreach ( $made as $id ) {
		wp_delete_post( $id, true );
	}
}

$failed = count( array_filter( $results, static function ( $ok ) {
	return ! $ok;
} ) );
printf( "\n%d passed, %d failed\n", count( $results ) - $failed, $failed );
if ( $failed ) {
	exit( 1 );
}
