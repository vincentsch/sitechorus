<?php
/**
 * Why WordPress AI is not ready when WordPress has no AI client.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sources;

use PHPUnit\Framework\TestCase;
use SiteChorus\Sources\WordPressAiSource;
use SiteChorus\Tests\Support\FakeAiClient;

final class WordPressAiReadinessTest extends TestCase {

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	public function test_only_a_wordpress_before_7_is_told_to_update_and_a_later_one_without_the_ai_client_cannot_run_it(): void {
		$client            = new FakeAiClient();
		$client->available = false;

		foreach ( array( '6.9.11', '6.8', '7.0-beta2' ) as $version ) {
			$client->version = $version;
			$ready           = ( new WordPressAiSource( $client ) )->is_ready();

			$this->assertFalse( $ready->ready, $version );
			$this->assertSame( 'needs_wordpress_7', $ready->reason, $version );
			$this->assertSame( 'Update WordPress to version 7.0 or later to use WordPress AI.', $ready->next_step, $version );
		}

		// On 7.0 and later the functions are missing for another reason, so an update would not help.
		foreach ( array( '7.0', '7.1.4', '7.2' ) as $version ) {
			$client->version = $version;
			$ready           = ( new WordPressAiSource( $client ) )->is_ready();

			$this->assertFalse( $ready->ready, $version );
			$this->assertSame( 'ai_unavailable', $ready->reason, $version );
			$this->assertSame( 'WordPress AI is not available on this site.', $ready->next_step, $version );
			$this->assertStringNotContainsString( 'Update WordPress', $ready->next_step, $version );
		}

		$this->assertSame( array( 'needs_wordpress_7', 'ai_unavailable' ), WordPressAiSource::CANNOT_RUN );
	}
}
