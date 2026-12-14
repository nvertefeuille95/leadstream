<?php
/**
 * Runs the cases in shared/attribution-cases.json, which the backend's Node
 * port of the classifier and the models must also pass
 * (backend/test/shared-cases.test.js). Add a case there, not here.
 *
 * @package LeadStream
 */

namespace LeadStream\Tests;

use LeadStream\Attribution;
use LeadStream\Classifier;
use PHPUnit\Framework\TestCase;

final class SharedCasesTest extends TestCase {

	private static function cases( string $group ): array {
		$json = file_get_contents( dirname( __DIR__, 3 ) . '/shared/attribution-cases.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$all  = json_decode( (string) $json, true );
		$out  = array();
		foreach ( $all[ $group ] as $case ) {
			$out[ $case['name'] ] = array( $case );
		}
		return $out;
	}

	public function classifyProvider(): array {
		return self::cases( 'classify' );
	}

	public function weightsProvider(): array {
		return self::cases( 'weights' );
	}

	/**
	 * @dataProvider classifyProvider
	 */
	public function test_classify( array $case ): void {
		$this->assertSame(
			$case['expect'],
			Classifier::classify( $case['params'], $case['referrer'], $case['host'] )
		);
	}

	/**
	 * @dataProvider weightsProvider
	 */
	public function test_weights( array $case ): void {
		$credits = array_column( Attribution::apply( $case['touches'], $case['model'] ), 'credit' );
		$this->assertEquals( $case['expect'], $credits );
	}
}
