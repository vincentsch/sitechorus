<?php
/**
 * The rules of the UnSpar connection that need no WordPress.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sources;

use PHPUnit\Framework\TestCase;
use SiteChorus\Auth\Pkce;
use SiteChorus\Security\SecretBox;
use SiteChorus\Sources\SourceFailure;
use SiteChorus\Sources\UnSpar\Address;
use SiteChorus\Sources\UnSpar\Client;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Sources\UnSpar\PendingApprovals;
use SiteChorus\Sources\UnSpar\UnSparSource;

final class UnSparRulesTest extends TestCase {

	protected function setUp(): void {
		sitechorus_fake_reset();
		$GLOBALS['sitechorus_fake_home'] = 'https://example.org';
	}

	public function test_a_sealed_secret_opens_with_its_key_only_and_never_twice_the_same(): void {
		$key = random_bytes( SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
		$box = new SecretBox( $key );

		$first  = $box->seal( 'acc_secret-token' );
		$second = $box->seal( 'acc_secret-token' );

		$this->assertSame( 'acc_secret-token', $box->open( $first ) );
		$this->assertNotSame( $first, $second, 'Every value gets its own nonce.' );
		$this->assertStringNotContainsString( 'secret-token', $first );
		$this->assertNull( ( new SecretBox( random_bytes( SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) ) )->open( $first ), 'Another key (new salts) cannot open it.' );
	}

	public function test_a_damaged_value_opens_to_nothing_instead_of_failing(): void {
		$box    = new SecretBox( random_bytes( SODIUM_CRYPTO_SECRETBOX_KEYBYTES ) );
		$sealed = $box->seal( 'ref_token' );
		$last   = substr( $sealed, -2, 1 );

		foreach ( array(
			'changed byte' => substr( $sealed, 0, -2 ) . ( 'A' === $last ? 'B' : 'A' ) . substr( $sealed, -1 ),
			'cut short'    => substr( $sealed, 0, 20 ),
			'no prefix'    => substr( $sealed, 4 ),
			'not base64'   => 'sb1:***',
			'empty'        => '',
		) as $case => $damaged ) {
			$this->assertNull( $box->open( $damaged ), $case );
		}
	}

	public function test_states_and_verifiers_are_random_base64url_and_the_challenge_is_s256(): void {
		$state    = PendingApprovals::new_state();
		$verifier = PendingApprovals::new_verifier();

		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', $state );
		$this->assertTrue( PendingApprovals::is_state( $state ) );
		$this->assertNotSame( $state, PendingApprovals::new_state() );
		$this->assertTrue( Pkce::is_valid_verifier( $verifier ) );
		$this->assertFalse( PendingApprovals::is_state( 'short' ) );
		$this->assertFalse( PendingApprovals::is_state( str_repeat( 'a', 42 ) . '/' ) );

		// RFC 7636, appendix B.
		$this->assertSame( 'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', Pkce::challenge( 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk' ) );
	}

	public function test_failed_calls_carry_a_catalogue_code_and_a_sentence_never_unspars_answer(): void {
		$api   = array(
			'status'  => 422,
			'data'    => array(
				'error' => array(
					'code'    => 'validation_failed',
					'message' => 'The url field must be a valid URL: secret-site.example',
				),
			),
			'headers' => array(),
		);
		$oauth = array(
			'status'  => 400,
			'data'    => array(
				'error'             => 'invalid_grant',
				'error_description' => 'The refresh token ref_123 was revoked.',
			),
			'headers' => array(),
		);

		$refused = Client::refused( $api );
		$this->assertSame( 'sitechorus_source_failed', $refused->error_code );
		$this->assertSame( SourceFailure::REASON_REFUSED, $refused->reason() );
		$this->assertSame( 'validation_failed', $refused->details['unspar_code'] );
		$this->assertStringNotContainsString( 'secret-site', $refused->getMessage() );
		$this->assertFalse( $refused->counts_as_spent() );

		$this->assertSame( 'invalid_grant', Client::error_code( $oauth ) );
		$this->assertStringNotContainsString( 'ref_123', Client::refused( $oauth )->getMessage() );

		$unreachable = Client::unreachable();
		$this->assertSame( 'sitechorus_unspar_unreachable', $unreachable->error_code );
		$this->assertSame( 'UnSpar did not answer. Try again in a minute.', $unreachable->getMessage() );
		$this->assertSame( SourceFailure::CHARGED_NO, $unreachable->charged );
	}

	public function test_readiness_says_why_unspar_is_not_ready_and_a_connected_one_is_ready_without_credits(): void {
		$connection = new Connection( new Address() );

		$this->assertSame( array( false, 'not_connected', 'Connect UnSpar in Translation sources.' ), self::readiness( $connection ) );

		$connection->store( self::stored( 'https://example.org' ), self::facts( 0 ) );
		$this->assertSame( array( true, '', '' ), self::readiness( $connection ), 'No credits is not a readiness state.' );
		$this->assertSame( '2026-11-12T08:00:00Z', UnSparSource::readiness( $connection )->checked_at );

		$GLOBALS['sitechorus_fake_home'] = 'https://staging.example.org';
		$this->assertSame( array( false, 'other_site', 'Connect again for this site.' ), self::readiness( $connection ) );
		$GLOBALS['sitechorus_fake_home'] = 'https://EXAMPLE.org/';
		$this->assertTrue( UnSparSource::readiness( $connection )->ready, 'Case and a trailing slash do not make another site.' );

		$this->assertTrue( $connection->end( Connection::ENDED_EXPIRED ) );
		$this->assertFalse( $connection->end( Connection::ENDED_EXPIRED ), 'A connection ends once.' );
		$this->assertSame( array( false, 'connection_ended', 'Connect again in Translation sources.' ), self::readiness( $connection ) );
		$this->assertNull( $connection->connection(), 'The tokens are forgotten.' );
		$this->assertSame( 'Birkenhof', $connection->facts()['team'] ?? null, 'The facts stay for the card.' );
	}

	public function test_each_end_of_a_connection_has_its_sentence(): void {
		$ended = static fn ( string $why, string $kind = Connection::KIND_OAUTH ): string => UnSparSource::ended_sentence(
			array(
				'why'  => $why,
				'kind' => $kind,
				'at'   => '',
			)
		);

		$this->assertSame( 'The UnSpar connection ended because it was not used for 30 days.', $ended( Connection::ENDED_EXPIRED ) );
		$this->assertSame( 'The UnSpar connection was ended in UnSpar.', $ended( Connection::ENDED_REVOKED ) );
		$this->assertSame( 'UnSpar no longer accepts the saved key.', $ended( Connection::ENDED_REVOKED, Connection::KIND_KEY ) );
		$this->assertStringStartsWith( 'SiteChorus can no longer read the saved UnSpar connection', $ended( Connection::ENDED_SECRETS, Connection::KIND_KEY ) );
		$this->assertSame( 'This connection belongs to example.com. Connect again for this site.', UnSparSource::other_site_sentence( 'https://example.com' ) );
		$this->assertSame( 'This connection belongs to example.com/blog. Connect again for this site.', UnSparSource::other_site_sentence( 'https://example.com/blog/' ) );
	}

	public function test_only_the_production_address_requires_https_and_endpoints_must_stay_on_unspar(): void {
		$production = new Address();
		$local      = new Address( 'http://127.0.0.1:8470/fake-unspar/' );

		$this->assertSame( 'https://app.unspar.com', $production->base );
		$this->assertTrue( $production->is_production() );
		$this->assertSame( 'https://app.unspar.com/api/v1', $production->resource() );
		$this->assertSame( 'https://app.unspar.com/terms', $production->url( '/terms' ) );
		$this->assertTrue( $production->owns( 'https://app.unspar.com:443/mcp/oauth/token' ) );
		$this->assertFalse( $production->owns( 'https://app.unspar.com.evil.example/mcp/oauth/token' ) );
		$this->assertFalse( $production->owns( 'http://app.unspar.com/mcp/oauth/token' ) );

		$this->assertFalse( $local->is_production() );
		$this->assertSame( 'http://127.0.0.1:8470/fake-unspar', $local->base );
		$this->assertSame( '127.0.0.1:8470', $local->host() );
		$this->assertTrue( $local->owns( 'http://127.0.0.1:8470/fake-unspar/mcp/oauth/authorize' ) );
	}

	public function test_the_stored_option_is_never_autoloaded_and_its_export_holds_no_secret(): void {
		$connection = new Connection( new Address() );
		$connection->store( self::stored( 'https://example.org' ), self::facts( 25 ) );

		$this->assertFalse( $GLOBALS['sitechorus_fake_options'][ Connection::OPTION ]['autoload'] );

		$export = (string) wp_json_encode( $connection->export() );
		$this->assertStringNotContainsString( 'sb1:', $export );
		$this->assertStringContainsString( '(sealed)', $export );
		$this->assertStringContainsString( 'Birkenhof', $export );
	}

	/**
	 * Readiness as `ready`, `reason` and `next_step`.
	 *
	 * @param Connection $connection Stored connection.
	 * @return array{0:bool|null,1:string,2:string}
	 */
	private static function readiness( Connection $connection ): array {
		$readiness = UnSparSource::readiness( $connection );

		return array( $readiness->ready, $readiness->reason, $readiness->next_step );
	}

	/**
	 * A stored OAuth connection.
	 *
	 * @param string $site Site address.
	 * @return array<string,mixed>
	 */
	private static function stored( string $site ): array {
		return array(
			'kind'              => Connection::KIND_OAUTH,
			'access_token'      => 'sb1:sealed-access',
			'refresh_token'     => 'sb1:sealed-refresh',
			'access_expires_at' => time() + 900,
			'api_key'           => '',
			'connected_site_id' => 'site_1',
			'site_url'          => $site,
			'user_id'           => 1,
			'connected_at'      => '2026-11-07T09:00:00Z',
			'approved_at'       => '2026-11-07T09:00:00Z',
			'expires_at'        => '2026-12-07T09:00:00Z',
			'record'            => 'fingerprint',
		);
	}

	/**
	 * Account facts.
	 *
	 * @param int $credits Credits.
	 * @return array{team:string,credits:int|null,allowance_left:int|null,allowance_total:int|null,usage_words:int|null,usage_credits:int|null,checked_at:string}
	 */
	private static function facts( int $credits ): array {
		return array(
			'team'            => 'Birkenhof',
			'credits'         => $credits,
			'allowance_left'  => 0,
			'allowance_total' => 5000,
			'usage_words'     => 12400,
			'usage_credits'   => 7,
			'checked_at'      => '2026-11-12T08:00:00Z',
		);
	}
}
