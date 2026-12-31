<?php
/**
 * M5 (security review): reliable event delivery.
 *
 * The outbox runs here against a real SQL database (SQLite through PDO,
 * one file, two connections standing in for two PHP processes), so the
 * claim, lease, acknowledgement and unique-key behaviour are exercised as
 * SQL, not as array stubs.
 */

require_once __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-events.php';
require_once __DIR__ . '/../reactwoo-support-portal/includes/class-rw-hub-events.php';

if ( ! function_exists( 'do_action' ) ) {
	/** Runs callables in $GLOBALS['rw_test_hooks'][ $hook ]. */
	function do_action( $hook, ...$args ) {
		foreach ( isset( $GLOBALS['rw_test_hooks'][ $hook ] ) ? (array) $GLOBALS['rw_test_hooks'][ $hook ] : array() as $cb ) {
			call_user_func_array( $cb, $args );
		}
	}
}

if ( ! class_exists( 'RW_SQLite_Wpdb' ) ) {
	/** The parts of wpdb the outbox uses, over PDO SQLite. */
	class RW_SQLite_Wpdb {
		public $prefix = 'wp_';
		public $pdo;
		public $last_error = '';
		public function __construct( $file ) {
			$this->pdo = new PDO( 'sqlite:' . $file );
			$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
			$this->pdo->exec( 'PRAGMA busy_timeout = 2000' );
		}
		public function prepare( $q, ...$args ) {
			$args = isset( $args[0] ) && is_array( $args[0] ) ? $args[0] : $args;
			$pdo  = $this->pdo;
			$i    = 0;
			return preg_replace_callback(
				'/%[sdf]/',
				static function ( $m ) use ( &$i, $args, $pdo ) {
					$v = $args[ $i++ ];
					return '%s' === $m[0] ? $pdo->quote( (string) $v ) : ( '%d' === $m[0] ? (string) (int) $v : (string) (float) $v );
				},
				$q
			);
		}
		public function query( $sql ) {
			$this->last_error = ''; // Like wpdb::flush(): each query starts clean.
			try {
				return $this->pdo->exec( $sql );
			} catch ( PDOException $e ) {
				$this->last_error = $e->getMessage();
				return false;
			}
		}
		public $insert_id = 0;
		public function suppress_errors( $on = true ) {
			unset( $on );
			return false;
		}
		/** When true, a failed read returns null and sets last_error, as wpdb does, instead of throwing. */
		public $soft_errors = false;
		private function read( $sql ) {
			$this->last_error = ''; // Like wpdb::flush(): each query starts clean.
			try {
				return $this->pdo->query( $sql );
			} catch ( PDOException $e ) {
				if ( ! $this->soft_errors ) {
					throw $e;
				}
				$this->last_error = $e->getMessage();
				return null;
			}
		}
		public function get_results( $sql, $output = 'OBJECT' ) {
			$q = $this->read( $sql );
			return null === $q ? null : $q->fetchAll( 'ARRAY_A' === $output ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ );
		}
		public function get_row( $sql, $output = 'OBJECT' ) {
			$q = $this->read( $sql );
			$r = null === $q ? false : $q->fetch( 'ARRAY_A' === $output ? PDO::FETCH_ASSOC : PDO::FETCH_OBJ );
			return false === $r ? null : $r;
		}
		public function get_var( $sql ) {
			$q = $this->read( $sql );
			$r = null === $q ? false : $q->fetchColumn();
			return false === $r ? null : $r;
		}
		public function get_col( $sql ) {
			$q = $this->read( $sql );
			return null === $q ? null : $q->fetchAll( PDO::FETCH_COLUMN, 0 );
		}
		public function insert( $table, $data, $formats = array() ) {
			unset( $formats );
			$cols = array_keys( $data );
			try {
				$st = $this->pdo->prepare( 'INSERT INTO ' . $table . ' ("' . implode( '","', $cols ) . '") VALUES (' . implode( ',', array_fill( 0, count( $cols ), '?' ) ) . ')' );
				$st->execute( array_values( $data ) );
				$this->insert_id = (int) $this->pdo->lastInsertId();
				return 1;
			} catch ( PDOException $e ) {
				$this->last_error = $e->getMessage();
				return false;
			}
		}
		public function update( $table, $data, $where ) {
			$set  = array();
			$cond = array();
			foreach ( array_keys( $data ) as $c ) {
				$set[] = '"' . $c . '" = ?';
			}
			foreach ( array_keys( $where ) as $c ) {
				$cond[] = '"' . $c . '" = ?';
			}
			try {
				$st = $this->pdo->prepare( 'UPDATE ' . $table . ' SET ' . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $cond ) );
				$st->execute( array_merge( array_values( $data ), array_values( $where ) ) );
				return $st->rowCount();
			} catch ( PDOException $e ) {
				$this->last_error = $e->getMessage();
				return false;
			}
		}
	}
}

$eo_file = sys_get_temp_dir() . '/rw-outbox-' . bin2hex( random_bytes( 4 ) ) . '.sqlite';
$eo_a    = new RW_SQLite_Wpdb( $eo_file );
$eo_b    = new RW_SQLite_Wpdb( $eo_file ); // A second "process".
$eo_t    = RW_Maint_DB::table( 'event_outbox' );
// The same columns, keys and defaults as the MySQL table in RW_Maint_DB.
$eo_a->pdo->exec( "CREATE TABLE {$eo_t} ( id INTEGER PRIMARY KEY AUTOINCREMENT, dedupe_key VARCHAR(64) NOT NULL UNIQUE, event_type VARCHAR(32) NOT NULL, portal_site_id INTEGER NOT NULL, payload TEXT NOT NULL, status VARCHAR(12) NOT NULL DEFAULT 'pending', attempts INTEGER NOT NULL DEFAULT 0, next_attempt_at DATETIME NOT NULL, lease_token VARCHAR(32) DEFAULT NULL, lease_until DATETIME DEFAULT NULL, last_error VARCHAR(191) NOT NULL DEFAULT '', dead_reason VARCHAR(20) NOT NULL DEFAULT '', created_at DATETIME NOT NULL, updated_at DATETIME NOT NULL )" );
$eo_a->pdo->exec( "CREATE INDEX status_next ON {$eo_t} (status, next_attempt_at)" );
$eo_db = (string) file_get_contents( __DIR__ . '/../reactwoo-maint-bridge/includes/class-rw-maint-db.php' );
rw_test( 'M5 the outbox is its own table with a unique dedupe key (DB 1.7+)', 1 === preg_match( "/const DB_VERSION = '1\\.([7-9]|[1-9][0-9])';/", $eo_db ) && false !== strpos( $eo_db, 'UNIQUE KEY dedupe_key (dedupe_key)' ) && false !== strpos( $eo_db, 'dbDelta( $out_sql );' ) && false !== strpos( $eo_db, 'lease_until DATETIME DEFAULT NULL' ) );

$eo_saved_wpdb    = isset( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
$eo_saved_filters = isset( $GLOBALS['rw_filters'] ) ? $GLOBALS['rw_filters'] : array();
$eo_saved_options = isset( $GLOBALS['rw_options'] ) ? $GLOBALS['rw_options'] : array();
$GLOBALS['wpdb']  = $eo_a;
$GLOBALS['rw_filters']['rw_maint_event_outbox_ready'] = static function () {
	return true;
};
$eo_posts = array();
$eo_reply = array( 'received' => true );
$GLOBALS['rw_filters']['rw_maint_events_post'] = static function () use ( &$eo_posts, &$eo_reply ) {
	return static function ( $route, $body ) use ( &$eo_posts, &$eo_reply ) {
		unset( $route );
		$eo_posts[] = $body;
		return is_callable( $eo_reply ) ? call_user_func( $eo_reply, $body ) : $eo_reply;
	};
};
$eo_ev = static function ( $n, $type = 'monitor_down', $site = 801 ) {
	return array(
		'schema'         => 'maint.event/v1',
		'type'           => $type,
		'portal_site_id' => $site,
		'occurred_at'    => '2026-12-23T08:00:00Z',
		'dedupe_key'     => RW_Maint_Events::dedupe_key( $type, $site, 'm5-' . $n ),
		'details'        => array( 'checked_at' => '2026-12-23T08:00:00Z' ),
	);
};
$eo_count = static function ( $where = '1=1' ) use ( $eo_a, $eo_t ) {
	return (int) $eo_a->get_var( "SELECT COUNT(*) FROM {$eo_t} WHERE {$where}" );
};
$eo_due = static function () use ( $eo_a, $eo_t ) {
	$eo_a->pdo->exec( "UPDATE {$eo_t} SET next_attempt_at = '2000-01-01 00:00:00'" );
};
$eo_expire = static function () use ( $eo_a, $eo_t ) {
	$eo_a->pdo->exec( "UPDATE {$eo_t} SET lease_until = '2000-01-01 00:00:00' WHERE lease_until IS NOT NULL" );
};
$eo_reset = static function () use ( $eo_a, $eo_t, &$eo_posts, &$eo_reply ) {
	$eo_a->pdo->exec( "DELETE FROM {$eo_t}" );
	$eo_posts = array();
	$eo_reply = array( 'received' => true );
	delete_option( RW_Maint_Events::OUTBOX );
	RW_Maint_Audit::$events = array();
};
$eo_audits = static function ( $what ) {
	$n = 0;
	foreach ( RW_Maint_Audit::$events as $e ) {
		if ( $what === $e['event'] ) {
			++$n;
		}
	}
	return $n;
};

// Acknowledged delivery.
$eo_reset();
rw_test( 'M5 an acknowledged event is sent once and its row deleted', true === RW_Maint_Events::send( $eo_ev( 1 ) ) && 1 === count( $eo_posts ) && 0 === $eo_count() && 1 === $eo_audits( 'event_sent' ) );
$eo_reset();
$eo_reply = array( 'filed' => true ); // No "received".
rw_test( 'M5 a reply without an acknowledgement keeps the row', false === RW_Maint_Events::send( $eo_ev( 2 ) ) && 1 === $eo_count( "status = 'pending' AND attempts = 1" ) );
$eo_reset();
$eo_reply = new WP_Error( 'rw_maint_portal_unreachable', 'down', array( 'status' => 502 ) );
RW_Maint_Events::send( $eo_ev( 3 ) );
$eo_row = $eo_a->get_row( "SELECT * FROM {$eo_t}" );
rw_test( 'M5 an unreachable portal leaves the event pending, unleased, with a backoff', is_object( $eo_row ) && 'pending' === $eo_row->status && null === $eo_row->lease_token && strtotime( $eo_row->next_attempt_at . ' UTC' ) >= time() + 50 && false !== strpos( $eo_row->last_error, 'HTTP 502' ) && 1 === $eo_audits( 'event_queued' ) );
$eo_reply = array( 'received' => true );
rw_test( 'M5 a flush before the backoff is due sends nothing', 0 === RW_Maint_Events::flush() && 1 === count( $eo_posts ) );
$eo_due();
rw_test( 'M5 once due, the flush delivers it and deletes the row', 1 === RW_Maint_Events::flush() && 0 === $eo_count() );

// More than 200 events while the portal is down: none dropped.
$eo_reset();
$eo_reply = new WP_Error( 'rw_maint_portal_unreachable', 'down', array( 'status' => 503 ) );
for ( $eo_i = 0; $eo_i < 250; $eo_i++ ) {
	RW_Maint_Events::send( $eo_ev( 'bulk-' . $eo_i ) );
}
rw_test( 'M5 250 undelivered events are all kept (the old outbox dropped all but 200)', 250 === $eo_count( "status = 'pending'" ) );
$eo_reply = array( 'received' => true );
$eo_posts = array();
$eo_due();
$eo_sent = 0;
for ( $eo_i = 0; $eo_i < 6; $eo_i++ ) {
	$eo_sent += RW_Maint_Events::flush();
}
$eo_keys = array();
foreach ( $eo_posts as $eo_p ) {
	$eo_keys[ $eo_p['dedupe_key'] ] = true;
}
rw_test( 'M5 they are delivered in batches of 50, each exactly once, oldest first', 250 === $eo_sent && 250 === count( $eo_posts ) && 250 === count( $eo_keys ) && 0 === $eo_count() && $eo_ev( 'bulk-0' )['dedupe_key'] === $eo_posts[0]['dedupe_key'] );

// Concurrency: process B flushes while process A is mid-send.
$eo_reset();
$eo_reply = new WP_Error( 'x', 'down', array( 'status' => 503 ) );
RW_Maint_Events::send( $eo_ev( 'c1' ) );
RW_Maint_Events::send( $eo_ev( 'c2' ) );
$eo_due();
$eo_reply = array( 'received' => true );
$eo_posts = array();
$eo_b_sent = null;
$eo_inner = false;
$eo_hook  = static function () use ( &$eo_inner, &$eo_b_sent, $eo_a, $eo_b ) {
	if ( $eo_inner ) {
		return;
	}
	$eo_inner        = true;
	$GLOBALS['wpdb'] = $eo_b; // Process B, its own connection.
	$eo_b_sent       = RW_Maint_Events::flush();
	$GLOBALS['wpdb'] = $eo_a;
};
$GLOBALS['rw_test_hooks']['rw_maint_event_before_post'] = array( $eo_hook );
$eo_a_sent = RW_Maint_Events::flush();
unset( $GLOBALS['rw_test_hooks']['rw_maint_event_before_post'] );
$eo_keys = array();
foreach ( $eo_posts as $eo_p ) {
	$eo_keys[] = $eo_p['dedupe_key'];
}
rw_test( 'M5 two concurrent flushes never send the same event twice', 2 === $eo_a_sent + (int) $eo_b_sent && 2 === count( $eo_posts ) && count( $eo_keys ) === count( array_unique( $eo_keys ) ) && 0 === $eo_count() );

// A sender that read the row just before another claimed it must lose.
$eo_reset();
$eo_reply = new WP_Error( 'x', 'down', array( 'status' => 503 ) );
RW_Maint_Events::send( $eo_ev( 'race' ) );
$eo_due();
$eo_reply = array( 'received' => true );
$eo_stale = $eo_b->get_row( "SELECT * FROM {$eo_t}" ); // B reads first.
$eo_posts = array();
$eo_raced   = null;
$eo_entered = false;
$GLOBALS['rw_test_hooks']['rw_maint_event_before_post'] = array(
	static function () use ( &$eo_raced, &$eo_entered, $eo_stale, $eo_a, $eo_b ) {
		if ( $eo_entered ) {
			return;
		}
		$eo_entered      = true;
		$GLOBALS['wpdb'] = $eo_b;
		$eo_raced        = RW_Maint_Events::deliver( $eo_stale ); // B tries while A holds the lease.
		$GLOBALS['wpdb'] = $eo_a;
	},
);
$eo_won = RW_Maint_Events::flush();
unset( $GLOBALS['rw_test_hooks']['rw_maint_event_before_post'] );
rw_test( 'M5 a sender holding a stale copy cannot claim a leased row', false === $eo_raced && 1 === $eo_won && 1 === count( $eo_posts ) && 0 === $eo_count() );

// Crash recovery.
$eo_reset();
$eo_reply = new WP_Error( 'x', 'down', array( 'status' => 503 ) );
RW_Maint_Events::send( $eo_ev( 'crash1' ) );
$eo_due();
$eo_reply = array( 'received' => true );
$eo_posts = array();
$GLOBALS['rw_test_hooks']['rw_maint_event_before_post'] = array(
	static function () {
		throw new RuntimeException( 'process died before posting' );
	},
);
try {
	RW_Maint_Events::flush();
} catch ( RuntimeException $e ) {
	unset( $e );
}
unset( $GLOBALS['rw_test_hooks']['rw_maint_event_before_post'] );
rw_test( 'M5 a crash after the claim leaves the row, leased, nothing posted', 1 === $eo_count( "status = 'pending' AND lease_token IS NOT NULL" ) && array() === $eo_posts );
rw_test( 'M5 while the lease holds, no one else sends it', 0 === RW_Maint_Events::flush() && array() === $eo_posts );
$eo_expire();
rw_test( 'M5 after the lease expires, it is delivered', 1 === RW_Maint_Events::flush() && 1 === count( $eo_posts ) && 0 === $eo_count() );

// Crash between the portal's acknowledgement and our delete: resent, and
// the portal answers with the incident already filed (idempotent).
$eo_reset();
$eo_sites        = RW_Sites::$sites;
RW_Sites::$sites = array( (object) array( 'id' => 801, 'user_id' => 61, 'subscription_id' => 9101, 'status' => 'connected', 'site_url' => 'https://example.com' ) );
$eo_flow         = array();
$GLOBALS['rw_filters']['rw_portal_support_create_item'] = static function () use ( &$eo_flow ) {
	return static function ( $args ) use ( &$eo_flow ) {
		// Flow's dedupe: one item per key (RWF_Intake::create_item()).
		if ( isset( $eo_flow[ $args['dedupe_key'] ] ) ) {
			return array( 'item_id' => $eo_flow[ $args['dedupe_key'] ], 'created' => false );
		}
		$eo_flow[ $args['dedupe_key'] ] = 9300 + count( $eo_flow );
		return array( 'item_id' => $eo_flow[ $args['dedupe_key'] ], 'created' => true );
	};
};
$eo_answers = array();
$eo_reply   = static function ( $body ) use ( &$eo_answers ) {
	$r            = RW_Hub_Events::file( $body );
	$eo_answers[] = $r;
	return $r;
};
$GLOBALS['rw_test_hooks']['rw_maint_event_after_post'] = array(
	static function () {
		throw new RuntimeException( 'process died before the delete' );
	},
);
try {
	RW_Maint_Events::send( $eo_ev( 'crash2' ) );
} catch ( RuntimeException $e ) {
	unset( $e );
}
unset( $GLOBALS['rw_test_hooks']['rw_maint_event_after_post'] );
rw_test( 'M5 a crash after the post keeps the row for a resend', 1 === $eo_count() && 1 === count( $eo_flow ) );
$eo_expire();
RW_Maint_Events::flush();
rw_test( 'M5 the resend is idempotent downstream: one incident, reported as a duplicate', 0 === $eo_count() && 1 === count( $eo_flow ) && 2 === count( $eo_answers ) && false === $eo_answers[0]['duplicate'] && true === $eo_answers[1]['duplicate'] && $eo_answers[0]['reference'] === $eo_answers[1]['reference'] );
RW_Sites::$sites = $eo_sites;

// Bounded retries and dead letters. (N3: an outage, 5xx, no longer uses up
// the attempts, so this uses a non-outage failure.)
$eo_reset();
$eo_reply = new WP_Error( 'rw_conflict', 'conflict', array( 'status' => 409 ) );
RW_Maint_Events::send( $eo_ev( 'retry' ) );
for ( $eo_i = 1; $eo_i < RW_Maint_Events::MAX_ATTEMPTS + 3; $eo_i++ ) {
	$eo_due();
	RW_Maint_Events::flush();
}
rw_test( 'M5 retries stop at MAX_ATTEMPTS; the event is kept as dead, not dropped', 1 === $eo_count( "status = 'dead' AND dead_reason = 'other' AND attempts = " . RW_Maint_Events::MAX_ATTEMPTS ) && RW_Maint_Events::MAX_ATTEMPTS === count( $eo_posts ) && 1 === $eo_audits( 'event_dead_letter' ) );
$eo_st = RW_Maint_Events::stats();
rw_test( 'M5 dead events are listed for a person', 1 === $eo_st['dead'] && 0 === $eo_st['pending'] && $eo_ev( 'retry' )['dedupe_key'] === $eo_st['dead_rows'][0]['dedupe_key'] );
$eo_reply = array( 'received' => true );
rw_test( 'M5 retry-dead makes it pending again and it is delivered', 1 === RW_Maint_Events::retry_dead() && 1 === RW_Maint_Events::flush() && 0 === $eo_count() );
$eo_reset();
$eo_reply = new WP_Error( 'rw_event_invalid', 'bad', array( 'status' => 400 ) );
RW_Maint_Events::send( $eo_ev( 'bad' ) );
rw_test( 'M5 a request the portal can never accept (400) is dead at once', 1 === $eo_count( "status = 'dead' AND attempts = 1" ) );
$eo_reply = array( 'received' => true );
rw_test( 'M5 the hub seeing the same event again revives a dead row and sends it', true === RW_Maint_Events::send( $eo_ev( 'bad' ) ) && 0 === $eo_count() );
$eo_reset();
$eo_reply = new WP_Error( 'rw_hub_signature', 'no', array( 'status' => 401 ) );
RW_Maint_Events::send( $eo_ev( 'auth' ) );
rw_test( 'M5 an auth failure (401, e.g. during a secret change) is retried, not dead', 1 === $eo_count( "status = 'pending'" ) );

// Migration from the old option outbox.
$eo_reset();
update_option(
	RW_Maint_Events::OUTBOX,
	array(
		$eo_ev( 'old1' )['dedupe_key'] => $eo_ev( 'old1' ),
		$eo_ev( 'old2' )['dedupe_key'] => $eo_ev( 'old2' ),
		'junk'                         => array( 'not' => 'an event' ),
	)
);
$eo_n = RW_Maint_Events::flush();
rw_test( 'M5 events in the old option outbox move to the table and are delivered', 2 === $eo_n && 2 === count( $eo_posts ) && 0 === $eo_count() && array( 'junk' => array( 'not' => 'an event' ) ) === get_option( RW_Maint_Events::OUTBOX ) );

// Before the table exists (DB 1.7 not applied yet): the old outbox, fixed.
$eo_reset();
$GLOBALS['rw_filters']['rw_maint_event_outbox_ready'] = static function () {
	return false;
};
$eo_reply = new WP_Error( 'x', 'down', array( 'status' => 503 ) );
for ( $eo_i = 0; $eo_i < 210; $eo_i++ ) {
	RW_Maint_Events::send( $eo_ev( 'legacy-' . $eo_i ) );
}
$eo_box = get_option( RW_Maint_Events::OUTBOX );
rw_test( 'M5 without the table, the old outbox no longer drops events past 200 and warns', 210 === count( $eo_box ) && $eo_audits( 'event_backlog' ) > 0 );
$eo_k0    = $eo_ev( 'legacy-0' )['dedupe_key'];
$eo_reply = static function ( $body ) use ( $eo_k0 ) {
	return $eo_k0 === $body['dedupe_key'] ? new WP_Error( 'x', 'down', array( 'status' => 503 ) ) : array( 'received' => true );
};
$eo_n   = RW_Maint_Events::flush();
$eo_box = get_option( RW_Maint_Events::OUTBOX );
rw_test( 'M5 without the table, a flush removes only acknowledged events', 209 === $eo_n && array( $eo_k0 ) === array_keys( $eo_box ) && false === get_option( 'rw_maint_event_outbox_lock' ) );
add_option( 'rw_maint_event_outbox_lock', time() );
$eo_posts = array();
rw_test( 'M5 without the table, a second flush does not run while one holds the lock', 0 === RW_Maint_Events::flush() && array() === $eo_posts );
delete_option( 'rw_maint_event_outbox_lock' );

$GLOBALS['wpdb']       = $eo_saved_wpdb;
$GLOBALS['rw_filters'] = $eo_saved_filters;
$GLOBALS['rw_options'] = $eo_saved_options;
RW_Maint_Audit::$events = array();
RW_Audit::$events       = array();
$eo_a = null;
$eo_b = null;
@unlink( $eo_file );
