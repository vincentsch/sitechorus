<?php
/**
 * What an import from Polylang does.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Import\Polylang;

use SiteChorus\Editions\Edition;

/**
 * The plan `ImportPlanner` makes from Polylang's data and SiteChorus's
 * current state. Its work lists are stable while Polylang's data does not
 * change, so a batch computes the plan again and continues at its position.
 * Holds texts for the run; it is never stored.
 *
 * @phpstan-type EditionPlan array{slug:string,term_id:int,edition:Edition,action:string,main:bool,launch:bool,polylang_address:string}
 * @phpstan-type Member array{id:int,edition:string,type:string,status:string}
 * @phpstan-type Unit array{kind:string,group:int,type:string,members:list<Member>,problem:string}
 * @phpstan-type MenuVersion array{edition:string,menu:int,action:string}
 * @phpstan-type MenuPlan array{location:string,label:string,menu:int,set_location:bool,versions:list<MenuVersion>,switchers:int,problem:string}
 * @phpstan-type Blocking array{code:string,message:string,next_step:array{text:string}}
 */
final class ImportPlan {

	/**
	 * Create a plan.
	 *
	 * @param PolylangData                                            $data              Polylang's data.
	 * @param list<array<string,mixed>>                               $editions          The editions, in Polylang's order.
	 * @phpstan-param list<EditionPlan> $editions
	 * @param string                                                  $main              ID of the main edition after the import.
	 * @param array{from:string,to:string}|null                       $rename            The main edition's new ID, when it changes.
	 * @param list<array<string,mixed>>                               $blocking          Reasons the import cannot run.
	 * @phpstan-param list<Blocking> $blocking
	 * @param string[]                                                $post_types        Post types to make translatable.
	 * @phpstan-param list<string> $post_types
	 * @param string[]                                                $taxonomies        Taxonomies to make translatable.
	 * @phpstan-param list<string> $taxonomies
	 * @param string[]                                                $unregistered      Translated types that nothing registers now.
	 * @phpstan-param list<string> $unregistered
	 * @param list<array<string,mixed>>                               $units             Posts and terms to take over, groups first.
	 * @phpstan-param list<Unit> $units
	 * @param list<array<string,mixed>>                               $menus             Theme locations of the active theme.
	 * @phpstan-param list<MenuPlan> $menus
	 * @param string[]                                                $other_themes      Themes whose menus are not taken over.
	 * @phpstan-param list<string> $other_themes
	 * @param list<array{edition:string,key:string,text:string}>      $site_texts The site title and tagline per edition.
	 * @param list<array{edition:string,original:string,text:string}> $strings Other texts per edition.
	 * @param list<array{attachment:int,edition:string,source:int}>   $media Media files whose translations' texts are taken over.
	 * @param int                                                     $media_files       Media files that have a language.
	 * @param bool                                                    $polylang_active   Whether Polylang is active on this site now.
	 */
	public function __construct(
		public readonly PolylangData $data,
		public readonly array $editions,
		public readonly string $main,
		public readonly ?array $rename,
		public readonly array $blocking,
		public readonly array $post_types,
		public readonly array $taxonomies,
		public readonly array $unregistered,
		public readonly array $units,
		public readonly array $menus,
		public readonly array $other_themes,
		public readonly array $site_texts,
		public readonly array $strings,
		public readonly array $media,
		public readonly int $media_files,
		public readonly bool $polylang_active
	) {
	}

	/**
	 * The edition of a Polylang language, or null.
	 *
	 * @param string $slug Language code.
	 * @return Edition|null
	 */
	public function edition( string $slug ): ?Edition {
		foreach ( $this->editions as $plan ) {
			if ( $plan['slug'] === $slug ) {
				return $plan['edition'];
			}
		}

		return null;
	}

	/**
	 * Whether the import may run.
	 *
	 * @return bool
	 */
	public function runnable(): bool {
		return array() === $this->blocking;
	}

	/**
	 * What each language other than the main one lists where its own
	 * version is missing (`hide` or `fallback`), by Polylang's code.
	 *
	 * @return array<string,string>
	 */
	public function content_policies(): array {
		$policies = array();

		foreach ( $this->editions as $plan ) {
			if ( ! $plan['main'] ) {
				$policies[ $plan['slug'] ] = $plan['edition']->content_policy;
			}
		}

		return $policies;
	}

	/**
	 * How long the import takes, from the objects it works through: `seconds`
	 * (a few seconds), `minute` (about a minute) or `minutes` (a few minutes).
	 * An import worked through about 700 objects in under 20 seconds.
	 *
	 * @return string
	 */
	public function duration(): string {
		return self::duration_for( $this->object_count() );
	}

	/**
	 * How long an import of a number of objects takes: `seconds`, `minute`
	 * or `minutes`.
	 *
	 * @param int $objects Objects the content step works through.
	 * @return string
	 */
	public static function duration_for( int $objects ): string {
		return match ( true ) {
			$objects <= 300  => 'seconds',
			$objects <= 3000 => 'minute',
			default          => 'minutes',
		};
	}

	/**
	 * Number of objects the content step works through.
	 *
	 * @return int
	 */
	public function object_count(): int {
		return array_sum( array_map( static fn ( array $unit ): int => count( $unit['members'] ), $this->units ) ) + count( $this->data->unassigned );
	}
}
