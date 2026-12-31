<?php
/**
 * Base class for tests that run the SiteChorus abilities.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use stdClass;
use WP_Error;

/**
 * Runs abilities through `WP_Ability::execute()`, where WordPress checks
 * the input and the output against the ability's schemas, on top of the
 * runs fixture: posts in each format, a German edition, an administrator,
 * and WordPress AI backed by the fake AI client.
 */
abstract class AbilitiesTestCase extends JobsTestCase {

	/**
	 * Run an ability as the current user.
	 *
	 * @param string $name  Ability name.
	 * @param mixed  $input Input.
	 * @return mixed The answer, or a WP_Error.
	 */
	protected function run_ability( string $name, mixed $input = null ): mixed {
		$ability = wp_get_ability( $name );
		$this->assertNotNull( $ability, "{$name} is registered." );

		return $ability->execute( $input );
	}

	/**
	 * Run an ability that must succeed.
	 *
	 * @param string $name  Ability name.
	 * @param mixed  $input Input.
	 * @return array<string,mixed> The answer as arrays.
	 */
	protected function answer( string $name, mixed $input = null ): array {
		$result = $this->run_ability( $name, $input );
		$this->assertNotWpError( $result );
		$this->assertInstanceOf( stdClass::class, $result, "{$name} answers an object." );

		return json_decode( (string) wp_json_encode( $result ), true );
	}

	/**
	 * Check a refusal: the catalogue code, its status, a request ID and the
	 * next step, whose text ends the message.
	 *
	 * @param mixed  $result What the ability answered.
	 * @param string $code   Error code.
	 * @param int    $status HTTP status.
	 * @return array<string,mixed> The error data, details as arrays.
	 */
	protected function assert_refused( mixed $result, string $code, int $status ): array {
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $code, $result->get_error_code(), $result->get_error_message() );

		$data = $result->get_error_data();
		$this->assertIsArray( $data );
		$this->assertSame( $status, $data['status'] );
		$this->assertMatchesRegularExpression( '/^[0-9A-HJKMNP-TV-Z]{26}$/', $data['request_id'] );
		$this->assertInstanceOf( stdClass::class, $data['details'] );
		$this->assertIsString( $data['next_step']['text'] );
		$this->assertStringEndsWith( ' ' . $data['next_step']['text'], $result->get_error_message() );
		$this->assertStringStartsWith( 'https://', $data['next_step']['docs'] );

		return json_decode( (string) wp_json_encode( $data ), true );
	}

	/**
	 * Activity of a user, newest first.
	 *
	 * @param int $user_id User.
	 * @return list<array<string,mixed>>
	 */
	protected function activity_of( int $user_id ): array {
		return array_values(
			array_filter(
				( new \SiteChorus\Storage\ActivityLog() )->recent( \SiteChorus\Security\Actor::system(), 200 ),
				static fn ( array $entry ): bool => $entry['user_id'] === $user_id
			)
		);
	}
}
