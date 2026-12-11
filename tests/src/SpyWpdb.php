<?php
/**
 * Spy $wpdb: records calls and emulates core wpdb formatting so tests can
 * assert on the SQL that would be executed. Loaded by tests/bootstrap.php.
 */

class SpyWpdb extends FakeWpdb {

	/** @var array[] */
	public array $inserts = array();

	/** @var string[] */
	public array $queries = array();

	public function insert( $table, $data, $format = null ) {
		$values = array();
		$index  = 0;
		foreach ( $data as $column => $value ) {
			$placeholder = $format[ $index ] ?? '%s';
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
		return null;
	}

	public function get_var( $query = null ) {
		return null;
	}

	public function get_results( $query = null, $output = 'OBJECT' ) {
		return array();
	}

	private function format_value( $value, string $placeholder ): string {
		switch ( $placeholder ) {
			case '%d':
				return (string) intval( $value );
			case '%f':
				return (string) floatval( $value );
			default:
				return "'" . addslashes( (string) $value ) . "'";
		}
	}
}
