<?php
/** The parts of $wpdb the class uses, including silent reconnection. */
final class HO_Wpdb {
	public $prefix     = 'ho_';
	public $last_error = '';
	public $pdo;
	public $before; // Callable run before each query: fn( $sql, $self ).
	public function __construct() {
		$this->connect();
	}
	public function connect() {
		$this->pdo = new PDO( (string) getenv( 'RW_AUTHORITY_TEST_DSN' ), (string) getenv( 'RW_AUTHORITY_TEST_USER' ), (string) getenv( 'RW_AUTHORITY_TEST_PASS' ), array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		$this->pdo->exec( 'SET SESSION innodb_lock_wait_timeout = 1' );
	}
	public function prepare( $q, ...$a ) {
		$a = isset( $a[0] ) && is_array( $a[0] ) ? $a[0] : $a;
		$i = 0;
		return preg_replace_callback(
			'/%[ds]/',
			function ( $m ) use ( &$i, $a ) {
				$v = $a[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : $this->pdo->quote( (string) $v );
			},
			$q
		);
	}
	private function go( $q ) {
		$this->last_error = '';
		if ( $this->before ) {
			call_user_func( $this->before, $q, $this );
		}
		try {
			return $this->pdo->query( $q );
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage();
			return false;
		}
	}
	public function query( $q ) {
		$s = $this->go( $q );
		return false === $s ? false : ( preg_match( '/^(UPDATE|INSERT|DELETE)/', $q ) ? $s->rowCount() : true );
	}
	public function update( $table, array $data, array $where, $formats = null, $where_formats = null ) {
		unset( $formats, $where_formats );
		$set = array();
		foreach ( $data as $k => $v ) {
			$set[] = $k . ' = ' . ( null === $v ? 'NULL' : $this->pdo->quote( (string) $v ) );
		}
		return $this->query( "UPDATE {$table} SET " . implode( ', ', $set ) . ' WHERE ' . key( $where ) . ' = ' . (int) current( $where ) );
	}
	public function get_var( $q ) {
		$s = $this->go( $q );
		$v = $s ? $s->fetchColumn() : false;
		return false === $v ? null : $v;
	}
	public function get_row( $q ) {
		$s = $this->go( $q );
		$v = $s ? $s->fetch( PDO::FETCH_OBJ ) : false;
		return $v ? $v : null;
	}
	public function get_results( $q ) {
		$s = $this->go( $q );
		return $s ? $s->fetchAll( PDO::FETCH_OBJ ) : null;
	}
}
