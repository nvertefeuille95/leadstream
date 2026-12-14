<?php
/**
 * @package LeadStream
 */

namespace LeadStream\Tests;

use LeadStream\Activator;
use PHPUnit\Framework\TestCase;
use WP_Mock;

final class ActivatorTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
		parent::tearDown();
	}

	public function test_maybe_upgrade_does_nothing_when_schema_is_current(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( Activator::SCHEMA_VERSION_OPTION, '' )
			->andReturn( Activator::SCHEMA_VERSION );
		WP_Mock::userFunction( 'dbDelta' )->never();
		WP_Mock::userFunction( 'update_option' )->never();

		Activator::maybe_upgrade();

		$this->addToAssertionCount( 1 );
	}
}
