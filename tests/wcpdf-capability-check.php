<?php
/**
 * PDF Invoices' document gate, asked both ways (adapters/wcpdf.php
 * minn_admin_wcpdf_can_manage), with no WordPress: the function is lifted
 * out of the adapter and run against a stand-in for each vendor shape.
 *
 *  - 5.x: an instance method on WPO_WCPDF()->admin. PHP 7.4 (Minn's floor)
 *    calls an instance method statically with a deprecation notice, so the
 *    check must not try the static form first (post-audit-4 F4).
 *  - 6.0: a static method, and ->admin null outside wp-admin.
 *
 * Run it under PHP 7.4 for the notice to show (PHP 8 refuses the static
 * call earlier, through is_callable):
 *   /opt/homebrew/opt/php@7.4/bin/php tests/wcpdf-capability-check.php 5
 *   /opt/homebrew/opt/php@7.4/bin/php tests/wcpdf-capability-check.php 6
 *
 * @package minn-admin
 */

namespace WPO\IPS {
	if ( '5' === ( $GLOBALS['argv'][1] ?? '' ) ) {
		class Admin {
			public function user_can_manage_document( $type ) {
				return 'invoice' === $type;
			}
		}
	} else {
		class Admin {
			public static function user_can_manage_document( $type ) {
				return 'invoice' === $type;
			}
		}
	}
}

namespace {
	$shape = $GLOBALS['argv'][1] ?? '';
	if ( ! in_array( $shape, array( '5', '6' ), true ) ) {
		fwrite( STDERR, "usage: php wcpdf-capability-check.php 5|6\n" );
		exit( 2 );
	}
	function WPO_WCPDF() {
		static $o;
		if ( ! $o ) {
			$o        = new stdClass();
			$o->admin = '5' === $GLOBALS['argv'][1] ? new \WPO\IPS\Admin() : null;
		}
		return $o;
	}
	$src = file_get_contents( dirname( __DIR__ ) . '/includes/adapters/wcpdf.php' );
	if ( ! preg_match( '/^function minn_admin_wcpdf_can_manage\(.*?^}\n/ms', $src, $m ) ) {
		echo "FAIL  minn_admin_wcpdf_can_manage() not found in the adapter\n";
		exit( 1 );
	}
	eval( $m[0] );

	$notices = array();
	set_error_handler( function ( $no, $str ) use ( &$notices ) {
		$notices[] = $str;
		return true;
	} );
	$yes = minn_admin_wcpdf_can_manage( 'invoice' );
	$no  = minn_admin_wcpdf_can_manage( 'packing-slip' );
	restore_error_handler();

	$results = array(
		array( "{$shape}.x: the plugin's own answer comes back (invoice yes, packing slip no)", true === $yes && false === $no, var_export( array( $yes, $no ), true ) ),
		array( "{$shape}.x: asking raises no notice", array() === $notices, implode( ' | ', $notices ) ),
	);
	$failed = 0;
	foreach ( $results as $r ) {
		$failed += $r[1] ? 0 : 1;
		printf( "%s  %s%s\n", $r[1] ? 'PASS' : 'FAIL', $r[0], $r[1] ? '' : ' — ' . $r[2] );
	}
	printf( "\nwcpdf-capability-check (%s.x, PHP %s): %d/%d passed\n", $shape, PHP_VERSION, count( $results ) - $failed, count( $results ) );
	exit( $failed ? 1 : 0 );
}
