<?php
/**
 * No secret and nobody's data in the export.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Export;

use SiteChorus\Security\SecretBox;
use SiteChorus\Seo\IndexNowQueue;
use SiteChorus\Seo\IndexNowState;
use SiteChorus\Sources\DeepL\Account;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Sources\UnSpar\PendingResume;
use SiteChorus\Storage\OAuthCodesTable;
use SiteChorus\Tests\Support\ExportTestCase;

/**
 * Every place that holds a secret or a person gets a value that is easy to
 * find; the export is then searched for each of them, and for everything
 * else those places hold.
 */
final class ExportSecretsTest extends ExportTestCase {

	/**
	 * Tables with logins of tools and answers kept for repeated requests.
	 */
	private const TABLES = array( 'oauth_clients', 'oauth_codes', 'oauth_connections', 'oauth_tokens', 'idempotency' );

	/**
	 * Names of fields that would say who did something.
	 */
	private const PERSON_FIELDS = array( 'updated_by', 'by', 'user', 'user_id', 'user_login', 'created_by', 'saved_by', 'approved_by', 'connected_by', 'post_author', 'email', 'display_name', 'ip', 'user_agent' );

	/**
	 * Every text in stored data that is long enough to recognize, without
	 * times: rows, options, and what is serialized or JSON inside them.
	 *
	 * @param mixed $value Stored value.
	 * @return list<string>
	 */
	private static function texts_in( mixed $value ): array {
		if ( is_array( $value ) ) {
			return array_merge( array(), ...array_map( array( self::class, 'texts_in' ), array_values( $value ) ) );
		}

		if ( ! is_string( $value ) || strlen( $value ) < 12 || 1 === preg_match( '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}Z?$/', $value ) ) {
			return array();
		}

		return array( $value );
	}

	/**
	 * Every key of the document, at any depth.
	 *
	 * @param array<int|string,mixed> $data Data.
	 * @return list<string>
	 */
	private static function keys_in( array $data ): array {
		$keys = array();

		foreach ( $data as $key => $value ) {
			$keys[] = (string) $key;

			if ( is_array( $value ) ) {
				array_push( $keys, ...self::keys_in( $value ) );
			}
		}

		return $keys;
	}

	/**
	 * Connect a tool, make a token and send a request that is kept for
	 * repeated calls, all as the manager; the tokens that only they know.
	 *
	 * @return array<string,string> Values by what they are.
	 */
	private function plant_logins(): array {
		$login  = $this->device_login( $this->manager );
		$client = $this->data(
			$this->api(
				'POST',
				'/oauth/register',
				array(),
				array(
					'client_name'   => 'Planted client',
					'redirect_uris' => array( 'https://planted-client.example/callback' ),
				)
			)
		);
		( new OAuthCodesTable() )->insert(
			hash( 'sha256', 'planted-authorization-code' ),
			array(
				'kind'           => 'authorization',
				'client_id'      => $client['client_id'],
				'user_id'        => $this->manager,
				'scopes'         => 'read manage',
				'granted_scopes' => 'read manage',
				'status'         => 'pending',
				'redirect_uri'   => 'https://planted-client.example/callback',
				'code_challenge' => 'planted-code-challenge',
				'request_ip'     => '203.0.113.77',
				'created_at'     => gmdate( 'Y-m-d H:i:s' ),
				'expires_at'     => gmdate( 'Y-m-d H:i:s', time() + 600 ),
			)
		);

		$this->login_with_application_password( $this->manager );
		$token = $this->data(
			$this->api(
				'POST',
				'/tokens',
				array(),
				array(
					'name'   => 'Planted token name',
					'scopes' => array( 'read' ),
				)
			)
		)['token'];
		$this->assertSame( 200, $this->api( 'PATCH', '/settings', array(), array( 'keep_activity' => '1_year' ), array( 'Idempotency-Key' => 'planted-idempotency-key' ) )->get_status() );

		return array(
			'access token'          => $login['access_token'],
			'refresh token'         => $login['refresh_token'],
			'personal access token' => $token,
			'authorization code'    => 'planted-authorization-code',
			'idempotency key'       => 'planted-idempotency-key',
		);
	}

	/**
	 * Connect UnSpar and DeepL, each with a secret sealed as they are
	 * stored, and give IndexNow a key and a queue.
	 *
	 * @return array<string,string> Values by what they are.
	 */
	private function plant_services(): array {
		$box = new SecretBox();

		update_option(
			Connection::OPTION,
			array(
				'connection' => array(
					'kind'          => 'oauth',
					'access_token'  => $box->seal( 'planted-unspar-access-token' ),
					'refresh_token' => $box->seal( 'planted-unspar-refresh-token' ),
					'approved_by'   => $this->manager,
				),
				'client'     => array( 'client_id' => 'planted-unspar-client' ),
				'facts'      => array( 'team' => array( 'name' => 'Planted UnSpar team' ) ),
			),
			false
		);
		set_transient( PendingResume::PREFIX . 'planted-state', array( 'verifier' => $box->seal( 'planted-unspar-verifier' ) ), 600 );
		( new Account() )->save_key( 'planted-deepl-key:fx', $this->manager, null, null );

		$indexnow        = IndexNowState::get();
		$indexnow['key'] = 'planted0indexnow0key0000000000ff';
		IndexNowState::save( $indexnow );
		update_option( IndexNowQueue::OPTION, array( 'planted' => 'planted-indexnow-queue' ), false );

		return array(
			'UnSpar access token'  => 'planted-unspar-access-token',
			'UnSpar refresh token' => 'planted-unspar-refresh-token',
			'UnSpar verifier'      => 'planted-unspar-verifier',
			'DeepL key'            => 'planted-deepl-key:fx',
		);
	}

	public function test_no_secret_and_no_person_is_in_it(): void {
		global $wpdb;

		$this->build_site();
		$secret = $this->plant_logins() + $this->plant_services();
		wp_update_post(
			array(
				'ID'            => $this->ids['about'],
				'post_password' => 'planted-password',
			)
		);

		// Everything those places hold, in clear, sealed or as a hash.
		$stored = array(
			'people' => $wpdb->get_results( $wpdb->prepare( 'SELECT user_login, user_email, display_name, user_pass FROM %i WHERE ID = %d', $wpdb->users, $this->manager ), ARRAY_A ),
		);

		foreach ( self::TABLES as $table ) {
			$stored[ $table ] = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $wpdb->prefix . 'sitechorus_' . $table ), ARRAY_A );
			$this->assertNotEmpty( $stored[ $table ], $table );
		}

		foreach ( array( Connection::OPTION, '_transient_' . PendingResume::PREFIX . 'planted-state', Account::OPTION, IndexNowState::OPTION, IndexNowQueue::OPTION ) as $option ) {
			$stored[ $option ] = get_option( $option );
			$this->assertNotEmpty( self::texts_in( $stored[ $option ] ), $option );
		}

		$everything = (string) wp_json_encode( $stored, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		foreach ( array( 'planted-address@example.org', 'Planted Name', 'Planted client', 'Planted token name', 'planted-code-challenge', '203.0.113.77', 'planted0indexnow0key0000000000ff', 'planted-indexnow-queue', 'Planted UnSpar team' ) as $planted ) {
			$this->assertStringContainsString( $planted, $everything, 'The test plants what it looks for.' );
		}

		// Asked for by the person whose data is everywhere, with their own token.
		$response = $this->bearer( $secret['access token'], 'GET', '/export' );
		$this->assertSame( 200, $response->get_status() );
		$json = (string) wp_json_encode( $response->get_data(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$this->assertStringContainsString( '"indexnow":true', $json, 'Whether IndexNow is on is a setting.' );

		foreach ( $secret as $what => $value ) {
			$this->assertStringNotContainsString( $value, $json, $what );
			$this->assertStringNotContainsString( hash( 'sha256', $value ), $json, "{$what}, as a hash" );
		}

		foreach ( array_unique( self::texts_in( $stored ) ) as $value ) {
			$this->assertStringNotContainsString( $value, $json );
		}

		foreach ( array( 'planted', 'sb1:', 'deepl_key', '54321', '203.0.113.' ) as $trace ) {
			$this->assertStringNotContainsStringIgnoringCase( $trace, $json );
		}

		$document = json_decode( $json, true );
		$this->assertIsArray( $document );
		$keys = array_unique( self::keys_in( $document ) );
		$this->assertContains( 'origin', $keys );
		$this->assertSame( array(), array_values( array_intersect( self::PERSON_FIELDS, $keys ) ) );
		$this->assertNotContains( 'sources', $keys );
		$this->assertNotContains( 'auto_translate_new', $keys );
	}
}
