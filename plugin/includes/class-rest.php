<?php
/**
 * REST endpoint for ITP-safe attribution capture. JS calls this on first
 * load instead of writing document.cookie directly. The endpoint runs the
 * Classifier and emits Set-Cookie HTTP headers so cookies are first-party
 * HTTP-set (subject to ITP's lenient inactivity rule rather than the harsh
 * 7-day creation cap that DOM-set cookies hit on Safari).
 *
 * @package LeadStream
 */

namespace LeadStream;

defined( 'ABSPATH' ) || exit;

final class Rest {

	public const NAMESPACE = 'leadstream/v1';
	public const ROUTE     = '/capture';

	public static function register(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'register_routes' ) );
		// Priority 99 runs just before WordPress core's own token check (100).
		add_filter( 'rest_authentication_errors', array( __CLASS__, 'ignore_stale_token' ), 99 );
	}

	/**
	 * A page cache can keep a page longer than the REST token printed in it
	 * lives (12 to 24 hours). WordPress core answers a request that carries an
	 * expired token with 403 before the route runs, which silently stops
	 * capture on every cached page. For the capture route only, treat an
	 * expired token as no token: the request goes on as a logged-out visitor,
	 * exactly as if the header had not been sent.
	 *
	 * @param mixed $result Answer from earlier filters; null when undecided.
	 * @return mixed
	 */
	public static function ignore_stale_token( $result ) {
		if ( ! empty( $result ) || ! self::is_capture_request() ) {
			return $result;
		}
		$nonce = isset( $_SERVER['HTTP_X_WP_NONCE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WP_NONCE'] ) ) : '';
		if ( '' === $nonce || false !== wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return $result;
		}
		wp_set_current_user( 0 );
		return true;
	}

	private static function is_capture_request(): bool {
		$route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';
		return '/' . self::NAMESPACE . self::ROUTE === rtrim( $route, '/' );
	}

	public static function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle_capture' ),
				'permission_callback' => array( __CLASS__, 'check_capture_permission' ),
				'args'                => array(
					'url'      => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'esc_url_raw',
					),
					'referrer' => array(
						'type'              => 'string',
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'esc_url_raw',
					),
				),
			)
		);
	}

	/**
	 * Visitors are anonymous and this is not a privileged endpoint; the check
	 * only confirms the request came from one of our own pages rather than
	 * from another site. A valid WP REST token (the one Assets::js_config
	 * localizes) passes as before. A cached page can carry an expired token,
	 * so the call also passes when the browser's Origin header, or the Referer
	 * when there is no Origin, names this site.
	 */
	public static function check_capture_permission( $request ): bool {
		if ( ! is_object( $request ) || ! method_exists( $request, 'get_header' ) ) {
			return false;
		}
		$nonce = (string) $request->get_header( 'x_wp_nonce' );
		if ( '' === $nonce ) {
			$nonce = (string) $request->get_header( 'X-WP-Nonce' );
		}
		if ( '' !== $nonce && false !== wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return true;
		}

		$from = (string) $request->get_header( 'origin' );
		if ( '' === $from ) {
			$from = (string) $request->get_header( 'referer' );
		}
		$host = self::host_from_url( $from );
		return '' !== $host && in_array( $host, self::site_hosts(), true );
	}

	/**
	 * Hosts a page of this site can be served from: the configured home URL
	 * and the host this request was sent to (they differ behind some proxies).
	 */
	private static function site_hosts(): array {
		$hosts = array( self::host_from_url( (string) home_url() ) );
		if ( isset( $_SERVER['HTTP_HOST'] ) ) {
			$host    = sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) );
			$hosts[] = strtolower( (string) preg_replace( '/:\d+$/', '', $host ) );
		}
		return array_filter( $hosts );
	}

	public static function handle_capture( $request ) {
		$url      = '';
		$referrer = '';
		if ( is_object( $request ) && method_exists( $request, 'get_param' ) ) {
			$url      = (string) $request->get_param( 'url' );
			$referrer = (string) $request->get_param( 'referrer' );
		}

		// Crawlers and testing tools are not visitors: store nothing, set no
		// cookies.
		if ( Bots::is_bot( self::user_agent() ) ) {
			return rest_ensure_response(
				array(
					'captured' => false,
					'bot'      => true,
				)
			);
		}

		$params       = self::extract_query_params( $url );
		$current_host = self::host_from_url( $url );

		$data = Classifier::classify( $params, $referrer, $current_host );

		// Visitor identity is set even on internal navigation so the cookie
		// lifetime extends for active users. Only the touch record requires a
		// meaningful classification.
		$visitor_id = Visitor::get_or_create();
		Visitor::set_cookie( $visitor_id );

		if ( empty( $data ) ) {
			return rest_ensure_response(
				array(
					'captured'   => false,
					'reason'     => 'internal',
					'visitor_id' => $visitor_id,
				)
			);
		}

		// Always record the touch — this is the multi-touch journal. Cookie
		// updates below are separate and only run when the attribution model
		// allows overwriting existing values.
		Touches::record(
			$visitor_id,
			$data,
			array(
				'referrer'   => $referrer,
				'page_url'   => $url,
				'ip_hash'    => self::ip_hash(),
				'user_agent' => self::user_agent(),
				'params'     => Recovery::tracking_params( $params ),
			)
		);

		$model               = (string) get_option( 'leadstream_attribution_model', 'last' );
		$has_existing_cookie = ! empty( $_COOKIE['leadstream_utm_source'] );
		$updates             = Cookies::touch_updates( $data, $referrer, $model );

		if ( empty( $updates ) ) {
			return rest_ensure_response(
				array(
					'captured'   => true,
					'mode'       => 'preserved',
					'fields'     => array_keys( $data ),
					'visitor_id' => $visitor_id,
				)
			);
		}

		$duration = max( 1, min( 365, (int) get_option( 'leadstream_cookie_duration', 30 ) ) );
		$expires  = time() + ( $duration * DAY_IN_SECONDS );

		// An empty value clears a field left over from an older touch.
		foreach ( $updates as $key => $value ) {
			self::set_cookie( 'leadstream_' . $key, $value, '' === $value ? 1 : $expires );
		}

		// first_page is immutable: only set on the truly first visit, never
		// overwritten by later touches regardless of model.
		if ( '' !== $url && empty( $_COOKIE['leadstream_first_page'] ) ) {
			self::set_cookie( 'leadstream_first_page', $url, $expires );
		}

		return rest_ensure_response(
			array(
				'captured'   => true,
				'mode'       => $has_existing_cookie ? 'updated' : 'first_touch',
				'fields'     => array_keys( $data ),
				'visitor_id' => $visitor_id,
			)
		);
	}

	private static function ip_hash(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return '' !== $ip ? hash( 'sha256', $ip ) : '';
	}

	private static function user_agent(): string {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		return '' !== $ua ? substr( $ua, 0, 500 ) : '';
	}

	public static function extract_query_params( string $url ): array {
		if ( '' === $url ) {
			return array();
		}
		$query = wp_parse_url( $url, PHP_URL_QUERY );
		if ( ! is_string( $query ) || '' === $query ) {
			return array();
		}
		$out = array();
		parse_str( $query, $out );
		$clean = array();
		foreach ( $out as $key => $value ) {
			if ( is_string( $value ) ) {
				$clean[ (string) $key ] = sanitize_text_field( $value );
			}
		}
		return $clean;
	}

	public static function host_from_url( string $url ): string {
		if ( '' === $url ) {
			return '';
		}
		$host = wp_parse_url( $url, PHP_URL_HOST );
		return is_string( $host ) ? strtolower( $host ) : '';
	}

	private static function set_cookie( string $name, string $value, int $expires ): void {
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			$name,
			$value,
			array(
				'expires'  => $expires,
				'path'     => '/',
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			)
		);
		$_COOKIE[ $name ] = $value;
	}
}
