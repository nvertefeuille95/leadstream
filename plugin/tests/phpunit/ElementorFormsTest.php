<?php
/**
 * @package LeadStream
 */

namespace LeadStream\Tests;

use LeadStream\Forms\ElementorForms;
use PHPUnit\Framework\TestCase;
use WP_Mock;

final class FakeFormRecord {
	public array $fields = array();

	public function set_field( array $args ): void {
		$this->fields[ $args['id'] ] = $args;
	}
}

final class FakeRecordWithoutSetField {
	public string $noop = '';
}

final class ElementorFormsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
		$_COOKIE = array();
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/**
	 * A visitor with an ad click and a later unexplained Direct visit.
	 */
	private function visitor_with_touches(): FakeWpdb {
		$_COOKIE['leadstream_visitor'] = '550e8400-e29b-41d4-a716-446655440000';
		$GLOBALS['wpdb']               = new FakeWpdb();
		$GLOBALS['wpdb']->rows         = array(
			array(
				'utm_source'    => 'google',
				'utm_medium'    => 'cpc',
				'click_id'      => 'g1',
				'click_id_type' => 'gclid',
				'created_at'    => '2026-12-01 10:00:00',
			),
			array(
				'utm_source'      => 'direct',
				'utm_medium'      => 'direct',
				'recovery_reason' => 'unknown',
				'created_at'      => '2026-12-08 10:00:00',
			),
		);
		return $GLOBALS['wpdb'];
	}

	public function test_webhook_body_gets_the_journey(): void {
		$this->visitor_with_touches();
		WP_Mock::userFunction( 'get_option' )->with( 'leadstream_elementor_auto_inject', true )->andReturn( true );

		$record = new FakeRecordWithFields(
			array(
				'referral' => array(
					'id'    => 'referral',
					'title' => 'How did you hear about us?',
					'value' => 'LinkedIn post',
				),
			)
		);
		$args   = ElementorForms::add_journey_to_webhook( array( 'body' => array( 'Name' => 'Pat' ) ), $record );

		$this->assertSame( 'Pat', $args['body']['Name'] );
		$journey = $args['body']['leadstream_journey'];
		$this->assertCount( 2, $journey );
		$this->assertSame( 'google', $journey[0]['utm_source'] );
		$this->assertSame( 'linkedin', $journey[1]['recovered_source'] );
		$this->assertSame( array( 'last', 'first', 'linear', 'position', 'time' ), array_keys( $journey[1]['credit'] ) );
	}

	public function test_webhook_untouched_when_setting_off_no_visitor_or_odd_body(): void {
		WP_Mock::userFunction( 'get_option' )->with( 'leadstream_elementor_auto_inject', true )->andReturn( false, true );
		$args = array( 'body' => array( 'Name' => 'Pat' ) );

		// Setting off.
		$this->visitor_with_touches();
		$this->assertSame( $args, ElementorForms::add_journey_to_webhook( $args, null ) );
		// Setting on, no visitor cookie.
		$_COOKIE = array();
		$this->assertSame( $args, ElementorForms::add_journey_to_webhook( $args, null ) );
		// A body some other code already turned into a string.
		$this->assertSame( array( 'body' => 'raw' ), ElementorForms::add_journey_to_webhook( array( 'body' => 'raw' ), null ) );
	}

	public function test_record_submission_stores_the_journey_with_the_event(): void {
		$wpdb = $this->visitor_with_touches();
		WP_Mock::userFunction( 'get_option' )->with( 'leadstream_gads_enabled', false )->andReturn( false );

		ElementorForms::record_submission( new FakeRecordWithFields( array() ) );

		$event   = $wpdb->inserts[0]['data'];
		$journey = json_decode( $event['journey'], true );
		$this->assertSame( 'elementor', $event['form_source'] );
		$this->assertCount( 2, $journey );
		// The unexplained Direct visit is in the path and takes no credit.
		$this->assertSame( 'direct', $journey[1]['utm_source'] );
		$this->assertSame( 0, $journey[1]['credit']['last'] );
		$this->assertSame( 1, $journey[0]['credit']['last'] );
	}

	public function test_self_reported_reads_field_by_id_or_label(): void {
		$by_id = new FakeRecordWithFields(
			array(
				'self_reported' => array(
					'id'    => 'self_reported',
					'title' => 'Source',
					'value' => ' Podcast ',
				),
			)
		);
		$none  = new FakeRecordWithFields(
			array(
				'message' => array(
					'id'    => 'message',
					'title' => 'Message',
					'value' => 'Hello',
				),
			)
		);

		$this->assertSame( 'Podcast', ElementorForms::self_reported( $by_id ) );
		$this->assertSame( '', ElementorForms::self_reported( $none ) );
		$this->assertSame( '', ElementorForms::self_reported( null ) );
	}

	public function test_is_active_false_when_elementor_pro_not_defined(): void {
		$this->assertFalse( ElementorForms::is_active() );
	}

	public function test_inject_adds_leadstream_prefixed_fields_per_non_empty_cookie(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( 'leadstream_elementor_auto_inject', true )
			->andReturn( true );

		$_COOKIE['leadstream_utm_source'] = 'linkedin';
		$_COOKIE['leadstream_utm_medium'] = 'paid';
		$_COOKIE['leadstream_click_id']   = 'li_abc';

		$record = new FakeFormRecord();
		ElementorForms::inject_attribution( $record );

		$this->assertArrayHasKey( 'leadstream_utm_source', $record->fields );
		$this->assertArrayHasKey( 'leadstream_utm_medium', $record->fields );
		$this->assertArrayHasKey( 'leadstream_click_id', $record->fields );
		$this->assertSame( 'linkedin', $record->fields['leadstream_utm_source']['value'] );
		$this->assertSame( 'hidden', $record->fields['leadstream_utm_source']['type'] );
	}

	public function test_inject_skips_empty_cookies(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( 'leadstream_elementor_auto_inject', true )
			->andReturn( true );

		$_COOKIE['leadstream_utm_source'] = 'linkedin';

		$record = new FakeFormRecord();
		ElementorForms::inject_attribution( $record );

		$this->assertArrayHasKey( 'leadstream_utm_source', $record->fields );
		$this->assertArrayNotHasKey( 'leadstream_utm_medium', $record->fields );
		$this->assertArrayNotHasKey( 'leadstream_click_id', $record->fields );
	}

	public function test_inject_no_op_when_setting_disabled(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( 'leadstream_elementor_auto_inject', true )
			->andReturn( false );

		$_COOKIE['leadstream_utm_source'] = 'linkedin';

		$record = new FakeFormRecord();
		ElementorForms::inject_attribution( $record );

		$this->assertSame( array(), $record->fields );
	}

	public function test_inject_handles_record_without_set_field_method(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( 'leadstream_elementor_auto_inject', true )
			->andReturn( true );

		$_COOKIE['leadstream_utm_source'] = 'linkedin';

		$record = new FakeRecordWithoutSetField();
		// Should not throw even though set_field is missing.
		ElementorForms::inject_attribution( $record );
		$this->assertSame( '', $record->noop );
	}

	public function test_extract_email_finds_first_email_in_array_fields(): void {
		$record = new FakeRecordWithFields(
			array(
				array( 'value' => 'Noah' ),
				array( 'value' => '8606179614' ),
				array( 'value' => 'noah@example.com' ),
			)
		);
		$this->assertSame( 'noah@example.com', ElementorForms::extract_email_from_record( $record ) );
	}

	public function test_extract_email_handles_object_fields(): void {
		$f1        = new \stdClass();
		$f1->value = 'Noah';
		$f2        = new \stdClass();
		$f2->value = 'noah@example.com';
		$record    = new FakeRecordWithFields( array( $f1, $f2 ) );
		$this->assertSame( 'noah@example.com', ElementorForms::extract_email_from_record( $record ) );
	}

	public function test_extract_email_returns_empty_when_none_present(): void {
		$record = new FakeRecordWithFields(
			array(
				array( 'value' => 'Noah' ),
				array( 'value' => '8606179614' ),
			)
		);
		$this->assertSame( '', ElementorForms::extract_email_from_record( $record ) );
	}

	public function test_extract_email_safe_on_unknown_record_shape(): void {
		$this->assertSame( '', ElementorForms::extract_email_from_record( new \stdClass() ) );
		$this->assertSame( '', ElementorForms::extract_email_from_record( null ) );
	}

}

final class FakeRecordWithFields {
	private array $fields;

	public function __construct( array $fields ) {
		$this->fields = $fields;
	}

	public function get( string $key ) {
		return 'fields' === $key ? $this->fields : null;
	}
}

