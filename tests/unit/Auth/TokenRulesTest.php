<?php
/**
 * Tokens, PKCE, user codes, scopes and lifetimes.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Auth;

use SiteChorus\Auth\Client;
use SiteChorus\Auth\DeviceFlow;
use SiteChorus\Auth\Lifetimes;
use SiteChorus\Auth\PendingCode;
use SiteChorus\Auth\Pkce;
use SiteChorus\Auth\RedirectUris;
use SiteChorus\Auth\Scopes;
use SiteChorus\Auth\Secrets;
use SiteChorus\Auth\StoredToken;
use SiteChorus\Auth\UserCode;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class TokenRulesTest extends TestCase {

	public function test_tokens_are_32_random_bytes_in_base64url_with_a_recognisable_prefix(): void {
		$tokens = array();

		foreach ( array( Secrets::ACCESS_PREFIX, Secrets::REFRESH_PREFIX, Secrets::PERSONAL_PREFIX ) as $prefix ) {
			$token = Secrets::generate( $prefix );

			$this->assertMatchesRegularExpression( '/^' . preg_quote( $prefix, '/' ) . '[A-Za-z0-9_-]{43}$/', $token );
			$this->assertTrue( Secrets::is_token( $token ) );
			$this->assertSame( 32, strlen( (string) base64_decode( strtr( substr( $token, strlen( $prefix ) ), '-_', '+/' ), true ) ) );
			$tokens[] = $token;
		}

		$this->assertSame( StoredToken::KIND_ACCESS, Secrets::kind( $tokens[0] ) );
		$this->assertSame( StoredToken::KIND_REFRESH, Secrets::kind( $tokens[1] ) );
		$this->assertSame( StoredToken::KIND_PERSONAL, Secrets::kind( $tokens[2] ) );
		$this->assertNotSame( Secrets::generate( Secrets::ACCESS_PREFIX ), Secrets::generate( Secrets::ACCESS_PREFIX ) );
		$this->assertNull( Secrets::kind( 'sc_at_short' ) );
		$this->assertNull( Secrets::kind( 'Bearer ' . $tokens[0] ) );
		$this->assertFalse( Secrets::is_token( 'sc_xx_' . str_repeat( 'a', 43 ) ) );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', Secrets::generate() );
	}

	public function test_tokens_are_stored_as_sha256_hashes(): void {
		$token = Secrets::generate( Secrets::ACCESS_PREFIX );
		$hash  = Secrets::hash( $token );

		$this->assertSame( hash( 'sha256', $token ), $hash );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $hash );
		$this->assertStringNotContainsString( substr( $token, 6, 20 ), $hash );
	}

	public function test_pkce_accepts_only_the_matching_s256_verifier(): void {
		$verifier  = 'M25iVXpKU3puUjFaYWg3T1NDTDQtcW1ROUY5YXlwalNoc0hhakxifmZHag';
		$challenge = 'qjrzSW9gMiUgpUvqgEPE4_-8swvyCtfOVvg55o5S_es';

		$this->assertSame( $challenge, Pkce::challenge( $verifier ) );
		$this->assertTrue( Pkce::verify( $verifier, $challenge ) );
		$this->assertFalse( Pkce::verify( $verifier . 'x', $challenge ) );
		$this->assertFalse( Pkce::verify( $challenge, $challenge ), 'The plain method is not accepted.' );
		$this->assertFalse( Pkce::verify( str_repeat( 'a', 42 ), Pkce::challenge( str_repeat( 'a', 42 ) ) ), 'Verifiers have at least 43 characters.' );
		$this->assertFalse( Pkce::verify( str_repeat( 'a', 129 ), Pkce::challenge( str_repeat( 'a', 129 ) ) ), 'Verifiers have at most 128 characters.' );
		$this->assertTrue( Pkce::verify( str_repeat( 'a', 128 ), Pkce::challenge( str_repeat( 'a', 128 ) ) ) );
		$this->assertFalse( Pkce::verify( str_repeat( 'a', 42 ) . '!', Pkce::challenge( str_repeat( 'a', 42 ) . '!' ) ), 'Only unreserved characters.' );
		$this->assertFalse( Pkce::is_valid_challenge( 'short' ) );
		$this->assertFalse( Pkce::verify( $verifier, '' ) );
	}

	public function test_user_codes_are_two_groups_of_four_consonants_and_typing_is_forgiving(): void {
		for ( $i = 0; $i < 50; $i++ ) {
			$this->assertMatchesRegularExpression( '/^[BCDFGHJKLMNPQRSTVWXZ]{4}-[BCDFGHJKLMNPQRSTVWXZ]{4}$/', UserCode::generate() );
		}

		$this->assertSame( 'WDJBMJHT', UserCode::normalize( 'WDJB-MJHT' ) );
		$this->assertSame( 'WDJBMJHT', UserCode::normalize( ' wdjb mjht ' ) );
		$this->assertSame( 'WDJB-MJHT', UserCode::format( 'WDJBMJHT' ) );
		$this->assertSame( UserCode::hash( 'WDJB-MJHT' ), UserCode::hash( 'wdjbmjht' ) );
		$this->assertNotSame( UserCode::hash( 'WDJB-MJHT' ), UserCode::hash( 'WDJB-MJHB' ) );
		$this->assertSame( '', UserCode::normalize( 'WDJB-MJH' ), 'Too short.' );
		$this->assertSame( '', UserCode::normalize( 'WAJB-MJHT' ), 'Vowels never appear in codes.' );
		$this->assertSame( '', UserCode::normalize( "WDJB-MJHT'" ) );
	}

	public function test_scopes_parse_in_canonical_order_and_unknown_scopes_are_refused(): void {
		$this->assertSame( array( 'read', 'write', 'manage' ), Scopes::parse( 'manage read  write read' ) );
		$this->assertSame( array(), Scopes::parse( '' ) );
		$this->assertNull( Scopes::parse( 'read admin' ) );
		$this->assertSame( 'read translate', Scopes::to_string( array( 'translate', 'read' ) ) );
	}

	public function test_people_grant_only_scopes_their_capabilities_allow(): void {
		$this->assertSame( array(), Scopes::grantable_with( false, false ) );
		$this->assertSame( array( 'read', 'write', 'translate' ), Scopes::grantable_with( true, false ), 'Translators cannot grant manage.' );
		$this->assertSame( array( 'read', 'manage' ), Scopes::grantable_with( false, true ) );
		$this->assertSame( array( 'read', 'write', 'translate', 'manage' ), Scopes::grantable_with( true, true ) );
	}

	public function test_a_refresh_repeated_within_30_seconds_is_a_grace_repeat_and_later_it_is_reuse(): void {
		$now = 1_800_000_000;

		$this->assertSame( Lifetimes::REFRESH_ROTATE, Lifetimes::refresh_use( null, $now ) );
		$this->assertSame( Lifetimes::REFRESH_GRACE_REPEAT, Lifetimes::refresh_use( $now, $now ) );
		$this->assertSame( Lifetimes::REFRESH_GRACE_REPEAT, Lifetimes::refresh_use( $now - 30, $now ) );
		$this->assertSame( Lifetimes::REFRESH_REUSED, Lifetimes::refresh_use( $now - 31, $now ) );
		$this->assertSame( Lifetimes::REFRESH_REUSED, Lifetimes::refresh_use( $now - 86400, $now ) );
	}

	public function test_token_expiry_rules(): void {
		$login = 1_800_000_000;

		$this->assertSame( $login + 3600, Lifetimes::access_expiry( $login, $login ), 'Access tokens live one hour.' );
		$this->assertSame( $login + 30 * 86400, Lifetimes::refresh_expiry( $login, $login ), 'Refresh tokens expire after 30 days unused.' );

		$late = $login + 80 * 86400;
		$this->assertSame( $login + 90 * 86400, Lifetimes::refresh_expiry( $late, $login ), 'And never later than 90 days after the login.' );
		$this->assertSame( $login + 90 * 86400, Lifetimes::access_expiry( $login + 90 * 86400 - 100, $login ) );

		$this->assertSame( $login + 86400, Lifetimes::personal_expiry( $login, 1 ) );
		$this->assertSame( $login + 365 * 86400, Lifetimes::personal_expiry( $login, 365 ) );
		$this->assertSame( $login + 365 * 86400, Lifetimes::personal_expiry( $login, 1000 ), 'At most one year.' );
		$this->assertSame( 600, Lifetimes::DEVICE_CODE );
		$this->assertSame( 5, Lifetimes::DEVICE_INTERVAL );
		$this->assertSame( 60, Lifetimes::AUTHORIZATION_CODE );
	}

	public function test_device_code_polls_answer_pending_slow_down_denied_expired_or_approved(): void {
		$now = 1_800_000_000;

		$this->assertSame( DeviceFlow::POLL_PENDING, DeviceFlow::poll_outcome( $this->device_code( PendingCode::STATUS_PENDING, $now, null ), $now ) );
		$this->assertSame( DeviceFlow::POLL_PENDING, DeviceFlow::poll_outcome( $this->device_code( PendingCode::STATUS_PENDING, $now, $now - 5 ), $now ) );
		$this->assertSame( DeviceFlow::POLL_SLOW, DeviceFlow::poll_outcome( $this->device_code( PendingCode::STATUS_PENDING, $now, $now - 4 ), $now ) );
		$this->assertSame( DeviceFlow::POLL_SLOW, DeviceFlow::poll_outcome( $this->device_code( PendingCode::STATUS_PENDING, $now, $now - 6, 10 ), $now ), 'After slow_down the interval is longer.' );
		$this->assertSame( DeviceFlow::POLL_APPROVED, DeviceFlow::poll_outcome( $this->device_code( PendingCode::STATUS_APPROVED, $now, $now - 5 ), $now ) );
		$this->assertSame( DeviceFlow::POLL_DENIED, DeviceFlow::poll_outcome( $this->device_code( PendingCode::STATUS_DENIED, $now, null ), $now ) );
		$this->assertSame( DeviceFlow::POLL_EXPIRED, DeviceFlow::poll_outcome( $this->device_code( PendingCode::STATUS_APPROVED, $now - 600, null ), $now ) );
		$this->assertSame( DeviceFlow::POLL_USED, DeviceFlow::poll_outcome( $this->device_code( PendingCode::STATUS_USED, $now, null ), $now ) );
	}

	public function test_redirect_uris_must_be_https_or_loopback_and_loopback_matches_any_port(): void {
		$this->assertTrue( RedirectUris::is_allowed( 'https://app.example/callback' ) );
		$this->assertTrue( RedirectUris::is_allowed( 'http://127.0.0.1:53682/callback' ) );
		$this->assertTrue( RedirectUris::is_allowed( 'http://[::1]:8080/cb' ) );
		$this->assertFalse( RedirectUris::is_allowed( 'http://app.example/callback' ) );
		$this->assertFalse( RedirectUris::is_allowed( 'http://localhost:8080/cb' ) );
		$this->assertFalse( RedirectUris::is_allowed( 'https://app.example/callback#frag' ) );
		$this->assertFalse( RedirectUris::is_allowed( 'https://user:pass@app.example/' ) );
		$this->assertFalse( RedirectUris::is_allowed( 'javascript:alert(1)' ) );
		$this->assertFalse( RedirectUris::is_allowed( "https://app.example/\ncb" ) );

		$registered = new Client( '01JC0000000000000000000000', 'App', false, array( 'http://127.0.0.1/callback', 'https://app.example/done' ), array( 'authorization_code' ) );
		$this->assertTrue( $registered->accepts_redirect( 'http://127.0.0.1:61234/callback' ) );
		$this->assertTrue( $registered->accepts_redirect( 'https://app.example/done' ) );
		$this->assertFalse( $registered->accepts_redirect( 'https://app.example/done?x=1' ), 'Other addresses match exactly.' );
		$this->assertFalse( $registered->accepts_redirect( 'https://app.example:8443/done' ) );
		$this->assertFalse( $registered->accepts_redirect( 'http://127.0.0.1:61234/other' ) );

		$builtin = new Client( 'sitechorus-cli', 'SiteChorus CLI', true, array(), array( 'authorization_code' ) );
		$this->assertTrue( $builtin->accepts_redirect( 'http://127.0.0.1:40000/callback' ) );
		$this->assertFalse( $builtin->accepts_redirect( 'https://evil.example/callback' ), 'Built-in clients only return to loopback addresses.' );
	}

	/**
	 * A device code record.
	 *
	 * @param string   $status         Status.
	 * @param int      $created_at     Creation time.
	 * @param int|null $last_polled_at Last poll.
	 * @param int      $interval       Poll interval.
	 */
	private function device_code( string $status, int $created_at, ?int $last_polled_at, int $interval = 5 ): PendingCode {
		return new PendingCode( 1, PendingCode::KIND_DEVICE, 'sitechorus-cli', 0, array( 'read' ), array(), $status, '', '', '', '', '', '', '', $interval, $last_polled_at, $created_at, $created_at + 600 );
	}
}
