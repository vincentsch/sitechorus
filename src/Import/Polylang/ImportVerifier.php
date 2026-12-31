<?php
/**
 * Checks an import against Polylang's data.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Import\Polylang;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\Members;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Menus\MenuVersions;
use SiteChorus\Options\SiteTexts;

/**
 * The last step of an import: every Polylang language has its edition,
 * every object with a Polylang language is in that edition, every Polylang
 * group is one SiteChorus group with the same members, no object has more
 * than one language, every menu location has its versions, and every
 * imported text reads back. Each mismatch is a problem with a plain
 * sentence and a next step; skipped items show up here too, because they
 * still differ from Polylang.
 */
final class ImportVerifier {

	/**
	 * Most problems listed; the count says how many there are.
	 */
	public const MAX_PROBLEMS = 100;

	/**
	 * Check a plan against what SiteChorus holds now.
	 *
	 * @param ImportPlan $plan Plan, computed after the import.
	 * @return array{passed:bool,problems:list<array<string,mixed>>,problem_count:int}
	 */
	public function verify( ImportPlan $plan ): array {
		$problems = array();
		$registry = new EditionRegistry();
		$state    = new ContentState();
		$several  = $state->with_two_languages();
		$reported = array();

		foreach ( $several as $object ) {
			$reported[ $object['kind'] ][ $object['id'] ] = true;
		}

		foreach ( $plan->data->languages as $language ) {
			if ( ! $registry->has( $language->slug ) ) {
				$problems[] = array(
					'code'    => 'sitechorus_polylang_language_missing',
					'edition' => $language->slug,
				);
			}
		}

		foreach ( $plan->units as $unit ) {
			$ids = array();

			foreach ( $unit['members'] as $member ) {
				$ids[] = $member['id'];

				// An object with two languages is reported once, below, whichever it reads as.
				if ( ! isset( $reported[ $unit['kind'] ][ $member['id'] ] ) && $state->edition( $unit['kind'], $member['id'] ) !== $member['edition'] ) {
					$problems[] = array(
						'code'    => 'sitechorus_polylang_language_differs',
						'objects' => array( ( new ObjectRef( $unit['kind'], $member['id'] ) )->to_array() ),
						'edition' => $member['edition'],
					);
				}
			}

			if ( $unit['group'] > 0 ) {
				$group   = $state->group( $unit['kind'], $ids[0] );
				$members = null === $group ? array() : $state->members( $unit['kind'], $group );

				sort( $members );
				sort( $ids );

				if ( $members !== $ids ) {
					$problems[] = array(
						'code'    => 'sitechorus_polylang_group_differs',
						'objects' => array_map( static fn ( int $id ): array => ( new ObjectRef( $unit['kind'], $id ) )->to_array(), $ids ),
					);
				}
			}
		}//end foreach

		foreach ( $several as $object ) {
			$problems[] = array(
				'code'     => 'sitechorus_polylang_two_languages',
				'objects'  => array( ( new ObjectRef( $object['kind'], $object['id'] ) )->to_array() ),
				'editions' => $object['editions'],
			);
		}

		$versions  = new MenuVersions();
		$locations = get_nav_menu_locations();

		foreach ( $plan->menus as $location ) {
			if ( '' !== $location['problem'] ) {
				continue;
			}

			$missing = (int) ( $locations[ $location['location'] ] ?? 0 ) !== $location['menu'];

			foreach ( $location['versions'] as $version ) {
				if ( ( $versions->versions( $location['menu'] )[ $version['edition'] ] ?? 0 ) !== $version['menu'] ) {
					$missing = true;
				}
			}

			if ( $missing ) {
				$problems[] = array(
					'code'     => 'sitechorus_polylang_menu_differs',
					'location' => $location['label'],
				);
			}
		}

		$texts = SiteTexts::stored();

		foreach ( $plan->site_texts as $text ) {
			if ( null === $texts->text( $text['edition'], $text['key'] ) ) {
				$problems[] = array(
					'code'    => 'sitechorus_polylang_site_text_missing',
					'key'     => $text['key'],
					'edition' => $text['edition'],
				);
			}
		}

		$missing = ( new ImportedStrings() )->missing( $plan->strings );

		if ( array() !== $missing ) {
			$problems[] = array(
				'code'  => 'sitechorus_polylang_text_missing',
				'count' => count( $missing ),
			);
		}

		return array(
			'passed'        => array() === $problems,
			'problems'      => array_slice( $problems, 0, self::MAX_PROBLEMS ),
			'problem_count' => count( $problems ),
		);
	}

	/**
	 * The next step for an object with two languages the import could not
	 * leave one, as it is now: a linked object in its Translations box,
	 * where it keeps the language visitors see unless it is unlinked
	 * first; an object without linked versions with `wp sitechorus
	 * set-language` or `PATCH /content/{kind}/{id}`; a post in the trash
	 * restored first. An object whose type SiteChorus no longer translates
	 * (it got its languages while the type was translated) needs the type
	 * back, then the next import repairs it. The verification runs after
	 * the import's repairs, so another import would mostly leave any other
	 * such object as it is; this step settles it either way.
	 *
	 * @param array<mixed> $found The object, as `{ kind, id }`.
	 * @return string
	 */
	private static function two_languages_step( array $found ): string {
		$ref  = new ObjectRef( 'term' === ( $found['kind'] ?? '' ) ? ObjectRef::TERM : ObjectRef::POST, (int) ( $found['id'] ?? 0 ) );
		$item = ( new ContentObjects() )->find( $ref );

		if ( null !== $item && ! ( new TranslatableTypes() )->includes( $item ) ) {
			// Its type was translated when it got its languages; the import repairs it once it is again.
			return __( 'SiteChorus no longer translates its type. Add the type under SiteChorus → Settings → Content, "What gets translated", then start the import again.', 'sitechorus' );
		}

		$members = new Members();
		$member  = null === $item ? null : $members->of( $item );
		$linked  = null !== $member && null !== $member->group && count( $members->group_of( $member ) ) > 1;
		$trashed = $ref->is_post() && 'trash' === get_post_status( $ref->id );

		if ( $linked ) {
			return $trashed
				? __( 'Restore it from the trash, then choose its language in its Translations box. To give it another language than the one visitors see, unlink it there first.', 'sitechorus' )
				: __( 'Open it and choose its language in its Translations box. To give it another language than the one visitors see, unlink it there first.', 'sitechorus' );
		}

		return $trashed
			/* translators: 1: `post` or `term`, 2: Its ID. */
			? sprintf( __( 'Restore it from the trash, then set its language with "wp sitechorus set-language %1$s %2$d --edition=<language>", or with "PATCH /content/%1$s/%2$d".', 'sitechorus' ), $ref->kind, $ref->id )
			/* translators: 1: `post` or `term`, 2: Its ID. */
			: sprintf( __( 'Set its language with "wp sitechorus set-language %1$s %2$d --edition=<language>", or with "PATCH /content/%1$s/%2$d".', 'sitechorus' ), $ref->kind, $ref->id );
	}

	/**
	 * A stored problem as callers read it, with its sentence and next step
	 * filled in now, so stored records hold no titles.
	 *
	 * @param array<string,mixed> $problem Stored problem.
	 * @return array<string,mixed>
	 */
	public static function view( array $problem ): array {
		$registry = new EditionRegistry();
		$language = static fn ( mixed $id ): string => $registry->find( (string) $id )->name ?? (string) $id;
		$objects  = array();

		foreach ( is_array( $problem['objects'] ?? null ) ? $problem['objects'] : array() as $object ) {
			if ( is_array( $object ) ) {
				$objects[] = Labels::object( new ObjectRef( 'term' === ( $object['kind'] ?? '' ) ? ObjectRef::TERM : ObjectRef::POST, (int) ( $object['id'] ?? 0 ) ) );
			}
		}

		[ $message, $next ] = match ( (string) ( $problem['code'] ?? '' ) ) {
			'sitechorus_polylang_language_missing' => array(
				/* translators: %s: Language code. */
				sprintf( __( 'The Polylang language %s has no language in SiteChorus.', 'sitechorus' ), (string) ( $problem['edition'] ?? '' ) ),
				__( 'Fix what the preview names for this language, then start the import again.', 'sitechorus' ),
			),
			'sitechorus_polylang_language_differs' => array(
				/* translators: 1: Post or term, such as "The page "Contact"", 2: Language name. */
				sprintf( __( '%1$s is not in %2$s, its language in Polylang.', 'sitechorus' ), ucfirst( $objects[0] ?? '' ), $language( $problem['edition'] ?? '' ) ),
				__( 'Open it, set its language in its Translations box, then start the import again.', 'sitechorus' ),
			),
			'sitechorus_polylang_two_languages'    => array(
				/* translators: 1: Post or term, such as "The post "Pricking out"", 2: Language names, such as "English and French". */
				sprintf( __( '%1$s has two languages: %2$s.', 'sitechorus' ), ucfirst( $objects[0] ?? '' ), Labels::language_list( array_values( array_map( $language, is_array( $problem['editions'] ?? null ) ? $problem['editions'] : array() ) ) ) ),
				self::two_languages_step( is_array( $problem['objects'][0] ?? null ) ? $problem['objects'][0] : array() ),
			),
			'sitechorus_polylang_group_differs'    => array(
				/* translators: %s: List of posts or terms, such as "the page "About" and the page "Über uns"". */
				sprintf( __( 'Polylang links %s as translations of each other; SiteChorus does not link exactly these.', 'sitechorus' ), wp_sprintf_l( '%l', $objects ) ),
				__( 'Link them on Translations ("Link as translations"), or unlink the page that does not belong, then start the import again.', 'sitechorus' ),
			),
			'sitechorus_polylang_menu_differs'     => array(
				/* translators: %s: Theme location name, such as "Primary menu". */
				sprintf( __( 'The menus at "%s" are not the ones Polylang shows there.', 'sitechorus' ), (string) ( $problem['location'] ?? '' ) ),
				__( 'Check the menu and its languages under Appearance → Menus.', 'sitechorus' ),
			),
			'sitechorus_polylang_site_text_missing' => array(
				sprintf(
					/* translators: 1: Site text, such as "site title", 2: Language name. */
					__( 'The %1$s in %2$s did not arrive.', 'sitechorus' ),
					'blogname' === ( $problem['key'] ?? '' ) ? __( 'site title', 'sitechorus' ) : __( 'tagline', 'sitechorus' ),
					$language( $problem['edition'] ?? '' )
				),
				__( 'Enter it on SiteChorus → Strings, in the "Your site" card.', 'sitechorus' ),
			),
			default                                => array(
				/* translators: %s: Number of texts. */
				sprintf( _n( '%s text Polylang translated did not arrive in SiteChorus.', '%s texts Polylang translated did not arrive in SiteChorus.', (int) ( $problem['count'] ?? 0 ), 'sitechorus' ), number_format_i18n( (int) ( $problem['count'] ?? 0 ) ) ),
				__( 'Translate them on SiteChorus → Strings (text domain polylang).', 'sitechorus' ),
			),
		};//end match

		return $problem + array(
			'message'   => $message,
			'next_step' => array( 'text' => $next ),
		);
	}
}
