<?php

use PHPUnit\Framework\TestCase;

/**
 * Tests for the price log database class: the incremental schema
 * ladder, the final schema (every field and key present with the
 * right definition) and the main class delegation.
 *
 * @since 4.0.0
 */
class DbTest extends TestCase {

	/**
	 * The activation path requires wp-admin's upgrade.php (dbDelta).
	 * This repository carries a gitignored test-only stub; on a fresh
	 * checkout (CI) the test writes it on demand.
	 *
	 * @since 4.0.0
	 */
	public static function setUpBeforeClass(): void {
		$file = ABSPATH . 'wp-admin/includes/upgrade.php';
		if ( ! is_file( $file ) ) {
			mkdir( dirname( $file ), 0777, true );
			file_put_contents(
				$file,
				'<?php
defined( "ABSPATH" ) || exit;
if ( ! function_exists( "dbDelta" ) ) {
	function dbDelta( $sql ) {
		$GLOBALS["__test_dbdelta"][] = $sql;
		return array();
	}
}
'
			);
		}
	}

	protected function setUp(): void {
		$GLOBALS['wpdb']                  = new SpyWpdb();
		$GLOBALS['wpdb']->iworks_omnibus  = 'wp_iworks_omnibus';
		$GLOBALS['__test_options']        = array();
		$GLOBALS['__test_dbdelta']        = array();
		require_once dirname( __DIR__, 2 ) . '/includes/iworks/omnibus/class-iworks-omnibus-db.php';
	}

	private function install(): void {
		( new iworks_omnibus_db() )->install();
	}

	/**
	 * Replay the recorded dbDelta statements in order the way dbDelta
	 * would apply them: the first statement creates the table, every
	 * later statement adds its fields and keys. Returns the final
	 * column definitions keyed by column name and the keys keyed by
	 * index name.
	 *
	 * @since 4.0.0
	 */
	private function replay_schema(): array {
		$columns = array();
		$keys    = array();
		foreach ( $GLOBALS['__test_dbdelta'] as $sql ) {
			foreach ( preg_split( '/\r?\n/', $sql ) as $line ) {
				$line = trim( $line, " \t," );
				if ( '' === $line || 0 === stripos( $line, 'CREATE TABLE' ) || 0 === strpos( $line, ')' ) ) {
					continue;
				}
				if ( preg_match( '/^primary key\s*\((.+)\)$/i', $line, $m ) ) {
					$keys['primary'] = 'primary key (' . trim( $m[1] ) . ')';
					continue;
				}
				if ( preg_match( '/^key\s+(\w+)\s*\((.+)\)$/i', $line, $m ) ) {
					$keys[ $m[1] ] = 'key ' . $m[1] . ' (' . trim( $m[2] ) . ')';
					continue;
				}
				$name             = strtok( $line, ' ' );
				$columns[ $name ] = $line;
			}
		}
		return array( $columns, $keys );
	}

	/**
	 * The schema ladder is incremental: the first step creates the
	 * table, every later step declares only its own delta, not a full
	 * table re-creation.
	 *
	 * @since 4.0.0
	 */
	public function test_install_ladder_is_incremental(): void {
		$this->install();
		$sqls = $GLOBALS['__test_dbdelta'];
		$this->assertCount( 4, $sqls, 'one dbDelta call per schema step' );
		$this->assertStringContainsString( 'CREATE TABLE', $sqls[0], 'the first step creates the table' );
		$this->assertStringContainsString( 'omnibus_id bigint unsigned', $sqls[0], 'the first step defines the base table' );
		foreach ( array_slice( $sqls, 1 ) as $i => $sql ) {
			$this->assertStringNotContainsString( 'omnibus_id bigint unsigned', $sql, sprintf( 'step %d declares only its delta, not the whole table', $i + 2 ) );
		}
		$this->assertStringContainsString( 'source varchar(20)', $sqls[1], 'the source step adds its column' );
		$this->assertStringContainsString( 'excluded tinyint', $sqls[2], 'the exclusion step adds its columns' );
		$this->assertStringContainsString( 'origin varchar(20)', $sqls[3], 'the origin step adds its column' );
	}

	/**
	 * Replaying the ladder against a fresh install must produce the
	 * complete final schema: every field with its exact definition and
	 * every key.
	 *
	 * @since 4.0.0
	 */
	public function test_final_schema_contains_all_fields(): void {
		$this->install();
		list( $columns, $keys ) = $this->replay_schema();
		// dbDelta appends added columns after the base ones, so the
		// final order mixes ladder order; compare as sorted sets.
		ksort( $columns );
		ksort( $keys );
		$expected_columns = array(
			'omnibus_id'      => 'omnibus_id bigint unsigned not null auto_increment',
				'product_origin'  => 'product_origin varchar(20) not null',
				'product_type'    => 'product_type varchar(20) not null',
				'post_id'         => 'post_id bigint unsigned not null',
				'user_id'         => 'user_id bigint unsigned not null',
				'source'          => "source varchar(20) not null default 'edit'",
				'currency'        => 'currency varchar(5) not null',
				'price_regular'   => 'price_regular decimal(26, 8) unsigned default null',
				'price_sale'      => 'price_sale decimal(26, 8) unsigned default null',
				'price_sale_from' => 'price_sale_from datetime not null',
				'excluded'        => 'excluded tinyint not null default 0',
				'excluded_by'     => 'excluded_by bigint unsigned not null default 0',
				'excluded_at'     => 'excluded_at datetime default null',
				'note'            => "note varchar(255) not null default ''",
				'origin'          => 'origin varchar(20) default null',
		);
		$expected_keys = array(
			'primary'         => 'primary key (omnibus_id)',
			'post_id'         => 'key post_id (post_id)',
			'currency'        => 'key currency (currency)',
			'price_sale_from' => 'key price_sale_from (price_sale_from)',
			'source'          => 'key source (source)',
			'excluded'        => 'key excluded (excluded)',
			'origin'          => 'key origin (origin)',
		);
		ksort( $expected_columns );
		ksort( $expected_keys );
		$this->assertSame(
			$expected_columns,
			$columns,
			'the final table has exactly the expected fields with the expected definitions'
		);
		$this->assertSame(
			$expected_keys,
			$keys,
			'the final table has exactly the expected keys'
		);
	}

	/**
	 * The feature fields land in the omnibus table: "source", the
	 * exclusion audit trio "excluded*", "note" and "origin", each with
	 * its definition and its key.
	 *
	 * @since 4.0.0
	 */
	public function test_omnibus_table_has_source_exclusion_note_and_origin_fields(): void {
		$this->install();
		list( $columns, $keys ) = $this->replay_schema();
		/**
		 * the fields from the original CREATE TABLE
		 */
		$base_fields = array(
			'omnibus_id'      => 'omnibus_id bigint unsigned not null auto_increment',
			'product_origin'  => 'product_origin varchar(20) not null',
			'product_type'    => 'product_type varchar(20) not null',
			'post_id'         => 'post_id bigint unsigned not null',
			'user_id'         => 'user_id bigint unsigned not null',
			'currency'        => 'currency varchar(5) not null',
			'price_regular'   => 'price_regular decimal(26, 8) unsigned default null',
			'price_sale'      => 'price_sale decimal(26, 8) unsigned default null',
			'price_sale_from' => 'price_sale_from datetime not null',
		);
		/**
		 * the fields added by the incremental steps
		 */
		$later_fields = array(
			'source'      => "source varchar(20) not null default 'edit'",
			'excluded'    => 'excluded tinyint not null default 0',
			'excluded_by' => 'excluded_by bigint unsigned not null default 0',
			'excluded_at' => 'excluded_at datetime default null',
			'note'        => "note varchar(255) not null default ''",
			'origin'      => 'origin varchar(20) default null',
		);
		foreach ( $base_fields + $later_fields as $field => $definition ) {
			$this->assertArrayHasKey( $field, $columns, "the $field field is in the omnibus table" );
			$this->assertSame( $definition, $columns[ $field ], "the $field field has the expected definition" );
		}
		foreach ( array( 'post_id', 'currency', 'price_sale_from', 'source', 'excluded', 'origin' ) as $key ) {
			$this->assertArrayHasKey( $key, $keys, "the $key field is indexed in the omnibus table" );
		}
		$this->assertSame( 'primary key (omnibus_id)', $keys['primary'], 'the primary key is on omnibus_id' );
		// The origin field is nullable: legacy rows stay null.
		$this->assertStringEndsWith( 'default null', $columns['origin'], 'the origin field is nullable' );
		$this->assertStringContainsString( 'not null', $columns['source'], 'the source field is not null' );
	}

	/**
	 * The DB version lands on the latest step and install() is a
	 * no-op when the schema is current.
	 *
	 * @since 4.0.0
	 */
	public function test_install_is_noop_when_version_is_current(): void {
		$this->install();
		$this->assertSame( 20261230, intval( get_option( 'iworks_omnibus_db_version' ) ), 'the db version lands on the latest step' );
		$GLOBALS['__test_dbdelta'] = array();
		$this->install();
		$this->assertSame( array(), $GLOBALS['__test_dbdelta'], 'a current schema runs no dbDelta steps' );
	}

	/**
	 * The main class db_install() is a thin delegation: it loads the
	 * DB class and runs the same ladder.
	 *
	 * @since 4.0.0
	 */
	public function test_main_class_db_install_delegates_to_the_db_class(): void {
		$ref    = new ReflectionClass( 'iworks_omnibus' );
		$plugin = $ref->newInstanceWithoutConstructor();
		$root   = $ref->getProperty( 'root' );
		$root->setValue( $plugin, dirname( __DIR__, 2 ) );
		$plugin->db_install();
		$this->assertTrue( class_exists( 'iworks_omnibus_db' ), 'the delegation loads the DB class' );
		$this->assertCount( 4, $GLOBALS['__test_dbdelta'], 'the delegation runs the ladder' );
		$this->assertSame( 20261230, intval( get_option( 'iworks_omnibus_db_version' ) ), 'the delegation lands on the latest step' );
	}
}
