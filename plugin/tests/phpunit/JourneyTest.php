<?php
/**
 * The journey's field list and the logic under it (recovery, credit) are
 * pinned by shared/attribution-cases.json. These tests cover how the plugin
 * assembles a journey from its own touch rows.
 *
 * @package LeadStream
 */

namespace LeadStream\Tests;

use LeadStream\Journey;
use PHPUnit\Framework\TestCase;

final class JourneyTest extends TestCase {

	protected function tearDown(): void {
		$_COOKIE = array();
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/**
	 * Rows as Touches::for_visitor() returns them: every column, nulls included.
	 */
	private static function rows(): array {
		$blank = array_fill_keys( array( 'utm_campaign', 'utm_term', 'utm_content', 'click_id', 'click_id_type', 'referrer', 'recovered_source', 'recovered_medium', 'recovered_campaign', 'recovery_confidence', 'recovery_reason', 'recovery_detail' ), null );
		return array(
			array_merge(
				$blank,
				array(
					'id'            => '1',
					'visitor_id'    => '550e8400-e29b-41d4-a716-446655440000',
					'touch_id'      => 'aaa',
					'utm_source'    => 'google',
					'utm_medium'    => 'cpc',
					'utm_campaign'  => 'brand',
					'click_id'      => 'g1',
					'click_id_type' => 'gclid',
					'page_url'      => 'https://example.com/?gclid=g1',
					'ip_hash'       => 'hash',
					'user_agent'    => 'Mozilla/5.0',
					'created_at'    => '2026-12-01 10:00:00',
				)
			),
			array_merge(
				$blank,
				array(
					'id'                  => '2',
					'visitor_id'          => '550e8400-e29b-41d4-a716-446655440000',
					'touch_id'            => 'bbb',
					'utm_source'          => 'direct',
					'utm_medium'          => 'direct',
					'page_url'            => 'https://example.com/pricing/',
					'ip_hash'             => 'hash',
					'user_agent'          => 'Mozilla/5.0',
					'recovered_source'    => 'google',
					'recovered_medium'    => 'cpc',
					'recovered_campaign'  => 'brand',
					'recovery_confidence' => 'medium',
					'recovery_reason'     => 'return_visit',
					'recovery_detail'     => 'google/cpc 7 days earlier',
					'created_at'          => '2026-12-08 10:00:00',
				)
			),
		);
	}

	public function test_from_touches_matches_the_identify_shape(): void {
		$journey = Journey::from_touches( self::rows() );

		$this->assertSame(
			array(
				array(
					'created_at'    => '2026-12-01T10:00:00Z',
					'utm_source'    => 'google',
					'utm_medium'    => 'cpc',
					'utm_campaign'  => 'brand',
					'click_id'      => 'g1',
					'click_id_type' => 'gclid',
					'page_url'      => 'https://example.com/?gclid=g1',
					'credit'        => array(
						'last'     => 0,
						'first'    => 1,
						'linear'   => 0.5,
						'position' => 0.5,
						'time'     => 0.333333,
					),
				),
				array(
					'created_at'          => '2026-12-08T10:00:00Z',
					'utm_source'          => 'direct',
					'utm_medium'          => 'direct',
					'page_url'            => 'https://example.com/pricing/',
					'recovered_source'    => 'google',
					'recovered_medium'    => 'cpc',
					'recovered_campaign'  => 'brand',
					'recovery_confidence' => 'medium',
					'recovery_reason'     => 'return_visit',
					'recovery_detail'     => 'google/cpc 7 days earlier',
					'credit'              => array(
						'last'     => 1,
						'first'    => 0,
						'linear'   => 0.5,
						'position' => 0.5,
						'time'     => 0.666667,
					),
				),
			),
			$journey
		);
	}

	public function test_from_touches_encodes_whole_credit_as_integers(): void {
		$json = json_encode( Journey::from_touches( array( self::rows()[0] ) ) );

		$this->assertStringContainsString( '"credit":{"last":1,"first":1,"linear":1,"position":1,"time":1}', $json );
	}

	public function test_self_reported_answer_recovers_an_unexplained_direct_touch(): void {
		$direct = array(
			'utm_source'      => 'direct',
			'utm_medium'      => 'direct',
			'recovery_reason' => 'unknown',
			'created_at'      => '2026-12-01 10:00:00',
		);

		$journey = Journey::from_touches( array( $direct ), 'A colleague told me about you' );

		$this->assertSame( 'referral', $journey[0]['recovered_source'] );
		$this->assertSame( 'self_reported', $journey[0]['recovered_medium'] );
		$this->assertSame( 'low', $journey[0]['recovery_confidence'] );
		$this->assertSame( 'self_reported', $journey[0]['recovery_reason'] );
	}

	public function test_self_reported_answer_never_replaces_an_earlier_recovery(): void {
		$journey = Journey::from_touches( self::rows(), 'Facebook' );

		$this->assertSame( 'google', $journey[1]['recovered_source'] );
		$this->assertSame( 'return_visit', $journey[1]['recovery_reason'] );
	}

	public function test_for_current_visitor_is_empty_without_a_visitor_cookie(): void {
		$this->assertSame( array(), Journey::for_current_visitor() );
	}

	public function test_for_current_visitor_reads_the_visitors_touches(): void {
		$_COOKIE['leadstream_visitor'] = '550e8400-e29b-41d4-a716-446655440000';
		$GLOBALS['wpdb']               = new FakeWpdb();
		$GLOBALS['wpdb']->rows         = self::rows();

		$journey = Journey::for_current_visitor();

		$this->assertCount( 2, $journey );
		$this->assertSame( array( '550e8400-e29b-41d4-a716-446655440000', 200 ), $GLOBALS['wpdb']->selects[0]['args'] );
	}

	public function test_lines_read_one_touch_per_line(): void {
		$rows   = self::rows();
		$rows[] = array(
			'utm_source'      => 'direct',
			'utm_medium'      => 'direct',
			'recovery_reason' => 'unknown',
			'created_at'      => '2026-12-09 10:00:00',
		);

		$lines = Journey::lines( Journey::from_touches( $rows ) );

		$this->assertSame(
			array(
				'2026-12-01 10:00:00 UTC | google / cpc | campaign brand | https://example.com/?gclid=g1 | credit: last 0%, first 100%, linear 50%, position 50%, time 33%',
				'2026-12-08 10:00:00 UTC | direct, recovered as google / cpc (return visit, medium confidence) | campaign brand | https://example.com/pricing/ | credit: last 100%, first 0%, linear 50%, position 50%, time 67%',
				'2026-12-09 10:00:00 UTC | direct (unknown) | credit: last 0%, first 0%, linear 0%, position 0%, time 0%',
			),
			$lines
		);
	}

	public function test_is_self_reported_field(): void {
		$this->assertTrue( Journey::is_self_reported_field( 'self_reported', '' ) );
		$this->assertTrue( Journey::is_self_reported_field( 'LS_Self_Reported', '' ) );
		$this->assertTrue( Journey::is_self_reported_field( 'field_7', 'How did you hear about us?' ) );
		$this->assertTrue( Journey::is_self_reported_field( '', 'How did you find us' ) );
		$this->assertFalse( Journey::is_self_reported_field( 'message', 'How can we help?' ) );
		$this->assertFalse( Journey::is_self_reported_field( '', '' ) );
	}
}
