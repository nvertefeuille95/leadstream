<?php
/**
 * Runs the cases in shared/attribution-cases.json, which the backend's Node
 * side must also pass (backend/test/shared-cases.test.js). Add a case there,
 * not here.
 *
 * @package LeadStream
 */

namespace LeadStream\Tests;

use LeadStream\Attribution;
use LeadStream\Bots;
use LeadStream\Classifier;
use LeadStream\Journey;
use LeadStream\Recovery;
use PHPUnit\Framework\TestCase;

final class SharedCasesTest extends TestCase {

	private static function file(): array {
		$json = file_get_contents( dirname( __DIR__, 3 ) . '/shared/attribution-cases.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		return json_decode( (string) $json, true );
	}

	private static function cases( string $group ): array {
		$out = array();
		foreach ( self::file()[ $group ] as $case ) {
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

	public function recoverProvider(): array {
		return self::cases( 'recover' );
	}

	public function journeyCreditsProvider(): array {
		return self::cases( 'journey_credits' );
	}

	public function botsProvider(): array {
		return self::cases( 'bots' );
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

	/**
	 * @dataProvider recoverProvider
	 */
	public function test_recover( array $case ): void {
		$expect = $case['expect'];
		$actual = Recovery::recover( $case['touch'], $case['context'] );
		// Same keys, values and types; key order is not part of the contract.
		ksort( $expect );
		ksort( $actual );
		$this->assertSame( $expect, $actual );
	}

	/**
	 * @dataProvider journeyCreditsProvider
	 */
	public function test_journey_credits( array $case ): void {
		$credits = array_column( Attribution::journey_credits( $case['touches'] ), 'credit' );
		$this->assertSame( $case['expect'], $credits );
	}

	/**
	 * The single-model path the dashboard uses must agree with the journey.
	 *
	 * @dataProvider journeyCreditsProvider
	 */
	public function test_apply_follows_the_direct_credit_rule( array $case ): void {
		foreach ( Attribution::MODELS as $model ) {
			$credits = array_column( Attribution::apply( $case['touches'], $model ), 'credit' );
			$this->assertEquals( array_column( $case['expect'], $model ), $credits, $model );
		}
	}

	/**
	 * @dataProvider botsProvider
	 */
	public function test_bots( array $case ): void {
		$this->assertSame( $case['expect'], Bots::is_bot( $case['user_agent'] ) );
	}

	public function test_journey_fields(): void {
		$this->assertSame( self::file()['journey_fields'], Journey::FIELDS );
	}
}
