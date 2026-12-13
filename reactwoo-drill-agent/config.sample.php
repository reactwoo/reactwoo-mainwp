<?php
/**
 * Copy to ~/drill/config.php (mode 600) and fill in. Never commit the copy.
 */
return array(
	// maint (the hub) and the shared secret (same value as RW_MAINT_DRILL_SECRET there).
	'maint_url'     => 'https://maint.reactwoo.com',
	'secret'        => 'CHANGE-ME-at-least-32-random-characters',

	// Where restored sites run (password-protected, noindex).
	'site_url'      => 'https://drill.reactwoo.click',
	'docroot'       => getenv( 'HOME' ) . '/public_html',
	'work'          => getenv( 'HOME' ) . '/drill/work',
	'log'           => getenv( 'HOME' ) . '/drill/logs/drill.log',

	// Files written by the account set-up (KEY=VALUE lines, mode 600).
	'db_env'        => getenv( 'HOME' ) . '/drill/.db-credentials.env',
	'basic_auth_env' => getenv( 'HOME' ) . '/drill/.basic-auth.env',

	// Tools.
	'wp'            => '/usr/local/bin/wp',
	'php'           => PHP_BINARY,

	// Disk: the account limit. Bigger backups are drilled database-only.
	'quota_bytes'   => 5000 * 1024 * 1024,
);
