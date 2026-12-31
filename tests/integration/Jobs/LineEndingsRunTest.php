<?php
/**
 * Runs on posts saved with Windows line endings.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Tests\Support\UnSparRunsTestCase;

/**
 * The classic editor saves "\r\n"; models answer with "\n". A run writes
 * the answer in the original's line endings, so each paragraph is there
 * once and the translation is up to date at once.
 */
final class LineEndingsRunTest extends UnSparRunsTestCase {

	public function test_an_unspar_run_on_a_windows_post_is_up_to_date_with_each_paragraph_once(): void {
		$post = $this->format_post( 'classic-crlf-post.html', 'Our allotment' );
		$run  = $this->start_unspar( array( $post ), array( 'de' ), array( 'status' => 'publish' ) );
		$job  = $this->work_unspar( $run['job'] );

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assert_translated_once( (int) $job['items'][0]['translation'], '[German] ', $post );
	}

	public function test_a_wordpress_ai_run_on_a_windows_post_is_up_to_date_with_each_paragraph_once(): void {
		$post = $this->format_post( 'classic-crlf-post.html', 'Our allotment' );
		$job  = $this->work( $this->start_ai( array( $post ), array( 'de' ), array( 'status' => 'publish' ) ) );

		$this->assertSame( 'done', $job['status'], (string) wp_json_encode( $job['items'] ) );
		$this->assert_translated_once( (int) $job['items'][0]['translation'], 'DE ', $post );
	}

	/**
	 * The translation holds each paragraph once, in "\r\n", and is up to date.
	 *
	 * @param int    $translation Translation.
	 * @param string $prefix      What the fake puts before each part.
	 * @param int    $source      Original.
	 */
	private function assert_translated_once( int $translation, string $prefix, int $source ): void {
		$content = (string) get_post_field( 'post_content', $translation );

		foreach ( array( 'Our allotment opened in spring', 'Everyone is welcome on Saturdays.', 'Come by the shed at nine.', 'Bring gloves if you have them.' ) as $paragraph ) {
			$this->assertSame( 1, substr_count( $content, $paragraph ), $paragraph );
		}

		$this->assertStringContainsString( $prefix . 'Our allotment opened', $content );
		$this->assertSame( 0, preg_match( '/(?<!\r)\n/', $content ), 'The translation keeps the original\'s line endings.' );
		$this->assertSame( 'up_to_date', $this->sync_report( $source )['status'] );
	}
}
