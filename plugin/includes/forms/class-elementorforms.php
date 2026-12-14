<?php
/**
 * Elementor Pro Forms integration. Injects leadstream_* fields into the
 * submission record so notifications, webhooks, and Mailchimp/ActiveCampaign
 * integrations see attribution without any admin field setup. The full
 * journey (every touch with each model's credit) is added to the Webhook
 * action's request and stored with the LeadStream event.
 *
 * @package LeadStream
 */

namespace LeadStream\Forms;

use LeadStream\Cookies;
use LeadStream\Journey;

defined( 'ABSPATH' ) || exit;

final class ElementorForms {

	/**
	 * The "title: value" lines of the fields added to the current record,
	 * as Elementor's Email action prints them for [all-fields].
	 *
	 * @var string[]
	 */
	private static $injected_lines = array();

	public static function register(): void {
		if ( ! self::is_active() ) {
			return;
		}
		// Inject at process time (after validation, BEFORE form actions run).
		// Every action reads the same record, so the fields reach Collect
		// Submissions, the Webhook action and any other action that sends
		// every field.
		add_action( 'elementor_pro/forms/process', array( __CLASS__, 'inject_attribution' ), 5, 1 );

		// The Email action prints every record field for [all-fields]. Take
		// the injected ones back out, so emails only carry attribution when
		// the opt-in block below is on.
		add_filter( 'elementor_pro/forms/wp_mail_message', array( __CLASS__, 'remove_injected_fields_from_email' ), 5 );

		// record_submission writes to our own events table and queues ad
		// platform uploads. Runs after actions complete.
		add_action( 'elementor_pro/forms/new_record', array( __CLASS__, 'record_submission' ), 20, 1 );

		// Append attribution to Elementor notification email bodies. This is
		// how attribution reaches CRMs that ingest leads via email parsing
		// (LeadSimple, Follow Up Boss). Opt-in because it affects every
		// Elementor email on the site, including user auto-responders if
		// configured.
		add_filter( 'elementor_pro/forms/wp_mail_message', array( __CLASS__, 'append_attribution_to_email' ) );

		// The Webhook action builds its request from the record; add the
		// journey to it.
		add_filter( 'elementor_pro/forms/webhooks/request_args', array( __CLASS__, 'add_journey_to_webhook' ), 10, 2 );
	}

	public static function is_active(): bool {
		return defined( 'ELEMENTOR_PRO_VERSION' );
	}

	/**
	 * Adds one hidden field per non-empty attribution cookie. Field ids are
	 * prefixed with leadstream_ to avoid colliding with admin-defined fields;
	 * a field the form already defines under that id is left as it is.
	 *
	 * Form_Record has no method that adds a field, so the field list is read
	 * with get(), extended and written back with set().
	 *
	 * @param object $record Elementor Pro Form_Record.
	 */
	public static function inject_attribution( $record ): void {
		self::$injected_lines = array();

		if ( ! get_option( 'leadstream_elementor_auto_inject', true ) ) {
			return;
		}
		if ( ! is_object( $record ) || ! method_exists( $record, 'get' ) || ! method_exists( $record, 'set' ) ) {
			return;
		}

		$fields = $record->get( 'fields' );
		if ( ! is_array( $fields ) ) {
			$fields = array();
		}

		foreach ( Cookies::all() as $key => $value ) {
			$id = 'leadstream_' . $key;
			if ( isset( $fields[ $id ] ) ) {
				continue;
			}
			$title         = 'LeadStream ' . str_replace( '_', ' ', $key );
			$fields[ $id ] = array(
				'id'        => $id,
				'type'      => 'hidden',
				'title'     => $title,
				'value'     => $value,
				'raw_value' => $value,
				'required'  => false,
			);

			self::$injected_lines[] = $title . ': ' . $value;
		}

		$record->set( 'fields', $fields );
	}

	/**
	 * Remove the injected fields from an Elementor email body. The Email
	 * action writes each record field as "title: value" plus a line break
	 * (<br> in HTML emails, a newline in plain text) wherever the content
	 * uses [all-fields].
	 *
	 * @param mixed $email_text Email body.
	 */
	public static function remove_injected_fields_from_email( $email_text ) {
		if ( ! is_string( $email_text ) ) {
			return $email_text;
		}
		foreach ( self::$injected_lines as $line ) {
			$email_text = str_replace( array( $line . '<br>', $line . "\n" ), '', $email_text );
		}
		return $email_text;
	}

	public static function record_submission( $record ): void {
		$form_id = '';
		if ( is_object( $record ) && method_exists( $record, 'get_form_settings' ) ) {
			$form_id = (string) $record->get_form_settings( 'id' );
		}
		$journey = Journey::for_current_visitor( self::self_reported( $record ) );

		\LeadStream\Events::record(
			array(
				'form_source' => 'elementor',
				'form_id'     => '' !== $form_id ? $form_id : null,
				'journey'     => empty( $journey ) ? '' : (string) wp_json_encode( $journey ),
			)
		);

		self::maybe_enqueue_google_ads_upload( $record );
	}

	/**
	 * Add the journey to the Webhook action's request body as
	 * leadstream_journey: a list of touches, oldest first, each with its
	 * credit under every model. Follows the "inject attribution" setting.
	 *
	 * @param mixed $args   wp_remote_post() arguments; body is an array.
	 * @param mixed $record Elementor Pro Form_Record.
	 */
	public static function add_journey_to_webhook( $args, $record = null ) {
		if ( ! is_array( $args ) || ! isset( $args['body'] ) || ! is_array( $args['body'] ) ) {
			return $args;
		}
		if ( ! get_option( 'leadstream_elementor_auto_inject', true ) ) {
			return $args;
		}
		$journey = Journey::for_current_visitor( self::self_reported( $record ) );
		if ( ! empty( $journey ) ) {
			$args['body'][ Journey::KEY ] = $journey;
		}
		return $args;
	}

	/**
	 * The record's "how did you hear about us" answer: the value of the
	 * first field with the ID self_reported or labelled with the question.
	 * Empty when the form has no such field.
	 *
	 * @param mixed $record Elementor Pro Form_Record.
	 */
	public static function self_reported( $record ): string {
		if ( ! is_object( $record ) || ! method_exists( $record, 'get' ) ) {
			return '';
		}
		$fields = $record->get( 'fields' );
		if ( ! is_array( $fields ) ) {
			return '';
		}
		foreach ( $fields as $key => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$id = (string) ( $field['id'] ?? $key );
			if ( ! Journey::is_self_reported_field( $id, (string) ( $field['title'] ?? '' ) ) ) {
				continue;
			}
			$value = $field['value'] ?? '';
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return trim( $value );
			}
		}
		return '';
	}

	private static function maybe_enqueue_google_ads_upload( $record ): void {
		if ( ! get_option( 'leadstream_gads_enabled', false ) ) {
			return;
		}
		if ( ! \LeadStream\Platforms\GoogleAds::is_configured() ) {
			return;
		}

		$click_id      = \LeadStream\Cookies::get( 'click_id' );
		$click_id_type = \LeadStream\Cookies::get( 'click_id_type' );
		if ( '' === $click_id || 'gclid' !== $click_id_type ) {
			return;
		}

		$email      = self::extract_email_from_record( $record );
		$email_hash = '' !== $email ? \LeadStream\Uploads::hash_email( $email ) : '';
		$event_id   = \LeadStream\Events::uuid();

		\LeadStream\Uploads::enqueue(
			array(
				'event_id'      => $event_id,
				'platform'      => \LeadStream\Platforms\GoogleAds::PLATFORM,
				'click_id'      => $click_id,
				'click_id_type' => $click_id_type,
				'email_hash'    => $email_hash,
			)
		);
	}

	/**
	 * Append a parseable attribution block to Elementor notification emails.
	 *
	 * Format keeps each field on its own "Label: value" line so CRM email
	 * parsers (LeadSimple, Follow Up Boss, regex-based pipelines) can pick
	 * out individual values without HTML parsing. HTML body emails get a
	 * preceded <br><br> separator; plain-text bodies just get newlines.
	 */
	public static function append_attribution_to_email( $email_text ) {
		if ( ! is_string( $email_text ) ) {
			return $email_text;
		}
		if ( ! get_option( 'leadstream_elementor_email_append', false ) ) {
			return $email_text;
		}

		$cookies = \LeadStream\Cookies::all();
		if ( empty( $cookies ) ) {
			return $email_text;
		}

		$labels = array(
			'utm_source'    => 'Source',
			'utm_medium'    => 'Medium',
			'utm_campaign'  => 'Campaign',
			'utm_term'      => 'Term',
			'utm_content'   => 'Content',
			'click_id'      => 'Click ID',
			'click_id_type' => 'Click ID Type',
			'first_page'    => 'First Page',
			'referrer'      => 'Referrer',
		);

		$is_html    = false !== stripos( $email_text, '<html' ) || false !== stripos( $email_text, '<br' );
		$line_break = $is_html ? '<br />' : "\n";
		$separator  = $is_html ? '<br /><br />' : "\n\n";

		$lines   = array( '--- LeadStream Attribution ---' );
		$lines[] = 'gclid: ' . ( ( ( $cookies['click_id_type'] ?? '' ) === 'gclid' ) ? ( $cookies['click_id'] ?? '' ) : '' );
		foreach ( $labels as $key => $label ) {
			if ( ! empty( $cookies[ $key ] ) ) {
				$lines[] = $label . ': ' . $cookies[ $key ];
			}
		}

		return $email_text . $separator . implode( $line_break, $lines );
	}

	public static function extract_email_from_record( $record ): string {
		if ( ! is_object( $record ) || ! method_exists( $record, 'get' ) ) {
			return '';
		}
		$fields = $record->get( 'fields' );
		if ( ! is_array( $fields ) ) {
			return '';
		}
		foreach ( $fields as $field ) {
			$value = '';
			if ( is_array( $field ) && isset( $field['value'] ) ) {
				$value = (string) $field['value'];
			} elseif ( is_object( $field ) && isset( $field->value ) ) {
				$value = (string) $field->value;
			}
			$value = trim( $value );
			if ( '' !== $value && filter_var( $value, FILTER_VALIDATE_EMAIL ) ) {
				return $value;
			}
		}
		return '';
	}
}
