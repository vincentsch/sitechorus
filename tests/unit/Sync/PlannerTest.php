<?php
/**
 * Planning updates.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Sync;

use PHPUnit\Framework\TestCase;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\PartState;
use SiteChorus\Sync\Plan;
use SiteChorus\Sync\Planner;
use SiteChorus\Sync\SegmentedPost;
use SiteChorus\Sync\SyncState;
use SiteChorus\Tests\Support\SegmentFixtures;
use SiteChorus\Tests\Support\SyncFixtures;

final class PlannerTest extends TestCase {

	protected function setUp(): void {
		sitechorus_fake_reset();
	}

	/**
	 * Actions by key.
	 *
	 * @param Plan $plan Plan.
	 * @return array<string,string>
	 */
	private static function actions( Plan $plan ): array {
		return array_column( $plan->parts, 'action', 'key' );
	}

	/**
	 * The blocks fixture edited in many ways at once: a changed paragraph, a
	 * removed table, the quote moved up before the list, a new paragraph
	 * after the heading, and a changed title.
	 *
	 * @return SegmentedPost
	 */
	private function edited_blocks(): SegmentedPost {
		$content = SegmentFixtures::read( 'blocks-post.html' );
		$content = str_replace( 'not at noon, and keep the leaves dry.', 'not at noon, and always keep the leaves dry.', $content );
		$table   = substr( $content, (int) strpos( $content, '<!-- wp:table -->' ), (int) strpos( $content, '<!-- /wp:table -->' ) + strlen( "<!-- /wp:table -->\n\n" ) - (int) strpos( $content, '<!-- wp:table -->' ) );
		$content = str_replace( $table, '', $content );
		$start   = (int) strpos( $content, '<!-- wp:quote -->' );
		$quote   = substr( $content, $start, (int) strpos( $content, '<!-- /wp:quote -->' ) + strlen( "<!-- /wp:quote -->\n\n" ) - $start );
		$content = str_replace( $quote, '', $content );
		$content = str_replace( '<!-- wp:list -->', $quote . '<!-- wp:list -->', $content );
		$content = str_replace( "<!-- /wp:heading -->\n\n", "<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>Good soil comes first.</p>\n<!-- /wp:paragraph -->\n\n", $content );

		return SyncFixtures::fixture( 'blocks-post.html', 'Watering tomatoes well', $content );
	}

	public function test_an_update_translates_only_what_changed_moves_inserts_and_removes(): void {
		$source   = SyncFixtures::fixture( 'blocks-post.html' );
		$target   = SyncFixtures::german( $source );
		$baseline = SyncFixtures::baseline( $source, $target );
		$edited   = $this->edited_blocks();

		$plan    = ( new Planner() )->plan( SyncFixtures::state( $edited, $target, $baseline ), SyncFixtures::record(), '2026-11-07 10:00:00' );
		$actions = self::actions( $plan );

		$this->assertSame( Plan::RETRANSLATE, $actions['title'] );
		$this->assertSame( Plan::INSERT, $actions['blocks/1/p'] );
		$this->assertSame( Plan::RETRANSLATE, $actions['blocks/2/p'] );
		$this->assertSame( Plan::MOVE, $actions['blocks/3/blockquote'] );
		$this->assertSame( Plan::REMOVE, $actions['blocks/3/td/0'] );
		$this->assertSame( Plan::KEEP, $actions['blocks/0/h2'] );
		$this->assertSame( array( 'blocks/1/p', 'title', 'blocks/2/p' ), $plan->translate );
		$this->assertFalse( $plan->left_outdated );

		$result = SyncFixtures::apply( $plan, $edited, $target );

		$this->assertSame( 'NEW Watering tomatoes well', $result['title'] );
		$this->assertStringNotContainsString( 'wp:table', $result['content'], 'The removed table is gone.' );
		$this->assertStringContainsString( "<!-- /wp:heading -->\n\n<!-- wp:paragraph -->\n<p>NEW Good soil comes first.</p>", $result['content'], 'The new paragraph follows the heading.' );
		$this->assertStringContainsString( '<p>NEW Water in the <a href="https://garden.example/morning" target="_blank" rel="noreferrer noopener">morning</a>, not at noon, and always keep the leaves dry.</p>', $result['content'] );
		$this->assertLessThan( strpos( $result['content'], '<!-- wp:list -->' ), strpos( $result['content'], '<!-- wp:quote -->' ), 'The quote moved before the list.' );
		$this->assertStringContainsString( '<p>DE Water the soil, not the plant.</p>', $result['content'], 'The moved quote keeps its translation.' );

		$after = SyncFixtures::fixture( 'blocks-post.html', $result['title'], $result['content'] );
		$this->assertSame( count( $edited->segments() ), count( $after->segments() ), 'Every part of the source has a counterpart again.' );
	}

	public function test_locked_parts_are_kept_or_reported_and_never_planned(): void {
		$source   = SyncFixtures::fixture( 'classic-page.html' );
		$target   = SyncFixtures::german( $source );
		$baseline = SyncFixtures::baseline( $source, $target );
		$edited   = SyncFixtures::rebuilt(
			$target,
			array(
				'html/text/0'     => 'Wir bauen Gemüse an.',
				'html/h3'         => 'Was wir anbauen',
				'html/blockquote' => 'Gärtnern macht glücklich.',
			)
		);
		$changed  = SyncFixtures::fixture(
			'classic-page.html',
			'Watering tomatoes',
			str_replace(
				array( 'Everyone is welcome on Saturdays.', "<blockquote>Gardening is a slow way to be happy.</blockquote>\n", 'Opening hours' ),
				array( 'Everyone is welcome on Sundays.', '', 'Hours' ),
				SegmentFixtures::read( 'classic-page.html' )
			)
		);

		$state   = SyncFixtures::state( $changed, $edited, $baseline );
		$plan    = ( new Planner() )->plan( $state, SyncFixtures::record(), '' );
		$actions = self::actions( $plan );

		$this->assertSame( Plan::CONFLICT, $actions['html/text/0'] );
		$this->assertSame( Plan::KEEP, $actions['html/h3'], 'Locked and unchanged: kept.' );
		$this->assertSame( Plan::CONFLICT, $actions['removed/html/blockquote'] );
		$this->assertSame( Plan::RETRANSLATE, $actions['html/td/0'] );
		$this->assertSame( array( 'html/td/0' ), $plan->translate );

		$result = SyncFixtures::apply( $plan, $changed, $edited );
		$this->assertStringContainsString( 'Wir bauen Gemüse an.', $result['content'] );
		$this->assertStringContainsString( 'Was wir anbauen', $result['content'] );
		$this->assertStringContainsString( '<blockquote>Gärtnern macht glücklich.</blockquote>', $result['content'] );
		$this->assertStringContainsString( '<td>NEW Hours</td>', $result['content'] );
	}

	public function test_a_take_authorizes_exactly_one_locked_part(): void {
		$source   = SyncFixtures::fixture( 'classic-page.html' );
		$target   = SyncFixtures::german( $source );
		$baseline = SyncFixtures::baseline( $source, $target );
		$edited   = SyncFixtures::rebuilt(
			$target,
			array(
				'html/text/0' => 'Wir bauen Gemüse an.',
				'html/h2'     => 'Über unseren Garten',
			)
		);
		$changed  = SyncFixtures::fixture( 'classic-page.html', 'Watering tomatoes', str_replace( array( 'Everyone is welcome on Saturdays.', 'About our allotment', 'Opening hours' ), array( 'Everyone is welcome on Sundays.', 'About the allotment', 'Hours' ), SegmentFixtures::read( 'classic-page.html' ) ) );

		$plan = ( new Planner() )->plan(
			SyncFixtures::state( $changed, $edited, $baseline ),
			SyncFixtures::record(),
			'',
			array(
				'only'       => array(),
				'structure'  => false,
				'authorized' => 'html/text/0',
			)
		);

		$this->assertSame( array( 'html/text/0' ), $plan->translate );
		$this->assertSame( Plan::RETRANSLATE, self::actions( $plan )['html/text/0'] );
		$this->assertSame( Plan::CONFLICT, self::actions( $plan )['html/h2'], 'The other decision stays open.' );
		$this->assertSame( Plan::KEEP, self::actions( $plan )['html/td/0'], 'Nothing else is planned.' );
		$this->assertSame( 'html/text/0', $plan->authorized );
	}

	public function test_a_translation_without_a_baseline_cannot_be_planned(): void {
		$source = SyncFixtures::fixture( 'markdown-post.md' );

		try {
			( new Planner() )->plan( SyncFixtures::state( $source, SyncFixtures::german( $source ), null ), SyncFixtures::record(), '' );
			$this->fail( 'A translation without a baseline was planned.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_baseline_unknown', $error->error_code );
			$this->assertSame( 'Check it side by side, then mark it as up to date. It then counts as up to date, and later runs update it when the original changes.', $error->details['next_step']['text'] );
		}
	}

	public function test_only_mark_as_outdated_plans_nothing(): void {
		$source  = SyncFixtures::fixture( 'markdown-post.md' );
		$target  = SyncFixtures::german( $source );
		$changed = SyncFixtures::fixture( 'markdown-post.md', 'Rye' );

		$plan = ( new Planner() )->plan( SyncFixtures::state( $changed, $target, SyncFixtures::baseline( $source, $target ) ), SyncFixtures::record(), '', array( 'rule' => 'flag_only' ) );

		$this->assertTrue( $plan->left_outdated );
		$this->assertTrue( $plan->is_empty() );
		$this->assertSame( array(), $plan->translate );
		$this->assertFalse( $plan->adapted );
	}

	public function test_an_adapted_version_plans_nothing_whatever_the_rule_and_the_run(): void {
		$source  = SyncFixtures::fixture( 'markdown-post.md' );
		$target  = SyncFixtures::german( $source );
		$changed = SyncFixtures::fixture( 'markdown-post.md', 'Rye' );
		$state   = SyncFixtures::state( $changed, $target, SyncFixtures::baseline( $source, $target ) );

		foreach ( array( array(), array( 'rule' => 'publish' ), array( 'rule' => 'draft' ), array( 'only' => array( 'title' ) ) ) as $options ) {
			$plan = ( new Planner() )->plan( $state, SyncFixtures::record(), '', $options + array( 'adapted' => true ) );

			$this->assertTrue( $plan->adapted );
			$this->assertTrue( $plan->left_outdated );
			$this->assertTrue( $plan->is_empty() );
			$this->assertSame( array(), $plan->translate );
			$this->assertTrue( Plan::from_array( $plan->to_array() )->adapted );
		}

		// A part a person asked for is planned: the caller leaves the option out.
		$this->assertNotSame( array(), ( new Planner() )->plan( $state, SyncFixtures::record(), '' )->translate );

		// Plans stored by earlier versions have no such field.
		$stored = $plan->to_array();
		unset( $stored['adapted'] );
		$this->assertFalse( Plan::from_array( $stored )->adapted );
	}

	public function test_markdown_inserts_moves_and_removals(): void {
		$source  = SyncFixtures::fixture( 'markdown-post.md', 'Rye' );
		$target  = SyncFixtures::german( $source );
		$content = str_replace(
			array( "1. Mix the flour, water and starter.\n2. Rest the dough for an hour.\n3. Shape it with wet hands.", "> Rye dough is sticky.\n> Do not add more flour.\n\n", "## What you need\n\n" ),
			array( "1. Mix the flour, water and starter.\n2. Shape it with wet hands.\n3. Rest the dough for an hour.", '', "## What you need\n\nA warm kitchen helps.\n\n" ),
			SegmentFixtures::read( 'markdown-post.md' )
		);
		$changed = SyncFixtures::fixture( 'markdown-post.md', 'Rye', $content );

		$plan   = ( new Planner() )->plan( SyncFixtures::state( $changed, $target, SyncFixtures::baseline( $source, $target ) ), SyncFixtures::record(), '' );
		$result = SyncFixtures::apply( $plan, $changed, $target );

		$this->assertStringContainsString( "## DE What you need\n\nNEW A warm kitchen helps.\n\n- DE 500 g rye flour", $result['content'] );
		$this->assertStringNotContainsString( 'Rye dough is sticky', $result['content'] );
		$this->assertStringContainsString( "1. DE Mix the flour, water and starter.\n2. DE Shape it with wet hands.\n3. DE Rest the dough for an hour.", $result['content'], 'The moved item keeps its translation, and the numbers follow the original.' );
	}

	public function test_a_changed_table_cell_is_translated_in_its_row(): void {
		$source  = SyncFixtures::fixture( 'markdown-post.md', 'Rye' );
		$target  = SyncFixtures::german( $source );
		$content = str_replace(
			array( "| Step | Time | Temperature |\n| --- | ---: | :---: |\n| Starter | 12 h | 24 °C |" ),
			array( "| Step | Time | Temperature |\n| --- | ---: | :---: |\n| Starter | 12 h | warm |" ),
			SegmentFixtures::read( 'markdown-post.md' )
		);
		$changed = SyncFixtures::fixture( 'markdown-post.md', 'Rye', $content );

		$plan = ( new Planner() )->plan( SyncFixtures::state( $changed, $target, SyncFixtures::baseline( $source, $target ) ), SyncFixtures::record(), '' );

		$this->assertSame( array( 'md/6/tr/1/td/2' ), $plan->translate );
		$this->assertStringContainsString( '| DE Starter | DE 12 h | NEW warm |', SyncFixtures::apply( $plan, $changed, $target )['content'] );
	}

	public function test_a_rebuilt_unit_never_drops_a_locked_part_whose_original_is_gone(): void {
		$source = SyncFixtures::fixture( 'markdown-post.md', 'Rye' );
		$target = SyncFixtures::german( $source );
		$edited = SyncFixtures::rebuilt( $target, array( 'md/6/tr/1/td/0' => 'Sauerteig' ) );
		$change = SyncFixtures::fixture( 'markdown-post.md', 'Rye', str_replace( '| Starter | 12 h | 24 °C |', '| 24 °C |', SegmentFixtures::read( 'markdown-post.md' ) ) );
		$state  = SyncFixtures::state( $change, $edited, SyncFixtures::baseline( $source, $target ) );

		$this->assertSame( array( 'removed/md/6/tr/1/td/0' ), array_column( $state->conflict_list(), 'key' ) );

		$plan    = ( new Planner() )->plan( $state, SyncFixtures::record(), '' );
		$actions = array_column( $plan->parts, null, 'key' );

		$this->assertSame( Plan::CONFLICT, $actions['removed/md/6/tr/1/td/0']['action'] );
		$this->assertFalse( $actions['md/6/tr/1/td/1']['placed'], 'The row is not rebuilt while it holds the locked part.' );
		$this->assertSame( array(), array_filter( $plan->operations, static fn ( array $operation ): bool => 'replace' === $operation['op'] ) );
		$this->assertStringContainsString( 'Sauerteig', SyncFixtures::apply( $plan, $change, $edited )['content'] );
	}

	/**
	 * The parts of a sync state by key, with their lock.
	 *
	 * @param SyncState $state State.
	 * @return array<string,string|null>
	 */
	private static function locks( SyncState $state ): array {
		$locks = array();

		foreach ( $state->parts as $part ) {
			$locks[ $part->key ] = $part->lock;
		}

		return $locks;
	}

	public function test_translating_again_plans_every_part_anew_and_keeps_the_parts_edited_by_hand_and_the_decisions(): void {
		$source   = SyncFixtures::fixture( 'classic-page.html' );
		$target   = SyncFixtures::german( $source );
		$baseline = SyncFixtures::baseline( $source, $target );
		// A person's own texts: one whose original stays, one whose original changed since (a decision).
		$edited  = SyncFixtures::rebuilt(
			$target,
			array(
				'html/h3'     => 'Was wir anbauen',
				'html/text/0' => 'Wir bauen Gemüse an.',
			)
		);
		$changed = SyncFixtures::fixture( 'classic-page.html', 'Watering tomatoes', str_replace( 'Everyone is welcome on Saturdays.', 'Everyone is welcome on Sundays.', SegmentFixtures::read( 'classic-page.html' ) ) );
		$state   = SyncFixtures::state( $changed, $edited, $baseline );
		$keys    = array_keys( self::locks( $state ) );

		// What Sync::plan_update() passes to translate again: every part, also those that are up to date.
		$plan    = ( new Planner() )->plan( $state, SyncFixtures::record(), '', array( 'only' => $keys ) );
		$actions = self::actions( $plan );
		$anew    = array_values( array_diff( $keys, array( 'html/h3', 'html/text/0' ) ) );

		$this->assertSame( Plan::KEEP, $actions['html/h3'], 'Edited by hand: kept.' );
		$this->assertSame( Plan::CONFLICT, $actions['html/text/0'], 'Its decision stays open.' );
		$this->assertNotEmpty( $anew );

		foreach ( $anew as $key ) {
			$this->assertSame( Plan::RETRANSLATE, $actions[ $key ], $key . ' is translated again, although it is up to date.' );
		}

		$this->assertEqualsCanonicalizing( $anew, $plan->translate );
		$this->assertSame( array(), $plan->unlocked, 'Nothing is unlocked unless a person includes the parts edited by hand.' );

		$result = SyncFixtures::apply( $plan, $changed, $edited );
		$this->assertStringContainsString( 'Was wir anbauen', $result['content'] );
		$this->assertStringContainsString( 'Wir bauen Gemüse an.', $result['content'] );
		$this->assertStringContainsString( 'NEW The plot has', $result['content'] );
	}

	public function test_translating_again_with_the_parts_edited_by_hand_unlocks_them_and_never_brings_back_a_part_removed_by_hand(): void {
		$source   = SyncFixtures::fixture( 'classic-page.html' );
		$target   = SyncFixtures::german( $source );
		$baseline = SyncFixtures::baseline( $source, $target );
		$edited   = SyncFixtures::rebuilt( $target, array( 'html/h3' => 'Was wir anbauen' ) );
		// The quote removed from the translation by hand.
		$edited = SyncFixtures::fixture( 'classic-page.html', 'DE Watering tomatoes', str_replace( "<blockquote>DE Gardening is a slow way to be happy.</blockquote>\n", '', $edited->content()->content ) );
		$state  = SyncFixtures::state( $source, $edited, $baseline );
		$locks  = self::locks( $state );

		$this->assertSame( PartState::LOCK_EDITED, $locks['html/h3'] );
		$this->assertSame( PartState::LOCK_REMOVED, $locks['html/blockquote'] );

		// What Sync::plan_update() passes when the parts edited by hand are included: only those locked as edited are unlocked.
		$plan    = ( new Planner() )->plan(
			$state,
			SyncFixtures::record(),
			'',
			array(
				'only'     => array_keys( $locks ),
				'unlocked' => array( 'html/h3' ),
			)
		);
		$actions = self::actions( $plan );

		$this->assertSame( Plan::RETRANSLATE, $actions['html/h3'] );
		$this->assertContains( 'html/h3', $plan->translate );
		$this->assertSame( Plan::KEEP, $actions['html/blockquote'], 'Removed by hand: never brought back.' );
		$this->assertNotContains( 'html/blockquote', $plan->translate );
		$this->assertSame( array( 'html/h3' ), $plan->unlocked );
		$this->assertSame( array( 'html/h3' ), Plan::from_array( $plan->to_array() )->unlocked, 'An update that waits for a person keeps what it unlocks.' );

		$result = SyncFixtures::apply( $plan, $source, $edited );
		$this->assertStringContainsString( '<h3>NEW What we grow</h3>', $result['content'] );
		$this->assertStringNotContainsString( 'blockquote', $result['content'] );
	}
}
