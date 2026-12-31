<?php
/**
 * How often SiteChorus asks DeepL for the plan's use: at most once a
 * minute per site for estimates, also when DeepL does not answer, and
 * always when a key is saved or tested. And the card's word about a
 * missing monthly cap.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sources;

use SiteChorus\Admin\SettingsScreen;
use SiteChorus\Tests\Support\DeepLTestCase;
use SiteChorus\Tests\Support\FakeDeepL;

final class DeepLUsageChecksTest extends DeepLTestCase {

	/**
	 * How often DeepL was asked for the plan's use.
	 *
	 * @return int
	 */
	private function usage_calls(): int {
		return count( $this->deepl->requests_to( '#^/v2/usage$#' ) );
	}

	/**
	 * Save the fake's Free key over the API.
	 */
	private function save(): void {
		$response = $this->api( 'PATCH', '/sources/deepl', array(), array( 'api_key' => FakeDeepL::FREE_KEY ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
	}

	public function test_estimates_ask_for_the_plans_use_at_most_once_a_minute_and_saving_or_testing_always_asks(): void {
		$this->save();
		$this->assertSame( 1, $this->usage_calls(), 'Saving a key asks at once.' );

		$post = $this->format_post( 'blocks-post.html' );
		$body = self::deepl_body( array( $post ) );

		// Right after saving, an estimate uses the answer the key's check got.
		$this->assertSame( 480000, $this->estimate( $body )['estimate']['allowance']['left'] );
		$this->assertSame( 1, $this->usage_calls() );

		// Two estimates a minute later ask once.
		$this->let_a_minute_pass();
		$this->deepl->set_usage( FakeDeepL::FREE_KEY, 30000, 500000 );
		$this->assertSame( 470000, $this->estimate( $body )['estimate']['allowance']['left'] );
		$this->assertSame( 470000, $this->data( $this->api( 'POST', '/jobs/estimate', array(), $body ) )['allowance']['left'] );
		$this->assertSame( 2, $this->usage_calls() );

		// A third after the minute asks again.
		$this->let_a_minute_pass();
		$this->estimate( $body );
		$this->assertSame( 3, $this->usage_calls() );

		// Within the minute, the card's Test and saving a key still ask.
		$this->assertTrue( $this->data( $this->api( 'POST', '/sources/deepl/test' ) )['ok'] );
		$this->assertSame( 4, $this->usage_calls() );
		$this->save();
		$this->assertSame( 5, $this->usage_calls() );
	}

	public function test_a_deepl_that_does_not_answer_is_asked_once_a_minute(): void {
		$this->save_key();
		$body = self::deepl_body( array( $this->format_post( 'blocks-post.html' ) ) );
		$this->deepl->fail( '#^/v2/usage$#', 'timeout', 10 );

		// The estimate goes on without what is left on the plan.
		$this->assertNull( $this->estimate( $body )['estimate']['allowance'] );
		$this->assertSame( 1, $this->usage_calls() );

		$this->assertNull( $this->estimate( $body )['estimate']['allowance'] );
		$this->assertSame( 202, $this->api( 'POST', '/jobs', array(), $body + array( 'confirm_estimate' => $this->estimate( $body )['estimate']['id'] ) )->get_status() );
		$this->assertSame( 1, $this->usage_calls(), 'The try that got no answer holds for a minute.' );

		$this->let_a_minute_pass();
		$this->estimate( $body );
		$this->assertSame( 2, $this->usage_calls() );
	}

	public function test_the_card_suggests_a_cap_while_none_is_set(): void {
		$this->assertStringNotContainsString( 'No monthly cap is set', $this->card(), 'Not without a key.' );

		$this->save_key();
		$card = $this->card();

		$this->assertStringContainsString( '<p data-sitechorus-deepl-cap>No monthly cap is set for DeepL. <a href="#sitechorus-source-deepl-cap">Set a cap<span class="screen-reader-text"> for DeepL</span></a></p>', $card );
		$this->assertStringContainsString( 'id="sitechorus-source-deepl-cap"', $card, 'The link leads to the card\'s Monthly cap field.' );

		$this->assertSame( 200, $this->api( 'PATCH', '/sources/deepl', array(), array( 'monthly_cap' => 100000 ) )->get_status() );
		$this->assertStringNotContainsString( 'No monthly cap is set', $this->card() );
		$this->assertStringNotContainsString( 'data-sitechorus-deepl-cap', $this->card() );
	}

	/**
	 * The DeepL card of the Translation sources tab, as an administrator sees it.
	 *
	 * @return string
	 */
	private function card(): string {
		wp_set_current_user( $this->admin() );
		$_GET = array(
			'page' => SettingsScreen::PAGE,
			'tab'  => 'sources',
		);
		ob_start();

		try {
			SettingsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		$this->assertSame( 1, preg_match( '#<section class="sc-card[^"]*sc-deepl".*?</section>#s', $html, $match ), 'The tab has the DeepL card.' );

		return $match[0];
	}
}
