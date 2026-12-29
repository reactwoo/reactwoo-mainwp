<?php
/**
 * Isolated fixture for the WordPress-facing collector: run with PHP CLI.
 * Stub APIs ensure the adapter is exercised without a WP install or network.
 */
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}
define( 'ABSPATH', __DIR__ . '/' );
define( 'WP_DEBUG', true );
// Deliberately absent: WordPress defaults WP_DEBUG_DISPLAY to true.
define( 'DISALLOW_FILE_EDIT', true );

$fixture_multisite = false;
$fixture_fail_plugins = false;
$fixture_calls = 0;

function is_multisite() {
	return $GLOBALS['fixture_multisite'];
}
function force_ssl_admin() {
	return true;
}
function get_bloginfo( $show, $filter ) {
	return 'version' === $show && 'raw' === $filter ? '6.8.3' : '';
}
function get_plugins() {
	++$GLOBALS['fixture_calls'];
	if ( $GLOBALS['fixture_fail_plugins'] ) {
		throw new RuntimeException( 'fixture-error-must-not-be-exported' );
	}
	return array(
		'example-plugin/example.php' => array( 'Version' => '1.2.3', 'Description' => 'fixture-description-not-exported' ),
	);
}
class RW_Test_Assessment_Theme {
	public function errors() {
		return false;
	}
	public function get( $field ) {
		return 'Version' === $field ? '2.0' : null;
	}
}
function wp_get_themes( $args ) {
	++$GLOBALS['fixture_calls'];
	if ( ! array_key_exists( 'errors', $args ) || null !== $args['errors'] ) {
		throw new RuntimeException( 'Broken themes would be excluded' );
	}
	return array( 'example-theme' => new RW_Test_Assessment_Theme() );
}

require_once __DIR__ . '/../reactwoo-support-connector/includes/class-rw-connector-security-assessment.php';
$local = RW_Connector_Security_Assessment::collect();
$fixture_fail_plugins = true;
$failed = RW_Connector_Security_Assessment::collect();
$policy_calls_before = $fixture_calls;
$policy = RW_Connector_Security_Assessment::collect_policy( str_repeat( 'a', 32 ) );
$policy_calls_after = $fixture_calls;
$fixture_multisite = true;
$calls_before = $fixture_calls;
$multi = RW_Connector_Security_Assessment::collect();

if ( array_column( $local['checks'], 'state' ) !== array( 'fail', 'pass', 'pass' )
	|| 'debug_display_enabled' !== $local['checks'][0]['evidence_code']
	|| '6.8.3' !== $local['inventory']['core']
	|| PHP_VERSION !== $local['inventory']['php']
	|| array( array( 'slug' => 'example-plugin', 'version' => '1.2.3' ) ) !== $local['inventory']['plugins']['rows']
	|| array( array( 'slug' => 'example-theme', 'version' => '2.0' ) ) !== $local['inventory']['themes']['rows']
	|| false !== strpos( json_encode( $local ), 'fixture-description' )
	|| 'unknown' !== $failed['inventory']['plugins']['state']
	|| 'metadata_only' !== $failed['inventory']['themes']['state']
	|| false !== strpos( json_encode( $failed ), 'fixture-error' )
	|| 'security.native-policy-result/v1' !== $policy['schema']
	|| str_repeat( 'a', 32 ) !== $policy['request_id']
	|| isset( $policy['inventory'] )
	|| $policy_calls_before !== $policy_calls_after
	|| $policy['checks'] !== $local['checks']
	|| 'multisite_unverified' !== $multi['scope']
	|| $calls_before !== $fixture_calls
) {
	fwrite( STDERR, "WordPress collector adapter fixture failed\n" );
	exit( 1 );
}
echo "WordPress collector adapter fixtures passed\n";
