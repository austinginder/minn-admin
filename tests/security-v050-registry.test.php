<?php
/**
 * Regressions for the v0.49.0 shipped-zip registry scan (findings that open
 * v0.50.0), server side.
 *
 * L5: Enable Media Replace's route wrote the new file with no word from the
 *   network's upload limits. wp-admin applies them through
 *   check_upload_size(), hooked only by the wp-admin includes, so on a
 *   network an Author could replace their media with files of any size and
 *   fill the site's quota. Minn_Admin::upload_limit_error() asks the same
 *   three questions core's REST media controller asks; every Minn path that
 *   writes an uploaded file outside core's media routes calls it before the
 *   write. Run on a network subsite for the limits themselves.
 * L4: deleting a Forminator registration entry left its pending signup, so
 *   the emailed activation link still created the account the administrator
 *   meant to reject. The delete now removes the signup first, through
 *   Forminator's own class, and refuses when the caller may not.
 * L3: the Gravity Forms pages show a condition missing its action, logic
 *   type or a rule's operator with the defaults (show, all, is), and a save
 *   after any rule edit stored those defaults, which changes what the
 *   condition does. A default sent back unchanged where the stored condition
 *   lacks the key stays missing: every key on a field condition, and the
 *   rules after the first on notifications and confirmations (their own
 *   pages fill the head and the first rule).
 *
 * Run: wp eval-file tests/security-v050-registry.test.php --user=admin --path=<site> [--url=<subsite>]
 *
 * @package minn-admin
 */

$results = array();
$check   = function ( $label, $ok, $detail = '' ) use ( &$results ) {
	$results[] = (bool) $ok;
	printf( "%s  %s%s\n", $ok ? 'PASS' : 'FAIL', $label, ( $ok || '' === $detail ) ? '' : " — {$detail}" );
};
$summary = function () use ( &$results ) {
	printf( "\nsecurity-v050-registry: %d/%d passed\n", count( array_filter( $results ) ), count( $results ) );
	exit( count( array_filter( $results ) ) === count( $results ) ? 0 : 1 );
};

if ( ! current_user_can( 'upload_files' ) || ! class_exists( 'Minn_Admin' ) ) {
	echo "SKIP  run with --user=<an administrator> on a site running Minn Admin\n";
	return;
}
$src = static function ( $rel ) {
	return (string) file_get_contents( dirname( __DIR__ ) . '/' . $rel ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
};

/*
 * L3: a condition's missing keys stay missing through a rule edit.
 */
( function () use ( $check ) {
	if ( ! class_exists( 'GFAPI' ) || ! function_exists( 'minn_admin_gfb_overlay' ) || ! function_exists( 'minn_admin_gfb_logic_out' ) ) {
		echo "SKIP  L3 Gravity Forms builder inactive\n";
		return;
	}
	$form = null;
	foreach ( GFAPI::get_forms() as $f ) {
		if ( count( $f['fields'] ) >= 2 && ! empty( $f['notifications'] ) && ! empty( $f['confirmations'] ) ) {
			$form = $f;
			break;
		}
	}
	if ( ! $form ) {
		echo "SKIP  L3 no form with two fields, a notification and a confirmation\n";
		return;
	}
	$fid  = (string) $form['fields'][0]->id;
	$fid2 = (string) $form['fields'][1]->id;

	// A field condition stored by the API with no action, logic or operator.
	$arr                     = (array) json_decode( wp_json_encode( $form['fields'][1] ), true );
	$arr['conditionalLogic'] = array( 'rules' => array( array( 'fieldId' => $fid, 'value' => 'before' ) ) );
	$served                  = minn_admin_gfb_logic_out( $arr['conditionalLogic'] );
	$check( 'L3 the builder shows the stored condition with its defaults (premise)', 'show' === ( $served['actionType'] ?? null ) && 'is' === ( $served['rules'][0]['operator'] ?? null ) );
	$served['rules'][0]['value'] = 'after';
	$out = minn_admin_gfb_overlay( $arr, array( 'conditionalLogic' => $served ), array( 'conditionalLogic' ), (int) $form['id'] );
	$cl  = is_wp_error( $out ) ? null : ( $out['conditionalLogic'] ?? null );
	$check( 'L3 a field condition\'s rule edit saves the new value', 'after' === ( $cl['rules'][0]['value'] ?? null ), wp_json_encode( $cl ) );
	$check( 'L3 and adds no action, logic type or operator the condition never had', is_array( $cl ) && ! array_key_exists( 'actionType', $cl ) && ! array_key_exists( 'logicType', $cl ) && ! array_key_exists( 'operator', $cl['rules'][0] ), wp_json_encode( $cl ) );

	// Control: a stored key keeps the value sent, defaults included.
	$arr['conditionalLogic'] = array( 'actionType' => 'show', 'logicType' => 'all', 'rules' => array( array( 'fieldId' => $fid, 'operator' => 'is', 'value' => 'before' ) ) );
	$served                  = minn_admin_gfb_logic_out( $arr['conditionalLogic'] );
	$served['rules'][0]['value'] = 'after';
	$out = minn_admin_gfb_overlay( $arr, array( 'conditionalLogic' => $served ), array( 'conditionalLogic' ), (int) $form['id'] );
	$cl  = is_wp_error( $out ) ? null : ( $out['conditionalLogic'] ?? null );
	$check( 'L3 control: a condition that stored its keys keeps them', 'show' === ( $cl['actionType'] ?? null ) && 'all' === ( $cl['logicType'] ?? null ) && 'is' === ( $cl['rules'][0]['operator'] ?? null ), wp_json_encode( $cl ) );

	// Control: a person who picks another test gets it.
	$arr['conditionalLogic'] = array( 'rules' => array( array( 'fieldId' => $fid, 'value' => 'before' ) ) );
	$served                  = minn_admin_gfb_logic_out( $arr['conditionalLogic'] );
	$served['rules'][0]['operator'] = 'isnot';
	$served['actionType']           = 'hide';
	$out = minn_admin_gfb_overlay( $arr, array( 'conditionalLogic' => $served ), array( 'conditionalLogic' ), (int) $form['id'] );
	$cl  = is_wp_error( $out ) ? null : ( $out['conditionalLogic'] ?? null );
	$check( 'L3 control: a test or action the person picked is saved', 'isnot' === ( $cl['rules'][0]['operator'] ?? null ) && 'hide' === ( $cl['actionType'] ?? null ), wp_json_encode( $cl ) );

	// Notifications and confirmations: the second rule's missing operator.
	// Their classes load only in wp-admin; the routes load them the same way.
	if ( ! function_exists( 'minn_admin_gfn_load' ) || ! minn_admin_gfn_load() ) {
		echo "SKIP  L3 Gravity Forms notifications unavailable\n";
		return;
	}
	$logic = array(
		'actionType' => 'show',
		'logicType'  => 'all',
		'rules'      => array(
			array( 'fieldId' => $fid, 'operator' => 'is', 'value' => 'one' ),
			array( 'fieldId' => $fid2, 'value' => 'two' ),
		),
	);
	$stored = array_merge( reset( $form['notifications'] ), array( 'conditionalLogic' => $logic ) );
	$body   = minn_admin_gfn_payload( $form, $stored, false )['notification'];
	$body['conditionalLogic']['rules'][0]['value'] = 'one, edited';
	$n  = minn_admin_gfn_build( $form, $stored, $body, false );
	$cl = is_wp_error( $n ) ? null : ( $n['conditionalLogic'] ?? null );
	$check( 'L3 a notification rule edit saves', 'one, edited' === ( $cl['rules'][0]['value'] ?? null ), is_wp_error( $n ) ? $n->get_error_message() : wp_json_encode( $cl ) );
	$check( 'L3 and a later rule with no operator keeps none', is_array( $cl ) && isset( $cl['rules'][1] ) && empty( $cl['rules'][1]['operator'] ) && ! array_key_exists( 'operator', $cl['rules'][1] ), wp_json_encode( $cl ) );

	$stored = array_merge( reset( $form['confirmations'] ), array( 'isDefault' => false, 'conditionalLogic' => $logic ) );
	$body   = minn_admin_gfc_payload( $form, $stored, false )['confirmation'];
	$body['conditionalLogic']['rules'][0]['value'] = 'one, edited';
	$c  = minn_admin_gfc_build( $form, $stored, $body, false );
	$cl = is_wp_error( $c ) ? null : ( $c['conditionalLogic'] ?? null );
	$check( 'L3 a confirmation\'s later rule with no operator keeps none through a rule edit', is_array( $cl ) && 'one, edited' === ( $cl['rules'][0]['value'] ?? null ) && isset( $cl['rules'][1] ) && ! array_key_exists( 'operator', $cl['rules'][1] ), is_wp_error( $c ) ? $c->get_error_message() : wp_json_encode( $cl ) );
} )();

/*
 * L4: a registration entry's pending signup goes with it.
 */
( function () use ( $check ) {
	global $wpdb;
	if ( ! class_exists( 'Forminator_API' ) || ! function_exists( 'forminator_plugin_dir' ) ) {
		echo "SKIP  L4 Forminator inactive\n";
		return;
	}
	require_once forminator_plugin_dir() . 'library/modules/custom-forms/user/class-forminator-cform-user-signups.php';
	Forminator_CForm_User_Signups::create_signups_table();
	$forms = Forminator_API::get_forms( null, 1, 1 );
	if ( ! $forms ) {
		echo "SKIP  L4 no Forminator form to file an entry under\n";
		return;
	}
	$form_id = (int) $forms[0]->id;
	$made    = array();
	$keys    = array();
	$entry   = static function ( $key ) use ( $form_id, $wpdb, &$made, &$keys ) {
		$e             = new Forminator_Form_Entry_Model();
		$e->entry_type = 'custom-forms';
		$e->form_id    = $form_id;
		$e->save();
		$e->set_fields( array( array( 'name' => 'activation_key', 'value' => $key ), array( 'name' => 'activation_method', 'value' => 'email' ) ) );
		$wpdb->insert(
			$wpdb->signups,
			array(
				'user_login'     => 'minnsignup' . substr( $key, 0, 8 ),
				'user_email'     => 'minnsignup' . substr( $key, 0, 8 ) . '@example.test',
				'registered'     => current_time( 'mysql', true ),
				'activation_key' => $key,
				'meta'           => maybe_serialize( array( 'entry_id' => $e->entry_id, 'form_id' => $form_id ) ),
				'active'         => 0,
			)
		);
		$made[] = (int) $e->entry_id;
		$keys[] = $key;
		return (int) $e->entry_id;
	};
	$pending = static function ( $key ) use ( $wpdb ) {
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->signups} WHERE activation_key = %s AND active = 0", $key ) );
	};
	$entry_there = static function ( $id ) use ( $wpdb ) {
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}frmt_form_entry WHERE entry_id = %d", $id ) );
	};
	$delete = static function ( $id ) {
		$r = rest_do_request( new WP_REST_Request( 'DELETE', '/minn-admin/v1/forminator/entries/' . (int) $id ) );
		return $r->get_status();
	};
	try {
		$key = strtolower( wp_generate_password( 16, false ) );
		$id  = $entry( $key );
		$check( 'L4 the fixture is a registration entry with a pending signup (premise)', $entry_there( $id ) && 1 === $pending( $key ) );
		$st = $delete( $id );
		$check( "L4 deleting the entry removes it ({$st})", 200 === $st && ! $entry_there( $id ) );
		$check( 'L4 and its pending signup, so the activation link creates no account', 0 === $pending( $key ) );

		// A caller Forminator would not let remove a signup (delete_users).
		$key2 = strtolower( wp_generate_password( 16, false ) );
		$id2  = $entry( $key2 );
		$deny = static function ( $all, $caps ) {
			if ( in_array( 'delete_users', $caps, true ) ) {
				$all['delete_users'] = false;
			}
			return $all;
		};
		add_filter( 'user_has_cap', $deny, 10, 2 );
		$st = $delete( $id2 );
		remove_filter( 'user_has_cap', $deny, 10 );
		$check( "L4 a caller who may not remove the signup is refused, with the entry kept ({$st})", 403 === $st && $entry_there( $id2 ) && 1 === $pending( $key2 ) );

		// An entry with no signup still deletes.
		$e3             = new Forminator_Form_Entry_Model();
		$e3->entry_type = 'custom-forms';
		$e3->form_id    = $form_id;
		$e3->save();
		$made[] = (int) $e3->entry_id;
		$st     = $delete( $e3->entry_id );
		$check( "L4 an ordinary entry still deletes ({$st})", 200 === $st && ! $entry_there( $e3->entry_id ) );
	} finally {
		foreach ( $keys as $k ) {
			$wpdb->delete( $wpdb->signups, array( 'activation_key' => $k ) );
		}
		foreach ( $made as $m ) {
			if ( $entry_there( $m ) ) {
				Forminator_Form_Entry_Model::delete_by_entry( $m );
			}
		}
	}
} )();

/*
 * L5: the limits, and the paths that must ask them.
 */
$check( 'L5 Minn_Admin::upload_limit_error() exists', method_exists( 'Minn_Admin', 'upload_limit_error' ) );

// Every Minn path that writes an uploaded or fetched file outside core's
// media routes asks before the write.
$emr = $src( 'includes/adapters/enable-media-replace.php' );
$at  = strpos( $emr, 'Minn_Admin::upload_limit_error(' );
$check( 'L5 the Enable Media Replace route asks the network\'s limits before Enable Media Replace runs', false !== $at && $at < (int) strpos( $emr, 'new \EnableMediaReplace\Controller\ReplaceController' ) );
$loc = $src( 'includes/adapters/media-localize.php' );
$at  = strpos( $loc, 'Minn_Admin::upload_limit_error(' );
$check( 'L5 localizing a design\'s images asks the network\'s limits before the sideload', false !== $at && $at < (int) strpos( $loc, 'media_handle_sideload( array(' ) );

if ( ! method_exists( 'Minn_Admin', 'upload_limit_error' ) ) {
	$summary();
}
if ( ! is_multisite() ) {
	$check( 'L5 a single site has no network upload limits', null === Minn_Admin::upload_limit_error( 50 * MB_IN_BYTES ) );
	echo "SKIP  L5 the network limits themselves: run with --url=<a network subsite>\n";
	$summary();
}

// Network and site options borrowed for the run, put back however it ends.
$was = array(
	'maxk'     => get_site_option( 'fileupload_maxk', null ),
	'disabled' => get_site_option( 'upload_space_check_disabled', null ),
	'space'    => get_option( 'blog_upload_space', null ),
);
$restore = static function () use ( $was ) {
	null === $was['maxk'] ? delete_site_option( 'fileupload_maxk' ) : update_site_option( 'fileupload_maxk', $was['maxk'] );
	null === $was['disabled'] ? delete_site_option( 'upload_space_check_disabled' ) : update_site_option( 'upload_space_check_disabled', $was['disabled'] );
	null === $was['space'] ? delete_option( 'blog_upload_space' ) : update_option( 'blog_upload_space', $was['space'] );
};
register_shutdown_function( $restore );
try {
	update_site_option( 'upload_space_check_disabled', 0 );
	update_option( 'blog_upload_space', 1000 );
	update_site_option( 'fileupload_maxk', 1500 );
	$check( 'L5 a small file within the limits may be written', null === Minn_Admin::upload_limit_error( 2 * KB_IN_BYTES ) );

	$e = Minn_Admin::upload_limit_error( 1600 * KB_IN_BYTES );
	$check( 'L5 a file over the network\'s per-file limit is refused (400)', is_wp_error( $e ) && 'minn_upload_file_too_big' === $e->get_error_code() && 400 === ( $e->get_error_data()['status'] ?? 0 ), is_wp_error( $e ) ? $e->get_error_code() : 'allowed' );

	update_option( 'blog_upload_space', 0 );
	delete_transient( 'dirsize_cache' );
	$e = Minn_Admin::upload_limit_error( 2 * KB_IN_BYTES );
	$check( 'L5 a file the site has no space left for is refused (400)', is_wp_error( $e ) && in_array( $e->get_error_code(), array( 'minn_upload_limited_space', 'minn_upload_quota_exceeded' ), true ), is_wp_error( $e ) ? $e->get_error_code() : 'allowed' );

	update_site_option( 'upload_space_check_disabled', 1 );
	$check( 'L5 a network that turned the space check off is not limited', null === Minn_Admin::upload_limit_error( 1600 * KB_IN_BYTES ) );
} finally {
	$restore();
}

$summary();
