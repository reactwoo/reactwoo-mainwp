<?php
/**
 * Constants the plugins define at runtime, for PHPStan.
 */
// ABSPATH, WP_CONTENT_DIR and WP_PLUGIN_DIR come from the WordPress stubs.
// Salts are defined in wp-config.php; the secret box checks defined() first.
define( 'AUTH_KEY', 'phpstan' );
define( 'SECURE_AUTH_KEY', 'phpstan' );
define( 'RW_CONNECTOR_VERSION', '0.0.0' );
define( 'RW_CONNECTOR_FILE', __FILE__ );
define( 'RW_CONNECTOR_DIR', __DIR__ . '/' );
define( 'RW_CONNECTOR_URL', 'https://example.com/' );
define( 'RW_CONNECTOR_REMOTE_DISABLED', false );
define( 'RW_MAINT_VERSION', '0.0.0' );
define( 'RW_MAINT_DIR', __DIR__ . '/' );
define( 'RW_MAINT_URL', 'https://example.com/' );
define( 'RW_MAINT_MENU_NAME', 'MainWP Bridge' );
define( 'RW_MAINT_REMOTE_ACTIONS_PAUSED', false );
define( 'RW_PORTAL_VERSION', '0.0.0' );
define( 'RW_PORTAL_DIR', __DIR__ . '/' );
define( 'RW_PORTAL_URL', 'https://example.com/' );
define( 'RW_PORTAL_REMOTE_ACTIONS_PAUSED', false );
define( 'MAINWP_CHILD_VERSION', '6.4' );
