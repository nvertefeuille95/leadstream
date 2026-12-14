<?php
/**
 * @package LeadStream
 */

namespace LeadStream\Tests;

use LeadStream\Forms\ElementorForms;
use PHPUnit\Framework\TestCase;
use WP_Mock;

/**
 * Stand-in for Elementor Pro's Form_Record, written from the 4.0.4 source.
 * It is built the same way (posted values plus the form's settings) and has
 * only methods the real class has, so a call to a method Elementor does not
 * offer does nothing here, as on a live site.
 */
final class FakeFormRecord {
	private $fields;
	private $form_settings;
	private $meta = array();

	public function __construct( array $sent_data, array $form ) {
		$this->form_settings = $form['settings'];
		foreach ( $this->form_settings['form_fields'] as $form_field ) {
			$id                  = $form_field['custom_id'];
			$value               = $sent_data[ $id ] ?? '';
			$this->fields[ $id ] = array(
				'id'        => $id,
				'type'      => $form_field['field_type'],
				'title'     => $form_field['field_label'],
				'value'     => $value,
				'raw_value' => $value,
				'required'  => ! empty( $form_field['required'] ),
			);
		}
	}

	public function get( $property ) {
		return isset( $this->{$property} ) ? $this->{$property} : null;
	}

	public function set( $property, $value ) {
		$this->{$property} = $value;
	}

	public function get_form_settings( $setting ) {
		return isset( $this->form_settings[ $setting ] ) ? $this->form_settings[ $setting ] : null;
	}

	// The real method calls wp_list_filter(): every field when $args is empty.
	public function get_field( $args ) {
		return array_filter(
			$this->fields,
			static function ( $field ) use ( $args ) {
				return array() === array_diff_assoc( (array) $args, $field );
			}
		);
	}

	public function remove_field( $id ) {
		unset( $this->fields[ $id ] );
	}

	public function update_field( $field_id, $property, $value ) {
		if ( ! isset( $this->fields[ $field_id ] ) || ! isset( $this->fields[ $field_id ][ $property ] ) ) {
			return;
		}
		$this->fields[ $field_id ][ $property ] = $value;
	}

	public function get_formatted_data( $with_meta = false ) {
		$formatted = array();
		$fields    = $with_meta ? array_merge( $this->fields, $this->meta ) : $this->fields;
		foreach ( $fields as $key => $field ) {
			if ( empty( $field['title'] ) ) {
				$formatted[ 'No Label ' . $key ] = $field['value'];
			} else {
				$formatted[ $field['title'] ] = $field['value'];
			}
		}
		return $formatted;
	}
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

	/**
	 * A submitted contact form with a name and an email field.
	 */
	private function contact_form_record( array $extra_fields = array(), array $extra_sent = array() ): FakeFormRecord {
		$form_fields = array(
			array(
				'custom_id'   => 'name',
				'field_type'  => 'text',
				'field_label' => 'Name',
			),
			array(
				'custom_id'   => 'email',
				'field_type'  => 'email',
				'field_label' => 'Email',
				'required'    => 'true',
			),
		);
		$sent_data   = array(
			'name'  => 'Pat',
			'email' => 'pat@example.com',
		);
		return new FakeFormRecord(
			array_merge( $sent_data, $extra_sent ),
			array(
				'settings' => array(
					'id'          => 'abc1234',
					'form_fields' => array_merge( $form_fields, $extra_fields ),
				),
			)
		);
	}

	public function test_inject_adds_leadstream_prefixed_fields_per_non_empty_cookie(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( 'leadstream_elementor_auto_inject', true )
			->andReturn( true );

		$_COOKIE['leadstream_utm_source'] = 'linkedin';
		$_COOKIE['leadstream_utm_medium'] = 'paid';
		$_COOKIE['leadstream_click_id']   = 'li_abc';

		$record = $this->contact_form_record();
		ElementorForms::inject_attribution( $record );

		$fields = $record->get( 'fields' );
		// The form's own fields stay, in front, and the new ones follow.
		$this->assertSame(
			array( 'name', 'email', 'leadstream_utm_source', 'leadstream_utm_medium', 'leadstream_click_id' ),
			array_keys( $fields )
		);
		$this->assertSame( 'Pat', $fields['name']['value'] );
		$this->assertSame(
			array(
				'id'        => 'leadstream_utm_source',
				'type'      => 'hidden',
				'title'     => 'LeadStream utm source',
				'value'     => 'linkedin',
				'raw_value' => 'linkedin',
				'required'  => false,
			),
			$fields['leadstream_utm_source']
		);
	}

	public function test_injected_fields_reach_what_submissions_and_webhooks_read(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( 'leadstream_elementor_auto_inject', true )
			->andReturn( true );

		$_COOKIE['leadstream_utm_source'] = 'linkedin';

		$record = $this->contact_form_record();
		ElementorForms::inject_attribution( $record );

		// Collect Submissions stores every field from get_field( null ).
		$this->assertSame( 'linkedin', $record->get_field( null )['leadstream_utm_source']['value'] );
		// The Webhook action's simple body is keyed by field label.
		$this->assertSame(
			array(
				'Name'                  => 'Pat',
				'Email'                 => 'pat@example.com',
				'LeadStream utm source' => 'linkedin',
			),
			$record->get_formatted_data( true )
		);
	}

	public function test_inject_skips_empty_cookies(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( 'leadstream_elementor_auto_inject', true )
			->andReturn( true );

		$_COOKIE['leadstream_utm_source'] = 'linkedin';

		$record = $this->contact_form_record();
		ElementorForms::inject_attribution( $record );

		$fields = $record->get( 'fields' );
		$this->assertArrayHasKey( 'leadstream_utm_source', $fields );
		$this->assertArrayNotHasKey( 'leadstream_utm_medium', $fields );
		$this->assertArrayNotHasKey( 'leadstream_click_id', $fields );
	}

	public function test_inject_leaves_a_field_the_form_already_defines(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( 'leadstream_elementor_auto_inject', true )
			->andReturn( true );

		$_COOKIE['leadstream_utm_source'] = 'linkedin';

		$record = $this->contact_form_record(
			array(
				array(
					'custom_id'   => 'leadstream_utm_source',
					'field_type'  => 'hidden',
					'field_label' => 'Source',
				),
			),
			array( 'leadstream_utm_source' => 'newsletter' )
		);
		ElementorForms::inject_attribution( $record );

		$field = $record->get( 'fields' )['leadstream_utm_source'];
		$this->assertSame( 'Source', $field['title'] );
		$this->assertSame( 'newsletter', $field['value'] );
	}

	public function test_inject_no_op_when_setting_disabled(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( 'leadstream_elementor_auto_inject', true )
			->andReturn( false );

		$_COOKIE['leadstream_utm_source'] = 'linkedin';

		$record = $this->contact_form_record();
		ElementorForms::inject_attribution( $record );

		$this->assertSame( array( 'name', 'email' ), array_keys( $record->get( 'fields' ) ) );
	}

	public function test_inject_safe_on_unknown_record_shape(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( 'leadstream_elementor_auto_inject', true )
			->andReturn( true );

		$_COOKIE['leadstream_utm_source'] = 'linkedin';

		$record = new \stdClass();
		// Should not throw on something that is not a Form_Record.
		ElementorForms::inject_attribution( $record );
		ElementorForms::inject_attribution( null );
		$this->assertEquals( new \stdClass(), $record );
	}

	/**
	 * What Elementor's Email action puts in place of [all-fields]: one
	 * "title: value" line per record field, each followed by the line break.
	 */
	private function all_fields_text( FakeFormRecord $record, string $line_break ): string {
		$text = '';
		foreach ( $record->get( 'fields' ) as $field ) {
			$text .= sprintf( '%s: %s', $field['title'], $field['value'] ) . $line_break;
		}
		return $text;
	}

	public function test_injected_fields_are_taken_out_of_html_and_plain_emails(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( 'leadstream_elementor_auto_inject', true )
			->andReturn( true );

		$_COOKIE['leadstream_utm_source']    = 'google';
		$_COOKIE['leadstream_click_id']      = 'Cj0abc';
		$_COOKIE['leadstream_click_id_type'] = 'gclid';

		$record = $this->contact_form_record();
		ElementorForms::inject_attribution( $record );

		$html = 'New lead<br>' . $this->all_fields_text( $record, '<br>' ) . '<br>---<br><br>Date: today<br>';
		$this->assertStringContainsString( 'LeadStream click id type: gclid', $html );
		$this->assertSame(
			'New lead<br>Name: Pat<br>Email: pat@example.com<br><br>---<br><br>Date: today<br>',
			ElementorForms::remove_injected_fields_from_email( $html )
		);

		$plain = $this->all_fields_text( $record, "\n" );
		$this->assertSame(
			"Name: Pat\nEmail: pat@example.com\n",
			ElementorForms::remove_injected_fields_from_email( $plain )
		);
	}

	public function test_email_with_the_opt_in_block_shows_attribution_once(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( 'leadstream_elementor_auto_inject', true )
			->andReturn( true );
		WP_Mock::userFunction( 'get_option' )
			->with( 'leadstream_elementor_email_append', false )
			->andReturn( true );

		$_COOKIE['leadstream_utm_source'] = 'google';

		$record = $this->contact_form_record();
		ElementorForms::inject_attribution( $record );

		// Same order as on a site: the removal runs first, then the block.
		$body = ElementorForms::remove_injected_fields_from_email( $this->all_fields_text( $record, '<br>' ) );
		$body = ElementorForms::append_attribution_to_email( $body );

		$this->assertSame( 1, substr_count( $body, 'google' ) );
		$this->assertStringContainsString( 'Source: google', $body );
		$this->assertStringNotContainsString( 'LeadStream utm source', $body );
	}

	public function test_email_untouched_when_nothing_was_injected(): void {
		WP_Mock::userFunction( 'get_option' )
			->with( 'leadstream_elementor_auto_inject', true )
			->andReturn( false );

		$_COOKIE['leadstream_utm_source'] = 'google';

		ElementorForms::inject_attribution( $this->contact_form_record() );

		$body = 'Name: Pat<br>LeadStream utm source: google<br>';
		$this->assertSame( $body, ElementorForms::remove_injected_fields_from_email( $body ) );
		$this->assertNull( ElementorForms::remove_injected_fields_from_email( null ) );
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

