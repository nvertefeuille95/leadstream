<?php
/**
 * @package LeadStream
 */

namespace LeadStream\Tests;

/**
 * Stand-in for $wpdb: hands back the rows a test gives it and remembers
 * every write.
 */
final class FakeWpdb {
	public string $prefix   = 'wp_';
	public int $insert_id   = 0;
	public array $rows      = array();
	public array $selects   = array();
	public array $writes    = array();
	public array $inserts   = array();

	public function prepare( string $sql, ...$args ): array {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		return array(
			'sql'  => $sql,
			'args' => $args,
		);
	}

	public function get_results( $query ) {
		$this->selects[] = $query;
		return $this->rows;
	}

	public function query( $query ) {
		$this->writes[]  = $query;
		$this->insert_id = 7;
		return 1;
	}

	public function insert( string $table, array $data ) {
		$this->inserts[] = array(
			'table' => $table,
			'data'  => $data,
		);
		$this->insert_id = 9;
		return 1;
	}

	/**
	 * The last INSERT written through query(), as column => value.
	 */
	public function last_row(): array {
		$write = end( $this->writes );
		preg_match( '/\((`[^)]*`)\)/', $write['sql'], $m );
		return array_combine( explode( ', ', str_replace( '`', '', $m[1] ) ), $write['args'] );
	}
}
