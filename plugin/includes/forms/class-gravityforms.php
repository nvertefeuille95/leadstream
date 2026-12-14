<?php
/**
 * Gravity Forms integration. Sets mapped hidden fields from the submitter's
 * cookies at submit time (never in rendered HTML, which page caches share)
 * and stores attribution as entry meta on submission. The full journey
 * (every touch with each model's credit) is stored as entry meta too and
 * added to Webhooks Add-On requests.
 *
 * @package LeadStream
 */

namespace LeadStream\Forms;

defined( 'ABSPATH' ) || exit;

final class GravityForms {

	public const FIELD_KEYS = array(
		'utm_source',
		'utm_medium',
		'utm_campaign',
		'utm_term',
		'utm_content',
		'click_id',
		'click_id_type',
		'first_page',
		'referrer',
	);

	public static function register(): void {
		if ( ! self::is_active() ) {
			return;
		}

		// Dynamic population runs while GF renders the form, so on a GET these
		// return empty and keep one visitor's values out of cached HTML.
		// Staying registered also stops GF from rendering a matching query
		// string value (?gclid=...), which page caches ignore in their keys.
		foreach ( self::FIELD_KEYS as $key ) {
			$resolver = static function () use ( $key ) {
				return self::field_value( $key );
			};
			add_filter( 'gform_field_value_' . $key, $resolver );
			add_filter( 'gform_field_value_ls_' . $key, $resolver );
		}
		foreach ( self::click_id_aliases() as $alias ) {
			add_filter(
				'gform_field_value_' . $alias,
				static function () use ( $alias ) {
					return self::field_value( $alias );
				}
			);
		}

		// Cached pages (WP Rocket etc.) carry the first visitor's rendered
		// values, so overwrite mapped fields from this visitor's cookies at
		// submit time. The POST itself is never cached.
		add_action( 'gform_pre_submission', array( __CLASS__, 'override_posted_values' ) );

		// Tag mapped field containers so capture.js can find them. GF names
		// its inputs input_<id>, which carries no hint of the field's purpose.
		add_filter( 'gform_field_css_class', array( __CLASS__, 'field_css_class' ), 10, 2 );

		add_action( 'gform_after_submission', array( __CLASS__, 'attach_meta' ), 10, 2 );
		add_filter( 'gform_webhooks_request_data', array( __CLASS__, 'add_journey_to_webhook' ), 10, 4 );
		add_filter( 'gform_custom_merge_tags', array( __CLASS__, 'register_merge_tags' ), 10, 1 );
		add_filter( 'gform_replace_merge_tags', array( __CLASS__, 'replace_merge_tags' ), 10, 1 );
		add_filter( 'gform_notification', array( __CLASS__, 'maybe_append_attribution' ), 10, 1 );

		// Inject attribution as hidden fields so every entry contains them, even
		// without admin form edits and without relying on notifications or webhooks.
		add_filter( 'gform_pre_render', array( __CLASS__, 'inject_fields' ) );
		add_filter( 'gform_pre_validation', array( __CLASS__, 'inject_fields' ) );
		add_filter( 'gform_pre_submission_filter', array( __CLASS__, 'inject_fields' ) );

		// Surface attribution as columns in the Entries list view. Our fields
		// are virtual (not in the persisted form definition), so GF's column
		// picker cannot see them without these filters.
		add_filter( 'gform_entry_list_columns', array( __CLASS__, 'entry_list_columns' ), 10, 2 );
		add_filter( 'gform_entries_field_value', array( __CLASS__, 'entry_list_column_value' ), 10, 4 );

		// Dedicated Attribution metabox on the individual entry detail page.
		add_action( 'gform_entry_detail_sidebar_middle', array( __CLASS__, 'render_entry_sidebar_meta' ), 10, 2 );
	}

	public static function is_active(): bool {
		return class_exists( '\GFForms' );
	}

	public static function attach_meta( array $entry, $form = array() ): void {
		$entry_id = isset( $entry['id'] ) ? (int) $entry['id'] : 0;
		$journey  = \LeadStream\Journey::for_current_visitor( self::self_reported( $entry, $form ) );
		$json     = empty( $journey ) ? '' : (string) wp_json_encode( $journey );

		if ( $entry_id > 0 && function_exists( 'gform_update_meta' ) ) {
			foreach ( self::FIELD_KEYS as $key ) {
				$value = self::cookie( $key );
				if ( '' !== $value ) {
					gform_update_meta( $entry_id, 'leadstream_' . $key, $value );
				}
			}
			if ( '' !== $json ) {
				gform_update_meta( $entry_id, \LeadStream\Journey::KEY, $json );
			}
		}

		\LeadStream\Events::record(
			array(
				'form_source' => 'gravity',
				'form_id'     => isset( $entry['form_id'] ) ? (string) $entry['form_id'] : null,
				'journey'     => $json,
			)
		);

		self::maybe_enqueue_google_ads_upload( $entry );
	}

	/**
	 * The entry's "how did you hear about us" answer: the value of the first
	 * field named self_reported or labelled with the question. Empty when
	 * the form has no such field.
	 *
	 * @param array $entry GF entry.
	 * @param mixed $form  GF form.
	 */
	public static function self_reported( array $entry, $form ): string {
		if ( ! is_array( $form ) || empty( $form['fields'] ) || ! is_array( $form['fields'] ) ) {
			return '';
		}
		foreach ( $form['fields'] as $field ) {
			$name  = is_object( $field ) ? ( $field->inputName ?? '' ) : ( $field['inputName'] ?? '' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$label = is_object( $field ) ? ( $field->label ?? '' ) : ( $field['label'] ?? '' );
			$id    = is_object( $field ) ? ( $field->id ?? '' ) : ( $field['id'] ?? '' );
			if ( ! \LeadStream\Journey::is_self_reported_field( (string) $name, (string) $label ) ) {
				continue;
			}
			$value = $entry[ (string) $id ] ?? '';
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				return trim( $value );
			}
		}
		return '';
	}

	/**
	 * Add the journey to a Webhooks Add-On request as leadstream_journey:
	 * a list of touches, oldest first, each with its credit under every
	 * model. Follows the "add leadstream fields to every form" setting.
	 *
	 * Feeds can run in a background request with no visitor cookie, so the
	 * journey comes from the entry meta attach_meta() saved. A feed that
	 * runs before that (same request) builds it from the cookie instead.
	 *
	 * @param mixed $request_data Request body as an array.
	 * @param mixed $feed         Webhook feed (unused).
	 * @param mixed $entry        GF entry.
	 * @param mixed $form         GF form.
	 */
	public static function add_journey_to_webhook( $request_data, $feed = null, $entry = null, $form = null ) {
		unset( $feed );
		if ( ! is_array( $request_data ) || ! is_array( $entry ) ) {
			return $request_data;
		}
		if ( ! get_option( 'leadstream_gf_auto_inject', true ) ) {
			return $request_data;
		}
		$journey = self::stored_journey( $entry );
		if ( empty( $journey ) ) {
			$journey = \LeadStream\Journey::for_current_visitor( self::self_reported( $entry, $form ) );
		}
		if ( ! empty( $journey ) ) {
			$request_data[ \LeadStream\Journey::KEY ] = $journey;
		}
		return $request_data;
	}

	/**
	 * The journey saved on an entry, as an array; empty when there is none.
	 *
	 * @param mixed $entry GF entry.
	 */
	public static function stored_journey( $entry ): array {
		$entry_id = is_array( $entry ) && isset( $entry['id'] ) ? (int) $entry['id'] : 0;
		if ( $entry_id <= 0 || ! function_exists( 'gform_get_meta' ) ) {
			return array();
		}
		$meta    = gform_get_meta( $entry_id, \LeadStream\Journey::KEY );
		$journey = is_string( $meta ) && '' !== $meta ? json_decode( $meta, true ) : null;
		return is_array( $journey ) ? $journey : array();
	}

	private static function maybe_enqueue_google_ads_upload( array $entry ): void {
		if ( ! get_option( 'leadstream_gads_enabled', false ) ) {
			return;
		}
		if ( ! \LeadStream\Platforms\GoogleAds::is_configured() ) {
			return;
		}

		$click_id      = self::cookie( 'click_id' );
		$click_id_type = self::cookie( 'click_id_type' );
		if ( '' === $click_id || 'gclid' !== $click_id_type ) {
			return;
		}

		$email      = \LeadStream\Uploads::extract_email_from_entry( $entry );
		$email_hash = '' !== $email ? \LeadStream\Uploads::hash_email( $email ) : '';

		$event_id = \LeadStream\Events::uuid();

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

	public static function cookie( string $key ): string {
		$name = 'leadstream_' . $key;
		if ( ! isset( $_COOKIE[ $name ] ) ) {
			return '';
		}
		return sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) );
	}

	/**
	 * Platform click-ID names (gclid, fbclid, ...) a form may use as a field's
	 * parameter name instead of LeadStream's canonical `click_id`.
	 */
	public static function click_id_aliases(): array {
		return array_column( \LeadStream\Classifier::CLICK_IDS, 'param' );
	}

	/**
	 * The LeadStream key (or click-ID alias) a GF field maps to, from its
	 * parameter name: `utm_source`, `ls_utm_source`, `leadstream_utm_source`
	 * or `gclid`. Empty string when the field is not ours.
	 *
	 * @param object|array $field GF_Field or field array.
	 */
	public static function field_key( $field ): string {
		$name = is_object( $field ) ? ( $field->inputName ?? '' ) : ( $field['inputName'] ?? '' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		if ( ! is_string( $name ) || '' === $name ) {
			return '';
		}
		$name = preg_replace( '/^(leadstream_|ls_)/', '', $name );

		if ( in_array( $name, self::FIELD_KEYS, true ) ) {
			return $name;
		}
		foreach ( self::click_id_aliases() as $alias ) {
			if ( strtolower( $alias ) === strtolower( $name ) ) {
				return $alias;
			}
		}
		return '';
	}

	/**
	 * This visitor's value for a key from field_key(). A click-ID alias only
	 * gets the click ID when its type matches, so a gclid field never holds
	 * an fbclid.
	 */
	public static function value_for_key( string $key ): string {
		if ( in_array( $key, self::FIELD_KEYS, true ) ) {
			return self::cookie( $key );
		}
		if ( strtolower( self::cookie( 'click_id_type' ) ) === strtolower( $key ) ) {
			return self::cookie( 'click_id' );
		}
		return '';
	}

	/**
	 * Whether this request is a POST. Page caches never store a POST response,
	 * so only then is it safe to write this visitor's cookie values into
	 * output. GF submissions (plain, AJAX and REST) and the notifications and
	 * confirmations they trigger all run on a POST.
	 */
	public static function is_post_request(): bool {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) ) {
			return false;
		}
		return 'POST' === strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) );
	}

	/**
	 * Dynamic population value for a key from field_key(): empty on page
	 * loads, the visitor's own value on a POST. capture.js fills the rendered
	 * field in the browser and override_posted_values() sets it at submit.
	 */
	public static function field_value( string $key ): string {
		return self::is_post_request() ? self::value_for_key( $key ) : '';
	}

	/**
	 * Replace the posted value of every mapped field with this visitor's
	 * cookie value, empty when there is no cookie. Runs on gform_pre_submission,
	 * which GF fires only for front-end submissions, after validation and
	 * before the entry is saved.
	 *
	 * @param array $form GF form.
	 */
	public static function override_posted_values( $form ): void {
		if ( ! is_array( $form ) || empty( $form['fields'] ) || ! is_array( $form['fields'] ) ) {
			return;
		}
		foreach ( $form['fields'] as $field ) {
			$key = self::field_key( $field );
			if ( '' === $key ) {
				continue;
			}
			$id = is_object( $field ) ? (int) ( $field->id ?? 0 ) : (int) ( $field['id'] ?? 0 );
			if ( $id > 0 ) {
				$_POST[ 'input_' . $id ] = self::value_for_key( $key );
			}
		}
	}

	/**
	 * Add `leadstream-field-<key>` to a mapped field's container class.
	 *
	 * @param string       $css_class Classes GF is about to render.
	 * @param object|array $field     GF_Field.
	 */
	public static function field_css_class( $css_class, $field ) {
		$key = self::field_key( $field );
		if ( '' === $key ) {
			return $css_class;
		}
		return trim( $css_class . ' leadstream-field-' . $key );
	}

	public static function register_merge_tags( array $merge_tags ): array {
		foreach ( self::FIELD_KEYS as $key ) {
			$merge_tags[] = array(
				'label' => sprintf( 'LeadStream: %s', self::label_for( $key ) ),
				'tag'   => '{leadstream:' . $key . '}',
			);
		}
		return $merge_tags;
	}

	/**
	 * Resolve {leadstream:<key>} tags. GF also runs this filter while it
	 * renders a form (default values, placeholders, HTML fields), so tags
	 * resolve to empty on page loads and to the submitter's cookies only on
	 * the POST, where notifications and confirmations are built.
	 *
	 * @param string $text Text containing merge tags.
	 */
	public static function replace_merge_tags( string $text ): string {
		if ( false === strpos( $text, '{leadstream:' ) ) {
			return $text;
		}
		$resolve = self::is_post_request();
		foreach ( self::FIELD_KEYS as $key ) {
			$text = str_replace( '{leadstream:' . $key . '}', $resolve ? self::cookie( $key ) : '', $text );
		}
		return $text;
	}

	public static function maybe_append_attribution( array $notification ): array {
		if ( ! get_option( 'leadstream_gf_auto_append_notifications', false ) ) {
			return $notification;
		}
		$block = self::render_attribution_block();
		if ( '' === $block ) {
			return $notification;
		}
		$notification['message'] = ( $notification['message'] ?? '' ) . $block;
		return $notification;
	}

	public static function render_attribution_block(): string {
		$rows = array();
		foreach ( self::FIELD_KEYS as $key ) {
			$value = self::cookie( $key );
			if ( '' !== $value ) {
				$rows[] = sprintf(
					'<li><strong>%s:</strong> %s</li>',
					esc_html( self::label_for( $key ) ),
					esc_html( $value )
				);
			}
		}
		if ( empty( $rows ) ) {
			return '';
		}
		return '<hr /><h3>' . esc_html__( 'Attribution', 'leadstream' ) . '</h3><ul>' . implode( '', $rows ) . '</ul>';
	}

	/**
	 * Compute the field-prop arrays we want to inject, without any dependency
	 * on GF_Fields so this is easy to unit test.
	 */
	public static function injected_field_props( array $form ): array {
		$max_id = 0;
		if ( ! empty( $form['fields'] ) && is_array( $form['fields'] ) ) {
			foreach ( $form['fields'] as $field ) {
				$fid = is_object( $field ) ? (int) ( $field->id ?? 0 ) : (int) ( $field['id'] ?? 0 );
				if ( $fid > $max_id ) {
					$max_id = $fid;
				}
			}
		}

		$form_id = isset( $form['id'] ) ? (int) $form['id'] : 0;
		$props   = array();
		foreach ( \LeadStream\Cookies::FIELD_KEYS as $key ) {
			++$max_id;
			$props[] = array(
				'type'         => 'hidden',
				'id'           => $max_id,
				'label'        => 'LeadStream ' . str_replace( '_', ' ', $key ),
				'inputName'    => 'leadstream_' . $key,
				// Rendered empty so page caches never hold a visitor's
				// values. capture.js fills it and override_posted_values()
				// sets it at submit.
				'defaultValue' => '',
				'formId'       => $form_id,
				'pageNumber'   => 1,
				'adminOnly'    => false,
				'cssClass'     => 'leadstream-injected',
			);
		}
		return $props;
	}

	public static function inject_fields( $form ) {
		if ( ! is_array( $form ) ) {
			return $form;
		}
		if ( ! get_option( 'leadstream_gf_auto_inject', true ) ) {
			return $form;
		}
		if ( ! class_exists( '\GF_Fields' ) ) {
			return $form;
		}

		if ( ! isset( $form['fields'] ) || ! is_array( $form['fields'] ) ) {
			$form['fields'] = array();
		}

		// One submission can run this on pre_validation and again on
		// pre_submission_filter with the already-filtered form. Inject once,
		// so the entry does not get a second, empty set of fields.
		if ( self::has_injected_fields( $form ) ) {
			return $form;
		}

		foreach ( self::injected_field_props( $form ) as $props ) {
			$form['fields'][] = \GF_Fields::create( $props );
		}
		return $form;
	}

	public static function has_injected_fields( array $form ): bool {
		foreach ( $form['fields'] ?? array() as $field ) {
			$class = is_object( $field ) ? ( $field->cssClass ?? '' ) : ( $field['cssClass'] ?? '' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			if ( is_string( $class ) && false !== strpos( $class, 'leadstream-injected' ) ) {
				return true;
			}
		}
		return false;
	}

	public static function entry_list_columns( $columns, $form_id = 0 ) {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}
		unset( $form_id );
		foreach ( \LeadStream\Cookies::FIELD_KEYS as $key ) {
			$columns[ 'leadstream_' . $key ] = 'LS ' . self::label_for( $key );
		}
		return $columns;
	}

	public static function entry_list_column_value( $value, $form_id, $field_id, $entry ) {
		unset( $form_id );
		if ( ! is_string( $field_id ) || 0 !== strpos( $field_id, 'leadstream_' ) ) {
			return $value;
		}
		if ( ! function_exists( 'gform_get_meta' ) ) {
			return $value;
		}
		$entry_id = is_array( $entry ) && isset( $entry['id'] ) ? (int) $entry['id'] : 0;
		if ( $entry_id <= 0 ) {
			return $value;
		}
		$meta = gform_get_meta( $entry_id, $field_id );
		return is_string( $meta ) ? $meta : '';
	}

	public static function render_entry_sidebar_meta( $form, $entry ): void {
		unset( $form );
		$entry_id = is_array( $entry ) && isset( $entry['id'] ) ? (int) $entry['id'] : 0;
		if ( $entry_id <= 0 || ! function_exists( 'gform_get_meta' ) ) {
			return;
		}

		$rows = array();
		foreach ( self::FIELD_KEYS as $key ) {
			$meta = gform_get_meta( $entry_id, 'leadstream_' . $key );
			if ( is_string( $meta ) && '' !== $meta ) {
				$rows[ $key ] = $meta;
			}
		}

		$journey = \LeadStream\Journey::lines( self::stored_journey( $entry ) );

		if ( empty( $rows ) && empty( $journey ) ) {
			return;
		}

		echo '<div id="leadstream_attribution" class="postbox">';
		echo '<h3 class="hndle"><span>' . esc_html__( 'LeadStream Attribution', 'leadstream' ) . '</span></h3>';
		echo '<div class="inside"><table class="widefat" style="border:0"><tbody>';
		foreach ( $rows as $key => $value ) {
			echo '<tr>';
			echo '<th style="text-align:left;padding:4px 0;vertical-align:top">' . esc_html( self::label_for( $key ) ) . '</th>';
			echo '<td style="padding:4px 0;word-break:break-word">' . esc_html( $value ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody></table>';
		if ( ! empty( $journey ) ) {
			echo '<h4 style="margin:12px 0 4px">' . esc_html__( 'Journey', 'leadstream' ) . '</h4>';
			echo '<ol style="margin:0 0 0 1.4em;word-break:break-word">';
			foreach ( $journey as $line ) {
				echo '<li>' . esc_html( $line ) . '</li>';
			}
			echo '</ol>';
		}
		echo '</div></div>';
	}

	public static function label_for( string $key ): string {
		switch ( $key ) {
			case 'utm_source':
				return __( 'Source', 'leadstream' );
			case 'utm_medium':
				return __( 'Medium', 'leadstream' );
			case 'utm_campaign':
				return __( 'Campaign', 'leadstream' );
			case 'utm_term':
				return __( 'Term', 'leadstream' );
			case 'utm_content':
				return __( 'Content', 'leadstream' );
			case 'click_id':
				return __( 'Click ID', 'leadstream' );
			case 'click_id_type':
				return __( 'Click ID Type', 'leadstream' );
			case 'first_page':
				return __( 'First page', 'leadstream' );
			case 'referrer':
				return __( 'Referrer', 'leadstream' );
		}
		return $key;
	}
}
