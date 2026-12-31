<?php
/**
 * A site chooses which SiteChorus abilities it offers.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Abilities;

use ReflectionProperty;
use SiteChorus\Abilities\AbilityTable;
use SiteChorus\Tests\Support\ApiTestCase;
use WP_Abilities_Registry;
use WP_Ability_Categories_Registry;

final class OfferedAbilitiesTest extends ApiTestCase {

	/**
	 * The filter's name, as the developer docs give it to sites.
	 */
	private const FILTER = 'sitechorus_abilities';

	/**
	 * The abilities that change nothing, in the order they are registered.
	 */
	private const READ = array(
		'sitechorus/get-status',
		'sitechorus/list-editions',
		'sitechorus/get-coverage',
		'sitechorus/list-content',
		'sitechorus/get-content',
		'sitechorus/get-segments',
		'sitechorus/get-sync',
		'sitechorus/get-job',
		'sitechorus/list-sources',
		'sitechorus/list-strings',
	);

	public function tear_down(): void {
		parent::tear_down();

		// The next test builds the registries again, with every ability.
		self::forget_registries();
	}

	public function test_every_ability_is_offered_without_the_filter(): void {
		$names = $this->offered_with( null );

		$this->assertCount( 21, $names );
		$this->assertSame( array_column( AbilityTable::all(), 'name' ), $names );
		$this->assertTrue( wp_has_ability_category( AbilityTable::CATEGORY ) );
		$this->assertSame( $names, $this->offered_with( 'all' ) );
	}

	public function test_read_offers_only_the_ten_abilities_that_change_nothing(): void {
		$names = $this->offered_with( 'read' );

		$this->assertSame( self::READ, $names );
		$this->assertTrue( wp_has_ability_category( AbilityTable::CATEGORY ) );

		foreach ( $names as $name ) {
			$this->assertTrue( wp_get_ability( $name )->get_meta()['annotations']['readonly'], $name );
		}
	}

	public function test_none_false_or_an_answer_the_filter_does_not_know_offers_nothing(): void {
		foreach ( array( 'none', false, true, '', 'readonly', 'ALL', array( 'read' ), 1 ) as $answer ) {
			$label = (string) wp_json_encode( $answer );

			$this->assertSame( array(), $this->offered_with( $answer ), $label );
			$this->assertFalse( wp_has_ability_category( AbilityTable::CATEGORY ), "{$label}: no category either." );
		}
	}

	/**
	 * The SiteChorus abilities WordPress registers when the filter answers
	 * the given value, or without the filter for null.
	 *
	 * @param mixed $answer What `sitechorus_abilities` answers.
	 * @return list<string> Ability names.
	 */
	private function offered_with( mixed $answer ): array {
		remove_all_filters( self::FILTER );

		if ( null !== $answer ) {
			add_filter( self::FILTER, static fn (): mixed => $answer );
		}

		self::forget_registries();

		$names = array();

		foreach ( wp_get_abilities() as $ability ) {
			if ( str_starts_with( $ability->get_name(), AbilityTable::CATEGORY . '/' ) ) {
				$names[] = $ability->get_name();
			}
		}

		return $names;
	}

	/**
	 * Drop WordPress's registries, so the next use builds them again and
	 * fires the hooks that register the abilities.
	 */
	private static function forget_registries(): void {
		( new ReflectionProperty( WP_Abilities_Registry::class, 'instance' ) )->setValue( null, null );
		( new ReflectionProperty( WP_Ability_Categories_Registry::class, 'instance' ) )->setValue( null, null );
	}
}
