<?php
/**
 * Base class for tests of the UnSpar source.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Admin\UnSparCallbackScreen;
use SiteChorus\Sources\UnSpar\Connection;

/**
 * An HTTPS site (its options and the request) with an administrator
 * (Lena Hartmann) logged in, and the
 * fake UnSpar answering on `https://app.unspar.com`. After every test,
 * every answer the fake's API gave is checked against UnSpar's pinned
 * OpenAPI document, so the fake keeps behaving like UnSpar.
 */
abstract class UnSparTestCase extends ApiTestCase {

	protected FakeUnSpar $unspar;

	protected int $admin;

	public function set_up(): void {
		parent::set_up();

		update_option( 'home', 'https://example.org' );
		update_option( 'siteurl', 'https://example.org' );
		$_SERVER['HTTPS'] = 'on';
		delete_option( Connection::OPTION );

		$this->admin = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'display_name' => 'Lena Hartmann',
			)
		);
		$this->login_with_application_password( $this->admin );

		$this->unspar = new FakeUnSpar();
		$this->unspar->install();
		HttpRecorder::reset();
	}

	public function tear_down(): void {
		$problems = array();

		foreach ( $this->unspar->api_answers as $answer ) {
			$problems = array_merge( $problems, UnSparContract::problems( $answer['method'], $answer['path'], $answer['status'], $answer['body'] ) );
		}

		$this->unspar->uninstall();
		unset( $_GET['code'], $_GET['state'], $_GET['iss'], $_GET['error'], $_SERVER['HTTPS'] );

		parent::tear_down();

		$this->assertSame( array(), $problems, 'Every answer of the fake UnSpar matches UnSpar\'s OpenAPI document.' );
	}

	/**
	 * Browse the site over plain http, with its addresses on http too.
	 */
	protected function use_http(): void {
		unset( $_SERVER['HTTPS'] );
		update_option( 'home', 'http://example.org' );
		update_option( 'siteurl', 'http://example.org' );
	}

	/**
	 * Start connecting from the card: UnSpar's authorization address.
	 *
	 * @param array<string,mixed> $back Where to come back to.
	 * @return string
	 */
	protected function start( array $back = array( 'screen' => 'settings' ) ): string {
		$started = $this->data( $this->api( 'POST', '/sources/unspar/connect', array(), array( 'return' => $back ) ) );

		$this->assertIsString( $started['authorization_url'] );

		return $started['authorization_url'];
	}

	/**
	 * Come back to the callback screen with UnSpar's parameters.
	 *
	 * @param array<string,string> $params `code`, `state`, `iss`, `error`.
	 * @return array<string,mixed> The outcome.
	 */
	protected function come_back( array $params ): array {
		unset( $_GET['code'], $_GET['state'], $_GET['iss'], $_GET['error'] );

		foreach ( $params as $name => $value ) {
			$_GET[ $name ] = $value;
		}

		UnSparCallbackScreen::handle();

		return (array) UnSparCallbackScreen::outcome();
	}

	/**
	 * Connect by OAuth all the way: start, approve in UnSpar, come back.
	 *
	 * @return array<string,mixed> The outcome.
	 */
	protected function connect_by_oauth(): array {
		$outcome = $this->come_back( $this->unspar->approve( $this->start() ) );

		$this->assertSame( 'connected', $outcome['outcome'], (string) ( $outcome['message'] ?? '' ) );

		return $outcome;
	}

	/**
	 * UnSpar as `GET /sources/unspar` describes it.
	 *
	 * @return array<string,mixed>
	 */
	protected function unspar_item(): array {
		return $this->data( $this->api( 'GET', '/sources/unspar' ) );
	}

	/**
	 * The stored connection, read past the cache.
	 *
	 * @return array<string,mixed>|null
	 */
	protected function stored(): ?array {
		return ( new Connection() )->connection( true );
	}

	/**
	 * Every token and key the fake UnSpar has handed out or accepts.
	 *
	 * @return list<string>
	 */
	protected function secrets(): array {
		return array_values( array_map( 'strval', array_merge( array_keys( $this->unspar->state['access'] ), array_keys( $this->unspar->state['refresh'] ), array_keys( $this->unspar->state['keys'] ) ) ) );
	}

	/**
	 * Messages of the activity log, newest first.
	 *
	 * @return list<array{action:string,message:string,details:string}>
	 */
	protected function activity(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Test lookup.
		$rows = $wpdb->get_results( "SELECT action, message, details FROM {$wpdb->prefix}sitechorus_activity ORDER BY id DESC", ARRAY_A );

		return array_map(
			static fn ( array $row ): array => array(
				'action'  => (string) $row['action'],
				'message' => (string) $row['message'],
				'details' => (string) $row['details'],
			),
			is_array( $rows ) ? $rows : array()
		);
	}
}
