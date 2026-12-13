<?php
/**
 * ReactWoo restore drill agent (ReactWoo Connect P3-06).
 *
 * Runs from cron on the drill account (drill.reactwoo.click), outside the
 * web root:
 *
 *   php ~/drill/bin/run.php            # one drill if maint has one, else exit
 *   php ~/drill/bin/run.php --wipe     # wipe the drill site and database now
 *
 * For one job it: downloads the backup with one-hour links from maint,
 * checks every archive opens, builds a fresh WordPress, installs the
 * silence plugin (no mail, no cron, no outgoing requests), imports the
 * database and files, points the copy at drill.reactwoo.click, checks the
 * home page answers with the site's title and that content is present,
 * then wipes everything and reports pass or fail to maint. Nothing from a
 * client site is kept. No storage key is ever held here.
 *
 * @package ReactWoo_Drill_Agent
 */

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

final class RW_Drill_Agent {

	/** Never deleted from the web root. */
	const KEEP_IN_DOCROOT = array( '.htaccess', '.htpasswd', '.user.ini', 'php.ini', 'cgi-bin', '.well-known' );

	/** @var array<string,mixed> */
	private $c;

	/** @var array<string,string> */
	private $db = array();

	/** @var string */
	private $mysql_cnf = '';

	/** @var float */
	private $started;

	/**
	 * @param array<string,mixed> $config Config.
	 */
	public function __construct( array $config ) {
		$this->c       = $config;
		$this->started = microtime( true );
	}

	/* -------------------------------------------------------------- utils */

	public function log( $message ) {
		$line = gmdate( 'c' ) . ' ' . $message . "\n";
		@file_put_contents( (string) $this->c['log'], $line, FILE_APPEND ); // phpcs:ignore
		fwrite( STDOUT, $line ); // phpcs:ignore
	}

	/**
	 * KEY=VALUE file (quotes allowed).
	 *
	 * @param string $path Path.
	 * @return array<string,string>
	 */
	public static function read_env( $path ) {
		$out = array();
		if ( ! is_readable( $path ) ) {
			return $out;
		}
		foreach ( (array) file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {
			$line = trim( (string) $line );
			if ( '' === $line || '#' === $line[0] || false === strpos( $line, '=' ) ) {
				continue;
			}
			list( $k, $v ) = explode( '=', $line, 2 );
			$k             = strtoupper( trim( preg_replace( '/^export\s+/', '', $k ) ) );
			$v             = trim( $v );
			if ( strlen( $v ) >= 2 && ( ( '"' === $v[0] && '"' === substr( $v, -1 ) ) || ( "'" === $v[0] && "'" === substr( $v, -1 ) ) ) ) {
				$v = substr( $v, 1, -1 );
			}
			$out[ $k ] = $v;
		}

		return $out;
	}

	/**
	 * First key present.
	 *
	 * @param array<string,string> $env  Env.
	 * @param array<int,string>    $keys Candidate names.
	 * @return string
	 */
	public static function pick( array $env, array $keys ) {
		foreach ( $keys as $k ) {
			if ( isset( $env[ $k ] ) && '' !== $env[ $k ] ) {
				return $env[ $k ];
			}
		}

		return '';
	}

	/**
	 * Run a command; arguments are escaped. Output is not logged (it can hold client data).
	 *
	 * @param array<int,string> $argv   Command and arguments.
	 * @param string            $output Captured stdout.
	 * @param string            $stdin_file File to feed on stdin, or ''.
	 * @return int Exit code.
	 */
	public function cmd( array $argv, &$output = '', $stdin_file = '' ) {
		$line = implode( ' ', array_map( 'escapeshellarg', $argv ) );
		if ( '' !== $stdin_file ) {
			$line .= ' < ' . escapeshellarg( $stdin_file );
		}
		$out  = array();
		$code = 0;
		exec( $line . ' 2>/dev/null', $out, $code ); // phpcs:ignore
		$output = implode( "\n", $out );

		return (int) $code;
	}

	/**
	 * @param array<int,string> $args wp-cli arguments.
	 * @param string            $out  Output.
	 * @return int
	 */
	public function wp( array $args, &$out = '' ) {
		return $this->cmd( array_merge( array( (string) $this->c['wp'], '--path=' . $this->c['docroot'], '--skip-plugins', '--skip-themes' ), $args ), $out );
	}

	/* ------------------------------------------------------------ signing */

	/**
	 * Signed POST to maint.
	 *
	 * @param string              $route Route, e.g. /reactwoo-maint/v1/drill/next.
	 * @param array<string,mixed> $body  Body.
	 * @return array<string,mixed>|null
	 */
	public function maint( $route, array $body ) {
		$json  = json_encode( $body ); // phpcs:ignore
		$ts    = (string) time();
		$nonce = bin2hex( random_bytes( 16 ) );
		$sig   = hash_hmac( 'sha256', 'POST|' . $route . '|' . $ts . '|' . $nonce . '|' . hash( 'sha256', (string) $json ), (string) $this->c['secret'] );
		// ?rest_route= works whatever maint's permalink setting is (maint uses plain permalinks).
		$ch    = curl_init( rtrim( (string) $this->c['maint_url'], '/' ) . '/?rest_route=' . rawurlencode( $route ) ); // phpcs:ignore
		curl_setopt_array( // phpcs:ignore
			$ch,
			array(
				CURLOPT_POST           => true,
				CURLOPT_POSTFIELDS     => $json,
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => 60,
				CURLOPT_HTTPHEADER     => array( 'Content-Type: application/json', 'X-RW-Drill-Timestamp: ' . $ts, 'X-RW-Drill-Nonce: ' . $nonce, 'X-RW-Drill-Signature: ' . $sig ),
			)
		);
		$res  = curl_exec( $ch ); // phpcs:ignore
		$code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE ); // phpcs:ignore
		curl_close( $ch ); // phpcs:ignore
		if ( 200 !== $code || ! is_string( $res ) ) {
			$this->log( 'maint answered HTTP ' . $code . ' for ' . $route );
			return null;
		}
		$data = json_decode( $res, true );

		return is_array( $data ) ? $data : null;
	}

	/* --------------------------------------------------------------- plan */

	/**
	 * Full restore, or database only when the files will not fit.
	 *
	 * @param array<int,array<string,mixed>> $files Files.
	 * @param int                            $quota Account limit (bytes).
	 * @return string full or db_only
	 */
	public static function choose_mode( array $files, $quota ) {
		$total = 0;
		foreach ( $files as $f ) {
			$total += (int) $f['size'];
		}

		// Archives plus their unpacked contents, with room to spare.
		return $total * 3 < (int) $quota * 0.8 ? 'full' : 'db_only';
	}

	/**
	 * Table prefix from the first part of an UpdraftPlus dump.
	 *
	 * @param string $head First lines of the SQL.
	 * @return string
	 */
	public static function table_prefix( $head ) {
		if ( preg_match( '/^#\s*Table prefix:\s*([A-Za-z0-9_]+)\s*$/m', $head, $m ) ) {
			return $m[1];
		}
		if ( preg_match( '/CREATE TABLE `([A-Za-z0-9_]+?)options`/', $head, $m ) ) {
			return $m[1];
		}

		return 'wp_';
	}

	/**
	 * Safe file name from maint (no paths).
	 *
	 * @param string $name Name.
	 * @return bool
	 */
	public static function safe_name( $name ) {
		return 1 === preg_match( '/^backup_[A-Za-z0-9_.-]+\.(gz|zip)$/', (string) $name ) && false === strpos( (string) $name, '..' );
	}

	/* ---------------------------------------------------------------- run */

	/**
	 * @return int Exit code.
	 */
	public function run() {
		$lock = fopen( $this->c['work'] . '/.lock', 'c' ); // phpcs:ignore
		if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			$this->log( 'Another drill is running.' );
			return 0;
		}
		if ( ! $this->load_db() ) {
			$this->log( 'Database credentials missing in ' . $this->c['db_env'] . ' (need DB_NAME, DB_USER, DB_PASSWORD).' );
			return 1;
		}

		$answer = $this->maint( '/reactwoo-maint/v1/drill/next', array( 'agent' => 'reactwoo-drill-agent/1' ) );
		if ( null === $answer ) {
			return 1;
		}
		if ( empty( $answer['job'] ) || ! is_array( $answer['job'] ) ) {
			return 0;
		}
		$job    = $answer['job'];
		$checks = array();
		$reason = '';
		$mode   = self::choose_mode( (array) $job['files'], (int) $this->c['quota_bytes'] );
		$this->log( 'Drill ' . $job['id'] . ' started (' . $mode . ', backup ' . $job['backup'] . ').' );

		try {
			$this->wipe();
			$reason = $this->drill( $job, $mode, $checks );
		} catch ( Throwable $e ) {
			$reason = 'Drill stopped: ' . substr( $e->getMessage(), 0, 120 );
		}
		$checks['wiped'] = $this->wipe();

		$required = 'full' === $mode
			? array( 'downloaded', 'archives_intact', 'database_imported', 'files_restored', 'home_page', 'title_matches', 'content_present', 'wiped' )
			: array( 'downloaded', 'archives_intact', 'database_imported', 'content_present', 'wiped' );
		$pass     = '' === $reason;
		foreach ( $required as $name ) {
			if ( empty( $checks[ $name ] ) ) {
				$pass   = false;
				$reason = '' !== $reason ? $reason : 'Check failed: ' . $name . '.';
			}
		}
		if ( 'db_only' === $mode && $pass ) {
			$reason = 'Files too large for the drill account; database restored and checked.';
		}

		$this->maint(
			'/reactwoo-maint/v1/drill/result',
			array(
				'job_id'     => $job['id'],
				'status'     => $pass ? 'pass' : 'fail',
				'mode'       => $mode,
				'checks'     => $checks,
				'reason'     => $reason,
				'duration_s' => (int) round( microtime( true ) - $this->started ),
			)
		);
		$this->log( 'Drill ' . $job['id'] . ' ' . ( $pass ? 'passed' : 'FAILED: ' . $reason ) );

		return 0;
	}

	/**
	 * @param array<string,mixed>  $job    Job.
	 * @param string               $mode   Mode.
	 * @param array<string,bool>   $checks Checks (filled in).
	 * @return string Reason it stopped, or '' when it ran to the end.
	 */
	private function drill( array $job, $mode, array &$checks ) {
		$work  = (string) $this->c['work'];
		$files = array();
		foreach ( (array) $job['files'] as $f ) {
			if ( 'db_only' === $mode && 'db' !== $f['entity'] ) {
				continue;
			}
			if ( ! self::safe_name( (string) $f['name'] ) ) {
				return 'Unexpected file name from maint.';
			}
			$files[] = $f;
		}

		// 1. Download.
		foreach ( $files as $f ) {
			$dest = $work . '/' . $f['name'];
			$fh   = fopen( $dest, 'wb' ); // phpcs:ignore
			$ch   = curl_init( (string) $f['url'] ); // phpcs:ignore
			curl_setopt_array( $ch, array( CURLOPT_FILE => $fh, CURLOPT_TIMEOUT => 1800, CURLOPT_FAILONERROR => true ) ); // phpcs:ignore
			$ok = curl_exec( $ch ); // phpcs:ignore
			curl_close( $ch ); // phpcs:ignore
			fclose( $fh ); // phpcs:ignore
			if ( ! $ok || filesize( $dest ) !== (int) $f['size'] ) {
				$checks['downloaded'] = false;
				return 'Download incomplete: ' . $f['name'] . '.';
			}
		}
		$checks['downloaded'] = true;

		// 2. Every archive opens.
		$db_file = '';
		foreach ( $files as $f ) {
			$path = $work . '/' . $f['name'];
			$code = 'db' === $f['entity'] ? $this->cmd( array( 'gzip', '-t', $path ) ) : $this->cmd( array( 'unzip', '-tq', $path ) );
			if ( 0 !== $code ) {
				$checks['archives_intact'] = false;
				return 'Archive damaged: ' . $f['name'] . '.';
			}
			if ( 'db' === $f['entity'] ) {
				$db_file = $path;
			}
		}
		$checks['archives_intact'] = true;

		// 3. Fresh WordPress, silenced before anything from the backup runs.
		$docroot = (string) $this->c['docroot'];
		if ( 0 !== $this->cmd( array( (string) $this->c['wp'], 'core', 'download', '--path=' . $docroot, '--skip-content', '--force', '--quiet' ) ) ) {
			return 'WordPress could not be downloaded.';
		}
		$sql = $work . '/restore.sql';
		if ( 0 !== $this->cmd( array( 'sh', '-c', 'gzip -dc ' . escapeshellarg( $db_file ) . ' > ' . escapeshellarg( $sql ) ) ) ) {
			return 'The database dump could not be unpacked.';
		}
		$head   = (string) file_get_contents( $sql, false, null, 0, 65536 ); // phpcs:ignore
		$prefix = self::table_prefix( $head );
		// Written directly so the database password never appears on a command line.
		if ( false === file_put_contents( $docroot . '/wp-config.php', self::wp_config( $this->db, $prefix ) ) ) { // phpcs:ignore
			return 'wp-config.php could not be written.';
		}
		chmod( $docroot . '/wp-config.php', 0600 ); // phpcs:ignore
		$this->install_silence();

		// 4. Database.
		if ( 0 !== $this->cmd( array( 'mysql', '--defaults-extra-file=' . $this->mysql_cnf, $this->db['name'] ), $ignored, $sql ) ) {
			$checks['database_imported'] = false;
			return 'The database did not import.';
		}
		@unlink( $sql ); // phpcs:ignore
		$old  = '';
		$this->wp( array( 'option', 'get', 'siteurl' ), $old );
		$name = '';
		$this->wp( array( 'option', 'get', 'blogname' ), $name );
		$checks['database_imported'] = 0 === strpos( trim( $old ), 'http' );
		if ( ! $checks['database_imported'] ) {
			return 'The database imported but has no site address.';
		}
		$count = '';
		$this->wp( array( 'db', 'query', "SELECT COUNT(*) FROM {$prefix}posts WHERE post_status = 'publish'", '--skip-column-names' ), $count );
		$checks['content_present'] = (int) trim( $count ) > 0;

		if ( 'db_only' === $mode ) {
			return '';
		}

		// 5. Files.
		foreach ( $files as $f ) {
			if ( 'db' === $f['entity'] ) {
				continue;
			}
			if ( 0 !== $this->cmd( array( 'unzip', '-qo', $work . '/' . $f['name'], '-d', $docroot . '/wp-content' ) ) ) {
				$checks['files_restored'] = false;
				return 'Files did not unpack: ' . $f['name'] . '.';
			}
		}
		$this->install_silence(); // Again, in case the backup carried mu-plugins.
		$checks['files_restored'] = is_dir( $docroot . '/wp-content/themes' );

		// 6. Point the copy at the drill site and load the home page.
		$new = rtrim( (string) $this->c['site_url'], '/' );
		$old = rtrim( trim( $old ), '/' );
		foreach ( array( $old, (string) preg_replace( '#^https?:#', 'http:', $old ) ) as $from ) {
			$this->wp( array( 'search-replace', $from, $new, '--all-tables-with-prefix', '--precise', '--no-report' ) );
		}
		$auth = self::read_env( (string) $this->c['basic_auth_env'] );
		$user = self::pick( $auth, array( 'BASIC_AUTH_USER', 'USER', 'USERNAME' ) );
		$pass = self::pick( $auth, array( 'BASIC_AUTH_PASS', 'BASIC_AUTH_PASSWORD', 'PASSWORD', 'PASS' ) );
		$ch   = curl_init( $new . '/' ); // phpcs:ignore
		curl_setopt_array( $ch, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3, CURLOPT_TIMEOUT => 60, CURLOPT_USERPWD => $user . ':' . $pass ) ); // phpcs:ignore
		$html = (string) curl_exec( $ch ); // phpcs:ignore
		$code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE ); // phpcs:ignore
		curl_close( $ch ); // phpcs:ignore
		$checks['home_page']     = 200 === $code && strlen( $html ) > 500;
		$title                   = trim( $name );
		$checks['title_matches'] = '' !== $title && ( false !== stripos( $html, $title ) || false !== stripos( $html, htmlspecialchars( $title, ENT_QUOTES ) ) );

		return $checks['home_page'] ? '' : 'The restored home page answered HTTP ' . $code . '.';
	}

	/**
	 * wp-config.php for the drill copy: silenced and locked.
	 *
	 * @param array<string,string> $db     Credentials.
	 * @param string               $prefix Table prefix.
	 * @return string
	 */
	public static function wp_config( array $db, $prefix ) {
		$q     = static function ( $v ) {
			return var_export( (string) $v, true ); // phpcs:ignore
		};
		$salts = '';
		foreach ( array( 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT' ) as $k ) {
			$salts .= "define( '{$k}', " . $q( bin2hex( random_bytes( 32 ) ) ) . " );\n";
		}
		$prefix = 1 === preg_match( '/^[A-Za-z0-9_]+$/', (string) $prefix ) ? $prefix : 'wp_';

		return "<?php\n// ReactWoo restore drill: temporary, wiped after every drill.\n"
			. 'define( \'DB_NAME\', ' . $q( $db['name'] ) . " );\n"
			. 'define( \'DB_USER\', ' . $q( $db['user'] ) . " );\n"
			. 'define( \'DB_PASSWORD\', ' . $q( $db['pass'] ) . " );\n"
			. 'define( \'DB_HOST\', ' . $q( $db['host'] ) . " );\n"
			. "define( 'DB_CHARSET', 'utf8mb4' );\ndefine( 'DB_COLLATE', '' );\n"
			. $salts
			. '$table_prefix = ' . $q( $prefix ) . ";\n"
			. "define( 'DISABLE_WP_CRON', true );\ndefine( 'WP_HTTP_BLOCK_EXTERNAL', true );\ndefine( 'DISALLOW_FILE_MODS', true );\ndefine( 'AUTOMATIC_UPDATER_DISABLED', true );\ndefine( 'WP_ENVIRONMENT_TYPE', 'staging' );\ndefine( 'WP_DEBUG', false );\n"
			. "if ( ! defined( 'ABSPATH' ) ) {\n\tdefine( 'ABSPATH', __DIR__ . '/' );\n}\nrequire_once ABSPATH . 'wp-settings.php';\n";
	}

	private function install_silence() {
		$dir = $this->c['docroot'] . '/wp-content/mu-plugins';
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0755, true ); // phpcs:ignore
		}
		copy( __DIR__ . '/rw-drill-silence.php', $dir . '/000-rw-drill-silence.php' ); // phpcs:ignore
	}

	/**
	 * Remove every table, the site files (keeping .htaccess) and the downloads.
	 *
	 * @return bool
	 */
	public function wipe() {
		$ok     = true;
		$tables = '';
		if ( '' !== $this->mysql_cnf ) {
			$this->cmd( array( 'mysql', '--defaults-extra-file=' . $this->mysql_cnf, '-N', '-e', 'SHOW TABLES', $this->db['name'] ), $tables );
			foreach ( array_filter( array_map( 'trim', explode( "\n", $tables ) ) ) as $t ) {
				if ( 1 === preg_match( '/^[A-Za-z0-9_$]+$/', $t ) ) {
					$ok = 0 === $this->cmd( array( 'mysql', '--defaults-extra-file=' . $this->mysql_cnf, '-e', 'DROP TABLE IF EXISTS `' . $t . '`', $this->db['name'] ) ) && $ok;
				}
			}
		}
		// Keep the account's own files (cPanel defaults, SSL validation, protection).
		foreach ( array( (string) $this->c['docroot'] => self::KEEP_IN_DOCROOT, (string) $this->c['work'] => array( '.lock', 'mysql.cnf' ) ) as $dir => $keep ) {
			foreach ( (array) scandir( $dir ) as $entry ) {
				if ( '.' === $entry || '..' === $entry || in_array( $entry, $keep, true ) ) {
					continue;
				}
				$ok = 0 === $this->cmd( array( 'rm', '-rf', '--', $dir . '/' . $entry ) ) && $ok;
			}
		}

		return $ok;
	}

	/**
	 * @return bool
	 */
	public function load_db() {
		$env      = self::read_env( (string) $this->c['db_env'] );
		$this->db = array(
			'name' => self::pick( $env, array( 'DB_NAME', 'DATABASE', 'MYSQL_DATABASE' ) ),
			'user' => self::pick( $env, array( 'DB_USER', 'USER', 'MYSQL_USER' ) ),
			'pass' => self::pick( $env, array( 'DB_PASSWORD', 'DB_PASS', 'PASSWORD', 'MYSQL_PASSWORD' ) ),
			'host' => self::pick( $env, array( 'DB_HOST', 'HOST', 'MYSQL_HOST' ) ),
		);
		$this->db['host'] = '' === $this->db['host'] ? 'localhost' : $this->db['host'];
		if ( '' === $this->db['name'] || '' === $this->db['user'] || '' === $this->db['pass'] ) {
			return false;
		}
		$this->mysql_cnf = $this->c['work'] . '/mysql.cnf';
		file_put_contents( $this->mysql_cnf, "[client]\nuser=\"" . addcslashes( $this->db['user'], '"\\' ) . "\"\npassword=\"" . addcslashes( $this->db['pass'], '"\\' ) . "\"\nhost=\"" . addcslashes( $this->db['host'], '"\\' ) . "\"\n" ); // phpcs:ignore
		chmod( $this->mysql_cnf, 0600 ); // phpcs:ignore

		return true;
	}
}

if ( ! defined( 'RW_DRILL_AGENT_NO_RUN' ) ) {
	$rw_opts   = getopt( '', array( 'config::', 'wipe' ) );
	$rw_config = isset( $rw_opts['config'] ) ? (string) $rw_opts['config'] : getenv( 'HOME' ) . '/drill/config.php';
	if ( ! is_readable( $rw_config ) ) {
		fwrite( STDERR, "Config not found: {$rw_config}\n" ); // phpcs:ignore
		exit( 1 );
	}
	$rw_agent = new RW_Drill_Agent( require $rw_config );
	if ( isset( $rw_opts['wipe'] ) ) {
		$rw_agent->load_db();
		exit( $rw_agent->wipe() ? 0 : 1 );
	}
	exit( $rw_agent->run() );
}
