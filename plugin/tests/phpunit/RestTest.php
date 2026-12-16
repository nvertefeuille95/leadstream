<?php
/**
 * @package LeadStream
 */

namespace LeadStream\Tests;

use LeadStream\Rest;
use PHPUnit\Framework\TestCase;
use WP_Mock;

final class RestTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		WP_Mock::setUp();
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
		$_COOKIE = array();
		unset( $_SERVER['HTTP_USER_AGENT'], $_SERVER['HTTP_HOST'], $_SERVER['HTTP_X_WP_NONCE'], $GLOBALS['wpdb'], $GLOBALS['wp'] );
		parent::tearDown();
	}

	public function test_handle_capture_stores_nothing_for_a_bot(): void {
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
		$GLOBALS['wpdb']            = new FakeWpdb();

		$response = Rest::handle_capture( new RestTestCapture( 'https://example.com/', '' ) );

		$this->assertSame(
			array(
				'captured' => false,
				'bot'      => true,
			),
			$response
		);
		$this->assertSame( array(), $GLOBALS['wpdb']->writes );
		$this->assertArrayNotHasKey( 'leadstream_visitor', $_COOKIE );
	}

	public function test_handle_capture_records_a_direct_visit_and_recovers_it(): void {
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36';
		$GLOBALS['wpdb']            = new FakeWpdb();
		WP_Mock::userFunction( 'get_option' )->with( 'leadstream_attribution_model', 'last' )->andReturn( 'last' );
		WP_Mock::userFunction( 'get_option' )->with( 'leadstream_cookie_duration', 30 )->andReturn( 30 );
		WP_Mock::userFunction( 'is_ssl' )->andReturn( true );

		// A Mailchimp link with no UTMs and no referrer: Direct to the classifier.
		$response = Rest::handle_capture( new RestTestCapture( 'https://example.com/offer/?mc_cid=abc&x=1', '' ) );
		$row      = $GLOBALS['wpdb']->last_row();

		$this->assertTrue( $response['captured'] );
		$this->assertSame( 'direct', $row['utm_source'] );
		$this->assertSame( 'mailchimp', $row['recovered_source'] );
		$this->assertSame( 'email', $row['recovered_medium'] );
		$this->assertSame( 'tracking_param', $row['recovery_reason'] );
		$this->assertSame( 'mc_cid', $row['recovery_detail'] );
	}

	public function test_extract_query_params_parses_utms_and_click_ids(): void {
		$params = Rest::extract_query_params(
			'https://example.com/page?utm_source=google&utm_medium=cpc&gclid=abc123'
		);

		$this->assertSame( 'google', $params['utm_source'] );
		$this->assertSame( 'cpc', $params['utm_medium'] );
		$this->assertSame( 'abc123', $params['gclid'] );
	}

	public function test_extract_query_params_empty_for_no_query(): void {
		$this->assertSame( array(), Rest::extract_query_params( 'https://example.com/page' ) );
		$this->assertSame( array(), Rest::extract_query_params( '' ) );
	}

	public function test_host_from_url(): void {
		$this->assertSame( 'example.com', Rest::host_from_url( 'https://example.com/foo' ) );
		$this->assertSame( 'sub.example.com', Rest::host_from_url( 'https://Sub.Example.com/?x=1' ) );
		$this->assertSame( '', Rest::host_from_url( '' ) );
		$this->assertSame( '', Rest::host_from_url( 'not a url' ) );
	}

	public function test_check_capture_permission_rejects_missing_nonce(): void {
		$request = new \stdClass();
		$request->headers = array();
		// Anonymous object without get_header => no nonce => deny.
		$this->assertFalse( Rest::check_capture_permission( null ) );
	}

	public function test_check_capture_permission_rejects_bad_nonce(): void {
		WP_Mock::userFunction( 'wp_verify_nonce' )
			->with( 'bad-nonce', 'wp_rest' )
			->andReturn( false );

		$request = new RestTestRequest( array( 'X-WP-Nonce' => 'bad-nonce' ) );
		$this->assertFalse( Rest::check_capture_permission( $request ) );
	}

	public function test_check_capture_permission_accepts_valid_nonce(): void {
		WP_Mock::userFunction( 'wp_verify_nonce' )
			->with( 'good-nonce', 'wp_rest' )
			->andReturn( 1 );

		$request = new RestTestRequest( array( 'X-WP-Nonce' => 'good-nonce' ) );
		$this->assertTrue( Rest::check_capture_permission( $request ) );
	}

	public function test_check_capture_permission_accepts_an_expired_token_from_a_page_on_this_site(): void {
		WP_Mock::userFunction( 'wp_verify_nonce' )->with( 'expired', 'wp_rest' )->andReturn( false );
		WP_Mock::userFunction( 'home_url' )->andReturn( 'https://example.com' );

		$request = new RestTestRequest(
			array(
				'X-WP-Nonce' => 'expired',
				'Origin'     => 'https://example.com',
			)
		);
		$this->assertTrue( Rest::check_capture_permission( $request ) );
	}

	public function test_check_capture_permission_accepts_no_token_from_a_page_on_this_site(): void {
		WP_Mock::userFunction( 'home_url' )->andReturn( 'https://example.com' );

		$request = new RestTestRequest( array( 'Origin' => 'https://Example.com' ) );
		$this->assertTrue( Rest::check_capture_permission( $request ) );
	}

	public function test_check_capture_permission_falls_back_to_the_referer(): void {
		WP_Mock::userFunction( 'home_url' )->andReturn( 'https://example.com' );

		$request = new RestTestRequest( array( 'Referer' => 'https://example.com/pricing/?utm_source=x' ) );
		$this->assertTrue( Rest::check_capture_permission( $request ) );
	}

	public function test_check_capture_permission_accepts_the_host_the_request_was_sent_to(): void {
		// Behind a proxy the configured home URL can differ from the public host.
		$_SERVER['HTTP_HOST'] = 'www.example.com:8443';
		WP_Mock::userFunction( 'home_url' )->andReturn( 'https://internal.example.net' );

		$request = new RestTestRequest( array( 'Origin' => 'https://www.example.com:8443' ) );
		$this->assertTrue( Rest::check_capture_permission( $request ) );
	}

	public function test_check_capture_permission_rejects_an_expired_token_from_another_site(): void {
		WP_Mock::userFunction( 'wp_verify_nonce' )->with( 'expired', 'wp_rest' )->andReturn( false );
		WP_Mock::userFunction( 'home_url' )->andReturn( 'https://example.com' );

		$request = new RestTestRequest(
			array(
				'X-WP-Nonce' => 'expired',
				'Origin'     => 'https://evil.example.org',
			)
		);
		$this->assertFalse( Rest::check_capture_permission( $request ) );
	}

	public function test_check_capture_permission_rejects_an_opaque_origin(): void {
		WP_Mock::userFunction( 'home_url' )->andReturn( 'https://example.com' );

		$request = new RestTestRequest( array( 'Origin' => 'null' ) );
		$this->assertFalse( Rest::check_capture_permission( $request ) );
	}

	public function test_ignore_stale_token_treats_an_expired_token_on_the_capture_route_as_no_token(): void {
		$GLOBALS['wp']               = (object) array( 'query_vars' => array( 'rest_route' => '/leadstream/v1/capture' ) );
		$_SERVER['HTTP_X_WP_NONCE'] = 'expired';
		WP_Mock::userFunction( 'wp_verify_nonce' )->with( 'expired', 'wp_rest' )->andReturn( false );
		WP_Mock::userFunction( 'wp_set_current_user' )->once()->with( 0 );

		$this->assertTrue( Rest::ignore_stale_token( null ) );
	}

	public function test_ignore_stale_token_leaves_a_valid_token_to_wordpress(): void {
		$GLOBALS['wp']               = (object) array( 'query_vars' => array( 'rest_route' => '/leadstream/v1/capture/' ) );
		$_SERVER['HTTP_X_WP_NONCE'] = 'good';
		WP_Mock::userFunction( 'wp_verify_nonce' )->with( 'good', 'wp_rest' )->andReturn( 1 );
		WP_Mock::userFunction( 'wp_set_current_user' )->never();

		$this->assertNull( Rest::ignore_stale_token( null ) );
	}

	public function test_ignore_stale_token_leaves_other_routes_alone(): void {
		$GLOBALS['wp']               = (object) array( 'query_vars' => array( 'rest_route' => '/wp/v2/posts' ) );
		$_SERVER['HTTP_X_WP_NONCE'] = 'expired';
		WP_Mock::userFunction( 'wp_verify_nonce' )->never();
		WP_Mock::userFunction( 'wp_set_current_user' )->never();

		$this->assertNull( Rest::ignore_stale_token( null ) );
	}

	public function test_ignore_stale_token_keeps_an_earlier_answer(): void {
		$GLOBALS['wp']               = (object) array( 'query_vars' => array( 'rest_route' => '/leadstream/v1/capture' ) );
		$_SERVER['HTTP_X_WP_NONCE'] = 'expired';
		WP_Mock::userFunction( 'wp_verify_nonce' )->never();
		$earlier = new \stdClass();

		$this->assertSame( $earlier, Rest::ignore_stale_token( $earlier ) );
	}
}

/**
 * Capture request stand-in: the url and referrer params.
 */
final class RestTestCapture {
	private array $params;

	public function __construct( string $url, string $referrer ) {
		$this->params = array(
			'url'      => $url,
			'referrer' => $referrer,
		);
	}

	public function get_param( string $name ) {
		return $this->params[ $name ] ?? null;
	}
}

/**
 * Minimal request stand-in that mimics WP_REST_Request's get_header method.
 */
final class RestTestRequest {
	private array $headers;

	public function __construct( array $headers ) {
		$normalized = array();
		foreach ( $headers as $key => $value ) {
			$normalized[ strtolower( str_replace( '-', '_', $key ) ) ] = $value;
		}
		$this->headers = $normalized;
	}

	public function get_header( string $name ): string {
		$key = strtolower( str_replace( '-', '_', $name ) );
		return isset( $this->headers[ $key ] ) ? (string) $this->headers[ $key ] : '';
	}
}
