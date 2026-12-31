<?php
/**
 * Polylang's functions that change languages and translations.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Compat\Polylang;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\Counterparts;
use SiteChorus\Content\EditionAssignments;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Routing\RequestContext;
use SiteChorus\Security\Actor;
use SiteChorus\Security\HtmlFiltering;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\FormatDetector;
use SiteChorus\Sync\GithuberMarkdown;
use WP_Error;
use WP_Post;
use WP_Term;

/**
 * The write side of Polylang's functions, through the services the API and
 * WP-CLI use (`Content\EditionAssignments` and `Content\TranslationGroups`).
 *
 * - They are code calls, not requests: they run as SiteChorus itself
 *   (`Actor` channel `system`; the trusted command line under WP-CLI), as
 *   Polylang's run without asking who is logged in. Code often calls them
 *   where the current user has no SiteChorus rights, such as on
 *   `transition_post_status` inside another plugin's REST request.
 * - Every content rule still applies: one member per language, objects of
 *   one kind per group, no language change of a linked object, no two
 *   objects at one address. Saving translations adds members to a group
 *   and never removes or replaces one.
 * - They never throw. A refusal returns false (or the error WordPress's
 *   own insert and update functions return), and its reason goes to the
 *   activity log. Each change writes its usual activity entry.
 * - Links made this way have the origin `human` and start as "Not checked
 *   yet", like "Link to an existing page".
 */
final class Writes {

	public const REFUSED = 'polylang_call_refused';

	/**
	 * `pll_set_post_language()` and `pll_set_term_language()`.
	 *
	 * @param string $kind     `post` or `term`.
	 * @param mixed  $id       Object ID.
	 * @param mixed  $language Code or language object.
	 * @return bool Whether the object is in the language now.
	 */
	public static function set_language( string $kind, mixed $id, mixed $language ): bool {
		$ref  = new ObjectRef( $kind, Translations::id( $id ) );
		$code = self::code( $language );

		try {
			( new EditionAssignments() )->assign( self::actor(), $ref, $code );
		} catch ( ServiceError $refusal ) {
			self::refused( 'post' === $kind ? 'pll_set_post_language' : 'pll_set_term_language', $refusal, $ref, $code );

			return false;
		} finally {
			Counterparts::forget();
		}

		return true;
	}

	/**
	 * `pll_save_post_translations()` and `pll_save_term_translations()`:
	 * link the objects as translations of each other, each in the language
	 * of its key (assigned first where it has none yet or another one).
	 *
	 * @param string $kind         `post` or `term`.
	 * @param mixed  $translations Object IDs by language code.
	 * @return array<string,int>|false The object's translations afterwards, false when refused.
	 */
	public static function save_translations( string $kind, mixed $translations ): array|false {
		$members = array();

		foreach ( is_array( $translations ) ? $translations : array() as $code => $id ) {
			$id = Translations::id( $id );

			if ( is_string( $code ) && '' !== $code && $id > 0 ) {
				$members[] = array(
					'id'      => $id,
					'edition' => $code,
				);
			}
		}

		$function = 'post' === $kind ? 'pll_save_post_translations' : 'pll_save_term_translations';
		$first    = isset( $members[0] ) ? new ObjectRef( $kind, $members[0]['id'] ) : null;

		if ( null === $first ) {
			return array();
		}

		try {
			if ( count( $members ) > 1 ) {
				( new TranslationGroups() )->link( self::actor(), $kind, $members );
			} else {
				( new EditionAssignments() )->assign( self::actor(), $first, $members[0]['edition'] );
			}
		} catch ( ServiceError $refusal ) {
			self::refused( $function, $refusal, $first, '' );

			return false;
		} finally {
			Counterparts::forget();
		}

		return Translations::all( $kind, $first->id );
	}

	/**
	 * `pll_insert_post()`: `wp_insert_post()` in a language, then the
	 * `translations` of the arguments saved with the new post.
	 *
	 * @param mixed $postarr  Arguments of `wp_insert_post()`, plus `translations`.
	 * @param mixed $language Code or language object.
	 * @return int|WP_Error The new post's ID.
	 */
	public static function insert_post( mixed $postarr, mixed $language ): int|WP_Error {
		$postarr      = is_array( $postarr ) ? $postarr : array();
		$translations = self::take( $postarr, 'translations' );
		$edition      = self::edition( $language );

		if ( null === $edition ) {
			return self::unknown_language( $language );
		}

		$post_id = EditionContext::creating_in( $edition->id, static fn () => wp_insert_post( $postarr, true ) );

		if ( $post_id instanceof WP_Error ) {
			return $post_id;
		}

		if ( $post_id <= 0 ) {
			return new WP_Error( 'sitechorus_not_created', __( 'The post was not created.', 'sitechorus' ) );
		}

		if ( is_array( $translations ) && array() !== $translations ) {
			self::save_translations( 'post', array( $edition->id => $post_id ) + $translations );
		}

		Counterparts::forget();

		return $post_id;
	}

	/**
	 * `pll_update_post()`: `wp_update_post()`, then `lang` and
	 * `translations` of the arguments.
	 *
	 * @param mixed $postarr Arguments of `wp_update_post()`, plus `lang` and `translations`.
	 * @return int|WP_Error The post's ID.
	 */
	public static function update_post( mixed $postarr ): int|WP_Error {
		$postarr      = is_array( $postarr ) ? $postarr : array();
		$language     = self::take( $postarr, 'lang' );
		$translations = self::take( $postarr, 'translations' );
		$save         = static fn (): int|WP_Error => wp_update_post( $postarr, true );

		if ( (int) ( $postarr['ID'] ?? 0 ) <= 0 ) {
			// WordPress would take the post of the page it shows at the moment.
			return new WP_Error( 'invalid_post', __( 'There is no post with this ID.', 'sitechorus' ) );
		}

		$post = isset( $postarr['post_content'] ) ? null : get_post( (int) $postarr['ID'] );

		if ( $post instanceof WP_Post && array( 'ID' ) === array_keys( $postarr ) ) {
			// Only another language or other translations: nothing of the post itself is to be saved.
			$save = static fn (): int => $post->ID;
		}

		// Without a text of its own, WordPress saves the one it has: Githuber MD would take its HTML for Markdown, and the filters for people who may not publish any HTML would change the signs in its Markdown. Which filters there are stays up to the request, as for `wp_update_post()`.
		$post_id = $post instanceof WP_Post
			? HtmlFiltering::keeping_signs( ( new FormatDetector() )->declared( $post )->markdown_filter( $post->post_content_filtered ), static fn (): int|WP_Error => GithuberMarkdown::without( $save ) )
			: $save();

		if ( $post_id instanceof WP_Error ) {
			return $post_id;
		}

		if ( $post_id <= 0 ) {
			return new WP_Error( 'sitechorus_not_updated', __( 'The post was not updated.', 'sitechorus' ) );
		}

		self::follow_up( 'post', $post_id, $language, $translations );

		return $post_id;
	}

	/**
	 * `pll_insert_term()`: `wp_insert_term()` in a language, then the
	 * `translations` of the arguments saved with the new term.
	 *
	 * @param mixed $term     Term name.
	 * @param mixed $taxonomy Taxonomy.
	 * @param mixed $language Code or language object.
	 * @param mixed $args     Arguments of `wp_insert_term()`, plus `translations`.
	 * @return array<string,mixed>|WP_Error `term_id` and `term_taxonomy_id`.
	 */
	public static function insert_term( mixed $term, mixed $taxonomy, mixed $language, mixed $args = array() ): array|WP_Error {
		$args         = is_array( $args ) ? $args : array();
		$translations = self::take( $args, 'translations' );
		$edition      = self::edition( $language );

		if ( null === $edition ) {
			return self::unknown_language( $language );
		}

		$result = EditionContext::creating_in( $edition->id, static fn () => wp_insert_term( (string) $term, (string) $taxonomy, $args ) );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		if ( is_array( $translations ) && array() !== $translations ) {
			self::save_translations( 'term', array( $edition->id => (int) $result['term_id'] ) + $translations );
		}

		Counterparts::forget();

		return $result;
	}

	/**
	 * `pll_update_term()`: `wp_update_term()`, then `lang` and
	 * `translations` of the arguments.
	 *
	 * @param mixed $term_id Term ID.
	 * @param mixed $args    Arguments of `wp_update_term()`, plus `lang` and `translations`.
	 * @return array<string,mixed>|WP_Error `term_id` and `term_taxonomy_id`.
	 */
	public static function update_term( mixed $term_id, mixed $args = array() ): array|WP_Error {
		$args         = is_array( $args ) ? $args : array();
		$language     = self::take( $args, 'lang' );
		$translations = self::take( $args, 'translations' );
		$term         = get_term( Translations::id( $term_id ) );

		if ( ! $term instanceof WP_Term ) {
			return new WP_Error( 'invalid_term', __( 'There is no such term.', 'sitechorus' ) );
		}

		$result = wp_update_term( (int) $term->term_id, $term->taxonomy, $args );

		if ( $result instanceof WP_Error ) {
			return $result;
		}

		self::follow_up( 'term', (int) $term->term_id, $language, $translations );

		return $result;
	}

	/**
	 * After an update: the language, then the translations, when given.
	 *
	 * @param string $kind         `post` or `term`.
	 * @param int    $id           Object ID.
	 * @param mixed  $language     Code, language object or null.
	 * @param mixed  $translations Object IDs by language code, or null.
	 */
	private static function follow_up( string $kind, int $id, mixed $language, mixed $translations ): void {
		if ( null !== $language && '' !== $language ) {
			self::set_language( $kind, $id, $language );
		}

		if ( is_array( $translations ) && array() !== $translations ) {
			$own = Translations::edition_id( $kind, $id );

			self::save_translations( $kind, null === $own ? $translations : array( $own => $id ) + $translations );
		}
	}

	/**
	 * Remove an argument SiteChorus handles itself and return its value.
	 *
	 * @param array<mixed> $args Arguments.
	 * @param string       $name Argument.
	 * @return mixed The value, null when absent.
	 */
	private static function take( array &$args, string $name ): mixed {
		$value = $args[ $name ] ?? null;
		unset( $args[ $name ] );

		return $value;
	}

	/**
	 * Who the writes run as: SiteChorus itself, or the trusted command line
	 * under WP-CLI.
	 *
	 * @return Actor
	 */
	private static function actor(): Actor {
		return RequestContext::is_cli() ? Actor::initiator( 0, Actor::CHANNEL_CLI ) : Actor::system();
	}

	/**
	 * A language code from what code passed.
	 *
	 * @param mixed $language Code or language object.
	 * @return string
	 */
	private static function code( mixed $language ): string {
		if ( is_object( $language ) && isset( $language->slug ) ) {
			$language = $language->slug;
		}

		return is_string( $language ) ? $language : '';
	}

	/**
	 * Any edition by code: code may write into hidden editions too.
	 *
	 * @param mixed $language Code or language object.
	 * @return Edition|null
	 */
	private static function edition( mixed $language ): ?Edition {
		$code = self::code( $language );

		return '' === $code ? null : EditionUrls::current()->document()->find( $code );
	}

	/**
	 * The error for a language that does not exist.
	 *
	 * @param mixed $language What code passed.
	 * @return WP_Error
	 */
	private static function unknown_language( mixed $language ): WP_Error {
		return new WP_Error(
			'sitechorus_edition_not_found',
			/* translators: %s: Language code. */
			sprintf( __( 'There is no language with the ID "%s".', 'sitechorus' ), self::code( $language ) )
		);
	}

	/**
	 * Record why a call changed nothing.
	 *
	 * @param string       $called   Polylang function name.
	 * @param ServiceError $refusal  Reason.
	 * @param ObjectRef    $ref      Object.
	 * @param string       $edition  Language asked for, empty for none.
	 */
	private static function refused( string $called, ServiceError $refusal, ObjectRef $ref, string $edition ): void {
		$exists    = $ref->id > 0 && ( $ref->is_post() ? null !== get_post( $ref->id ) : get_term( $ref->id ) instanceof WP_Term );
		$described = $exists ? Labels::object( $ref ) : $ref->label();

		( new ActivityLog() )->record(
			self::actor(),
			self::REFUSED,
			sprintf(
				/* translators: 1: Function name, such as "pll_set_post_language()", 2: Post or term, such as "the page "Contact"", 3: Reason, a full sentence. */
				__( 'Code written for Polylang called %1$s for %2$s. Nothing changed: %3$s', 'sitechorus' ),
				$called . '()',
				$described,
				$refusal->getMessage()
			),
			$ref->id > 0 ? $ref : null,
			$edition,
			'',
			array(
				'function' => $called,
				'code'     => $refusal->error_code,
			)
		);
	}
}
