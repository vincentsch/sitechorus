<?php
/**
 * The Translations screen.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Api\Cursor;
use SiteChorus\Api\ContentController;
use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\Coverage;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\LaunchFacts;
use SiteChorus\Content\LeftUntranslated;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostCopier;
use SiteChorus\Content\PostRoles;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Content\TranslationGroups;
use SiteChorus\Content\TranslationState;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Jobs\SelectionResolver;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketReasons;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\TranslationActions;

/**
 * SiteChorus → Translations (`ux.md` 5.3): every original with its
 * versions in each language, filtered by language and status, with the
 * chips that lead to the right next step, bulk actions and the Translate
 * dialog. Server-rendered; the filter row is a `GET` form and the chips are
 * links, so everything works without JavaScript. The list is
 * `GET /content` with the screen's filter, 50 rows per page with a cursor;
 * the chip counts come from `GET /coverage`.
 *
 * Its dialogs are `view=` pages: `view=translate` (the Translate dialog's
 * page, `TranslatePage`), `view=mark` (mark as up to date), `view=link`
 * (link as translations), `view=leave` (leave untranslated, translate
 * after all), `view=market` (leave out of a market language, show there
 * again), `view=adapt` (make an adapted version for a market) and
 * `view=role` (make a version an adapted version or a translation, keep a
 * page only in its own language).
 *
 * @phpstan-type Row array<string,mixed>
 */
final class TranslationsScreen {

	public const NONCE_ACTION = 'sitechorus_translations';
	public const NONCE_FIELD  = 'sitechorus_translations_nonce';

	/**
	 * Rows per page.
	 */
	public const PAGE_SIZE = 50;

	/**
	 * The chip of a page a market language leaves out (`ux.md` 2.5): its
	 * kind is not shown as market pages there, or it was left out of it.
	 * Its status is `left_untranslated`, by `market`.
	 */
	public const CHIP_NOT_IN_MARKET = 'not_in_market';

	/**
	 * The chip of a post kept only in its own language (`ux.md` 2.5),
	 * "Only in German (Austria)", in every other language. Its status is
	 * `left_untranslated`, by `market_only`.
	 */
	public const CHIP_ONLY_IN = LeftUntranslated::BY_MARKET_ONLY;

	/**
	 * Most rows one bulk action takes: a page.
	 */
	private const MAX_ROWS = 50;

	/**
	 * The refusal of the last form submission.
	 *
	 * @var ServiceError|null
	 */
	private static ?ServiceError $error = null;

	/**
	 * The rows the last link submission picked.
	 *
	 * @var list<string>
	 */
	private static array $picked = array();

	/**
	 * Screen load: the dialog's form, a bulk action chosen from the list, or
	 * a confirmed change; then redirect.
	 */
	public static function on_load(): void {
		$redirect = 'translate' === Ui::query_arg( 'view' ) ? TranslatePage::handle() : ( self::bulk_redirect() ?? self::handle() );

		if ( null !== $redirect ) {
			wp_safe_redirect( $redirect );
			exit;
		}
	}

	/**
	 * The bulk form is a `GET` form: "Apply" goes to the dialog of the
	 * chosen action with the checked rows. Nothing changes here, so it
	 * needs no nonce.
	 *
	 * @return string|null Address of the dialog, null when no bulk action was chosen.
	 */
	public static function bulk_redirect(): ?string {
		$action = Ui::query_arg( 'bulk' );

		if ( ! in_array( $action, array( 'translate', 'again', 'mark', 'link', 'leave', 'unleave', 'market_out', 'market_in' ), true ) ) {
			return null;
		}

		// "Translate again…" opens the Translate dialog with "Translate again" ticked.
		$again = 'again' === $action;

		// The list the bulk action came from, so its dialog and result return to it.
		$registry = new EditionRegistry();
		$filter   = TranslationsFilter::from_args( Ui::query_args( TranslationsFilter::ARGS ), $registry );
		$back     = $filter->args();
		$edition  = null === $filter->edition ? '' : $filter->edition->id;
		$view     = match ( $action ) {
			'unleave' => 'leave',
			'market_out', 'market_in' => 'market',
			default => $action,
		};
		$extra = match ( $action ) {
			'leave' => array( 'left' => '1' ),
			'unleave' => array( 'left' => '0' ),
			// "Leave out of …" and "Show in …" share the market dialog.
			'market_out' => array( 'shown' => '0' ),
			'market_in' => array( 'shown' => '1' ),
			default => array(),
		};

		// "Select all that match": everything the filter lists, not only the checked rows.
		if ( '1' === Ui::query_arg( 'all' ) && 'link' !== $action ) {
			if ( 'translate' === $action || $again ) {
				return TranslateRequest::filter( $filter, 'translations' )->with_again( $again )->url();
			}

			return Screens::url(
				Screens::TRANSLATIONS,
				array(
					'view' => $view,
					'all'  => 'filter',
				) + $extra + $back
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: which rows the next dialog shows.
		$rows    = isset( $_GET['rows'] ) && is_array( $_GET['rows'] ) ? array_map( 'sanitize_text_field', wp_unslash( $_GET['rows'] ) ) : array();
		$objects = self::refs( implode( ',', array_slice( $rows, 0, self::MAX_ROWS ) ), 'translate' === $action );

		if ( array() === $objects ) {
			return Screens::url( Screens::TRANSLATIONS, array( 'notice' => 'none_checked' ) + $back );
		}

		if ( 'translate' === $action || $again ) {
			return TranslateRequest::objects( $objects, '' === $edition ? array() : array( $edition ), 'translations', $filter->back() )->with_again( $again )->url();
		}

		return Screens::url(
			Screens::TRANSLATIONS,
			array(
				'view'    => $view,
				'objects' => implode( ',', array_map( static fn ( ObjectRef $ref ): string => $ref->kind . ':' . $ref->id, $objects ) ),
			) + $extra + $back
		);
	}

	/**
	 * Handle the confirmed actions of the dialogs. Checks the nonce and the
	 * capability before reading any input, and calls the services the API
	 * calls.
	 *
	 * @return string|null Address to redirect to after a change, null to render the screen.
	 */
	public static function handle(): ?string {
		self::$error  = null;
		self::$picked = array();

		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) ) {
			return null;
		}

		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );

		if ( ! current_user_can( Capabilities::TRANSLATE ) ) {
			wp_die( esc_html__( 'You do not have permission to translate on this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$action  = isset( $_POST['sitechorus_action'] ) ? sanitize_key( wp_unslash( $_POST['sitechorus_action'] ) ) : '';
		$edition = isset( $_POST['edition'] ) ? sanitize_key( wp_unslash( $_POST['edition'] ) ) : '';
		$objects = isset( $_POST['objects'] ) && is_string( $_POST['objects'] ) ? sanitize_text_field( wp_unslash( $_POST['objects'] ) ) : '';
		$members = isset( $_POST['members'] ) && is_array( $_POST['members'] ) ? array_values( array_map( 'sanitize_text_field', wp_unslash( $_POST['members'] ) ) ) : array();
		$all     = isset( $_POST['all'] ) ? sanitize_key( wp_unslash( $_POST['all'] ) ) : '';
		$left    = isset( $_POST['left'] ) && '1' === sanitize_key( wp_unslash( $_POST['left'] ) );
		$shown   = isset( $_POST['shown'] ) && '1' === sanitize_key( wp_unslash( $_POST['shown'] ) );
		$from    = isset( $_POST['from'] ) ? sanitize_key( wp_unslash( $_POST['from'] ) ) : '';
		$role    = isset( $_POST['role'] ) ? sanitize_key( wp_unslash( $_POST['role'] ) ) : '';
		// The list's query string: parsed first, then every value is sanitized (sanitize_text_field() would strip its percent-encoded characters).
		$back  = TranslationsFilter::from_back( isset( $_POST['back'] ) && is_string( $_POST['back'] ) ? wp_unslash( $_POST['back'] ) : '', new EditionRegistry() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- TranslationsFilter::from_back() parses it and sanitizes each value.
		$actor = Actor::current();

		try {
			if ( 'mark' === $action && 'not_checked' === $all ) {
				// Without a language: the Overview's one row for every language.
				return '' === $edition ? self::mark_not_checked_everywhere( $actor, $back, $from ) : self::mark_not_checked( $actor, $edition, $back, $from );
			}

			if ( 'mark' === $action ) {
				return self::mark( $actor, 'filter' === $all ? self::matching( $actor, $back ) : self::refs( $objects ), $edition, $back );
			}

			if ( 'leave' === $action ) {
				return self::leave( $actor, 'filter' === $all ? self::matching( $actor, $back ) : self::refs( $objects ), $edition, $left, $back );
			}

			if ( 'market' === $action ) {
				return self::market( $actor, 'filter' === $all ? self::matching( $actor, $back ) : self::refs( $objects ), $edition, $shown, $back );
			}

			if ( 'adapt' === $action ) {
				return self::adapt( $actor, self::only_post( $objects ), $edition );
			}

			if ( 'role' === $action ) {
				return self::change_role( $actor, self::only_post( $objects ), '' === $role ? null : $role, $back );
			}

			if ( 'link' === $action ) {
				self::$picked = $members;

				return self::link( $actor, self::refs( implode( ',', $members ) ), $edition );
			}
		} catch ( ServiceError $error ) {
			self::$error = $error;
		}//end try

		return null;
	}

	/**
	 * Everything a filter lists, as "Select all that match" means it: every
	 * page of the list, at most the most items one run takes.
	 *
	 * @param Actor              $actor  Who reads.
	 * @param TranslationsFilter $filter Filter.
	 * @return list<ObjectRef>
	 */
	private static function matching( Actor $actor, TranslationsFilter $filter ): array {
		$refs  = array();
		$after = null;

		do {
			$page = ( new ContentCatalog() )->list( $actor, $filter->content_filters(), 200, $after, false );

			foreach ( $page['items'] as $item ) {
				$refs[] = new ObjectRef( (string) $item['kind'], (int) $item['id'] );
			}

			$after = $page['next'];
			$full  = count( $refs ) >= SelectionResolver::MAX_ITEMS;
		} while ( null !== $after && ! $full );

		return array_slice( $refs, 0, SelectionResolver::MAX_ITEMS );
	}

	/**
	 * Mark every page and post translation in a language that is not
	 * checked yet as up to date (the Overview's "Mark all as up to date"),
	 * as `wp sitechorus mark-up-to-date --all-not-checked` does.
	 *
	 * @param Actor              $actor   Who marks them.
	 * @param string             $edition Language.
	 * @param TranslationsFilter $back    The list to return to.
	 * @param string             $from    `overview` when the Overview asked.
	 * @return string Address with the result.
	 */
	private static function mark_not_checked( Actor $actor, string $edition, TranslationsFilter $back, string $from ): string {
		( new EditionRegistry() )->get( $edition );

		$result = ( new TranslationActions() )->mark_all_not_checked( $actor, $edition, false );
		$notice = array(
			'notice'  => $result['marked'] === $result['matched'] ? 'marked' : 'marked_some',
			'count'   => (string) $result['marked'],
			'skipped' => (string) ( $result['skipped'] + $result['failed'] ),
		);

		if ( 'overview' === $from ) {
			return Screens::url( Screens::OVERVIEW, $notice + array( 'edition' => $edition ) );
		}

		return Screens::url( Screens::TRANSLATIONS, $notice + $back->args() );
	}

	/**
	 * Mark the page and post translations that are not checked yet as up to
	 * date in every language besides the main one, each language in turn,
	 * as the Overview's one "not checked yet" row offers it: the same as
	 * `wp sitechorus mark-up-to-date --all-not-checked` for each language.
	 * One notice counts them all.
	 *
	 * @param Actor              $actor Who marks them.
	 * @param TranslationsFilter $back  The list to return to.
	 * @param string             $from  `overview` when the Overview asked.
	 * @return string Address with the result.
	 */
	private static function mark_not_checked_everywhere( Actor $actor, TranslationsFilter $back, string $from ): string {
		$marked  = 0;
		$matched = 0;
		$skipped = 0;

		foreach ( array_keys( self::not_checked_counts( $actor ) ) as $edition ) {
			$result   = ( new TranslationActions() )->mark_all_not_checked( $actor, $edition, false );
			$marked  += $result['marked'];
			$matched += $result['matched'];
			$skipped += $result['skipped'] + $result['failed'];
		}

		if ( 'overview' === $from ) {
			return Screens::url(
				Screens::OVERVIEW,
				array(
					'notice'  => $marked === $matched ? 'marked_all' : 'marked_all_some',
					'count'   => (string) $marked,
					'skipped' => (string) $skipped,
				)
			);
		}

		return Screens::url(
			Screens::TRANSLATIONS,
			array(
				'notice' => $marked === $matched ? 'marked' : 'marked_some',
				'count'  => (string) $marked,
			) + $back->args()
		);
	}

	/**
	 * Leave the checked rows untranslated in a language on purpose, or
	 * translate them after all, as `POST
	 * /content/{kind}/{id}/leave-untranslated` does for each. Rows that do
	 * not apply (they have a version there, or are not left untranslated)
	 * are left as they are; rows the person may not edit are skipped and
	 * counted.
	 *
	 * @param Actor              $actor   Who changes them.
	 * @param ObjectRef[]        $objects Checked rows.
	 * @phpstan-param list<ObjectRef> $objects
	 * @param string             $edition Language.
	 * @param bool               $left    Whether they stay untranslated.
	 * @param TranslationsFilter $back    The list to return to.
	 * @return string Address of the list with the result.
	 * @throws ServiceError When none could be changed.
	 */
	private static function leave( Actor $actor, array $objects, string $edition, bool $left, TranslationsFilter $back ): string {
		$target  = ( new EditionRegistry() )->get( $edition );
		$service = new LeftUntranslated();
		$changed = 0;
		$skipped = 0;
		$refusal = null;

		foreach ( self::leavable( $actor, $objects, $target->id, $left ) as $ref ) {
			try {
				$service->set( $actor, $ref, $target->id, $left );
				++$changed;
			} catch ( ServiceError $error ) {
				++$skipped;
				$refusal ??= $error;
			}
		}

		if ( 0 === $changed && null !== $refusal ) {
			throw $refusal;
		}

		return Screens::url(
			Screens::TRANSLATIONS,
			array(
				'notice'  => $left ? 'left' : 'unleft',
				'count'   => (string) $changed,
				'skipped' => (string) $skipped,
			) + $back->args()
		);
	}

	/**
	 * The rows a leave action applies to: without a version in the language
	 * (to leave them untranslated), or left untranslated by their own mark
	 * (to translate them after all).
	 *
	 * @param Actor       $actor   Who reads.
	 * @param ObjectRef[] $objects Rows.
	 * @phpstan-param list<ObjectRef> $objects
	 * @param string      $edition Language.
	 * @param bool        $left    Whether they are to stay untranslated.
	 * @return list<ObjectRef>
	 */
	private static function leavable( Actor $actor, array $objects, string $edition, bool $left ): array {
		$found = array();

		foreach ( array_chunk( $objects, ContentCatalog::MAX_INCLUDE ) as $chunk ) {
			foreach ( ObjectRef::KINDS as $kind ) {
				$ids = array_map( static fn ( ObjectRef $ref ): int => $ref->id, array_values( array_filter( $chunk, static fn ( ObjectRef $ref ): bool => $kind === $ref->kind ) ) );

				if ( array() === $ids ) {
					continue;
				}

				$items = ( new ContentCatalog() )->list(
					$actor,
					array(
						'kind'    => $kind,
						'include' => implode( ',', $ids ),
					),
					ContentCatalog::MAX_INCLUDE,
					null,
					false
				)['items'];

				foreach ( $items as $item ) {
					$entry = (array) ( ( (array) $item['translations'] )[ $edition ] ?? array() );
					$fits  = $left
						? TranslationState::STATUS_MISSING === ( $entry['status'] ?? null )
						: LeftUntranslated::BY_ITEM === ( $entry['left_untranslated_by'] ?? null );

					if ( $fits && ! GroupMeta::is_version( $item['role'] ) ) {
						$found[] = new ObjectRef( $kind, (int) $item['id'] );
					}
				}
			}//end foreach
		}//end foreach

		return $found;
	}

	/**
	 * Leave the checked rows out of a market language, or show them there
	 * again, as `POST /content/post/{id}/market-page` does for each. Rows
	 * that do not apply are left as they are; rows the person may not edit
	 * are skipped and counted.
	 *
	 * @param Actor              $actor   Who changes them.
	 * @param ObjectRef[]        $objects Checked rows.
	 * @phpstan-param list<ObjectRef> $objects
	 * @param string             $edition Market language.
	 * @param bool               $shown   Whether they are to be shown there.
	 * @param TranslationsFilter $back    The list to return to.
	 * @return string Address of the list with the result.
	 * @throws ServiceError When none could be changed.
	 */
	private static function market( Actor $actor, array $objects, string $edition, bool $shown, TranslationsFilter $back ): string {
		$target  = ( new EditionRegistry() )->get( $edition );
		$service = new MarketPages();
		$changed = 0;
		$skipped = 0;
		$refusal = null;

		foreach ( self::market_rows( $actor, $objects, $target->id, $shown ) as $ref ) {
			try {
				$service->set_shown( $actor, $ref, $target->id, $shown );
				++$changed;
			} catch ( ServiceError $error ) {
				++$skipped;
				$refusal ??= $error;
			}
		}

		if ( 0 === $changed && null !== $refusal ) {
			throw $refusal;
		}

		return Screens::url(
			Screens::TRANSLATIONS,
			array(
				'notice'  => $shown ? 'market_shown' : 'market_left',
				'count'   => (string) $changed,
				'skipped' => (string) $skipped,
			) + $back->args()
		);
	}

	/**
	 * The rows a market action applies to: pages the language shows as
	 * market pages (to leave them out), or pages only "Leave out of …" keeps
	 * out of it (to show them again). Originals and unlinked posts only.
	 *
	 * @param Actor       $actor   Who reads.
	 * @param ObjectRef[] $objects Rows.
	 * @phpstan-param list<ObjectRef> $objects
	 * @param string      $edition Market language.
	 * @param bool        $shown   Whether they are to be shown there.
	 * @return list<ObjectRef>
	 */
	private static function market_rows( Actor $actor, array $objects, string $edition, bool $shown ): array {
		$found = array();
		$posts = array_values( array_filter( $objects, static fn ( ObjectRef $ref ): bool => $ref->is_post() ) );

		foreach ( array_chunk( $posts, ContentCatalog::MAX_INCLUDE ) as $chunk ) {
			$items = ( new ContentCatalog() )->list(
				$actor,
				array(
					'kind'    => ObjectRef::POST,
					'include' => implode( ',', array_map( static fn ( ObjectRef $ref ): int => $ref->id, $chunk ) ),
				),
				ContentCatalog::MAX_INCLUDE,
				null,
				false
			)['items'];

			foreach ( $items as $item ) {
				$entry = (array) ( ( (array) $item['translations'] )[ $edition ] ?? array() );

				if ( ! GroupMeta::is_version( $item['role'] ) && self::shown_now( $item, $entry ) === ! $shown ) {
					$found[] = ObjectRef::post( (int) $item['id'] );
				}
			}
		}

		return $found;
	}

	/**
	 * Which market action a row offers in a language: true when it is
	 * shown there as a market page ("Leave out of …"), false when only its
	 * mark keeps it out ("Show in …"), null for neither. Posts only.
	 *
	 * @param array               $item  Row from `GET /content`.
	 * @phpstan-param Row $item
	 * @param array<string,mixed> $entry Its entry in the language.
	 * @return bool|null Whether it is shown there now.
	 */
	private static function shown_now( array $item, array $entry ): ?bool {
		if ( ObjectRef::POST !== $item['kind'] || null !== ( $entry['id'] ?? null ) ) {
			return null;
		}

		if ( TranslationState::STATUS_MARKET_PAGE === ( $entry['status'] ?? null ) ) {
			return true;
		}

		return MarketReasons::LEFT_OUT === ( $entry['market_reason'] ?? null ) ? false : null;
	}

	/**
	 * Make an adapted version of a page or post for a language, always as
	 * a draft, as `POST /content/post/{id}/translations` with the role
	 * `adaptation` does.
	 *
	 * @param Actor     $actor   Who makes it.
	 * @param ObjectRef $post    The page or post.
	 * @param string    $edition Language.
	 * @return string Address of the draft in its editor.
	 */
	private static function adapt( Actor $actor, ObjectRef $post, string $edition ): string {
		$report = ( new PostCopier() )->copy( $actor, $post->id, $edition, 'draft', false, true, role: GroupMeta::ROLE_ADAPTATION );

		return admin_url( 'post.php?action=edit&post=' . (int) $report['post_id'] );
	}

	/**
	 * Change what a page or post is among its versions, as `POST
	 * /content/post/{id}/role` does.
	 *
	 * @param Actor              $actor Who changes it.
	 * @param ObjectRef          $post  The page or post.
	 * @param string|null        $role  The role to give it; null ends "Only in …".
	 * @param TranslationsFilter $back  The list to return to.
	 * @return string Address of the list with the result.
	 */
	private static function change_role( Actor $actor, ObjectRef $post, ?string $role, TranslationsFilter $back ): string {
		( new PostRoles() )->set( $actor, $post, $role );

		return Screens::url(
			Screens::TRANSLATIONS,
			array(
				'notice' => 'role',
				'post'   => (string) $post->id,
			) + $back->args()
		);
	}

	/**
	 * The one page or post a form names.
	 *
	 * @param string $objects Objects, such as `post:41`.
	 * @return ObjectRef
	 * @throws ServiceError When it names none.
	 */
	private static function only_post( string $objects ): ObjectRef {
		$ref = self::refs( $objects )[0] ?? null;

		if ( null === $ref || ! $ref->is_post() ) {
			$refusal = ServiceError::not_found( 'sitechorus_object_not_found', __( 'This page or post does not exist.', 'sitechorus' ) );
			throw $refusal;
		}

		return $ref;
	}

	/**
	 * Mark the checked rows' translations into a language as up to date,
	 * as `POST /content/post/{id}/mark-up-to-date` does for each.
	 *
	 * @param Actor              $actor   Who marks them.
	 * @param ObjectRef[]        $objects Checked originals.
	 * @phpstan-param list<ObjectRef> $objects
	 * @param string             $edition Language.
	 * @param TranslationsFilter $back    The list to return to.
	 * @return string Address of the list with the result.
	 * @throws ServiceError When none could be marked.
	 */
	private static function mark( Actor $actor, array $objects, string $edition, TranslationsFilter $back ): string {
		$registry = new EditionRegistry();
		$registry->get( $edition );

		$marked  = 0;
		$skipped = 0;
		$refusal = null;
		$actions = new TranslationActions();

		foreach ( self::with_translation( $actor, $objects, $edition ) as $ref ) {
			try {
				$actions->mark_up_to_date( $actor, $ref->id, $edition, false );
				++$marked;
			} catch ( ServiceError $error ) {
				++$skipped;
				$refusal ??= $error;
			}
		}

		if ( 0 === $marked && null !== $refusal ) {
			throw $refusal;
		}

		return Screens::url(
			Screens::TRANSLATIONS,
			array(
				'notice'  => null === $refusal ? 'marked' : 'marked_some',
				'count'   => (string) $marked,
				'skipped' => (string) $skipped,
			) + $back->args()
		);
	}

	/**
	 * Link the picked rows as translations of each other, as `POST /groups`
	 * does. Refuses two rows in one language and rows of different kinds.
	 *
	 * @param Actor       $actor   Who links them.
	 * @param ObjectRef[] $members Picked rows.
	 * @phpstan-param list<ObjectRef> $members
	 * @param string      $edition The list's language, to return to.
	 * @return string Address of the list with the result.
	 * @throws ServiceError When the rows cannot be linked.
	 */
	private static function link( Actor $actor, array $members, string $edition ): string {
		if ( count( $members ) < 2 ) {
			$refusal = ServiceError::invalid( 'sitechorus_invalid_parameter', __( 'Pick at least two rows to link: one per language.', 'sitechorus' ), array( 'field' => 'members' ) );
			throw $refusal;
		}

		$kinds = array_unique( array_map( static fn ( ObjectRef $ref ): string => $ref->kind, $members ) );

		if ( count( $kinds ) > 1 ) {
			$refusal = ServiceError::invalid( 'sitechorus_invalid_parameter', __( 'Link posts with posts and terms with terms.', 'sitechorus' ), array( 'field' => 'members' ) );
			throw $refusal;
		}

		$catalog   = new ContentCatalog();
		$languages = array();

		foreach ( $members as $ref ) {
			$item                                     = $catalog->get( $actor, $ref );
			$languages[ (string) $item['edition'] ][] = (string) $item['title'];
		}

		foreach ( $languages as $id => $titles ) {
			if ( count( $titles ) > 1 ) {
				$name    = ( new EditionRegistry() )->find( $id )->name ?? $id;
				$refusal = ServiceError::invalid(
					'sitechorus_invalid_parameter',
					/* translators: 1: Titles, 2: Language name. */
					sprintf( __( '%1$s are both in %2$s. Pick one row per language.', 'sitechorus' ), wp_sprintf_l( '%l', array_map( static fn ( string $title ): string => '"' . $title . '"', $titles ) ), $name ),
					array( 'field' => 'members' )
				);
				throw $refusal;
			}
		}

		( new TranslationGroups() )->link( $actor, (string) reset( $kinds ), array_map( static fn ( ObjectRef $ref ): array => array( 'id' => $ref->id ), $members ) );

		return Screens::url(
			Screens::TRANSLATIONS,
			array(
				'edition' => $edition,
				'notice'  => 'linked',
				'count'   => (string) count( $members ),
			)
		);
	}

	/**
	 * Render the screen or one of its dialogs.
	 */
	public static function render(): void {
		if ( ! current_user_can( Capabilities::TRANSLATE ) ) {
			wp_die( esc_html__( 'You do not have permission to see the translations of this site.', 'sitechorus' ), '', array( 'response' => 403 ) );
		}

		$registry = new EditionRegistry();

		if ( count( $registry->all() ) < 2 ) {
			self::render_without_language();
			return;
		}

		switch ( Ui::query_arg( 'view' ) ) {
			case 'translate':
				TranslatePage::render( $registry );
				return;
			case 'mark':
				self::render_mark( $registry );
				return;
			case 'link':
				self::render_link( $registry );
				return;
			case 'leave':
				self::render_leave( $registry );
				return;
			case 'market':
				self::render_market( $registry );
				return;
			case 'adapt':
				self::render_adapt( $registry );
				return;
			case 'role':
				self::render_role( $registry );
				return;
		}//end switch

		self::render_list( $registry );
	}

	/**
	 * A site with one language: nothing to translate into yet.
	 */
	private static function render_without_language(): void {
		Ui::page_start( __( 'Translations', 'sitechorus' ), array( 'intro' => __( 'Each row is an original with its versions. Filter by language and status, then translate or update in one go.', 'sitechorus' ) ) );
		echo '<section class="sc-card">';
		Ui::empty_state(
			__( 'Add a language first.', 'sitechorus' ),
			current_user_can( Capabilities::MANAGE )
				? __( 'Translations list your pages, posts and terms with their versions once your site has a second language.', 'sitechorus' )
				: __( 'Translations list your pages, posts and terms with their versions once your site has a second language. Ask an administrator to add one.', 'sitechorus' ),
			current_user_can( Capabilities::MANAGE ) ? Screens::url( Screens::LANGUAGES, array( 'view' => 'add' ) ) : '',
			__( 'Add a language', 'sitechorus' ),
			true,
			true
		);
		echo '</section>';
		Ui::page_end( array( 'wp sitechorus editions create <id> --language=<tag> --locale=<locale> --name=<name>' ), array( 'POST /wp-json/sitechorus/v1/editions' ) );
	}

	/**
	 * The list: header, filters, chips, bulk actions, table and pagination.
	 *
	 * @param EditionRegistry $registry Editions.
	 */
	private static function render_list( EditionRegistry $registry ): void {
		$actor  = Actor::current();
		$filter = TranslationsFilter::from_args( Ui::query_args( TranslationsFilter::ARGS ), $registry, get_current_user_id() );
		$filter->remember( get_current_user_id() );

		$edition  = $filter->edition;
		$main     = $registry->main();
		$columns  = array_values( array_filter( $registry->all(), static fn ( Edition $other ): bool => $other->id !== $main->id || $other->id === $edition?->id ) );
		$request  = TranslateRequest::filter( $filter, 'translations' );
		$coverage = new Coverage( $registry );
		$counts   = self::chip_counts( $actor, $coverage, $filter );
		$page     = self::page( $actor, $filter );
		$name     = null === $edition ? '' : $edition->name;
		$market   = self::shows_market_pages( $edition, $registry );

		Ui::page_start(
			__( 'Translations', 'sitechorus' ),
			array(
				'action'            => $request->url(),
				'action_label'      => __( 'Translate…', 'sitechorus' ),
				'action_attributes' => array(
					'data-sitechorus-translate' => (string) wp_json_encode( $request->dialog_data() ),
					'aria-haspopup'             => 'dialog',
				),
				'intro'             => __( 'Each row is an original with its versions. Filter by language and status, then translate or update in one go.', 'sitechorus' ),
			)
		);

		self::render_notices( $name, $edition );
		self::render_filters( $registry, $filter, $columns );

		$chips = array();
		foreach ( TranslationsFilter::CHIPS as $chip ) {
			// Only a language that shows market pages has the chip, or a list that asks for it.
			if ( TranslationState::STATUS_MARKET_PAGE === $chip && ! $market && $chip !== $filter->chip && 0 === $counts[ $chip ] ) {
				continue;
			}

			$chips[] = array(
				'label'   => self::chip_label( $chip ),
				'count'   => $counts[ $chip ],
				'url'     => Screens::url( Screens::TRANSLATIONS, $filter->with_chip( $chip )->args() ),
				// "All" ends a list of named originals.
				'current' => $chip === $filter->chip && array() === $filter->included,
			);
		}

		Ui::chip_filters( '', $chips );

		$extras = array() === $filter->included ? self::list_extras_sentence( $actor, $coverage, $filter ) : '';

		if ( array() !== $filter->included ) {
			echo '<p class="sc-muted sc-small sc-list-extras">' . esc_html__( 'This list shows only the pages you came to review.', 'sitechorus' ) . ' ';
			Ui::link( Screens::url( Screens::TRANSLATIONS, $filter->with_chip( 'all' )->args() ), __( 'Show all', 'sitechorus' ), 'link' );
			echo '</p>';
		}

		if ( '' !== $extras ) {
			echo '<p class="sc-muted sc-small sc-list-extras">' . esc_html( $extras ) . '</p>';
		}

		echo '<section class="sc-card" aria-labelledby="sitechorus-translations-title"><h2 id="sitechorus-translations-title" class="screen-reader-text">' . esc_html__( 'Originals and their versions', 'sitechorus' ) . '</h2>';

		if ( array() === $page['items'] ) {
			self::render_empty( $filter, $name );
			echo '</section>';
			self::render_footer( $filter );
			return;
		}

		$translating = self::translating( $page['items'] );

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" data-sitechorus-bulk-form>';
		echo '<input type="hidden" name="page" value="' . esc_attr( Screens::TRANSLATIONS ) . '" />';

		// The list's filter goes along, so the dialog and its result come back to this list.
		foreach ( $filter->args() as $arg => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $arg ) . '" value="' . esc_attr( $value ) . '" />';
		}

		$matching = self::chip_total( $counts, $filter );

		echo '<div class="sc-actions-bar sc-bulk" data-sitechorus-bulk-bar>';
		echo '<label class="screen-reader-text" for="sitechorus-bulk">' . esc_html__( 'Bulk actions', 'sitechorus' ) . '</label>';
		echo '<select id="sitechorus-bulk" name="bulk"><option value="">' . esc_html__( 'Bulk actions', 'sitechorus' ) . '</option>';
		echo '<option value="translate">' . esc_html__( 'Translate…', 'sitechorus' ) . '</option>';
		echo '<option value="again">' . esc_html__( 'Translate again…', 'sitechorus' ) . '</option>';
		echo '<option value="mark">' . esc_html__( 'Mark as up to date', 'sitechorus' ) . '</option>';
		echo '<option value="leave">' . esc_html__( 'Leave untranslated', 'sitechorus' ) . '</option>';
		echo '<option value="unleave">' . esc_html__( 'Translate after all', 'sitechorus' ) . '</option>';

		if ( $market && null !== $edition ) {
			echo '<option value="market_out">' . esc_html( Labels::market_action( $edition, true ) ) . '</option>';
			echo '<option value="market_in">' . esc_html( Labels::market_action( $edition, false ) ) . '</option>';
		}

		echo '<option value="link">' . esc_html__( 'Link as translations…', 'sitechorus' ) . '</option></select> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Apply', 'sitechorus' ) . '</button>';
		echo '<span class="sc-muted sc-small" data-sitechorus-bulk-count aria-live="polite"></span>';

		// After the page's rows are all checked: everything the filter lists, on every page.
		if ( $matching > count( $page['items'] ) ) {
			/* translators: %s: Number of items the filter lists. */
			echo '<label class="sc-select-matching" data-sitechorus-select-matching hidden><input type="checkbox" name="all" value="1" /> ' . esc_html( sprintf( _n( 'Select all %s that matches', 'Select all %s that match', $matching, 'sitechorus' ), number_format_i18n( $matching ) ) ) . '</label>';
		}

		if ( array() !== $translating ) {
			echo '<a class="button-link" href="' . esc_url( Screens::url( Screens::TRANSLATIONS, $filter->args() ) ) . '" data-sitechorus-no-js>' . esc_html__( 'Refresh', 'sitechorus' ) . '</a>';
		}

		echo '</div>';

		$table_columns = array(
			array(
				'label'      => __( 'Select all on this page', 'sitechorus' ),
				'class'      => 'sc-check',
				'hidden'     => true,
				'select_all' => 'sitechorus-select-page',
			),
			array( 'label' => __( 'Title', 'sitechorus' ) ),
		);

		foreach ( $columns as $column ) {
			$table_columns[] = array( 'label' => $column->name );
		}

		$table_columns[] = array( 'label' => __( 'Changed', 'sitechorus' ) );

		Ui::table_start(
			$table_columns,
			__( 'Originals and their versions', 'sitechorus' ),
			count( $columns ) > 6,
			array(
				'data-sitechorus-translations' => (string) wp_json_encode( self::chip_templates( $columns ) ),
			)
		);

		foreach ( $page['items'] as $item ) {
			self::render_row( $item, $columns, $edition, $translating, $filter );
		}

		Ui::table_end();
		echo '</form>';

		self::render_pagination( $filter, $page['next'] );
		echo '</section>';
		self::render_footer( $filter );
	}

	/**
	 * Result notices after a redirect, and the refusal of a change.
	 *
	 * @param string       $name    Name of the list's language.
	 * @param Edition|null $edition The list's language.
	 */
	private static function render_notices( string $name, ?Edition $edition = null ): void {
		$count    = (int) Ui::query_arg( 'count' );
		$copied   = (int) Ui::query_arg( 'copied' );
		$skipped  = (int) Ui::query_arg( 'skipped' );
		$stripped = (int) Ui::query_arg( 'stripped' );
		$copy     = sprintf(
			/* translators: 1: Number of items, 2: Language name. */
			_n( 'Copied %1$s item into %2$s as a draft.', 'Copied %1$s items into %2$s as drafts.', $copied, 'sitechorus' ),
			number_format_i18n( $copied ),
			'' === $name ? __( 'the other languages', 'sitechorus' ) : $name
		);

		if ( $skipped > 0 ) {
			/* translators: %s: Number of items. */
			$copy .= ' ' . sprintf( _n( '%s already had a version and was left as it is.', '%s already had a version and were left as they are.', $skipped, 'sitechorus' ), number_format_i18n( $skipped ) );
		}

		if ( $stripped > 0 ) {
			/* translators: %s: Number of copies. */
			$copy .= ' ' . sprintf( _n( 'WordPress removed HTML from %s copy, because you may not publish that HTML. An update by someone who may publish any HTML puts it back.', 'WordPress removed HTML from %s copies, because you may not publish that HTML. An update by someone who may publish any HTML puts it back.', $stripped, 'sitechorus' ), number_format_i18n( $stripped ) );
		}

		Ui::result_notice(
			array(
				'copied'       => array( 0 === $stripped ? 'success' : 'warning', $copy ),
				/* translators: %s: Number of items. */
				'copied_some'  => array( 'warning', $copy . ' ' . sprintf( _n( '%s item could not be copied; you may not have the rights for it.', '%s items could not be copied; you may not have the rights for them.', (int) Ui::query_arg( 'refused' ), 'sitechorus' ), number_format_i18n( (int) Ui::query_arg( 'refused' ) ) ) ),
				/* translators: %s: Number of translations. */
				'marked'       => array( 'success', sprintf( _n( 'Marked %s translation as up to date.', 'Marked %s translations as up to date.', $count, 'sitechorus' ), number_format_i18n( $count ) ) ),
				/* translators: %s: Number of translations. */
				'marked_some'  => array( 'warning', sprintf( _n( 'Marked %s translation as up to date. The others could not be marked; open them to see why.', 'Marked %s translations as up to date. The others could not be marked; open them to see why.', $count, 'sitechorus' ), number_format_i18n( $count ) ) ),
				/* translators: 1: Number of items, 2: Language name. */
				'left'         => array( 0 === $skipped ? 'success' : 'warning', sprintf( _n( 'Left %1$s item untranslated in %2$s.', 'Left %1$s items untranslated in %2$s.', $count, 'sitechorus' ), number_format_i18n( $count ), $name ) . self::skipped_sentence( $skipped ) ),
				/* translators: 1: Number of items, 2: Language name. */
				'unleft'       => array( 0 === $skipped ? 'success' : 'warning', sprintf( _n( '%1$s item is missing in %2$s again, so it will be translated.', '%1$s items are missing in %2$s again, so they will be translated.', $count, 'sitechorus' ), number_format_i18n( $count ), $name ) . self::skipped_sentence( $skipped ) ),
				/* translators: 1: Number of items, 2: Language name, such as "German (Austria)", 3: Name of the language that stands in, such as "German", or "German (Austria) or German". */
				'market_left'  => array( 0 === $skipped ? 'success' : 'warning', sprintf( _n( 'Left %1$s item out of %2$s. It stays at its %3$s address.', 'Left %1$s items out of %2$s. They stay at their %3$s address.', $count, 'sitechorus' ), number_format_i18n( $count ), $name, null === $edition ? '' : LaunchFacts::stand_in_name( $edition ) ) . self::skipped_sentence( $skipped ) ),
				/* translators: 1: Language name, such as "German (Austria)", 2: Number of items. */
				'market_shown' => array( 0 === $skipped ? 'success' : 'warning', sprintf( _n( '%1$s shows %2$s item again.', '%1$s shows %2$s items again.', $count, 'sitechorus' ), $name, number_format_i18n( $count ) ) . self::skipped_sentence( $skipped ) ),
				/* translators: %s: Number of items. */
				'linked'       => array( 'success', sprintf( _n( 'Linked %s item as translations of each other.', 'Linked %s items as translations of each other.', $count, 'sitechorus' ), number_format_i18n( $count ) ) ),
				'none_checked' => array( 'info', __( 'Check the rows first, then choose what to do with them.', 'sitechorus' ) ),
			)
		);

		self::render_role_notice();

		if ( null !== self::$error ) {
			Ui::notice( 'error', self::$error->getMessage() );
		}
	}

	/**
	 * What a page or post is now, after its role changed: "Made the German
	 * (Austria) version of "Coffee grinders" an adapted version. Runs no
	 * longer update it."
	 */
	private static function render_role_notice(): void {
		$post = (int) Ui::query_arg( 'post' );

		if ( 'role' !== Ui::query_arg( 'notice' ) || $post < 1 || ! current_user_can( 'edit_post', $post ) ) {
			return;
		}

		$sentences = ( new PostRoles() )->outcome( ObjectRef::post( $post ) );

		if ( array() !== $sentences ) {
			Ui::notice( 'success', implode( ' ', $sentences ) );
		}
	}

	/**
	 * " 2 could not be changed; you may not have the rights for them.", or
	 * nothing.
	 *
	 * @param int $skipped Items skipped.
	 * @return string
	 */
	private static function skipped_sentence( int $skipped ): string {
		/* translators: %s: Number of items. */
		return $skipped > 0 ? ' ' . sprintf( _n( '%s could not be changed; you may not have the rights for it.', '%s could not be changed; you may not have the rights for them.', $skipped, 'sitechorus' ), number_format_i18n( $skipped ) ) : '';
	}

	/**
	 * The filter row: a `GET` form.
	 *
	 * @param EditionRegistry    $registry Editions.
	 * @param TranslationsFilter $filter   Filter.
	 * @param array              $columns  Languages besides the main one, and the main one when the list is about it.
	 * @phpstan-param list<Edition> $columns
	 */
	private static function render_filters( EditionRegistry $registry, TranslationsFilter $filter, array $columns ): void {
		$languages = array();
		foreach ( $columns as $column ) {
			$languages[ $column->id ] = $column->name;
		}

		$types = array( '' => __( 'All', 'sitechorus' ) );
		$known = new TranslatableTypes();

		foreach ( $known->post_types() as $type ) {
			$types[ 'post:' . $type ] = Labels::content_type( ObjectRef::POST, $type );
		}

		foreach ( $known->taxonomies() as $taxonomy ) {
			$types[ 'term:' . $taxonomy ] = Labels::content_type( ObjectRef::TERM, $taxonomy );
		}

		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '" class="sc-filters" role="search">';
		echo '<input type="hidden" name="page" value="' . esc_attr( Screens::TRANSLATIONS ) . '" />';

		if ( 'all' !== $filter->chip ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( $filter->chip ) . '" />';
		}

		Ui::select( 'edition', __( 'In language', 'sitechorus' ), $languages, null === $filter->edition ? '' : $filter->edition->id );
		Ui::select( 'type', __( 'Content', 'sitechorus' ), $types, '' === $filter->type ? '' : $filter->kind . ':' . $filter->type );
		Ui::field( 'search', __( 'Search titles', 'sitechorus' ), $filter->search, '', '', array(), 'search' );

		$authors = array( '' => __( 'Anyone', 'sitechorus' ) );
		foreach ( get_users(
			array(
				'has_published_posts' => true,
				'fields'              => array( 'ID', 'display_name' ),
				'orderby'             => 'display_name',
				'number'              => 100,
			)
		) as $user ) {
			$authors[ (string) $user->ID ] = (string) $user->display_name;
		}

		// The languages of the originals: one, or several as the offer to translate a language again names them.
		$originals = array( '' => __( 'Any language', 'sitechorus' ) );
		foreach ( $registry->all() as $known ) {
			$originals[ $known->id ] = $known->name;
		}

		if ( count( $filter->sources ) > 1 ) {
			$originals[ implode( ',', $filter->sources ) ] = wp_sprintf_l( '%l', array_map( static fn ( string $id ): string => $registry->get( $id )->name, $filter->sources ) );
		}

		Ui::disclosure_start( 'translations-more-filters', __( 'More filters', 'sitechorus' ), '' !== $filter->changed_after || $filter->author > 0 || array() !== $filter->sources );
		Ui::field( 'changed_after', __( 'Changed after', 'sitechorus' ), $filter->changed_after, '', '', array(), 'date' );
		Ui::select( 'author', __( 'Author', 'sitechorus' ), $authors, $filter->author > 0 ? (string) $filter->author : '' );
		Ui::select( 'source_edition', __( 'Originals in', 'sitechorus' ), $originals, implode( ',', $filter->sources ) );
		Ui::disclosure_end();

		echo '<div class="sc-field sc-filters-submit"><button type="submit" class="button">' . esc_html__( 'Filter', 'sitechorus' ) . '</button></div>';
		echo '</form>';
	}

	/**
	 * Counts of the chips for the filter's language (and content type),
	 * from the coverage, for the originals the list shows: those written in
	 * the languages of "Originals in" (`source_edition`) when it narrows
	 * the list, with their market pages, and the unlinked items written in
	 * the list's language only when that language is one of them.
	 *
	 * @param Actor              $actor    Who reads.
	 * @param Coverage           $coverage Coverage counter.
	 * @param TranslationsFilter $filter   Filter.
	 * @return array<string,int> By chip.
	 */
	private static function chip_counts( Actor $actor, Coverage $coverage, TranslationsFilter $filter ): array {
		$counts = array_fill_keys( TranslationsFilter::CHIPS, 0 );

		if ( null === $filter->edition ) {
			return $counts;
		}

		// "All" also lists the unlinked items written in the language, so they can be linked.
		$counts['all'] = $coverage->unlinked_in( $actor, $filter->edition->id, $filter->kind, $filter->type, $filter->sources );

		// The list shows site parts and unpublished originals, so its chips count them too.
		foreach ( self::filtered_rows( $actor, $coverage, $filter, true, true ) as $row ) {
			$counts['all']               += (int) $row['total'];
			$counts['missing']           += (int) $row['missing'];
			$counts['outdated']          += (int) $row['outdated'];
			$counts['decision']          += (int) $row['conflicts'];
			$counts['draft']             += (int) $row['draft'];
			$counts['unknown_baseline']  += (int) $row['unknown_baseline'];
			$counts['up_to_date']        += (int) $row['up_to_date'];
			$counts['left_untranslated'] += (int) $row['left_untranslated'];
			$counts['market_page']       += (int) $row['market_pages'];
		}

		return $counts;
	}

	/**
	 * The coverage rows of the filter's language (and content type), for
	 * the originals written in the filter's languages of the originals.
	 *
	 * @param Actor              $actor       Who reads.
	 * @param Coverage           $coverage    Coverage counter.
	 * @param TranslationsFilter $filter      Filter, with a language.
	 * @param bool               $site_parts  Whether to count site parts.
	 * @param bool               $unpublished Whether to count unpublished originals.
	 * @return list<array<string,mixed>>
	 */
	private static function filtered_rows( Actor $actor, Coverage $coverage, TranslationsFilter $filter, bool $site_parts, bool $unpublished ): array {
		$by      = '' === $filter->type ? Coverage::BY_EDITION : Coverage::BY_TYPE;
		$edition = null === $filter->edition ? '' : $filter->edition->id;

		return array_values(
			array_filter(
				$coverage->rows( $actor, $by, $site_parts, $unpublished, $filter->sources ),
				static fn ( array $row ): bool => $row['edition'] === $edition && ( '' === $filter->type || ( $row['kind'] === $filter->kind && $row['type'] === $filter->type ) )
			)
		);
	}

	/**
	 * What the list shows besides the published content the Overview
	 * counts, for the filter's language (and content type): site parts,
	 * unpublished originals and unlinked items written only in the
	 * language. The site parts and unpublished originals are the
	 * difference between the coverage with and without them.
	 *
	 * @param Actor              $actor    Who reads.
	 * @param Coverage           $coverage Coverage counter.
	 * @param TranslationsFilter $filter   Filter.
	 * @return array{site_parts:int,unpublished:int,unlinked:int}
	 */
	private static function list_extras( Actor $actor, Coverage $coverage, TranslationsFilter $filter ): array {
		$extras = array(
			'site_parts'  => 0,
			'unpublished' => 0,
			'unlinked'    => 0,
		);

		if ( null === $filter->edition ) {
			return $extras;
		}

		$total = static fn ( array $rows ): int => array_sum( array_map( static fn ( array $row ): int => (int) $row['total'], $rows ) );
		$all   = $total( self::filtered_rows( $actor, $coverage, $filter, true, true ) );
		$parts = $total( self::filtered_rows( $actor, $coverage, $filter, true, false ) );

		$extras['site_parts']  = $parts - $total( self::filtered_rows( $actor, $coverage, $filter, false, false ) );
		$extras['unpublished'] = $all - $parts;
		$extras['unlinked']    = $coverage->unlinked_in( $actor, $filter->edition->id, $filter->kind, $filter->type, $filter->sources );

		return $extras;
	}

	/**
	 * The muted sentence under the chips that names what the list shows
	 * besides the Overview's published content, only the items that exist.
	 * Empty when there are none.
	 *
	 * @param Actor              $actor    Who reads.
	 * @param Coverage           $coverage Coverage counter.
	 * @param TranslationsFilter $filter   Filter.
	 * @return string
	 */
	private static function list_extras_sentence( Actor $actor, Coverage $coverage, TranslationsFilter $filter ): string {
		$extras = self::list_extras( $actor, $coverage, $filter );
		$parts  = array();

		if ( $extras['unpublished'] > 0 ) {
			/* translators: %s: Number of originals that are not published. */
			$parts[] = sprintf( _n( '%s unpublished original', '%s unpublished originals', $extras['unpublished'], 'sitechorus' ), number_format_i18n( $extras['unpublished'] ) );
		}

		if ( $extras['unlinked'] > 0 && null !== $filter->edition ) {
			/* translators: 1: Number of items, 2: Language name, such as "German". */
			$parts[] = sprintf( _n( '%1$s item written only in %2$s', '%1$s items written only in %2$s', $extras['unlinked'], 'sitechorus' ), number_format_i18n( $extras['unlinked'] ), $filter->edition->name );
		}

		// Site parts come last, so their "such as" never runs into the next item.
		if ( $extras['site_parts'] > 0 ) {
			/* translators: %s: Number of site parts. */
			$parts[] = sprintf( _n( '%s site part, such as a template or menu', '%s site parts, such as templates and menus', $extras['site_parts'], 'sitechorus' ), number_format_i18n( $extras['site_parts'] ) );
		}

		if ( array() === $parts ) {
			return '';
		}

		$list = match ( count( $parts ) ) {
			1 => $parts[0],
			/* translators: 1: A kind of items, such as "4 unpublished originals", 2: Another kind of items. */
			2 => sprintf( __( '%1$s and %2$s', 'sitechorus' ), $parts[0], $parts[1] ),
			/* translators: 1: A kind of items, such as "4 unpublished originals", 2: Another kind of items, 3: The last kind of items, such as "13 site parts, such as templates and menus". */
			default => sprintf( __( '%1$s, %2$s and %3$s', 'sitechorus' ), $parts[0], $parts[1], $parts[2] ),
		};

		/* translators: %s: The kinds of items, such as "4 unpublished originals and 2 items written only in German". */
		return sprintf( __( 'This list also shows %s.', 'sitechorus' ), $list ) . ' ' . __( 'The Overview counts published content only.', 'sitechorus' );
	}

	/**
	 * The number of items the current filter lists, from the chip counts:
	 * the count of the active chip, which "Select all that match" offers.
	 * Unknown while a search, author, date, the originals' languages or
	 * named originals narrow the list.
	 *
	 * @param array<string,int>  $counts Counts by chip.
	 * @param TranslationsFilter $filter Filter.
	 * @return int
	 */
	private static function chip_total( array $counts, TranslationsFilter $filter ): int {
		if ( '' !== $filter->search || $filter->author > 0 || '' !== $filter->changed_after || array() !== $filter->sources || array() !== $filter->included ) {
			return 0;
		}

		return $counts[ $filter->chip ] ?? 0;
	}

	/**
	 * One page of rows, `GET /content` with the filter and the cursor.
	 *
	 * @param Actor              $actor  Who reads.
	 * @param TranslationsFilter $filter Filter.
	 * @return array{items:list<Row>,next:?string}
	 */
	private static function page( Actor $actor, TranslationsFilter $filter ): array {
		$after  = null;
		$cursor = Ui::query_arg( 'cursor' );

		if ( '' !== $cursor ) {
			try {
				$position = Cursor::decode( $cursor, ContentController::CURSOR, array( 'kind', 'id' ) );

				if ( in_array( $position['kind'], ObjectRef::KINDS, true ) && is_int( $position['id'] ) ) {
					$after = array(
						'kind' => (string) $position['kind'],
						'id'   => $position['id'],
					);
				}
			} catch ( ServiceError $error ) {
				$after = null;
			}
		}

		try {
			$page = ( new ContentCatalog() )->list( $actor, $filter->content_filters(), self::PAGE_SIZE, $after );
		} catch ( ServiceError $error ) {
			self::$error = $error;

			return array(
				'items' => array(),
				'next'  => null,
			);
		}

		return array(
			'items' => $page['items'],
			'next'  => null === $page['next'] ? null : Cursor::encode( ContentController::CURSOR, $page['next'] ),
		);
	}

	/**
	 * The pairs of the rows a run is working on.
	 *
	 * @param array $items Rows.
	 * @phpstan-param list<Row> $items
	 * @return array<string,true> Keys `<kind>:<id>|<edition>`.
	 */
	private static function translating( array $items ): array {
		$ids = array();

		foreach ( $items as $item ) {
			$ids[ (string) $item['kind'] ][] = (int) $item['id'];
		}

		$table = new JobItemsTable();
		$pairs = array();

		foreach ( $ids as $kind => $list ) {
			$pairs += $table->in_progress_for( $kind, $list );
		}

		return $pairs;
	}

	/**
	 * One row.
	 *
	 * @param array              $item        Row from `GET /content`.
	 * @phpstan-param Row $item
	 * @param array              $columns     Languages besides the main one.
	 * @phpstan-param list<Edition> $columns
	 * @param Edition|null       $edition     The list's language.
	 * @param array<string,true> $translating Pairs a run is working on.
	 * @param TranslationsFilter $filter      The list's filter.
	 */
	private static function render_row( array $item, array $columns, ?Edition $edition, array $translating, TranslationsFilter $filter ): void {
		$kind  = (string) $item['kind'];
		$id    = (int) $item['id'];
		$title = '' === (string) $item['title'] ? __( '(no title)', 'sitechorus' ) : (string) $item['title'];
		$key   = $kind . ':' . $id;
		$words = (int) $item['words'];
		$links = (array) $item['links'];
		$state = null === $edition ? null : (array) ( ( (array) $item['translations'] )[ $edition->id ] ?? array() );
		$warm  = null !== $state && ( (int) ( $state['conflicts'] ?? 0 ) > 0 );

		echo '<tr data-sitechorus-row="' . esc_attr( $key ) . '" data-sitechorus-type="' . esc_attr( (string) $item['type'] ) . '"' . ( $warm ? ' class="sc-attention"' : '' ) . '>';
		echo '<td class="sc-check"><input type="checkbox" name="rows[]" value="' . esc_attr( $key ) . '" id="' . esc_attr( 'sitechorus-row-' . $kind . '-' . $id ) . '" /><label class="screen-reader-text" for="' . esc_attr( 'sitechorus-row-' . $kind . '-' . $id ) . '">' . esc_html( $title ) . '</label></td>';

		Ui::cell_start( __( 'Title', 'sitechorus' ), 'sc-title-cell' );
		echo '<a class="sc-strong" href="' . esc_url( (string) $links['admin'] ) . '">' . esc_html( $title ) . '</a>';
		echo '<div class="sc-muted sc-small">' . esc_html( self::type_name( $kind, (string) $item['type'] ) );

		if ( $words > 0 ) {
			/* translators: %s: Number of words. */
			echo ' &middot; ' . esc_html( sprintf( _n( '%s word', '%s words', $words, 'sitechorus' ), number_format_i18n( $words ) ) );
		}

		echo '</div>';
		self::render_row_actions( $item, $edition, $title, $filter );
		echo '</td>';

		foreach ( $columns as $column ) {
			Ui::cell_start( $column->name, 'sc-lang-cell' );
			echo '<span data-sitechorus-chip="' . esc_attr( $column->id ) . '">';

			if ( (string) $item['edition'] === $column->id ) {
				echo '<span class="sc-muted sc-small">' . esc_html__( 'Original', 'sitechorus' ) . '</span>';
			} else {
				$entry = (array) ( ( (array) $item['translations'] )[ $column->id ] ?? array() );
				self::render_chip( $item, $column, $entry, isset( $translating[ $key . '|' . $column->id ] ), $title );
				self::render_role_name( $entry );

				if ( ! isset( $translating[ $key . '|' . $column->id ] ) ) {
					NotInMarket::render_line( NotInMarket::line( $entry, $kind, (string) $item['type'], $column ) );
				}
			}

			echo '</span></td>';
		}

		$modified = is_string( $item['modified_at'] ?? null ) ? (int) strtotime( $item['modified_at'] ) : 0;
		Ui::cell_start( __( 'Changed', 'sitechorus' ), 'sc-muted' );

		if ( $modified > 0 ) {
			/* translators: %s: Time span, such as "2 days". */
			echo '<time datetime="' . esc_attr( (string) $item['modified_at'] ) . '">' . esc_html( sprintf( __( '%s ago', 'sitechorus' ), human_time_diff( $modified ) ) ) . '</time>';
		} else {
			echo '<span aria-hidden="true">&ndash;</span><span class="screen-reader-text">' . esc_html__( 'Not recorded', 'sitechorus' ) . '</span>';
		}

		echo '</td></tr>';
	}

	/**
	 * A language cell's chip, linked to the next step of its status
	 * (`ux.md` 5.3): Missing → Translate this one, Outdated → What changed,
	 * Needs a decision → Side by side, Draft → the draft in the editor, Up
	 * to date and Not checked yet → Side by side, Market page → the page
	 * there. Terms link to the term. An outdated chip counts the parts the
	 * translation needs when its record knows them ("Outdated · 3 parts",
	 * the entry's `changed_parts`).
	 *
	 * @param array               $item        Row.
	 * @phpstan-param Row $item
	 * @param Edition             $column      Language of the cell.
	 * @param array<string,mixed> $entry       The row's member in that language.
	 * @param bool                $translating Whether a run is working on it.
	 * @param string              $title       The row's title, for screen readers.
	 */
	private static function render_chip( array $item, Edition $column, array $entry, bool $translating, string $title ): void {
		/* translators: 1: Title, 2: Language name. */
		$subject = sprintf( __( '%1$s in %2$s', 'sitechorus' ), $title, $column->name );

		if ( $translating ) {
			Ui::chip( 'info', __( 'Translating', 'sitechorus' ), Screens::url( Screens::JOBS, array( 'status' => 'running' ) ), $subject, true );
			return;
		}

		$status = (string) ( $entry['status'] ?? 'missing' );
		$chip   = (int) ( $entry['conflicts'] ?? 0 ) > 0 ? 'decision' : $status;

		if ( TranslationState::STATUS_LEFT_UNTRANSLATED === $chip ) {
			$chip = match ( $entry['left_untranslated_by'] ?? null ) {
				LeftUntranslated::BY_MARKET      => self::CHIP_NOT_IN_MARKET,
				LeftUntranslated::BY_MARKET_ONLY => self::CHIP_ONLY_IN,
				default                          => $chip,
			};
		}

		$url = self::chip_url( $item, $column, $entry, $chip );

		if ( in_array( $chip, array( 'missing', TranslationState::STATUS_LEFT_UNTRANSLATED, self::CHIP_NOT_IN_MARKET, self::CHIP_ONLY_IN ), true ) ) {
			// Translating an item left untranslated on purpose is an explicit choice, and takes the mark back; one left out of a market, or kept only in its own language, gets a version of its own.
			$request  = TranslateRequest::objects( array( new ObjectRef( (string) $item['kind'], (int) $item['id'] ) ), array( $column->id ), 'translations' );
			$original = Labels::language( (string) $item['edition'] );
			$label    = match ( $chip ) {
				'missing' => __( 'Missing', 'sitechorus' ),
				self::CHIP_NOT_IN_MARKET => Labels::not_in_market(),
				self::CHIP_ONLY_IN => Labels::only_in( $original ),
				default => Labels::left_in( $original ),
			};

			echo '<a class="sc-chip sc-chip--' . esc_attr( self::chip_tone( $chip ) ) . '" href="' . esc_url( $request->url() ) . '" data-sitechorus-translate="' . esc_attr( (string) wp_json_encode( $request->dialog_data( $title ) ) ) . '" aria-haspopup="dialog">' . esc_html( $label ) . '<span class="screen-reader-text"> ' . esc_html( $subject ) . '</span></a>';
			return;
		}

		$parts = $entry['changed_parts'] ?? null;
		$label = 'outdated' === $chip && is_int( $parts ) && $parts > 0
			/* translators: %s: Number of parts. */
			? sprintf( _n( 'Outdated · %s part', 'Outdated · %s parts', $parts, 'sitechorus' ), number_format_i18n( $parts ) )
			: self::chip_label( $chip );

		Ui::chip( self::chip_tone( $chip ), $label, $url, $subject );
	}

	/**
	 * "Adapted version" under the chip of one, as muted text: a role, not a
	 * status.
	 *
	 * @param array<string,mixed> $entry The row's member in a language.
	 */
	private static function render_role_name( array $entry ): void {
		if ( GroupMeta::ROLE_ADAPTATION === ( $entry['role'] ?? null ) ) {
			echo '<span class="sc-role">' . esc_html( Labels::role( GroupMeta::ROLE_ADAPTATION ) ) . '</span>';
		}
	}

	/**
	 * Where a chip leads.
	 *
	 * @param array               $item   Row.
	 * @phpstan-param Row $item
	 * @param Edition             $column Language.
	 * @param array<string,mixed> $entry  Member.
	 * @param string              $chip   Chip.
	 * @return string
	 */
	private static function chip_url( array $item, Edition $column, array $entry, string $chip ): string {
		$translation = is_int( $entry['id'] ?? null ) ? $entry['id'] : 0;

		// Shown at the language's own address: the page or archive as visitors see it.
		if ( TranslationState::STATUS_MARKET_PAGE === $chip ) {
			return is_string( $entry['url'] ?? null ) ? $entry['url'] : '';
		}

		if ( ObjectRef::TERM === $item['kind'] ) {
			return $translation > 0 ? admin_url( 'term.php?tag_ID=' . $translation ) : '';
		}

		$args = array(
			'kind'    => 'post',
			'id'      => (string) $item['id'],
			'edition' => $column->id,
		);

		return match ( $chip ) {
			'outdated' => Screens::url( Screens::CHANGES, $args ),
			'draft'    => $translation > 0 ? admin_url( 'post.php?action=edit&post=' . $translation ) : '',
			default    => Screens::url( Screens::COMPARE, $args ),
		};
	}

	/**
	 * What the admin script needs to draw a cell again when a row changed:
	 * the chip words and tones (`{language}` stands for the name of the
	 * row's own language), the role of an adapted version, the languages'
	 * names, why a market does not show something (`{language}` stands for
	 * the market, `{kind}` for the name of the row's type, `{title}` for the
	 * page or term that has the address; `address_unnamed` is for one the
	 * person may not see), and the addresses with placeholders (`{id}` the
	 * original, `{translation}`, `{edition}`).
	 *
	 * @param array $columns Languages.
	 * @phpstan-param list<Edition> $columns
	 * @return array<string,mixed>
	 */
	private static function chip_templates( array $columns ): array {
		$labels   = array();
		$registry = new EditionRegistry();

		foreach ( array( 'missing', 'outdated', 'decision', 'draft', 'unknown_baseline', 'up_to_date', 'left_untranslated', 'translating', TranslationState::STATUS_MARKET_PAGE, self::CHIP_NOT_IN_MARKET, self::CHIP_ONLY_IN ) as $chip ) {
			$labels[ $chip ] = array(
				'label' => match ( $chip ) {
					'translating'       => __( 'Translating', 'sitechorus' ),
					'left_untranslated' => Labels::left_in( '{language}' ),
					self::CHIP_ONLY_IN  => Labels::only_in( '{language}' ),
					default             => self::chip_label( $chip ),
				},
				'tone'  => 'translating' === $chip ? 'info' : self::chip_tone( $chip ),
			);
		}

		return array(
			'chips'    => $labels,
			'adapted'  => Labels::role( GroupMeta::ROLE_ADAPTATION ),
			'reasons'  => array_combine( MarketReasons::ALL, array_map( static fn ( string $reason ): string => Labels::market_reason( $reason, '{language}', '{kind}', '{title}' ), MarketReasons::ALL ) ) + array( 'address_unnamed' => Labels::market_reason( MarketReasons::ADDRESS, '{language}', '{kind}' ) ),
			/* translators: %s: Title of a page, post, category or tag. */
			'title'    => sprintf( __( '"%s"', 'sitechorus' ), '{title}' ),
			'kinds'    => self::kind_names(),
			'names'    => (object) array_column( array_map( static fn ( Edition $edition ): array => array( $edition->id, $edition->name ), $registry->all() ), 1, 0 ),
			'editions' => array_map( static fn ( Edition $edition ): string => $edition->id, $columns ),
			'urls'     => array(
				'changes'     => Screens::url( Screens::CHANGES ) . '&kind=post&id={id}&edition={edition}',
				'compare'     => Screens::url( Screens::COMPARE ) . '&kind=post&id={id}&edition={edition}',
				'draft'       => admin_url( 'post.php?action=edit&post={translation}' ),
				'term'        => admin_url( 'term.php?tag_ID={translation}' ),
				'translate'   => Screens::url( Screens::TRANSLATIONS ) . '&view=translate&objects={kind}:{id}&editions={edition}&from=translations',
				'translating' => Screens::url( Screens::JOBS, array( 'status' => 'running' ) ),
			),
		);
	}

	/**
	 * The translated post types and taxonomies by the names WordPress has
	 * for them.
	 *
	 * @return array{post:object,term:object}
	 */
	private static function kind_names(): array {
		$types = new TranslatableTypes();
		$named = static fn ( string $kind, array $names ): object => (object) array_combine( $names, array_map( static fn ( string $type ): string => Labels::content_type( $kind, $type ), $names ) );

		return array(
			ObjectRef::POST => $named( ObjectRef::POST, $types->post_types() ),
			ObjectRef::TERM => $named( ObjectRef::TERM, $types->taxonomies() ),
		);
	}

	/**
	 * The row's actions (on hover and focus, like WordPress lists):
	 * Translate, Side by side, Translate again, What changed, Mark as up to
	 * date, Edit; for a language with market details "Adapt…", for one that
	 * shows market pages what puts the row there or takes it out, and on a
	 * site with a market the change of role the row or its version offers.
	 *
	 * @param array              $item    Row.
	 * @phpstan-param Row $item
	 * @param Edition|null       $edition The list's language.
	 * @param string             $title   Title, for screen readers.
	 * @param TranslationsFilter $filter  The list's filter, which the row's dialogs return to.
	 */
	private static function render_row_actions( array $item, ?Edition $edition, string $title, TranslationsFilter $filter ): void {
		$filter_args = $filter->args();
		$back        = $filter->back();
		$kind        = (string) $item['kind'];
		$id          = (int) $item['id'];
		$entry       = null === $edition ? array() : (array) ( ( (array) $item['translations'] )[ $edition->id ] ?? array() );
		$has         = null !== $edition && is_int( $entry['id'] ?? null ) && (string) $item['edition'] !== $edition->id;

		echo '<div class="sc-row-actions">';

		if ( null !== $edition && ! $has && (string) $item['edition'] !== $edition->id ) {
			echo '<span>';
			TranslateButton::render( __( 'Translate', 'sitechorus' ), TranslateRequest::objects( array( new ObjectRef( $kind, $id ) ), array( $edition->id ), 'translations', $back ), 'link', $title, $title );
			echo '</span>';

			$status = (string) ( $entry['status'] ?? '' );
			$by     = (string) ( $entry['left_untranslated_by'] ?? '' );

			if ( self::adaptable( $item, $edition, $entry ) ) {
				self::render_dialog_action(
					__( 'Adapt…', 'sitechorus' ),
					$title,
					array(
						'view'    => 'adapt',
						'objects' => 'post:' . $id,
					) + $filter_args
				);
			}

			if ( ! GroupMeta::is_version( $item['role'] ?? null ) && ( TranslationState::STATUS_MISSING === $status || LeftUntranslated::BY_ITEM === $by ) ) {
				$left = TranslationState::STATUS_MISSING === $status;

				echo '<span>';
				Ui::link(
					Screens::url(
						Screens::TRANSLATIONS,
						array(
							'view'    => 'leave',
							'objects' => $kind . ':' . $id,
							'left'    => $left ? '1' : '0',
						) + $filter_args
					),
					$left ? __( 'Leave untranslated', 'sitechorus' ) : __( 'Translate after all', 'sitechorus' ),
					'link',
					$title,
					true
				);
				echo '</span>';
			}

			// "Leave out of German (Austria)" on a market page, "Show in German (Austria)" on a page left out of it.
			$shown = GroupMeta::is_version( $item['role'] ?? null ) ? null : self::shown_now( $item, $entry );

			if ( null !== $shown ) {
				echo '<span>';
				Ui::link(
					Screens::url(
						Screens::TRANSLATIONS,
						array(
							'view'    => 'market',
							'objects' => $kind . ':' . $id,
							'shown'   => $shown ? '0' : '1',
						) + $filter_args
					),
					Labels::market_action( $edition, $shown ),
					'link',
					$title,
					true
				);
				echo '</span>';
			}

			// "Choose market pages" for a kind that is not chosen, "Open "Kontakt"" for a page that has the address.
			$step = NotInMarket::step( $entry );

			if ( null !== $step ) {
				echo '<span>';
				Ui::link( $step['url'], $step['label'], 'link', $title );
				echo '</span>';
			}
		}//end if

		if ( $has && ObjectRef::POST === $kind ) {
			$args = array(
				'kind'    => 'post',
				'id'      => (string) $id,
				'edition' => $edition->id,
			);

			echo '<span>';
			Ui::link( Screens::url( Screens::COMPARE, $args ), __( 'Side by side', 'sitechorus' ), 'link', $title );
			echo '</span>';

			// A version that is up to date, outdated or a draft can be translated again; a draft's chip does not say whether it has a baseline, so the run decides. Runs leave an adapted version to the person.
			if ( ! GroupMeta::is_version( $item['role'] ?? null ) && GroupMeta::ROLE_ADAPTATION !== ( $entry['role'] ?? null ) && in_array( (string) ( $entry['status'] ?? '' ), array( TranslationState::STATUS_UP_TO_DATE, TranslationState::STATUS_OUTDATED, TranslationState::STATUS_DRAFT ), true ) ) {
				echo '<span>';
				TranslateButton::render( __( 'Translate again', 'sitechorus' ), TranslateRequest::objects( array( new ObjectRef( $kind, $id ) ), array( $edition->id ), 'translations', $back )->with_again( true ), 'link', $title, $title );
				echo '</span>';
			}

			echo '<span>';
			Ui::link( Screens::url( Screens::CHANGES, $args ), __( 'What changed', 'sitechorus' ), 'link', $title );
			echo '</span>';

			if ( 'draft' !== ( $entry['status'] ?? '' ) || true === ( $entry['needs_update'] ?? false ) ) {
				echo '<span>';
				Ui::link(
					Screens::url(
						Screens::TRANSLATIONS,
						array(
							'view'    => 'mark',
							'objects' => 'post:' . $id,
						) + $filter_args
					),
					__( 'Mark as up to date', 'sitechorus' ),
					'link',
					$title,
					true
				);
				echo '</span>';
			}
		}//end if

		self::render_role_action( $item, $entry, $has, $title, $filter_args );

		echo '<span>';
		Ui::link( (string) ( (array) $item['links'] )['admin'], __( 'Edit', 'sitechorus' ), 'link', $title );
		echo '</span></div>';
	}

	/**
	 * Whether a row offers "Adapt…" in a language: a page or post with no
	 * version there, in a language with market details, where it is
	 * missing, shown as a market page or left out of the market.
	 *
	 * @param array               $item    Row.
	 * @phpstan-param Row $item
	 * @param Edition             $edition Language.
	 * @param array<string,mixed> $entry   Its entry there.
	 * @return bool
	 */
	private static function adaptable( array $item, Edition $edition, array $entry ): bool {
		return null !== $edition->market
			&& ObjectRef::POST === $item['kind']
			&& ! GroupMeta::is_version( $item['role'] ?? null )
			&& ( in_array( $entry['status'] ?? null, array( TranslationState::STATUS_MISSING, TranslationState::STATUS_MARKET_PAGE ), true ) || LeftUntranslated::BY_MARKET === ( $entry['left_untranslated_by'] ?? null ) );
	}

	/**
	 * The change of role a row offers on a site with a market
	 * (`Content\PostRoles::offered()`): "Make it an adapted version" or
	 * "Make it a translation" for its version in the list's language, or
	 * "Keep only in German (Austria)" and "Allow other languages again" for
	 * a page or post without versions.
	 *
	 * @param array                $item        Row.
	 * @phpstan-param Row $item
	 * @param array<string,mixed>  $entry       Its entry in the list's language.
	 * @param bool                 $has         Whether it has a version there.
	 * @param string               $title       Title, for screen readers.
	 * @param array<string,string> $filter_args The list's filter.
	 */
	private static function render_role_action( array $item, array $entry, bool $has, string $title, array $filter_args ): void {
		if ( ObjectRef::POST !== $item['kind'] || ! MarketPages::site_has_markets( ( new EditionRegistry() )->document() ) ) {
			return;
		}

		$alone = null === $item['group'];

		if ( ! $alone && ! $has ) {
			return;
		}

		$role   = $alone ? ( $item['role'] ?? null ) : ( $entry['role'] ?? null );
		$change = PostRoles::offered( is_string( $role ) ? $role : null, ! $alone );

		if ( null === $change ) {
			return;
		}

		self::render_dialog_action(
			Labels::role_action( $change['role'], Labels::language( (string) $item['edition'] ) ),
			$title,
			array(
				'view'    => 'role',
				'objects' => 'post:' . ( $alone ? (int) $item['id'] : (int) $entry['id'] ),
				'role'    => (string) $change['role'],
			) + $filter_args
		);
	}

	/**
	 * A row action that opens one of the screen's dialogs.
	 *
	 * @param string               $label Label.
	 * @param string               $title The row's title, for screen readers.
	 * @param array<string,string> $args  The dialog's query.
	 */
	private static function render_dialog_action( string $label, string $title, array $args ): void {
		echo '<span>';
		Ui::link( Screens::url( Screens::TRANSLATIONS, $args ), $label, 'link', $title, true );
		echo '</span>';
	}

	/**
	 * The empty state of the current filter.
	 *
	 * @param TranslationsFilter $filter Filter.
	 * @param string             $name   Language name.
	 */
	private static function render_empty( TranslationsFilter $filter, string $name ): void {
		$narrowed = '' !== $filter->search || '' !== $filter->type || $filter->author > 0 || '' !== $filter->changed_after || array() !== $filter->included;

		[ $title, $sentence ] = match ( $filter->chip ) {
			/* translators: %s: Language name. */
			'missing'          => array( sprintf( __( 'Nothing is missing in %s.', 'sitechorus' ), $name ), sprintf( __( 'Every item has a %s version.', 'sitechorus' ), $name ) ),
			/* translators: %s: Language name. */
			'outdated'         => array( sprintf( __( 'No %s translation is outdated.', 'sitechorus' ), $name ), __( 'When an original changes, its translation shows up here.', 'sitechorus' ) ),
			/* translators: %s: Language name. */
			'decision'         => array( sprintf( __( 'No %s translation needs a decision.', 'sitechorus' ), $name ), __( 'A part you edited by hand shows up here when its original changes.', 'sitechorus' ) ),
			/* translators: %s: Language name. */
			'draft'            => array( sprintf( __( 'No %s translation is a draft.', 'sitechorus' ), $name ), __( 'Translations saved as drafts show up here until they are published.', 'sitechorus' ) ),
			/* translators: %s: Language name. */
			'unknown_baseline' => array( sprintf( __( 'Every %s translation is checked.', 'sitechorus' ), $name ), __( 'Translations linked by hand show up here until they are marked as up to date.', 'sitechorus' ) ),
			/* translators: %s: Language name. */
			'up_to_date'       => array( sprintf( __( 'No %s translation is up to date yet.', 'sitechorus' ), $name ), __( 'Translations show up here once they match their originals.', 'sitechorus' ) ),
			/* translators: %s: Language name. */
			'left_untranslated' => array( sprintf( __( 'Nothing is left untranslated in %s on purpose.', 'sitechorus' ), $name ), __( 'Items you leave in their own language show up here. They are not missing.', 'sitechorus' ) ),
			/* translators: %s: Language name. */
			'market_page'      => array( sprintf( __( '%s shows no market pages.', 'sitechorus' ), $name ), sprintf( __( 'Pages and archives of the kinds chosen in Settings → Content show up here while %s has no version of its own.', 'sitechorus' ), $name ) ),
			default            => array( __( 'Nothing to translate yet.', 'sitechorus' ), __( 'Your pages, posts and terms show up here with their versions in each language.', 'sitechorus' ) ),
		};

		if ( $narrowed ) {
			Ui::empty_state( __( 'Nothing matches these filters.', 'sitechorus' ), __( 'Change the filters or clear them to see more.', 'sitechorus' ), Screens::url( Screens::TRANSLATIONS, array_intersect_key( $filter->args(), array_flip( array( 'edition', 'status' ) ) ) ), __( 'Clear the filters', 'sitechorus' ) );
			return;
		}

		Ui::empty_state( $title, $sentence );
	}

	/**
	 * "Previous" and "Next 50".
	 *
	 * @param TranslationsFilter $filter Filter.
	 * @param string|null        $next   Cursor of the next page.
	 */
	private static function render_pagination( TranslationsFilter $filter, ?string $next ): void {
		$cursor  = Ui::query_arg( 'cursor' );
		$history = array_values( array_filter( explode( '~', Ui::query_arg( 'previous' ) ) ) );

		if ( '' === $cursor && null === $next ) {
			return;
		}

		echo '<nav class="sc-actions-bar sc-pages" aria-label="' . esc_attr__( 'Pages', 'sitechorus' ) . '">';

		if ( '' !== $cursor ) {
			$back = $history;
			$prev = (string) array_pop( $back );
			Ui::link(
				Screens::url(
					Screens::TRANSLATIONS,
					$filter->args() + array_filter(
						array(
							'cursor'   => $prev,
							'previous' => implode( '~', $back ),
						)
					)
				),
				__( 'Previous', 'sitechorus' )
			);
		}

		if ( null !== $next ) {
			Ui::link(
				Screens::url(
					Screens::TRANSLATIONS,
					$filter->args() + array_filter(
						array(
							'cursor'   => $next,
							'previous' => implode( '~', array_merge( $history, array( $cursor ) ) ),
						)
					)
				),
				/* translators: %d: Rows per page. */
				sprintf( __( 'Next %d', 'sitechorus' ), self::PAGE_SIZE )
			);
		}

		echo '</nav>';
	}

	/**
	 * The footer with the same list and run through WP-CLI and the API.
	 *
	 * @param TranslationsFilter $filter Filter.
	 */
	private static function render_footer( TranslationsFilter $filter ): void {
		$status = 'all' === $filter->chip || 'decision' === $filter->chip ? '' : ' --status=' . $filter->chip;

		Ui::page_end(
			array( 'wp sitechorus coverage', 'wp sitechorus translate --edition=' . ( null === $filter->edition ? '<id>' : $filter->edition->id ) . $status . ' --source=<source> --dry-run' ),
			array( 'GET /wp-json/sitechorus/v1/content?' . $filter->api_query(), 'GET /wp-json/sitechorus/v1/coverage', 'POST /wp-json/sitechorus/v1/jobs/estimate' )
		);
	}

	/**
	 * "Mark 3 translations as up to date?" (`ux.md` 5.3), for the checked
	 * rows, for everything the filter lists (`all=filter`), or for every
	 * translation in a language that is not checked yet (`all=not_checked`,
	 * the Overview's "Mark all as up to date"), and without a language for
	 * every language at once (the Overview's one row for all of them),
	 * naming how many it marks in each. For exactly one translation, such
	 * as the row link's, it warns about parts that still have the
	 * original's text, as the parts view's confirm does.
	 *
	 * @param EditionRegistry $registry Editions.
	 */
	private static function render_mark( EditionRegistry $registry ): void {
		$actor   = Actor::current();
		$edition = $registry->find( Ui::query_arg( 'edition' ) );
		$all     = Ui::query_arg( 'all' );
		$from    = 'overview' === Ui::query_arg( 'from' ) ? 'overview' : '';
		$back    = self::back_filter( $registry );
		$close   = 'overview' === $from ? Screens::url( Screens::OVERVIEW ) : Screens::url( Screens::TRANSLATIONS, $back->args() );
		$hidden  = array();

		if ( 'not_checked' === $all && null === $edition && '' === Ui::query_arg( 'edition' ) ) {
			self::render_mark_everywhere( $registry, $actor, $from, $back, $close );
			return;
		}

		if ( 'not_checked' === $all && null !== $edition ) {
			$marked = array();
			$count  = self::not_checked_count( $actor, $edition->id );
			/* translators: 1: Number of translations, 2: Language name. */
			$title = sprintf( _n( 'Mark %1$s %2$s translation as up to date?', 'Mark %1$s %2$s translations as up to date?', $count, 'sitechorus' ), number_format_i18n( $count ), $edition->name );
			/* translators: %s: Language name. */
			$intro  = sprintf( __( 'Use this when they are the %s your visitors see today.', 'sitechorus' ), $edition->name );
			$hidden = array( 'all' => 'not_checked' );
		} else {
			$objects = 'filter' === $all ? self::matching( $actor, $back ) : self::refs( Ui::query_arg( 'objects' ) );
			$marked  = null === $edition ? array() : self::with_translation( $actor, $objects, $edition->id );
			$count   = count( $marked );
			/* translators: %s: Number of translations. */
			$title  = sprintf( _n( 'Mark %s translation as up to date?', 'Mark %s translations as up to date?', $count, 'sitechorus' ), number_format_i18n( $count ) );
			$intro  = __( 'Accept translations as matching their originals as they are now.', 'sitechorus' );
			$hidden = 'filter' === $all ? array( 'all' => 'filter' ) : array( 'objects' => implode( ',', array_map( static fn ( ObjectRef $ref ): string => $ref->kind . ':' . $ref->id, $marked ) ) );
		}

		Ui::page_start(
			$title,
			array(
				'back'       => $close,
				'back_label' => 'overview' === $from ? __( 'Overview', 'sitechorus' ) : __( 'Translations', 'sitechorus' ),
				'intro'      => $intro,
			)
		);

		if ( null !== self::$error ) {
			Ui::notice( 'error', self::$error->getMessage() );
		}

		Ui::dialog_start( $title, 'sitechorus-mark-title', $close );
		echo '<div class="sc-dialog-body">';

		if ( null === $edition || 0 === $count ) {
			echo '<p>' . esc_html__( 'None of the checked rows has a translation in this language to mark.', 'sitechorus' ) . '</p></div>';
			echo '<div class="sc-dialog-foot"><a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Close', 'sitechorus' ) . '</a></div>';
			Ui::dialog_end();
			Ui::page_end();
			return;
		}

		echo '<p>' . esc_html( 'not_checked' === $all ? $intro . ' ' . __( 'SiteChorus records the originals as they are now. Translations you may not edit are skipped.', 'sitechorus' ) : __( 'SiteChorus records the originals as they are now. Check the translations side by side first if you are not sure.', 'sitechorus' ) ) . '</p>';

		if ( 'filter' !== $all && 'not_checked' !== $all && count( self::refs( Ui::query_arg( 'objects' ) ) ) > $count ) {
			$rest = count( self::refs( Ui::query_arg( 'objects' ) ) ) - $count;
			/* translators: 1: Number of rows, 2: Language name. */
			echo '<p class="sc-muted">' . esc_html( sprintf( _n( '%1$s checked row has no %2$s translation to mark and is left as it is.', '%1$s checked rows have no %2$s translation to mark and are left as they are.', $rest, 'sitechorus' ), number_format_i18n( $rest ), $edition->name ) ) . '</p>';
		}

		if ( 1 === $count && 'not_checked' !== $all ) {
			self::render_same_as_original( $actor, $marked[0], $edition );
		}

		echo '</div><form method="post" action="' . esc_url( Screens::url( Screens::TRANSLATIONS ) ) . '" class="sc-dialog-foot">';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<input type="hidden" name="sitechorus_action" value="mark" /><input type="hidden" name="edition" value="' . esc_attr( $edition->id ) . '" />';
		echo '<input type="hidden" name="back" value="' . esc_attr( $back->back() ) . '" /><input type="hidden" name="from" value="' . esc_attr( $from ) . '" />';

		foreach ( $hidden as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
		}

		echo '<a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Cancel', 'sitechorus' ) . '</a>';
		/* translators: %s: Number of translations. */
		echo '<button type="submit" class="button button-primary">' . esc_html( sprintf( _n( 'Mark %s as up to date', 'Mark %s as up to date', $count, 'sitechorus' ), number_format_i18n( $count ) ) ) . '</button>';
		echo '</form>';
		Ui::dialog_end();

		Ui::page_end(
			'not_checked' === $all
				? array( 'wp sitechorus mark-up-to-date --all-not-checked --edition=' . $edition->id . ' --dry-run' )
				: array_map( static fn ( ObjectRef $ref ): string => 'wp sitechorus mark-up-to-date ' . $ref->id . ' --edition=' . $edition->id, array_slice( $marked, 0, 3 ) ),
			array(
				'GET /wp-json/sitechorus/v1/content?edition=' . $edition->id . '&status=unknown_baseline&kind=post',
				'POST /wp-json/sitechorus/v1/content/post/{id}/mark-up-to-date {"edition":"' . $edition->id . '"}',
			)
		);
	}

	/**
	 * "Mark 31 translations as up to date?" for every language besides the
	 * main one at once, as the Overview's one "not checked yet" row asks:
	 * how many it marks in each language, then one button that marks each
	 * language in turn.
	 *
	 * @param EditionRegistry    $registry Editions.
	 * @param Actor              $actor    Who marks.
	 * @param string             $from     `overview` when the Overview asked.
	 * @param TranslationsFilter $back     The list to return to.
	 * @param string             $close    Where Cancel leads.
	 */
	private static function render_mark_everywhere( EditionRegistry $registry, Actor $actor, string $from, TranslationsFilter $back, string $close ): void {
		$counts = self::not_checked_counts( $actor );
		$count  = array_sum( $counts );
		/* translators: %s: Number of translations. */
		$title = sprintf( _n( 'Mark %s translation as up to date?', 'Mark %s translations as up to date?', $count, 'sitechorus' ), number_format_i18n( $count ) );

		Ui::page_start(
			$title,
			array(
				'back'       => $close,
				'back_label' => 'overview' === $from ? __( 'Overview', 'sitechorus' ) : __( 'Translations', 'sitechorus' ),
				'intro'      => __( 'Use this when they are the translations your visitors see today.', 'sitechorus' ),
			)
		);

		if ( null !== self::$error ) {
			Ui::notice( 'error', self::$error->getMessage() );
		}

		Ui::dialog_start( $title, 'sitechorus-mark-title', $close );
		echo '<div class="sc-dialog-body">';

		if ( 0 === $count ) {
			echo '<p>' . esc_html__( 'No translation is waiting to be checked.', 'sitechorus' ) . '</p></div>';
			echo '<div class="sc-dialog-foot"><a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Close', 'sitechorus' ) . '</a></div>';
			Ui::dialog_end();
			Ui::page_end();
			return;
		}

		echo '<p>' . esc_html__( 'Use this when they are the translations your visitors see today.', 'sitechorus' ) . ' ' . esc_html__( 'SiteChorus records the originals as they are now. Translations you may not edit are skipped.', 'sitechorus' ) . '</p>';
		echo '<ul class="sc-mark-counts">';

		foreach ( $counts as $id => $number ) {
			/* translators: 1: Language name, 2: Number of translations. */
			echo '<li>' . esc_html( sprintf( _n( '%1$s: %2$s translation', '%1$s: %2$s translations', $number, 'sitechorus' ), $registry->find( $id )->name ?? $id, number_format_i18n( $number ) ) ) . '</li>';
		}

		echo '</ul></div><form method="post" action="' . esc_url( Screens::url( Screens::TRANSLATIONS ) ) . '" class="sc-dialog-foot">';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<input type="hidden" name="sitechorus_action" value="mark" /><input type="hidden" name="all" value="not_checked" /><input type="hidden" name="edition" value="" />';
		echo '<input type="hidden" name="back" value="' . esc_attr( $back->back() ) . '" /><input type="hidden" name="from" value="' . esc_attr( $from ) . '" />';
		echo '<a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Cancel', 'sitechorus' ) . '</a>';
		/* translators: %s: Number of translations. */
		echo '<button type="submit" class="button button-primary">' . esc_html( sprintf( _n( 'Mark %s as up to date', 'Mark %s as up to date', $count, 'sitechorus' ), number_format_i18n( $count ) ) ) . '</button>';
		echo '</form>';
		Ui::dialog_end();

		Ui::page_end(
			array_map( static fn ( string $id ): string => 'wp sitechorus mark-up-to-date --all-not-checked --edition=' . $id . ' --dry-run', array_keys( $counts ) ),
			array( 'GET /wp-json/sitechorus/v1/status', 'POST /wp-json/sitechorus/v1/content/post/{id}/mark-up-to-date {"edition":"<id>"}' )
		);
	}

	/**
	 * The warning of the confirm for one translation when parts still have
	 * the original's text, as the parts view's confirm shows it. Nothing
	 * when the translation cannot be read; the mark then says why.
	 *
	 * @param Actor     $actor    Who marks.
	 * @param ObjectRef $original The original.
	 * @param Edition   $edition  The translation's language.
	 */
	private static function render_same_as_original( Actor $actor, ObjectRef $original, Edition $edition ): void {
		$sync = new Sync();

		try {
			$member = $sync->member_for( $original->id, $edition->id );

			if ( null !== $member ) {
				PartForms::render_same_as_original( $sync->state( $actor, $member->ref->id ) );
			}
		} catch ( ServiceError ) {
			return;
		}
	}

	/**
	 * Page and post translations in a language that are not checked yet,
	 * from the coverage, as the Overview counts them.
	 *
	 * @param Actor  $actor   Who reads.
	 * @param string $edition Language.
	 * @return int
	 */
	private static function not_checked_count( Actor $actor, string $edition ): int {
		return self::not_checked_counts( $actor, true )[ $edition ] ?? 0;
	}

	/**
	 * Page and post translations that are not checked yet per language
	 * besides the main one, in display order, from the coverage; languages
	 * without any are left out.
	 *
	 * @param Actor $actor     Who reads.
	 * @param bool  $with_main Whether to count the main language too.
	 * @return array<string,int>
	 */
	private static function not_checked_counts( Actor $actor, bool $with_main = false ): array {
		$registry = new EditionRegistry();
		$main     = $registry->main()->id;
		$counts   = array();

		foreach ( ( new Coverage( $registry ) )->rows( $actor, Coverage::BY_EDITION, true, true ) as $row ) {
			if ( ObjectRef::POST === $row['kind'] && ( $with_main || $row['edition'] !== $main ) ) {
				$counts[ $row['edition'] ] = ( $counts[ $row['edition'] ] ?? 0 ) + (int) $row['unknown_baseline'];
			}
		}

		return array_filter( $counts, static fn ( int $count ): bool => $count > 0 );
	}

	/**
	 * "Leave 3 items untranslated in German?" and "Translate 3 items into
	 * German after all?" (`ux.md` 5.3), for the checked rows or for
	 * everything the filter lists.
	 *
	 * @param EditionRegistry $registry Editions.
	 */
	private static function render_leave( EditionRegistry $registry ): void {
		$actor   = Actor::current();
		$edition = $registry->find( Ui::query_arg( 'edition' ) );
		$left    = '0' !== Ui::query_arg( 'left' );
		$all     = 'filter' === Ui::query_arg( 'all' );
		$back    = self::back_filter( $registry );
		$close   = Screens::url( Screens::TRANSLATIONS, $back->args() );
		$asked   = $all ? self::matching( $actor, $back ) : self::refs( Ui::query_arg( 'objects' ) );
		$rows    = null === $edition ? array() : self::leavable( $actor, $asked, $edition->id, $left );
		$count   = count( $rows );
		$name    = null === $edition ? '' : $edition->name;
		$main    = $registry->main()->name;
		$title   = $left
			/* translators: 1: Number of items, 2: Language name. */
			? sprintf( _n( 'Leave %1$s item untranslated in %2$s?', 'Leave %1$s items untranslated in %2$s?', $count, 'sitechorus' ), number_format_i18n( $count ), $name )
			/* translators: 1: Number of items, 2: Language name. */
			: sprintf( _n( 'Translate %1$s item into %2$s after all?', 'Translate %1$s items into %2$s after all?', $count, 'sitechorus' ), number_format_i18n( $count ), $name );

		Ui::page_start(
			$title,
			array(
				'back'       => $close,
				'back_label' => __( 'Translations', 'sitechorus' ),
				'intro'      => __( 'Content that stays in one language on purpose is not missing in the others.', 'sitechorus' ),
			)
		);

		if ( null !== self::$error ) {
			Ui::notice( 'error', self::$error->getMessage() );
		}

		Ui::dialog_start( $title, 'sitechorus-leave-title', $close );
		echo '<div class="sc-dialog-body">';

		if ( null === $edition || 0 === $count ) {
			echo '<p>' . esc_html(
				$left
					/* translators: %s: Language name. */
					? sprintf( __( 'None of these rows is missing in %s.', 'sitechorus' ), $name )
					/* translators: %s: Language name. */
					: sprintf( __( 'None of these rows is left untranslated in %s on its own. Content types kept in one language change under Settings, Content.', 'sitechorus' ), $name )
			) . '</p></div>';
			echo '<div class="sc-dialog-foot"><a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Close', 'sitechorus' ) . '</a></div>';
			Ui::dialog_end();
			Ui::page_end();
			return;
		}

		echo '<p>' . esc_html(
			$left
				/* translators: 1: Language name, 2: Name of the main language. */
				? sprintf( __( 'They are not missing in %1$s any more and stay out of "everything missing". Visitors see them as for any page without a %1$s version. Translating one on purpose later still works.', 'sitechorus' ), $name, $main )
				/* translators: %s: Language name. */
				: sprintf( __( 'They count as missing in %s again, and "everything missing" includes them.', 'sitechorus' ), $name )
		) . '</p>';

		if ( count( $asked ) > $count ) {
			$rest = count( $asked ) - $count;
			/* translators: %s: Number of rows. */
			echo '<p class="sc-muted">' . esc_html( sprintf( _n( '%s row does not apply and is left as it is.', '%s rows do not apply and are left as they are.', $rest, 'sitechorus' ), number_format_i18n( $rest ) ) ) . '</p>';
		}

		echo '</div><form method="post" action="' . esc_url( Screens::url( Screens::TRANSLATIONS ) ) . '" class="sc-dialog-foot">';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<input type="hidden" name="sitechorus_action" value="leave" /><input type="hidden" name="edition" value="' . esc_attr( $edition->id ) . '" /><input type="hidden" name="left" value="' . esc_attr( $left ? '1' : '0' ) . '" />';
		echo '<input type="hidden" name="back" value="' . esc_attr( $back->back() ) . '" />';

		if ( $all ) {
			echo '<input type="hidden" name="all" value="filter" />';
		} else {
			echo '<input type="hidden" name="objects" value="' . esc_attr( implode( ',', array_map( static fn ( ObjectRef $ref ): string => $ref->kind . ':' . $ref->id, $rows ) ) ) . '" />';
		}

		echo '<a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Cancel', 'sitechorus' ) . '</a>';
		echo '<button type="submit" class="button button-primary">' . esc_html(
			$left
				/* translators: %s: Number of items. */
				? sprintf( _n( 'Leave %s untranslated', 'Leave %s untranslated', $count, 'sitechorus' ), number_format_i18n( $count ) )
				/* translators: %s: Number of items. */
				: sprintf( _n( 'Translate %s after all', 'Translate %s after all', $count, 'sitechorus' ), number_format_i18n( $count ) )
		) . '</button>';
		echo '</form>';
		Ui::dialog_end();

		$first = $rows[0];

		Ui::page_end(
			array( 'wp sitechorus leave-untranslated ' . $first->kind . ' ' . $first->id . ' --edition=' . $edition->id . ( $left ? '' : ' --undo' ) ),
			array( 'POST /wp-json/sitechorus/v1/content/' . $first->kind . '/' . $first->id . '/leave-untranslated {"edition":"' . $edition->id . '","left":' . ( $left ? 'true' : 'false' ) . '}' )
		);
	}

	/**
	 * "Leave 3 items out of German (Austria)?" and "Show 3 items in German
	 * (Austria)?" (`ux.md` 5.3), for the checked rows or for everything the
	 * filter lists.
	 *
	 * @param EditionRegistry $registry Editions.
	 */
	private static function render_market( EditionRegistry $registry ): void {
		$actor   = Actor::current();
		$edition = $registry->find( Ui::query_arg( 'edition' ) );
		$shown   = '1' === Ui::query_arg( 'shown' );
		$all     = 'filter' === Ui::query_arg( 'all' );
		$back    = self::back_filter( $registry );
		$close   = Screens::url( Screens::TRANSLATIONS, $back->args() );
		$asked   = $all ? self::matching( $actor, $back ) : self::refs( Ui::query_arg( 'objects' ) );
		$rows    = self::shows_market_pages( $edition, $registry ) && null !== $edition ? self::market_rows( $actor, $asked, $edition->id, $shown ) : array();
		$count   = count( $rows );
		$name    = null === $edition ? '' : $edition->name;
		$title   = $shown
			/* translators: 1: Number of items, 2: Language name, such as "German (Austria)". */
			? sprintf( _n( 'Show %1$s item in %2$s?', 'Show %1$s items in %2$s?', $count, 'sitechorus' ), number_format_i18n( $count ), $name )
			/* translators: 1: Number of items, 2: Language name, such as "German (Austria)". */
			: sprintf( _n( 'Leave %1$s item out of %2$s?', 'Leave %1$s items out of %2$s?', $count, 'sitechorus' ), number_format_i18n( $count ), $name );

		Ui::page_start(
			$title,
			array(
				'back'       => $close,
				'back_label' => __( 'Translations', 'sitechorus' ),
				'intro'      => null === $edition ? '' : Labels::policy_text( $edition, $registry->document() ),
			)
		);

		if ( null !== self::$error ) {
			Ui::notice( 'error', self::$error->getMessage() );
		}

		Ui::dialog_start( $title, 'sitechorus-market-title', $close );
		echo '<div class="sc-dialog-body">';

		if ( null === $edition || 0 === $count ) {
			echo '<p>' . esc_html(
				$shown
					/* translators: %s: Language name, such as "German (Austria)". */
					? sprintf( __( 'None of these rows is left out of %s. The kinds of pages it shows change under Settings, Content.', 'sitechorus' ), $name )
					/* translators: %s: Language name, such as "German (Austria)". */
					: sprintf( __( 'None of these rows is a market page in %s.', 'sitechorus' ), $name )
			) . '</p></div>';
			echo '<div class="sc-dialog-foot"><a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Close', 'sitechorus' ) . '</a></div>';
			Ui::dialog_end();
			Ui::page_end();
			return;
		}

		echo '<p>' . esc_html(
			$shown
				/* translators: %s: Language name, such as "German (Austria)". */
				? sprintf( __( '%s shows them at its own address as market pages, until it has a version of its own.', 'sitechorus' ), $name )
				/* translators: 1: Language name, such as "German (Austria)", 2: Name of the language that stands in, such as "German", or "German (Austria) or German". */
				: sprintf( __( '%1$s stops showing them. Their addresses in %1$s lead to their %2$s address.', 'sitechorus' ), $name, LaunchFacts::stand_in_name( $edition ) )
		) . '</p>';

		if ( count( $asked ) > $count ) {
			$rest = count( $asked ) - $count;
			/* translators: %s: Number of rows. */
			echo '<p class="sc-muted">' . esc_html( sprintf( _n( '%s row does not apply and is left as it is.', '%s rows do not apply and are left as they are.', $rest, 'sitechorus' ), number_format_i18n( $rest ) ) ) . '</p>';
		}

		echo '</div><form method="post" action="' . esc_url( Screens::url( Screens::TRANSLATIONS ) ) . '" class="sc-dialog-foot">';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<input type="hidden" name="sitechorus_action" value="market" /><input type="hidden" name="edition" value="' . esc_attr( $edition->id ) . '" /><input type="hidden" name="shown" value="' . esc_attr( $shown ? '1' : '0' ) . '" />';
		echo '<input type="hidden" name="back" value="' . esc_attr( $back->back() ) . '" />';

		if ( $all ) {
			echo '<input type="hidden" name="all" value="filter" />';
		} else {
			echo '<input type="hidden" name="objects" value="' . esc_attr( implode( ',', array_map( static fn ( ObjectRef $ref ): string => $ref->kind . ':' . $ref->id, $rows ) ) ) . '" />';
		}

		echo '<a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Cancel', 'sitechorus' ) . '</a>';
		echo '<button type="submit" class="button button-primary">' . esc_html(
			$shown
				/* translators: %s: Number of items. */
				? sprintf( _n( 'Show %s', 'Show %s', $count, 'sitechorus' ), number_format_i18n( $count ) )
				/* translators: %s: Number of items. */
				: sprintf( _n( 'Leave %s out', 'Leave %s out', $count, 'sitechorus' ), number_format_i18n( $count ) )
		) . '</button>';
		echo '</form>';
		Ui::dialog_end();

		$first = $rows[0];

		Ui::page_end(
			array( 'wp sitechorus market-pages leave-out ' . $first->id . ' --edition=' . $edition->id . ( $shown ? ' --undo' : '' ) ),
			array( 'POST /wp-json/sitechorus/v1/content/post/' . $first->id . '/market-page {"edition":"' . $edition->id . '","shown":' . ( $shown ? 'true' : 'false' ) . '}' )
		);
	}

	/**
	 * "Adapt for German (Austria)?" (`ux.md` 5.3): what the adapted version
	 * will be, in the sentences of the copy's preview, and "Make a draft",
	 * which opens it in its editor. The classic editor leads here too
	 * (`from=editor`); the way back is its page then.
	 *
	 * @param EditionRegistry $registry Editions.
	 */
	private static function render_adapt( EditionRegistry $registry ): void {
		$edition   = $registry->find( Ui::query_arg( 'edition' ) );
		$objects   = Ui::query_arg( 'objects' );
		$name      = null === $edition ? '' : $edition->name;
		$sentences = array();
		$refusal   = self::$error;
		$source    = 0;

		try {
			$report    = ( new PostCopier( $registry ) )->copy( Actor::current(), self::only_post( $objects )->id, null === $edition ? '' : $edition->id, 'draft', true, true, role: GroupMeta::ROLE_ADAPTATION );
			$sentences = $report['summary'] ?? array();
			$source    = $report['source_id'];
		} catch ( ServiceError $error ) {
			$refusal ??= $error;
		}

		self::render_one_post(
			array(
				/* translators: %s: Language name, such as "German (Austria)". */
				'title'     => sprintf( __( 'Adapt for %s?', 'sitechorus' ), $name ),
				'intro'     => __( 'An adapted version starts as a copy, and its text differs from the original on purpose.', 'sitechorus' ),
				'sentences' => $sentences,
				'button'    => __( 'Make a draft', 'sitechorus' ),
				'action'    => 'adapt',
				'objects'   => $objects,
				'fields'    => array( 'edition' => null === $edition ? '' : $edition->id ),
				'commands'  => array( 'wp sitechorus adapt ' . $source . ' --edition=' . ( null === $edition ? '' : $edition->id ) ),
				'routes'    => array( 'POST /wp-json/sitechorus/v1/content/post/' . $source . '/translations {"edition":"' . ( null === $edition ? '' : $edition->id ) . '","role":"adaptation"}' ),
			),
			$refusal,
			$registry
		);
	}

	/**
	 * "Make it an adapted version?" and the other changes of role (`ux.md`
	 * 5.3): what the change does, in the sentences of its preview, and the
	 * action as the button.
	 *
	 * @param EditionRegistry $registry Editions.
	 */
	private static function render_role( EditionRegistry $registry ): void {
		$objects   = Ui::query_arg( 'objects' );
		$role      = '' === Ui::query_arg( 'role' ) ? null : Ui::query_arg( 'role' );
		$name      = '';
		$sentences = array();
		$refusal   = self::$error;
		$id        = 0;

		try {
			$report    = ( new PostRoles( $registry ) )->set( Actor::current(), self::only_post( $objects ), $role, true );
			$sentences = $report['summary'];
			$name      = Labels::language( $report['edition'] );
			$id        = $report['object']['id'];
		} catch ( ServiceError $error ) {
			$refusal ??= $error;
		}

		self::render_one_post(
			array(
				'title'     => Labels::role_question( $role, $name ),
				'intro'     => GroupMeta::is_version( $role )
					? __( 'A translation follows its original. The text of an adapted version differs from it on purpose, and only people change it.', 'sitechorus' )
					: __( 'A page kept only in its own language is not missing in the others.', 'sitechorus' ),
				'sentences' => $sentences,
				'button'    => Labels::role_action( $role, $name ),
				'action'    => 'role',
				'objects'   => $objects,
				'fields'    => array( 'role' => (string) $role ),
				'commands'  => array( 'wp sitechorus set-role ' . $id . ' ' . ( null === $role ? 'none' : $role ) ),
				'routes'    => array( 'POST /wp-json/sitechorus/v1/content/post/' . $id . '/role {"role":' . (string) wp_json_encode( $role ) . '}' ),
			),
			$refusal,
			$registry
		);
	}

	/**
	 * A dialog about one page or post: the sentences of a change's preview
	 * with its button, or why it cannot be made. Its form comes back to the
	 * same address, so a refusal shows here.
	 *
	 * @param array{title:string,intro:string,sentences:list<string>,button:string,action:string,objects:string,fields:array<string,string>,commands:list<string>,routes:list<string>} $dialog What the dialog asks.
	 * @param ServiceError|null                                                                                                                                                        $refusal Why it cannot be made.
	 * @param EditionRegistry                                                                                                                                                          $registry Editions.
	 */
	private static function render_one_post( array $dialog, ?ServiceError $refusal, EditionRegistry $registry ): void {
		$back   = self::back_filter( $registry );
		$ref    = self::refs( $dialog['objects'] )[0] ?? null;
		$editor = 'editor' === Ui::query_arg( 'from' ) && null !== $ref && $ref->is_post() ? (string) get_edit_post_link( $ref->id, 'raw' ) : '';
		$close  = '' === $editor ? Screens::url( Screens::TRANSLATIONS, $back->args() ) : $editor;
		$id     = 'sitechorus-' . $dialog['action'] . '-title';

		Ui::page_start(
			$dialog['title'],
			array(
				'back'       => $close,
				'back_label' => '' === $editor ? __( 'Translations', 'sitechorus' ) : __( 'Back to the editor', 'sitechorus' ),
				'intro'      => $dialog['intro'],
			)
		);

		Ui::dialog_start( $dialog['title'], $id, $close );
		echo '<div class="sc-dialog-body">';

		if ( null !== $refusal ) {
			Ui::notice( 'error', $refusal->getMessage() );
		}

		foreach ( $dialog['sentences'] as $sentence ) {
			echo '<p>' . esc_html( $sentence ) . '</p>';
		}

		echo '</div>';

		if ( array() === $dialog['sentences'] ) {
			echo '<div class="sc-dialog-foot"><a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Close', 'sitechorus' ) . '</a></div>';
			Ui::dialog_end();
			Ui::page_end();
			return;
		}

		$args = array(
			'view'    => $dialog['action'],
			'objects' => $dialog['objects'],
		) + $dialog['fields'] + ( '' === $editor ? array() : array( 'from' => 'editor' ) ) + $back->args();

		echo '<form method="post" action="' . esc_url( Screens::url( Screens::TRANSLATIONS, $args ) ) . '" class="sc-dialog-foot">';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<input type="hidden" name="sitechorus_action" value="' . esc_attr( $dialog['action'] ) . '" /><input type="hidden" name="objects" value="' . esc_attr( $dialog['objects'] ) . '" />';
		echo '<input type="hidden" name="back" value="' . esc_attr( $back->back() ) . '" />';

		foreach ( $dialog['fields'] as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
		}

		echo '<a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Cancel', 'sitechorus' ) . '</a>';
		echo '<button type="submit" class="button button-primary">' . esc_html( $dialog['button'] ) . '</button></form>';
		Ui::dialog_end();
		Ui::page_end( $dialog['commands'], $dialog['routes'] );
	}

	/**
	 * Whether a language shows market pages, so the list offers its chip
	 * and its market actions.
	 *
	 * @param Edition|null    $edition  Language.
	 * @param EditionRegistry $registry Editions.
	 * @return bool
	 */
	private static function shows_market_pages( ?Edition $edition, EditionRegistry $registry ): bool {
		return null !== $edition && MarketPages::uses_market_pages( $edition, $registry->document() );
	}

	/**
	 * The list a dialog page returns to: the filter in its query.
	 *
	 * @param EditionRegistry $registry Editions.
	 * @return TranslationsFilter
	 */
	private static function back_filter( EditionRegistry $registry ): TranslationsFilter {
		return TranslationsFilter::from_args( Ui::query_args( TranslationsFilter::ARGS ), $registry );
	}

	/**
	 * "Link as translations" (`ux.md` 5.3): the checked rows by language,
	 * one per language.
	 *
	 * @param EditionRegistry $registry Editions.
	 */
	private static function render_link( EditionRegistry $registry ): void {
		$actor   = Actor::current();
		$edition = Ui::query_arg( 'edition' );
		$objects = self::refs( Ui::query_arg( 'objects' ) );
		$close   = Screens::url( Screens::TRANSLATIONS, '' === $edition ? array() : array( 'edition' => $edition ) );
		$catalog = new ContentCatalog();
		$picked  = null === self::$error ? null : self::$picked;
		$title   = __( 'Link as translations', 'sitechorus' );

		Ui::page_start(
			$title,
			array(
				'back'       => $close,
				'back_label' => __( 'Translations', 'sitechorus' ),
				'intro'      => __( 'Make existing pages, posts or terms translations of each other.', 'sitechorus' ),
			)
		);

		Ui::dialog_start( $title, 'sitechorus-link-title', $close );
		echo '<form method="post" action="' . esc_url(
			Screens::url(
				Screens::TRANSLATIONS,
				array(
					'view'    => 'link',
					'objects' => Ui::query_arg( 'objects' ),
					'edition' => $edition,
				)
			)
		) . '">';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		echo '<input type="hidden" name="sitechorus_action" value="link" /><input type="hidden" name="edition" value="' . esc_attr( $edition ) . '" />';
		echo '<div class="sc-dialog-body">';
		// With JavaScript the dialog says so as soon as two rows of one language are ticked, with the sentence link() answers, and holds the button.
		$taken = array(
			/* translators: 1: Titles, 2: Language name. */
			'sentence' => __( '%1$s are both in %2$s. Pick one row per language.', 'sitechorus' ),
			'two'      => wp_sprintf_l( '%l', array( '{0}', '{1}' ) ),
			'three'    => wp_sprintf_l( '%l', array( '{0}', '{1}', '{2}' ) ),
		);

		echo '<fieldset class="sc-checks" data-sitechorus-one-per-language="' . esc_attr( (string) wp_json_encode( $taken ) ) . '"' . ( null === self::$error ? '' : ' aria-invalid="true" aria-describedby="sitechorus-link-error"' ) . '><legend class="sc-label">' . esc_html__( 'Pick one row per language', 'sitechorus' ) . '</legend>';
		echo '<p class="sc-error" id="sitechorus-link-error" role="alert">' . ( null === self::$error ? '' : esc_html( self::$error->getMessage() ) ) . '</p>';

		// The dialog opens with the first row of each language ticked; after a refusal, the rows that were sent.
		$ticked = array();

		foreach ( $objects as $ref ) {
			try {
				$item = $catalog->get( $actor, $ref );
			} catch ( ServiceError $error ) {
				continue;
			}

			$key      = $ref->kind . ':' . $ref->id;
			$language = $registry->find( (string) $item['edition'] );
			$id       = 'sitechorus-link-' . $ref->kind . '-' . $ref->id;
			$checked  = null === $picked ? ! isset( $ticked[ (string) $item['edition'] ] ) : in_array( $key, $picked, true );

			if ( $checked ) {
				$ticked[ (string) $item['edition'] ] = true;
			}

			echo '<label for="' . esc_attr( $id ) . '"><input type="checkbox" id="' . esc_attr( $id ) . '" name="members[]" value="' . esc_attr( $key ) . '" data-edition="' . esc_attr( (string) $item['edition'] ) . '" data-language="' . esc_attr( null === $language ? (string) $item['edition'] : $language->name ) . '" data-title="' . esc_attr( (string) $item['title'] ) . '"' . checked( $checked, true, false ) . ' /> ';
			echo '<span><strong>' . esc_html( '' === (string) $item['title'] ? __( '(no title)', 'sitechorus' ) : (string) $item['title'] ) . '</strong> <span class="sc-muted">' . esc_html( null === $language ? (string) $item['edition'] : $language->name ) . ' &middot; ' . esc_html( self::type_name( $ref->kind, (string) $item['type'] ) );

			if ( null !== $item['group'] ) {
				echo ' &middot; ' . esc_html__( 'already has translations', 'sitechorus' );
			}

			echo '</span></span></label>';
		}//end foreach

		echo '</fieldset><p class="sc-help">' . esc_html__( 'Linked items share their versions: the switcher and search engines show them as one page in different languages.', 'sitechorus' ) . '</p></div>';
		echo '<div class="sc-dialog-foot"><a class="button" href="' . esc_url( $close ) . '" data-sitechorus-dialog-close>' . esc_html__( 'Cancel', 'sitechorus' ) . '</a>';
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Link as translations', 'sitechorus' ) . '</button></div>';
		echo '</form>';
		Ui::dialog_end();

		Ui::page_end( array( 'wp sitechorus link <id> <id>' ), array( 'POST /wp-json/sitechorus/v1/groups {"members":[{"kind":"post","id":12},{"kind":"post","id":34}]}' ) );
	}

	/**
	 * The originals among the objects that have a post translation in a
	 * language, which "Mark as up to date" can mark. For one made from
	 * another version, such as German (Austria)'s from the German
	 * translation, that version instead: a mark names the post a
	 * translation was made from.
	 *
	 * @param Actor       $actor   Who reads.
	 * @param ObjectRef[] $objects Objects.
	 * @phpstan-param list<ObjectRef> $objects
	 * @param string      $edition Language.
	 * @return list<ObjectRef>
	 */
	private static function with_translation( Actor $actor, array $objects, string $edition ): array {
		$posts = array_values( array_filter( $objects, static fn ( ObjectRef $ref ): bool => ObjectRef::POST === $ref->kind ) );

		if ( array() === $posts ) {
			return array();
		}

		$found = array();

		foreach ( array_chunk( $posts, ContentCatalog::MAX_INCLUDE ) as $chunk ) {
			$found = array_merge(
				$found,
				( new ContentCatalog() )->list(
					$actor,
					array(
						'kind'    => ObjectRef::POST,
						'include' => implode( ',', array_map( static fn ( ObjectRef $ref ): int => $ref->id, $chunk ) ),
					),
					ContentCatalog::MAX_INCLUDE,
					null,
					false
				)['items']
			);
		}

		$versions = array();

		foreach ( $found as $item ) {
			$entry = (array) ( ( (array) $item['translations'] )[ $edition ] ?? array() );

			if ( is_int( $entry['id'] ?? null ) && 'missing' !== ( $entry['status'] ?? 'missing' ) ) {
				$versions[ (int) $item['id'] ] = $entry['id'];
			}
		}

		$with = array();
		update_meta_cache( 'post', array_values( $versions ) );

		foreach ( $versions as $original => $version ) {
			$with[] = ObjectRef::post( GroupMeta::read( ObjectRef::post( $version ) )['source_id'] ?? $original );
		}

		return $with;
	}

	/**
	 * Objects named as `post:12,term:7`; with `$images`, images too
	 * (`media:12`), for the Translate dialog, which translates their texts.
	 * Marking, linking and leaving untranslated take posts and terms only.
	 *
	 * @param string $keys   Objects, separated by commas.
	 * @param bool   $images Whether images are taken.
	 * @return list<ObjectRef>
	 */
	private static function refs( string $keys, bool $images = false ): array {
		$refs    = array();
		$pattern = $images ? '/^(post|term|media):([1-9][0-9]*)$/' : '/^(post|term):([1-9][0-9]*)$/';

		foreach ( explode( ',', $keys ) as $key ) {
			if ( 1 === preg_match( $pattern, trim( $key ), $match ) ) {
				$refs[ $match[1] . ':' . $match[2] ] = new ObjectRef( $match[1], (int) $match[2] );
			}
		}

		return array_slice( array_values( $refs ), 0, self::MAX_ROWS );
	}

	/**
	 * Singular name of a post type or taxonomy: "Page", "Category".
	 *
	 * @param string $kind `post` or `term`.
	 * @param string $type Post type or taxonomy.
	 * @return string
	 */
	private static function type_name( string $kind, string $type ): string {
		$object = ObjectRef::TERM === $kind ? get_taxonomy( $type ) : get_post_type_object( $type );

		return false !== $object && null !== $object && is_string( $object->labels->singular_name ?? null ) ? $object->labels->singular_name : $type;
	}

	/**
	 * The words of a chip.
	 *
	 * @param string $chip One of `TranslationsFilter::CHIPS`.
	 * @return string
	 */
	public static function chip_label( string $chip ): string {
		return match ( $chip ) {
			'all'                   => __( 'All', 'sitechorus' ),
			'decision'              => __( 'Needs a decision', 'sitechorus' ),
			self::CHIP_NOT_IN_MARKET => Labels::not_in_market(),
			self::CHIP_ONLY_IN      => Labels::role( GroupMeta::ROLE_MARKET_ONLY ),
			default                 => Labels::status( $chip ),
		};
	}

	/**
	 * The tone of a status chip (`ux.md` 2.5).
	 *
	 * @param string $chip Chip.
	 * @return string
	 */
	public static function chip_tone( string $chip ): string {
		return match ( $chip ) {
			'up_to_date'       => 'ok',
			'outdated'         => 'warn',
			'draft', TranslationState::STATUS_MARKET_PAGE => 'info',
			'decision'         => 'bad',
			'unknown_baseline' => 'dashed',
			'left_untranslated', self::CHIP_NOT_IN_MARKET, self::CHIP_ONLY_IN => 'dashed',
			default            => 'idle',
		};
	}
}
