<?php
/**
 * Which address DeepL calls go to: DeepL's own `https` hosts, or an
 * override that never sends the key in clear text over a network.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sources;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sources\DeepL\Client;

final class DeepLAddressTest extends TestCase {

	private const FREE_KEY = 'a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b3f9a:fx';

	private const PAID_KEY = 'a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b3f9a';

	public function test_without_an_override_the_key_decides_the_host(): void {
		$this->assertSame( Client::FREE_URL, Client::base_with( self::FREE_KEY, null ) );
		$this->assertSame( Client::PAID_URL, Client::base_with( self::PAID_KEY, null ) );
	}

	protected function tearDown(): void {
		sitechorus_fake_reset();

		parent::tearDown();
	}

	public function test_http_is_used_only_on_this_computer(): void {
		$this->assertSame( 'http://127.0.0.1:8123/fake-deepl', Client::base_with( self::FREE_KEY, 'http://127.0.0.1:8123/fake-deepl' ) );
		$this->assertSame( 'http://localhost/fake-deepl', Client::base_with( self::PAID_KEY, 'http://localhost/fake-deepl/' ) );
		$this->assertSame( 'http://[::1]:8080', Client::base_with( self::FREE_KEY, 'http://[::1]:8080' ) );
		$this->assertSame( 'http://[::1]/fake-deepl', Client::base_with( self::PAID_KEY, 'http://[::1]/fake-deepl' ) );
		$this->assertSame( 'HTTP://LOCALHOST:9000/fake', Client::base_with( self::FREE_KEY, 'HTTP://LOCALHOST:9000/fake' ) );
		$this->assertSame( 'HTTP://127.0.0.1', Client::base_with( self::FREE_KEY, 'HTTP://127.0.0.1' ), 'The scheme and the host are read without regard to case.' );
		$this->assertSame( 'Http://127.0.0.1:8123/fake-deepl', Client::base_with( self::PAID_KEY, 'Http://127.0.0.1:8123/fake-deepl/' ) );
	}

	public function test_an_override_that_could_send_the_key_in_clear_text_falls_back_to_deepl(): void {
		foreach ( array( 'http://deepl.example.com', 'http://192.168.1.20/fake-deepl', 'http://localhost.example.com', 'http://127.0.0.1.example.com', 'ftp://127.0.0.1/fake-deepl', 'ftp://deepl.example.com', 'deepl.example.com', '', 'https://', 42 ) as $override ) {
			$this->assertSame( Client::FREE_URL, Client::base_with( self::FREE_KEY, $override ), (string) wp_json_encode( $override ) );
			$this->assertSame( Client::PAID_URL, Client::base_with( self::PAID_KEY, $override ), (string) wp_json_encode( $override ) );
		}
	}

	public function test_an_address_that_only_starts_like_this_computer_falls_back_to_deepl(): void {
		// Before an `@` stand a user and a password: the host is the one after it.
		foreach ( array( 'http://127.0.0.1@evil.example', 'http://localhost@evil.example', 'http://127.0.0.1:80@evil.example', 'http://127.0.0.1:8123@evil.example/fake-deepl', 'http://user:pass@evil.example', 'http://[::1]@evil.example', 'HTTP://LOCALHOST@EVIL.EXAMPLE', 'http://127.0.0.1\\@evil.example' ) as $override ) {
			$this->assertSame( Client::FREE_URL, Client::base_with( self::FREE_KEY, $override ), $override );
			$this->assertSame( Client::PAID_URL, Client::base_with( self::PAID_KEY, $override ), $override );
		}

		$this->assertSame( 'http://user@127.0.0.1:8123', Client::base_with( self::FREE_KEY, 'http://user@127.0.0.1:8123' ), 'A user in front of this computer still calls this computer.' );
	}

	public function test_a_redirect_is_never_followed_so_the_key_goes_nowhere_else(): void {
		$calls = array();
		add_filter(
			'pre_http_request',
			static function ( $preempt, $args, $url ) use ( &$calls ) {
				$calls[] = array(
					'url'  => $url,
					'args' => $args,
				);

				// An address that moved, as a proxy or a tampered answer might say, to a host without HTTPS.
				return array(
					'headers'  => array( 'Location' => 'http://evil.example/v2/usage' ),
					'body'     => '',
					'response' => array(
						'code'    => 302,
						'message' => 'Found',
					),
				);
			},
			10,
			3
		);

		$answer = ( new Client() )->request( self::FREE_KEY, 'GET', '/v2/usage' );

		$this->assertSame( 0, $calls[0]['args']['redirection'] ?? null );
		$this->assertSame( array( Client::FREE_URL . '/v2/usage' ), array_column( $calls, 'url' ), 'Only DeepL was called.' );
		$this->assertSame( 302, $answer['status'] );
		$this->assertNull( $answer['data'] );
	}

	public function test_any_https_address_is_used(): void {
		$this->assertSame( 'https://proxy.example.com', Client::base_with( self::PAID_KEY, 'https://proxy.example.com/' ) );
		$this->assertSame( 'https://proxy.example.com/deepl', Client::base_with( self::FREE_KEY, 'https://proxy.example.com/deepl' ) );
	}
}
