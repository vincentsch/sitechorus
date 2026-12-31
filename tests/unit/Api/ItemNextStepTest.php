<?php
/**
 * The next steps of failed run items: a concrete step for each failure,
 * with a link where a person can act on it, and never "later".
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Api;

use SiteChorus\Api\NextStep;
use SiteChorus\Sources\SourceFailure;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

final class ItemNextStepTest extends TestCase {

	private const SETTINGS = 'https://example.test/wp-admin/admin.php?page=sitechorus-settings&tab=sources';
	private const COMPARE  = 'https://example.test/wp-admin/admin.php?page=sitechorus-compare&kind=post&id=41&edition=de';

	/**
	 * The context of an item of a run with WordPress AI.
	 *
	 * @param string|null $compare Side by side, when the translation exists.
	 * @return array<string,scalar|null>
	 */
	private static function context( ?string $compare = null ): array {
		return array(
			'site'         => 'https://example.test',
			'kind'         => 'post',
			'id'           => 41,
			'edition'      => 'de',
			'source_name'  => 'WordPress AI',
			'settings_url' => self::SETTINGS,
			'compare_url'  => $compare,
		);
	}

	/**
	 * Each per-item failure with its details, the step's sentence, its link
	 * (label and address) or null, and whether next to Retry it is left out.
	 *
	 * @return array<string,array{0:string,1:array<string,mixed>,2:string|null,3:string,4:array{label:string,url:string}|null,5:bool}>
	 */
	public static function failures(): array {
		return array(
			'rate limited'                   => array( 'sitechorus_rate_limited', array(), null, 'Wait a few minutes before you retry; the provider limits how many requests it takes.', null, false ),
			'refused'                        => array(
				'sitechorus_source_failed',
				array( 'reason' => SourceFailure::REASON_REFUSED ),
				null,
				'Check the settings of WordPress AI before you retry.',
				array(
					'label' => 'Open WordPress AI settings',
					'url'   => self::SETTINGS,
				),
				false,
			),
			'no answer'                      => array( 'sitechorus_source_failed', array( 'reason' => SourceFailure::REASON_NO_ANSWER ), null, 'Retry the failed items.', null, true ),
			// A used-up plan: the source's card shows the plan's use.
			'plan used up'                   => array(
				'sitechorus_source_failed',
				array(
					'reason' => SourceFailure::REASON_QUOTA_EXCEEDED,
					'status' => 456,
				),
				null,
				'Retry the failed items when your plan has characters again, or change your plan in your DeepL account.',
				array(
					'label' => 'Open Translation sources',
					'url'   => self::SETTINGS,
				),
				false,
			),
			// A request too large for the provider's server: never "check the settings" or "connect again".
			'too large'                      => array(
				'sitechorus_source_failed',
				array(
					'reason' => SourceFailure::REASON_TOO_LARGE,
					'status' => 413,
				),
				null,
				'Retry the failed items.',
				null,
				true,
			),
			'failed without a reason'        => array( 'sitechorus_source_failed', array(), null, 'Retry the failed items.', null, true ),
			'unusable answer'                => array( 'sitechorus_invalid_answer', array(), null, 'Retry the failed items; parts already applied are not sent again.', null, true ),
			'unusable answer, translation'   => array(
				'sitechorus_invalid_answer',
				array(),
				self::COMPARE,
				'Retry the failed items, or translate the missing parts by hand side by side.',
				array(
					'label' => 'Open side by side',
					'url'   => self::COMPARE,
				),
				false,
			),
			'parts not applied'              => array( 'sitechorus_parts_not_applied', array( 'parts' => 2 ), null, 'Retry the failed items; kept texts are applied without translating them again.', null, true ),
			'parts not applied, translation' => array(
				'sitechorus_parts_not_applied',
				array( 'parts' => 2 ),
				self::COMPARE,
				'Retry the failed items, or translate the missing parts by hand side by side.',
				array(
					'label' => 'Open side by side',
					'url'   => self::COMPARE,
				),
				false,
			),
			'interrupted'                    => array( 'sitechorus_run_interrupted', array(), null, 'Retry the failed items as a new run.', null, true ),
			// A source's text refused unread for its size: a retry asks the source again.
			'answer too long'                => array( 'sitechorus_text_too_long', array( 'reason' => 'answer_size' ), null, 'Retry the failed items to ask for that part again, or translate it by hand.', null, false ),
			'answer too long, translation'   => array(
				'sitechorus_text_too_long',
				array( 'reason' => 'answer_size' ),
				self::COMPARE,
				'Retry the failed items to ask for that part again, or translate it by hand.',
				array(
					'label' => 'Edit by hand',
					'url'   => self::COMPARE,
				),
				false,
			),
			// A text longer than its part allows comes back as long from a retry: a person shortens it.
			'part limit'                     => array( 'sitechorus_text_too_long', array( 'parts' => array( 'slug' ) ), null, 'Shorten the text to the part\'s max_length, a media or site text to 1,000 characters, or a theme or plugin text to 5,000.', null, false ),
			'part limit, translation'        => array( 'sitechorus_text_too_long', array( 'parts' => array( 'slug' ) ), self::COMPARE, 'Shorten the text to the part\'s max_length, a media or site text to 1,000 characters, or a theme or plugin text to 5,000.', null, false ),
			'original not published'         => array( 'sitechorus_original_not_public', array( 'reason' => 'not_published' ), self::COMPARE, 'Publish the original first, then update the translation.', null, false ),
			'original has a password'        => array( 'sitechorus_original_not_public', array( 'reason' => 'password' ), self::COMPARE, 'Give the translation the original\'s password, then update it again.', null, false ),
			'original not public, no reason' => array( 'sitechorus_original_not_public', array(), null, 'Publish the original, or give the translation the original\'s password, then update the translation again.', null, false ),
		);
	}

	/**
	 * Each failure maps to its step.
	 *
	 * @dataProvider failures
	 *
	 * @param string                                   $code    Code.
	 * @param array<string,mixed>                      $details Details.
	 * @param string|null                              $compare Side by side.
	 * @param string                                   $text    Expected sentence.
	 * @param array{label:string,url:string}|null      $link    Expected link.
	 * @param bool                                     $left    Whether it is left out next to Retry.
	 */
	public function test_each_failure_has_a_concrete_next_step( string $code, array $details, ?string $compare, string $text, ?array $link, bool $left ): void {
		$step = NextStep::for_item( $code, $details, self::context( $compare ) );

		$this->assertSame( $text, $step['text'] );
		$this->assertSame( $link, $step['link'] ?? null );
		$this->assertSame( NextStep::DOCS . $code, $step['docs'] );
		$this->assertStringNotContainsStringIgnoringCase( 'later', $step['text'] );
		$this->assertSame( $left, NextStep::only_retries( $code, $step ) );
	}

	public function test_a_refusal_without_a_known_source_still_points_to_translation_sources(): void {
		$step = NextStep::for_item( 'sitechorus_source_failed', array( 'reason' => 'refused' ), array( 'settings_url' => self::SETTINGS ) );

		$this->assertSame( 'Check the source under Translation sources before you retry.', $step['text'] );
		$this->assertSame(
			array(
				'label' => 'Open Translation sources',
				'url'   => self::SETTINGS,
			),
			$step['link']
		);
	}

	public function test_other_codes_keep_the_catalogue_step_and_are_shown_next_to_retry(): void {
		$step = NextStep::for_item( 'sitechorus_baseline_unknown', array(), self::context() );

		$this->assertSame( NextStep::for_code( 'sitechorus_baseline_unknown', self::context() ), $step );
		$this->assertFalse( NextStep::only_retries( 'sitechorus_baseline_unknown', $step ) );
	}

	public function test_the_catalogue_never_says_retry_later_for_run_items(): void {
		foreach ( array( 'sitechorus_rate_limited', 'sitechorus_source_failed', 'sitechorus_invalid_answer', 'sitechorus_parts_not_applied', 'sitechorus_run_interrupted' ) as $code ) {
			$this->assertStringNotContainsString( 'later', NextStep::for_code( $code, array() )['text'], $code );
		}
	}
}
