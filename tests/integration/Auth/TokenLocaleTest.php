<?php
/**
 * A tool that logs in with a token and asks for the person's own language
 * (`_locale=user`, as the CLI does) gets answers in that person's language
 * and number format, and the switch ends with the request.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Auth;

use SiteChorus\Auth\BearerLogin;
use SiteChorus\Routing\CurrentRequest;
use SiteChorus\Tests\Support\OAuthTestCase;
use WP_Locale;

final class TokenLocaleTest extends OAuthTestCase {

	/**
	 * The site language before the test, restored afterwards.
	 *
	 * @var string|null
	 */
	private ?string $saved_locale = null;

	/**
	 * WordPress's date and number format object before the test, restored afterwards.
	 *
	 * @var WP_Locale
	 */
	private WP_Locale $saved_wp_locale;

	public function set_up(): void {
		global $locale, $wp_locale;

		$this->saved_locale    = isset( $locale ) ? (string) $locale : null;
		$this->saved_wp_locale = $wp_locale;

		// A German site, so its main language is German too.
		$locale = 'de_DE'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The test sets the site language.

		parent::set_up();

		CurrentRequest::forget();
		$this->german_numbers();
	}

	public function tear_down(): void {
		global $locale, $wp_locale;

		parent::tear_down();

		if ( is_locale_switched() ) {
			restore_current_locale();
		}

		$locale    = $this->saved_locale; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the site language.
		$wp_locale = $this->saved_wp_locale; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restores the number format.
		unset( $_SERVER['HTTP_ACCEPT'] );
		CurrentRequest::forget();
	}

	/**
	 * The site's number format as German writes it: the test site has no
	 * German language pack, so the test sets it itself.
	 */
	private function german_numbers(): void {
		global $wp_locale;

		$wp_locale                                 = new WP_Locale(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh copy the test may change.
		$wp_locale->number_format['thousands_sep'] = '.';
		$wp_locale->number_format['decimal_point'] = ',';
	}

	/**
	 * A token for a new administrator.
	 *
	 * @param string $user_locale The person's own language, empty for none.
	 * @return string
	 */
	private function token( string $user_locale ): string {
		$user = $this->admin();

		if ( '' !== $user_locale ) {
			update_user_meta( $user, 'locale', $user_locale );
		}

		return (string) $this->device_login( $user )['access_token'];
	}

	/**
	 * A published page of about 5,600 words, so the setup checklist says
	 * how many words there are to translate.
	 */
	private function long_page(): void {
		self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Garden',
				'post_status'  => 'publish',
				'post_content' => "<!-- wp:paragraph -->\n<p>" . trim( str_repeat( 'water ', 5580 ) ) . "</p>\n<!-- /wp:paragraph -->",
			)
		);
	}

	/**
	 * `GET /status` with a token, as the CLI sends it: JSON, and with
	 * `_locale=user` when asked. Returns the text of the setup checklist's
	 * translate step, which counts the words to translate, and whether the
	 * locale was switched while the route ran.
	 *
	 * @param string $token       Token.
	 * @param bool   $user_locale Whether the request asks for the user's language.
	 * @return array{text:string,switched:bool,words:int}
	 */
	private function status( string $token, bool $user_locale ): array {
		$switched = false;
		$watch    = static function ( mixed $response ) use ( &$switched ): mixed {
			$switched = is_locale_switched();

			return $response;
		};

		// WordPress uses the user's language only for JSON requests, so the header matters: a switch after the login would pass without it.
		$query                  = $user_locale ? array( '_locale' => 'user' ) : array();
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$_GET                   = $query;

		add_filter( 'rest_post_dispatch', $watch, 1 );
		$response = $this->bearer( $token, 'GET', '/status', $query, null, array( 'Accept' => 'application/json' ) );
		remove_filter( 'rest_post_dispatch', $watch, 1 );

		$_GET = array();
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$data = $this->data( $response );
		$step = array_values( array_filter( $data['setup']['steps'], static fn ( array $item ): bool => 'translate' === $item['id'] ) );

		return array(
			'text'     => (string) $step[0]['text'],
			'switched' => $switched,
			'words'    => (int) $data['site']['content']['words'],
		);
	}

	public function test_a_token_request_that_asks_for_the_persons_language_gets_their_number_format(): void {
		$token = $this->token( 'en_US' );
		$this->long_page();
		$this->german_numbers();

		$answer = $this->status( $token, true );

		$this->assertGreaterThanOrEqual( 5550, $answer['words'], 'The page rounds to 5,600 words.' );
		$this->assertLessThan( 5650, $answer['words'], 'The page rounds to 5,600 words.' );
		$this->assertStringContainsString( 'about 5,600 words', $answer['text'] );
		$this->assertTrue( $answer['switched'], 'The route ran in the person\'s language.' );

		// The switch ends with the request: the next one starts from the site's language.
		$this->assertFalse( is_locale_switched() );
		$this->assertSame( 'de_DE', determine_locale() );
	}

	public function test_a_token_request_without_the_persons_language_keeps_the_sites_number_format(): void {
		$token = $this->token( 'en_US' );
		$this->long_page();
		$this->german_numbers();

		$answer = $this->status( $token, false );

		$this->assertStringContainsString( 'about 5.600 words', $answer['text'] );
		$this->assertFalse( $answer['switched'] );
		$this->assertFalse( is_locale_switched() );
	}

	public function test_a_token_user_without_a_language_of_their_own_gets_the_sites_number_format(): void {
		$token = $this->token( '' );
		$this->long_page();
		$this->german_numbers();

		$answer = $this->status( $token, true );

		$this->assertStringContainsString( 'about 5.600 words', $answer['text'] );
		$this->assertFalse( $answer['switched'], 'The person\'s language is the site\'s: nothing to switch.' );
		$this->assertFalse( is_locale_switched() );
	}

	public function test_forgetting_the_login_switches_back_to_the_sites_language(): void {
		$token = $this->token( 'en_US' );

		$query                  = array( '_locale' => 'user' );
		$_SERVER['HTTP_ACCEPT'] = 'application/json';
		$_GET                   = $query;

		// The login as the API runs it, without forgetting it afterwards.
		wp_set_current_user( 0 );
		$response = $this->api( 'GET', '/me', $query, null, array( 'Authorization' => 'Bearer ' . $token ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$this->assertTrue( is_locale_switched(), 'Switched for the token user.' );
		$this->assertSame( 'en_US', determine_locale() );

		BearerLogin::forget();
		$_GET = array();

		$this->assertFalse( is_locale_switched() );
		$this->assertSame( 0, get_current_user_id() );
		$this->assertSame( 'de_DE', determine_locale() );
	}
}
