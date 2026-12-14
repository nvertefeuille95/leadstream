<?php
/**
 * @package LeadStream
 */

namespace LeadStream\Tests;

use LeadStream\Touches;
use PHPUnit\Framework\TestCase;
use WP_Mock;

final class TouchesTest extends TestCase {

	private const VISITOR = '550e8400-e29b-41d4-a716-446655440000';

	private const DIRECT = array(
		'utm_source' => 'direct',
		'utm_medium' => 'direct',
	);

	protected function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	private function wpdb( array $rows = array() ): FakeWpdb {
		$GLOBALS['wpdb']       = new FakeWpdb();
		$GLOBALS['wpdb']->rows = $rows;
		return $GLOBALS['wpdb'];
	}

	private static function days_ago( int $days ): string {
		return gmdate( 'Y-m-d H:i:s', time() - $days * 86400 );
	}

	public function test_record_stores_a_direct_visit_with_reason_unknown(): void {
		$wpdb = $this->wpdb();

		$id  = Touches::record( self::VISITOR, self::DIRECT, array( 'page_url' => 'https://example.com/' ) );
		$row = $wpdb->last_row();

		$this->assertSame( 7, $id );
		$this->assertSame( 'direct', $row['utm_source'] );
		$this->assertSame( 'direct', $row['utm_medium'] );
		$this->assertSame( 'unknown', $row['recovery_reason'] );
		$this->assertArrayNotHasKey( 'recovered_source', $row );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $row['created_at'] );
	}

	public function test_record_recovers_a_direct_visit_from_an_earlier_touch(): void {
		$wpdb = $this->wpdb(
			array(
				array(
					'utm_source'   => 'google',
					'utm_medium'   => 'cpc',
					'utm_campaign' => 'brand',
					'click_id'     => 'g1',
					'created_at'   => self::days_ago( 3 ),
				),
			)
		);

		Touches::record( self::VISITOR, self::DIRECT );
		$row = $wpdb->last_row();

		// The raw source stays; the recovered one sits beside it.
		$this->assertSame( 'direct', $row['utm_source'] );
		$this->assertSame( 'google', $row['recovered_source'] );
		$this->assertSame( 'cpc', $row['recovered_medium'] );
		$this->assertSame( 'brand', $row['recovered_campaign'] );
		$this->assertSame( 'medium', $row['recovery_confidence'] );
		$this->assertSame( 'return_visit', $row['recovery_reason'] );
		$this->assertSame( 'google/cpc 3 days earlier', $row['recovery_detail'] );
		$this->assertArrayNotHasKey( 'utm_campaign', $row );
		$this->assertArrayNotHasKey( 'click_id', $row );
	}

	public function test_record_honours_the_lookback_filter(): void {
		$wpdb = $this->wpdb(
			array(
				array(
					'utm_source' => 'google',
					'utm_medium' => 'cpc',
					'created_at' => self::days_ago( 10 ),
				),
			)
		);
		WP_Mock::onFilter( 'leadstream_lookback_days' )->with( 30 )->reply( 7 );

		Touches::record( self::VISITOR, self::DIRECT );

		$this->assertSame( 'unknown', $wpdb->last_row()['recovery_reason'] );
	}

	public function test_record_recovers_from_a_tracking_param(): void {
		$wpdb = $this->wpdb();

		Touches::record( self::VISITOR, self::DIRECT, array( 'params' => array( 'mc_cid' => 'abc' ) ) );
		$row = $wpdb->last_row();

		$this->assertSame( 'mailchimp', $row['recovered_source'] );
		$this->assertSame( 'tracking_param', $row['recovery_reason'] );
		$this->assertSame( 'high', $row['recovery_confidence'] );
	}

	public function test_record_recovers_from_a_campaign_page(): void {
		$wpdb = $this->wpdb();
		WP_Mock::onFilter( 'leadstream_campaign_pages' )->with( array() )->reply(
			array(
				array(
					'path'     => '/lp/fall-webinar',
					'source'   => 'mailchimp',
					'medium'   => 'email',
					'campaign' => 'fall-webinar',
				),
			)
		);

		Touches::record( self::VISITOR, self::DIRECT, array( 'page_url' => 'https://example.com/lp/fall-webinar/' ) );
		$row = $wpdb->last_row();

		$this->assertSame( 'campaign_page', $row['recovery_reason'] );
		$this->assertSame( 'fall-webinar', $row['recovered_campaign'] );
	}

	public function test_record_leaves_a_real_source_alone(): void {
		$wpdb = $this->wpdb();

		Touches::record(
			self::VISITOR,
			array(
				'utm_source' => 'google',
				'utm_medium' => 'organic',
			),
			array( 'params' => array( 'mc_cid' => 'abc' ) )
		);
		$row = $wpdb->last_row();

		$this->assertSame( 'google', $row['utm_source'] );
		$this->assertArrayNotHasKey( 'recovery_reason', $row );
		$this->assertArrayNotHasKey( 'recovered_source', $row );
		// No history lookup for a touch that needs no recovery.
		$this->assertSame( array(), $wpdb->selects );
	}

	public function test_record_ignores_internal_navigation_and_bad_visitors(): void {
		$wpdb = $this->wpdb();

		$this->assertSame( 0, Touches::record( self::VISITOR, array() ) );
		$this->assertSame( 0, Touches::record( 'not-a-uuid', self::DIRECT ) );
		$this->assertSame( array(), $wpdb->writes );
	}

	public function test_deterministic_touch_id_changes_with_recovered_source(): void {
		$a = Touches::deterministic_touch_id( self::VISITOR, self::DIRECT, 100 );
		$b = Touches::deterministic_touch_id( self::VISITOR, self::DIRECT + array( 'recovered_source' => 'mailchimp' ), 100 );

		$this->assertNotSame( $a, $b );
	}

	public function test_is_meaningful_false_for_empty_data(): void {
		$this->assertFalse( Touches::is_meaningful( array() ) );
	}

	public function test_is_meaningful_true_for_click_id(): void {
		$this->assertTrue( Touches::is_meaningful( array( 'click_id' => 'gclid_abc' ) ) );
	}

	public function test_is_meaningful_true_for_utm_source(): void {
		$this->assertTrue( Touches::is_meaningful( array( 'utm_source' => 'google', 'utm_medium' => 'cpc' ) ) );
	}

	public function test_is_meaningful_true_for_direct_visit(): void {
		$this->assertTrue(
			Touches::is_meaningful(
				array(
					'utm_source' => 'direct',
					'utm_medium' => 'direct',
				)
			)
		);
	}

	public function test_is_meaningful_true_for_referral_classification(): void {
		$this->assertTrue(
			Touches::is_meaningful(
				array(
					'utm_source' => 'github.com',
					'utm_medium' => 'referral',
				)
			)
		);
	}

	public function test_deterministic_touch_id_stable_within_bucket(): void {
		$visitor = '550e8400-e29b-41d4-a716-446655440000';
		$data    = array(
			'utm_source' => 'google',
			'utm_medium' => 'cpc',
			'click_id'   => 'abc',
		);

		$bucket = 12345;
		$a      = Touches::deterministic_touch_id( $visitor, $data, $bucket );
		$b      = Touches::deterministic_touch_id( $visitor, $data, $bucket );

		$this->assertSame( $a, $b );
		$this->assertSame( 64, strlen( $a ) );
	}

	public function test_deterministic_touch_id_changes_across_buckets(): void {
		$visitor = '550e8400-e29b-41d4-a716-446655440000';
		$data    = array( 'utm_source' => 'google' );

		$a = Touches::deterministic_touch_id( $visitor, $data, 100 );
		$b = Touches::deterministic_touch_id( $visitor, $data, 200 );

		$this->assertNotSame( $a, $b );
	}

	public function test_deterministic_touch_id_changes_with_data(): void {
		$visitor = '550e8400-e29b-41d4-a716-446655440000';

		$a = Touches::deterministic_touch_id( $visitor, array( 'utm_source' => 'google' ), 100 );
		$b = Touches::deterministic_touch_id( $visitor, array( 'utm_source' => 'facebook' ), 100 );

		$this->assertNotSame( $a, $b );
	}

	public function test_table_uses_wpdb_prefix(): void {
		global $wpdb;
		$wpdb         = new \stdClass();
		$wpdb->prefix = 'wp_test_';

		$this->assertSame( 'wp_test_leadstream_touches', Touches::table() );
	}
}
