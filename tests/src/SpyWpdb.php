<?php
/**
 * Spy $wpdb: records calls and emulates core wpdb formatting so tests can
 * assert on the SQL that would be executed. Loaded by tests/bootstrap.php.
 */

class SpyWpdb extends FakeWpdb {

	/** The WP Desk price logger table name, set by the migration. */
	public $wp_desk_omnibus = '';

	/** @var array[] */
	public array $inserts = array();

	/** @var string[] */
	public array $queries = array();

	/** Configurable result for the next get_row() call. */
	public $next_row = null;

	/** Configurable result for the next get_var() call. */
	public $next_var = null;

	/** Configurable result for the next get_results() call. */
	public $next_results = array();

	/** Configurable insert_id reported after a query(). */
	public $insert_id = 0;

	/** Configurable result for update(); false simulates a DB failure. */
	public $update_result = 1;

	public function get_charset_collate() {
		return 'DEFAULT CHARACTER SET utf8mb4';
	}

	/** @var array[] */
	public array $updates = array();

	public function update( $table, $data, $where, $format = null, $where_format = null ) {
		$this->updates[] = array(
			'table' => $table,
			'data'  => $data,
			'where' => $where,
		);
		return $this->update_result ?? 1;
	}

	public function insert( $table, $data, $format = null ) {
		$values = array();
		$index  = 0;
		foreach ( $data as $column => $value ) {
			// Core wpdb accepts formats keyed by field name too.
			$placeholder = is_array( $format )
				? ( $format[ $column ] ?? $format[ $index ] ?? '%s' )
				: '%s';
			$values[]    = $this->format_value( $value, $placeholder );
			$index++;
		}
		$this->inserts[] = array(
			'table'  => $table,
			'data'   => $data,
			'format' => $format,
			'sql'    => sprintf( 'INSERT INTO %s VALUES (%s)', $table, implode( ', ', $values ) ),
		);
		return 1;
	}

	public function query( $query ) {
		$this->queries[] = $query;
		return 1;
	}

	public function prepare( $query, ...$args ) {
		// Core wpdb::prepare() accepts a single array of args too.
		if ( 1 === count( $args ) && isset( $args[0] ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$sql  = $query;
		$sql  = preg_replace( '/%i\b/', '`__identifier__`', $sql );
		foreach ( $args as $arg ) {
			$pos = strpos( $sql, '%d' ) !== false ? strpos( $sql, '%d' ) : strpos( $sql, '%f' );
			$pos = ( false !== $pos && ( false === strpos( $sql, '%s' ) || $pos < strpos( $sql, '%s' ) ) ) ? $pos : strpos( $sql, '%s' );
			if ( false === $pos ) {
				break;
			}
			$placeholder = substr( $sql, $pos, 2 );
			$sql         = substr_replace( $sql, $this->format_value( $arg, $placeholder ), $pos, 2 );
		}
		return $sql;
	}

	public function get_row( $query = null, $output = 'OBJECT' ) {
		$this->queries[] = $query;
		return $this->next_row;
	}

	public function get_var( $query = null ) {
		$this->queries[] = $query;
		return $this->next_var;
	}

	public function get_results( $query = null, $output = 'OBJECT' ) {
		$this->queries[] = (string) $query;
		return $this->next_results;
	}

	private function format_value( $value, string $placeholder ): string {
		if ( null === $value ) {
			// Core wpdb inserts PHP null as SQL NULL regardless of format.
			return 'NULL';
		}
		switch ( $placeholder ) {
			case '%d':
				return (string) intval( $value );
			case '%f':
				return (string) floatval( $value );
			default:
				return "'" . addslashes( (string) $value ) . "'";
		}
	}

	/** Configurable result for the next get_col() call. */
	public $next_col = array();

	public function get_col( $query = null ) {
		$this->queries[] = (string) $query;
		return $this->next_col;
	}
}
