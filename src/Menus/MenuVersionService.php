<?php
/**
 * Listing, making and unlinking menu versions.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Menus;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\Members;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ServiceError;
use SiteChorus\Support\SuccessNextStep;
use SiteChorus\Switcher\MenuItem;
use WP_Error;
use WP_Post;
use WP_Term;

/**
 * Classic menus and their versions per edition, as the API and WP-CLI show
 * and change them.
 *
 * Making a version copies the main menu into a new menu named "<menu name>
 * (<language name>)": items that point to posts and terms point to their
 * members in the edition, whatever their publication state, so a person can
 * publish the drafts later; in a language that shows market pages, items
 * without a member there point to the member of the nearest language of
 * its base language (a market page, or a post or term at its own address);
 * items without a member are left off and their children move up; custom
 * links and custom titles are copied for a person or agent to adjust; a
 * language switcher item keeps its options; the order is kept and the main
 * menu is untouched.
 *
 * A version's texts that are still the main menu's are listed wherever the
 * version is shown: a label, description or title attribute whose stored
 * text, trimmed, is not empty and equals the same field of an item of the
 * main menu. No mapping between the items is stored, so this also works for
 * versions made earlier. Switcher items are never listed, because their
 * labels never show. The texts route sets such texts and keeps every other
 * field of the items.
 *
 * @phpstan-type MenuText array{item:int,field:string,text:string}
 * @phpstan-type LabelledText array{item:int,field:string,text:string,label:string}
 * @phpstan-type ItemTexts array{item:int,texts:array<string,string>,label:string,listed:bool}
 * @phpstan-type MenuView array{id:int,name:string,items:int,locations:list<string>,edition:string,of:int|null,versions:array<string,int|null>|null,untranslated:list<MenuText>|null}
 */
final class MenuVersionService {

	public const TRANSLATE_ACTION = 'translate_menu';

	public const UNLINK_ACTION = 'unlink_menu';

	public const TEXTS_ACTION = 'update_menu_texts';

	/**
	 * The texts of a menu item as the API names them, each with the post
	 * field WordPress stores it in.
	 */
	public const TEXT_FIELDS = array(
		'title'       => 'post_title',
		'description' => 'post_content',
		'attr_title'  => 'post_excerpt',
	);

	/**
	 * Items one request may change the texts of.
	 */
	public const MAX_TEXT_ITEMS = 200;

	/**
	 * Post statuses a member may have to be linked in a new version.
	 */
	private const LINKABLE_STATUSES = array( 'publish', 'future', 'draft', 'pending', 'private' );

	/**
	 * Edition registry.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Version links.
	 *
	 * @var MenuVersions
	 */
	private MenuVersions $versions;

	/**
	 * Group members.
	 *
	 * @var Members
	 */
	private Members $members;

	/**
	 * Translatable types.
	 *
	 * @var TranslatableTypes
	 */
	private TranslatableTypes $types;

	/**
	 * The trimmed texts of main menus as this service read them, by menu ID
	 * and field.
	 *
	 * @var array<int,array<string,array<string,true>>>
	 */
	private array $main_texts = array();

	/**
	 * The texts of versions that are still their main menu's, as this
	 * service read them, by version ID.
	 *
	 * @var array<int,list<LabelledText>>
	 */
	private array $untranslated = array();

	/**
	 * Create the service.
	 *
	 * @param EditionRegistry|null $registry Edition registry.
	 * @param Policy|null          $policy   Permission policy.
	 * @param ActivityLog|null     $activity Activity log.
	 * @param MenuVersions|null    $versions Version links.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?Policy $policy = null, ?ActivityLog $activity = null, ?MenuVersions $versions = null ) {
		$this->registry = $registry ?? new EditionRegistry();
		$this->policy   = $policy ?? new Policy();
		$this->activity = $activity ?? new ActivityLog();
		$this->versions = $versions ?? new MenuVersions();
		$this->members  = new Members( null, null, $this->registry );
		$this->types    = new TranslatableTypes();
	}

	/**
	 * Every menu with its locations and its versions, by term ID.
	 *
	 * @param Actor $actor Actor.
	 * @return array{menus:list<array<string,mixed>>}
	 */
	public function all( Actor $actor ): array {
		$this->policy->require_read_content( $actor );

		$menus = get_terms(
			array(
				'taxonomy'   => MenuVersions::TAXONOMY,
				'hide_empty' => false,
				'orderby'    => 'term_id',
				'order'      => 'ASC',
			)
		);

		$views = array();

		foreach ( is_array( $menus ) ? $menus : array() as $menu ) {
			if ( $menu instanceof WP_Term ) {
				$views[] = $this->view( $actor, $menu );
			}
		}

		return array( 'menus' => $views );
	}

	/**
	 * Make a menu's version in an edition.
	 *
	 * @param Actor  $actor   Actor.
	 * @param int    $id      Main menu term ID.
	 * @param string $edition Edition ID.
	 * @param bool   $dry_run Only report.
	 * @return array<string,mixed> `{ action, dry_run, changed, menu, items, next_step }`, with `summary` for a dry run. `items.untranslated` lists the texts still the same as in the main menu: with the version's item IDs, or for a dry run with the main menu's.
	 * @throws ServiceError When the menu or edition does not exist, the edition is the main one, the menu is a version, or a version exists.
	 */
	public function translate( Actor $actor, int $id, string $edition, bool $dry_run = false ): array {
		$this->policy->require_translate_menus( $actor );

		$menu   = $this->menu( $id );
		$target = $this->edition( $actor, $edition );

		$this->refuse_main_edition( $target, $id );

		$of = $this->versions->of( $id );

		if ( null !== $of ) {
			$refusal = ServiceError::refused(
				'sitechorus_menu_is_version',
				/* translators: %d: Menu ID. */
				sprintf( __( 'This menu is a version of menu %d. Make versions of the main menu instead.', 'sitechorus' ), $of['menu'] ),
				array(
					'menu' => $id,
					'of'   => $of['menu'],
				)
			);
			throw $refusal;
		}

		$existing = $this->versions->versions( $id )[ $target->id ] ?? null;

		if ( null !== $existing ) {
			$refusal = ServiceError::refused(
				'sitechorus_menu_version_exists',
				/* translators: 1: Language name, such as "German", 2: Menu ID. */
				sprintf( __( 'This menu already has a %1$s version, menu %2$d.', 'sitechorus' ), $target->name, $existing ),
				array(
					'menu'      => $existing,
					'of'        => $id,
					'edition'   => $target->id,
					'next_step' => array(
						/* translators: %d: Menu ID. */
						'text' => sprintf( __( 'Edit menu %d under Appearance → Menus, or unlink it first to make a new version.', 'sitechorus' ), $existing ),
					),
				)
			);
			throw $refusal;
		}

		$plan = $this->plan( $menu, $target );
		$name = $this->free_name( sprintf( '%1$s (%2$s)', $menu->name, $target->native_name ) );

		$report = array(
			'action'  => self::TRANSLATE_ACTION,
			'dry_run' => $dry_run,
			'changed' => true,
			'menu'    => array(
				'id'      => null,
				'name'    => $name,
				'edition' => $target->id,
				'of'      => $id,
			),
			'items'   => $plan['report'],
		);

		if ( $dry_run ) {
			// The version's items do not exist yet: the texts are named by the items they are copied from.
			$untranslated = self::same_texts( $plan['texts'], $this->main_texts_of( $id ) );

			$report['items']['untranslated'] = self::without_labels( $untranslated );
			$report['next_step']             = self::texts_next_step( $id, $name, $menu->name, $target, $untranslated, true );
			$report['summary']               = $this->summary( $menu, $target, $plan['report'], $untranslated );

			return $report;
		}

		$version = wp_create_nav_menu( $name );

		if ( $version instanceof WP_Error ) {
			$refusal = ServiceError::refused(
				'sitechorus_copy_failed',
				__( 'WordPress could not create the menu. Nothing was changed.', 'sitechorus' ),
				array( 'reason' => $version->get_error_code() )
			);
			throw $refusal;
		}

		$this->copy_items( (int) $version, $plan['items'] );
		$this->versions->link( $id, $target->id, (int) $version );

		$untranslated = $this->untranslated_of( (int) $version, $id );

		$report['menu']['id']            = (int) $version;
		$report['items']['untranslated'] = self::without_labels( $untranslated );
		$report['next_step']             = self::texts_next_step( $id, $name, $menu->name, $target, $untranslated, false );

		$this->activity->record(
			$actor,
			'menu_translated',
			/* translators: 1: Menu name, 2: Language name, such as "German", 3: New menu name. */
			sprintf( __( 'Made the %2$s version of the menu "%1$s" as "%3$s".', 'sitechorus' ), $menu->name, $target->name, $name ),
			ObjectRef::term( (int) $version ),
			$target->id,
			'',
			array(
				'of'       => $id,
				'left_off' => $plan['report']['left_off'],
			)
		);

		return $report;
	}

	/**
	 * Remove the link between a menu and its version in an edition. Both
	 * menus stay; the version becomes an ordinary menu.
	 *
	 * @param Actor  $actor   Actor.
	 * @param int    $id      Main menu term ID, or the version's.
	 * @param string $edition Edition ID.
	 * @param bool   $dry_run Only report.
	 * @return array<string,mixed> `{ action, dry_run, changed, menu, version, summary }`; `summary` says what was done, or for a dry run what would be done.
	 * @throws ServiceError When the menu, the edition or the link does not exist.
	 */
	public function unlink( Actor $actor, int $id, string $edition, bool $dry_run = false ): array {
		$this->policy->require_translate_menus( $actor );

		$this->menu( $id );
		$target = $this->edition( $actor, $edition );

		[ 'main' => $main, 'version' => $version ] = $this->linked_version( $id, $target );

		$main_menu    = $this->menu( $main );
		$version_menu = $this->menu( $version );

		if ( ! $dry_run ) {
			$this->versions->unlink( $main, $target->id );

			$this->activity->record(
				$actor,
				'menu_unlinked',
				/* translators: 1: Menu name, 2: Language name, such as "German", 3: Version menu name. */
				sprintf( __( 'Unlinked "%3$s" from the menu "%1$s"; it is no longer its %2$s version.', 'sitechorus' ), $main_menu->name, $target->name, $version_menu->name ),
				ObjectRef::term( $version ),
				$target->id,
				'',
				array( 'of' => $main )
			);
		}

		$report = array(
			'action'  => self::UNLINK_ACTION,
			'dry_run' => $dry_run,
			'changed' => true,
			'menu'    => $this->view( $actor, $main_menu, $dry_run ? array( $target->id => null ) : array() ),
			'version' => $dry_run ? array_merge(
				$this->view( $actor, $version_menu ),
				array(
					'edition'      => $this->registry->document()->main()->id,
					'of'           => null,
					'untranslated' => null,
				)
			) : $this->view( $actor, $version_menu ),
		);

		$report['summary'] = array(
			$dry_run
				/* translators: 1: Version menu name, 2: Menu name, 3: Language name. */
				? sprintf( __( 'Unlink "%1$s" from "%2$s". %3$s pages then show "%2$s" with its links mapped, and "%1$s" stays as an ordinary menu.', 'sitechorus' ), $version_menu->name, $main_menu->name, $target->name )
				/* translators: 1: Version menu name, 2: Menu name, 3: Language name. */
				: sprintf( __( 'Unlinked "%1$s" from "%2$s". %3$s pages now show "%2$s" with its links mapped, and "%1$s" stays as an ordinary menu.', 'sitechorus' ), $version_menu->name, $main_menu->name, $target->name ),
		);

		return $report;
	}

	/**
	 * Set the labels, descriptions and title attributes of items of a menu's
	 * version in an edition. A text that is sent replaces the item's own, a
	 * field left out stays as it is, and an empty label makes a page's or
	 * term's item show its title again. Every other field of an item stays
	 * as it is. Nothing changes unless every item of the request is one of
	 * the version's and every text is valid.
	 *
	 * @param Actor               $actor   Actor.
	 * @param int                 $id      Main menu term ID, or the version's.
	 * @param string              $edition Edition ID.
	 * @param array<string,mixed> $request `{ items: [ { item, title?, description?, attr_title? } ] }`.
	 * @param bool                $dry_run Only report.
	 * @return array<string,mixed> `{ action, dry_run, changed, menu, summary }`: `menu` is the version as the list shows it (for a dry run, as it would be), and `summary` says what was done (for a dry run, what would be done).
	 * @throws ServiceError When the menu, the edition or the version does not exist, the request names an item that is not the version's or a text that is not valid, or WordPress refuses an item.
	 */
	public function update_texts( Actor $actor, int $id, string $edition, array $request, bool $dry_run = false ): array {
		$this->policy->require_translate_menus( $actor );

		$this->menu( $id );
		$target = $this->edition( $actor, $edition );

		[ 'main' => $main, 'version' => $version ] = $this->linked_version( $id, $target );

		$main_menu    = $this->menu( $main );
		$version_menu = $this->menu( $version );
		$items        = array();

		// Items a person added but did not save yet are drafts; they can be changed too.
		foreach ( self::items( $version, 'publish,draft' ) as $item ) {
			$items[ (int) $item->ID ] = $item;
		}

		$changes = self::text_changes( $request, $items, $version_menu, $main_menu, $target );
		$count   = 0;

		foreach ( $changes as $change ) {
			$count += count( $change['texts'] );
		}

		if ( ! $dry_run && $count > 0 ) {
			self::write_texts( $version, $items, $changes );
			unset( $this->untranslated[ $version ] );

			$this->activity->record(
				$actor,
				'menu_texts_updated',
				sprintf(
					/* translators: 1: Number of texts, 2: Language name, such as "English", 3: Main menu name. */
					_n( 'Changed %1$d text of the %2$s version of the menu "%3$s".', 'Changed %1$d texts of the %2$s version of the menu "%3$s".', $count, 'sitechorus' ),
					$count,
					$target->name,
					$main_menu->name
				),
				ObjectRef::term( $version ),
				$target->id,
				'',
				array(
					'of'    => $main,
					'items' => array_map(
						static fn ( array $change ): array => array(
							'item'   => $change['item'],
							'fields' => array_keys( $change['texts'] ),
						),
						$changes
					),
				)
			);
		}//end if

		$view = $this->view( $actor, $version_menu );

		if ( $dry_run ) {
			$view['untranslated'] = self::without_labels( self::same_texts( self::texts_after( $items, $changes ), $this->main_texts_of( $main ) ) );
		}

		return array(
			'action'  => self::TEXTS_ACTION,
			'dry_run' => $dry_run,
			'changed' => $count > 0,
			'menu'    => $view,
			'summary' => array( self::texts_summary( $count, $target, $main_menu, $dry_run ) ),
		);
	}

	/**
	 * The texts of a version that are still the same as in its main menu,
	 * each with the label of its item for sentences. Empty for a menu that
	 * is no version.
	 *
	 * @param int $version Version menu term ID.
	 * @return list<array{item:int,field:string,text:string,label:string}>
	 */
	public function untranslated_texts( int $version ): array {
		$of = $this->versions->of( $version );

		return null === $of ? array() : $this->untranslated_of( $version, $of['menu'] );
	}

	/**
	 * Untranslated texts as sentences name them: a label in quotes, or "the
	 * description of "Help"" and "the title attribute of "Help"".
	 *
	 * @param array<int,array{item:int,field:string,text:string,label:string}> $texts Texts with the labels of their items.
	 * @return list<string>
	 */
	public static function text_phrases( array $texts ): array {
		$phrases = array();

		foreach ( $texts as $text ) {
			if ( 'description' === $text['field'] ) {
				$phrases[] = sprintf(
					/* translators: %s: Label of a menu item. */
					__( 'the description of "%s"', 'sitechorus' ),
					$text['label']
				);
			} elseif ( 'attr_title' === $text['field'] ) {
				$phrases[] = sprintf(
					/* translators: %s: Label of a menu item. */
					__( 'the title attribute of "%s"', 'sitechorus' ),
					$text['label']
				);
			} else {
				$phrases[] = '"' . self::plain( $text['text'] ) . '"';
			}
		}

		return $phrases;
	}

	/**
	 * The main menu and its version in an edition, for a request that names
	 * either of them.
	 *
	 * @param int     $id      Main menu term ID, or the version's.
	 * @param Edition $edition Edition.
	 * @return array{main:int,version:int}
	 * @throws ServiceError When the menu has no version in the edition.
	 */
	private function linked_version( int $id, Edition $edition ): array {
		$of      = $this->versions->of( $id );
		$main    = null !== $of && $of['edition'] === $edition->id ? $of['menu'] : $id;
		$version = $this->versions->versions( $main )[ $edition->id ] ?? null;

		if ( null === $version ) {
			$refusal = ServiceError::not_found(
				'sitechorus_menu_version_not_found',
				/* translators: 1: Menu ID, 2: Language name, such as "German". */
				sprintf( __( 'Menu %1$d has no %2$s version.', 'sitechorus' ), $id, $edition->name ),
				array(
					'menu'    => $id,
					'edition' => $edition->id,
				)
			);
			throw $refusal;
		}

		return array(
			'main'    => $main,
			'version' => $version,
		);
	}

	/**
	 * Check a request to change texts before anything changes, and find the
	 * texts it changes: the fields whose text, trimmed, differs from the
	 * stored one. Every problem is listed, each naming its item.
	 *
	 * @param array<string,mixed> $request Request.
	 * @param array<int,WP_Post>  $items   The version's items by ID.
	 * @param WP_Term             $version Version.
	 * @param WP_Term             $main    Main menu.
	 * @param Edition             $edition The version's edition.
	 * @return list<array{item:int,texts:array<string,string>}> The new texts by item, only those that change.
	 * @throws ServiceError `sitechorus_invalid_parameter` with every problem in `details.errors`.
	 */
	private static function text_changes( array $request, array $items, WP_Term $version, WP_Term $main, Edition $edition ): array {
		$entries  = $request['items'] ?? null;
		$problems = array();

		foreach ( array_diff( array_keys( $request ), array( 'items' ) ) as $unknown ) {
			/* translators: %s: Field name the request sent. */
			$problems[] = self::problem( (string) $unknown, sprintf( __( 'This request has no "%s". Send the texts in "items".', 'sitechorus' ), $unknown ) );
		}

		if ( ! is_array( $entries ) || ! array_is_list( $entries ) ) {
			$problems[] = self::problem( 'items', __( 'Send the texts in "items": a list of the menu items to change, each with its ID in "item" and its new texts in "title", "description" and "attr_title".', 'sitechorus' ) );
			$entries    = array();
		} elseif ( count( $entries ) > self::MAX_TEXT_ITEMS ) {
			/* translators: %d: Maximum number of menu items. */
			$problems[] = self::problem( 'items', sprintf( __( 'Send at most %d menu items at a time.', 'sitechorus' ), self::MAX_TEXT_ITEMS ) );
			$entries    = array();
		}

		$changes = array();
		$seen    = array();

		foreach ( $entries as $index => $entry ) {
			$field = 'items[' . $index . ']';

			if ( ! is_array( $entry ) || ( array() !== $entry && array_is_list( $entry ) ) ) {
				$problems[] = self::problem( $field, __( 'Each entry of "items" needs the ID of a menu item in "item" and the texts to change.', 'sitechorus' ) );
				continue;
			}

			$id = $entry['item'] ?? null;

			if ( ! is_int( $id ) || $id < 1 ) {
				$problems[] = self::problem( $field . '.item', __( 'Name each menu item by its ID in "item", such as 812.', 'sitechorus' ) );
				continue;
			}

			foreach ( array_diff( array_map( 'strval', array_keys( $entry ) ), array_merge( array( 'item' ), array_keys( self::TEXT_FIELDS ) ) ) as $unknown ) {
				/* translators: 1: Field name the request sent, 2: Menu item ID. */
				$problems[] = self::problem( $field . '.' . $unknown, sprintf( __( 'Menu items have no text called "%1$s" (item %2$d). Send "title", "description" or "attr_title".', 'sitechorus' ), $unknown, $id ) );
			}

			$item = $items[ $id ] ?? null;

			if ( null === $item ) {
				/* translators: 1: Menu item ID, 2: Name of the version, 3: Language name, such as "German", 4: Main menu name. */
				$problems[] = self::problem( $field . '.item', sprintf( __( 'Item %1$d is not in "%2$s", the %3$s version of "%4$s". Send only the IDs of its items.', 'sitechorus' ), $id, $version->name, $edition->name, $main->name ) );
				continue;
			}

			if ( isset( $seen[ $id ] ) ) {
				/* translators: %d: Menu item ID. */
				$problems[] = self::problem( $field . '.item', sprintf( __( 'Item %d is sent twice. Send each item once, with all the texts to change.', 'sitechorus' ), $id ) );
				continue;
			}

			$seen[ $id ] = true;
			$texts       = array();

			foreach ( array_keys( self::TEXT_FIELDS ) as $name ) {
				if ( ! array_key_exists( $name, $entry ) ) {
					continue;
				}

				if ( ! is_string( $entry[ $name ] ) ) {
					/* translators: 1: Field name, such as "title", 2: Menu item ID. */
					$problems[] = self::problem( $field . '.' . $name, sprintf( __( 'Send "%1$s" of item %2$d as text, or leave it out to keep it as it is.', 'sitechorus' ), $name, $id ) );
					continue;
				}

				$text = trim( $entry[ $name ] );

				if ( 'title' === $name && '' === $text && 'custom' === ( get_object_vars( $item )['type'] ?? '' ) ) {
					/* translators: %d: Menu item ID. */
					$problems[] = self::problem( $field . '.title', sprintf( __( 'Item %d is a custom link, so it needs a label. Send a "title" that is not empty.', 'sitechorus' ), $id ) );
					continue;
				}

				if ( trim( self::stored_text( $item, $name ) ) !== $text ) {
					$texts[ $name ] = $text;
				}
			}//end foreach

			if ( array() !== $texts ) {
				$changes[] = array(
					'item'  => $id,
					'texts' => $texts,
				);
			}
		}//end foreach

		if ( array() !== $problems ) {
			$refusal = ServiceError::validation( $problems );
			throw $refusal;
		}

		return $changes;
	}

	/**
	 * Write changed texts through WordPress, each item with all its other
	 * fields as they are. When WordPress refuses an item, the items written
	 * before it get their texts back.
	 *
	 * @param int                                                   $version Version menu term ID.
	 * @param array<int,WP_Post>                                    $items   The version's items by ID.
	 * @param array<int,array{item:int,texts:array<string,string>}> $changes New texts by item.
	 * @phpstan-param list<array{item:int,texts:array<string,string>}> $changes
	 * @throws ServiceError When WordPress refuses an item.
	 */
	private static function write_texts( int $version, array $items, array $changes ): void {
		$written = array();

		foreach ( $changes as $change ) {
			$kept  = self::kept_args( $items[ $change['item'] ] );
			$texts = array();

			foreach ( $change['texts'] as $field => $text ) {
				$texts[ self::text_arg( $field ) ] = $text;
			}

			$result = wp_update_nav_menu_item( $version, $change['item'], wp_slash( array_merge( $kept, $texts ) ) );

			if ( $result instanceof WP_Error ) {
				foreach ( $written as $item => $args ) {
					wp_update_nav_menu_item( $version, $item, wp_slash( $args ) );
				}

				$refusal = ServiceError::refused(
					'sitechorus_save_failed',
					/* translators: %d: Menu item ID. */
					sprintf( __( 'WordPress could not save menu item %d, so no text was changed.', 'sitechorus' ), $change['item'] ),
					array(
						'reason' => $result->get_error_code(),
						'item'   => $change['item'],
					)
				);
				throw $refusal;
			}

			$written[ $change['item'] ] = $kept;
		}//end foreach
	}

	/**
	 * What the texts route says it did, or for a dry run would do.
	 *
	 * @param int     $count   Texts that change.
	 * @param Edition $edition The version's edition.
	 * @param WP_Term $main    Main menu.
	 * @param bool    $dry_run Whether it is a dry run.
	 * @return string
	 */
	private static function texts_summary( int $count, Edition $edition, WP_Term $main, bool $dry_run ): string {
		if ( 0 === $count ) {
			return $dry_run ? __( 'Nothing would change.', 'sitechorus' ) : __( 'Nothing changed.', 'sitechorus' );
		}

		if ( $dry_run ) {
			return sprintf(
				/* translators: 1: Number of texts, 2: Language name, such as "English", 3: Main menu name. */
				_n( 'Change %1$d text of the %2$s version of "%3$s".', 'Change %1$d texts of the %2$s version of "%3$s".', $count, 'sitechorus' ),
				$count,
				$edition->name,
				$main->name
			);
		}

		return sprintf(
			/* translators: 1: Number of texts, 2: Language name, such as "English", 3: Main menu name. */
			_n( 'Changed %1$d text of the %2$s version of "%3$s".', 'Changed %1$d texts of the %2$s version of "%3$s".', $count, 'sitechorus' ),
			$count,
			$edition->name,
			$main->name
		);
	}

	/**
	 * What to do about the texts of a new version that are still the main
	 * menu's: change them under Appearance → Menus, or send them to the
	 * texts route with `sitechorus menus texts set`. WP-CLI has no command
	 * for menu texts. On the real call the command names the item and field
	 * of the first listed text; a dry run makes no items, so `<item>.<field>`
	 * stands for them. `<text>` stands for the text the person writes, and
	 * the step's text says what goes in each placeholder. Null when no text
	 * is listed.
	 *
	 * @param int                            $main         Main menu term ID.
	 * @param string                         $name         Name of the version.
	 * @param string                         $of           Name of the main menu.
	 * @param Edition                        $edition      The version's edition.
	 * @param array<int,array<string,mixed>> $untranslated Texts still the same as in the main menu, in the order `items.untranslated` lists them.
	 * @phpstan-param list<LabelledText> $untranslated
	 * @param bool                           $dry_run      Whether the version is not made yet.
	 * @return array{text:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string}}|null
	 */
	private static function texts_next_step( int $main, string $name, string $of, Edition $edition, array $untranslated, bool $dry_run ): ?array {
		$count = count( $untranslated );

		if ( 0 === $count ) {
			return null;
		}

		$command = 'sitechorus menus texts set ' . $main . ' --edition ' . $edition->id . ' --set ';

		if ( $dry_run ) {
			$text = sprintf(
				/* translators: 1: Number of texts, 2: Name of the new menu, 3: Main menu name, 4: Language name, such as "German", 5: Placeholder in the command for an item and field, "<item>.<field>", 6: Placeholder in the command for the text, "<text>". */
				_n( '%1$d text of "%2$s" would be the same as in "%3$s". Once the menu is made, change it under Appearance → Menus if it needs a version in %4$s, or with the command, replacing %5$s with its item and field in "%2$s" and %6$s with the %4$s text.', '%1$d texts of "%2$s" would be the same as in "%3$s". Once the menu is made, change them under Appearance → Menus if they need a version in %4$s, or with the command (one --set per text), replacing %5$s with an item and field of "%2$s" and %6$s with the %4$s text.', $count, 'sitechorus' ),
				$count,
				$name,
				$of,
				$edition->name,
				'<item>.<field>',
				'<text>'
			);

			return SuccessNextStep::of( $text, $command . '<item>.<field>=<text>', null, 'PUT', '/menus/' . $main . '/texts/' . rawurlencode( $edition->id ) );
		}

		$text = sprintf(
			/* translators: 1: Number of texts, 2: Name of the new menu, 3: Main menu name, 4: Language name, such as "German", 5: Placeholder in the command for the text, "<text>". */
			_n( '%1$d text of "%2$s" is still the same as in "%3$s". Change it under Appearance → Menus if it needs a version in %4$s, or with the command, replacing %5$s with the %4$s text.', '%1$d texts of "%2$s" are still the same as in "%3$s". Change them under Appearance → Menus if they need a version in %4$s, or with the command (one --set per text), replacing %5$s with the %4$s text.', $count, 'sitechorus' ),
			$count,
			$name,
			$of,
			$edition->name,
			'<text>'
		);

		return SuccessNextStep::of( $text, $command . $untranslated[0]['item'] . '.' . $untranslated[0]['field'] . '=<text>', null, 'PUT', '/menus/' . $main . '/texts/' . rawurlencode( $edition->id ) );
	}

	/**
	 * A menu as the list shows it.
	 *
	 * @param Actor               $actor    Actor.
	 * @param WP_Term             $menu     Menu.
	 * @param array<string,mixed> $override Versions to show differently (for a dry run), by edition ID.
	 * @return array<string,mixed>
	 * @phpstan-return MenuView
	 */
	public function view( Actor $actor, WP_Term $menu, array $override = array() ): array {
		$document = $this->registry->document();
		$hidden   = $this->policy->can_see_hidden_editions( $actor );
		$id       = (int) $menu->term_id;
		$of       = $this->versions->of( $id );
		$versions = null;

		if ( null === $of ) {
			$stored   = $this->versions->versions( $id );
			$versions = array();

			foreach ( $document->all() as $edition ) {
				if ( $document->is_main( $edition->id ) || ( ! $edition->is_live() && ! $hidden ) ) {
					continue;
				}

				$versions[ $edition->id ] = array_key_exists( $edition->id, $override ) ? null : ( $stored[ $edition->id ] ?? null );
			}
		}

		$locations = array();

		foreach ( get_nav_menu_locations() as $location => $menu_id ) {
			if ( (int) $menu_id === $id ) {
				$locations[] = (string) $location;
			}
		}

		return array(
			'id'           => $id,
			'name'         => $menu->name,
			'items'        => (int) $menu->count,
			'locations'    => $locations,
			'edition'      => null === $of ? $document->main()->id : $of['edition'],
			'of'           => null === $of ? null : $of['menu'],
			'versions'     => $versions,
			'untranslated' => null === $of ? null : self::without_labels( $this->untranslated_of( $id, $of['menu'] ) ),
		);
	}

	/**
	 * What the version gets: every item of the main menu with its target in
	 * the edition, the items left off and their children moved up, and the
	 * texts of the items it copies, named by the items they come from.
	 *
	 * @param WP_Term $menu    Main menu.
	 * @param Edition $edition Target edition.
	 * @return array{items:list<array<string,mixed>>,report:array{copied:int,mapped:int,custom:int,left_off:list<array<string,mixed>>},texts:list<ItemTexts>}
	 */
	private function plan( WP_Term $menu, Edition $edition ): array {
		$items = self::items( (int) $menu->term_id );

		// The main menu's texts, for the texts its version keeps.
		$this->main_texts[ (int) $menu->term_id ] = self::text_set( $items );

		$parents  = array();
		$left_out = array();
		$planned  = array();
		$texts    = array();
		$mapped   = 0;
		$custom   = 0;

		foreach ( $items as $item ) {
			// Menu items carry the fields wp_setup_nav_menu_item() added.
			$fields         = get_object_vars( $item );
			$id             = (int) $item->ID;
			$parents[ $id ] = (int) ( $fields['menu_item_parent'] ?? 0 );
			$type           = (string) ( $fields['type'] ?? '' );
			$object         = (string) ( $fields['object'] ?? '' );
			$object_id      = (int) ( $fields['object_id'] ?? 0 );
			$ref            = $this->translatable_ref( $type, $object, $object_id );

			if ( null !== $ref ) {
				$member = $this->member_in( $ref, $this->linked_editions( $edition ) );

				if ( null === $member ) {
					$left_out[ $id ] = true;
					$planned[ $id ]  = array(
						'item'   => $id,
						'object' => $ref->to_array(),
						'title'  => self::left_off_title( $item, $ref ),
					);
					continue;
				}

				$object_id = $member;
				++$mapped;
			} elseif ( 'custom' === $type ) {
				++$custom;
			}

			$planned[ $id ] = array( 'menu-item-object-id' => $object_id ) + self::item_args( $item );
			$texts[ $id ]   = self::item_texts( $item );
		}//end foreach

		$remaining = MenuTree::without( $parents, $left_out );
		$moved     = MenuTree::children_moved( $parents, $left_out );
		$copy      = array();
		$left_off  = array();
		$copied    = array();

		foreach ( array_keys( $parents ) as $id ) {
			if ( isset( $left_out[ $id ] ) ) {
				$left_off[] = $planned[ $id ] + array( 'children_moved' => $moved[ $id ] ?? 0 );
				continue;
			}

			$copy[]   = array(
				'source' => $id,
				'parent' => $remaining[ $id ] ?? 0,
				'args'   => $planned[ $id ],
			);
			$copied[] = $texts[ $id ];
		}

		return array(
			'items'  => $copy,
			'report' => array(
				'copied'   => count( $copy ),
				'mapped'   => $mapped,
				'custom'   => $custom,
				'left_off' => $left_off,
			),
			'texts'  => $copied,
		);
	}

	/**
	 * The arguments of `wp_update_nav_menu_item()` that copy a menu item as
	 * it is: its type, object, link, texts, target, classes and XFN.
	 * WordPress rewrites every field from these arguments and falls back to
	 * a custom link for the ones it is not given.
	 *
	 * @param WP_Post $item Menu item, with the fields wp_setup_nav_menu_item() added.
	 * @return array<string,mixed>
	 */
	private static function item_args( WP_Post $item ): array {
		$fields  = get_object_vars( $item );
		$type    = (string) ( $fields['type'] ?? '' );
		$classes = is_array( $fields['classes'] ?? null ) ? $fields['classes'] : array();

		return array(
			'menu-item-object-id'   => (int) ( $fields['object_id'] ?? 0 ),
			'menu-item-object'      => (string) ( $fields['object'] ?? '' ),
			'menu-item-type'        => $type,
			'menu-item-title'       => $item->post_title,
			'menu-item-url'         => 'custom' === $type ? (string) ( $fields['url'] ?? '' ) : '',
			'menu-item-description' => $item->post_content,
			'menu-item-attr-title'  => $item->post_excerpt,
			'menu-item-target'      => (string) ( $fields['target'] ?? '' ),
			'menu-item-classes'     => implode( ' ', array_filter( array_map( 'strval', $classes ) ) ),
			'menu-item-xfn'         => (string) ( $fields['xfn'] ?? '' ),
			'menu-item-status'      => 'publish',
		);
	}

	/**
	 * The arguments that write an existing menu item back as it is: those of
	 * `item_args()`, with the item's own parent, position, status and dates,
	 * which WordPress would otherwise reset.
	 *
	 * @param WP_Post $item Menu item, with the fields wp_setup_nav_menu_item() added.
	 * @return array<string,mixed>
	 */
	private static function kept_args( WP_Post $item ): array {
		// wp_get_nav_menu_items() numbers the items it returns 1, 2, 3…; the stored position can have gaps.
		$position = (int) get_post_field( 'menu_order', (int) $item->ID, 'raw' );

		return array_merge(
			self::item_args( $item ),
			array(
				'menu-item-parent-id'     => (int) ( get_object_vars( $item )['menu_item_parent'] ?? 0 ),
				// WordPress gives the first item of an empty menu position 0, and moves an item with position 0 to the end.
				'menu-item-position'      => max( 1, $position ),
				'menu-item-status'        => 'draft' === $item->post_status ? 'draft' : 'publish',
				'menu-item-post-date'     => $item->post_date,
				'menu-item-post-date-gmt' => $item->post_date_gmt,
			)
		);
	}

	/**
	 * The argument of `wp_update_nav_menu_item()` for a text.
	 *
	 * @param string $field `title`, `description` or `attr_title`.
	 * @return string
	 */
	private static function text_arg( string $field ): string {
		return match ( $field ) {
			'title' => 'menu-item-title',
			'description' => 'menu-item-description',
			default => 'menu-item-attr-title',
		};
	}

	/**
	 * A text of a menu item as stored, not as WordPress fills it in for
	 * display: an item without a label of its own has an empty title.
	 *
	 * @param WP_Post $item  Menu item.
	 * @param string  $field `title`, `description` or `attr_title`.
	 * @return string
	 */
	private static function stored_text( WP_Post $item, string $field ): string {
		return match ( $field ) {
			'title' => $item->post_title,
			'description' => $item->post_content,
			default => $item->post_excerpt,
		};
	}

	/**
	 * A menu item's stored texts by field, with its label for sentences and
	 * whether its texts can be listed: not for a switcher item, whose label
	 * never shows, nor for an item whose page or term is gone, which
	 * WordPress leaves out of menus.
	 *
	 * @param WP_Post $item Menu item, with the fields wp_setup_nav_menu_item() added.
	 * @return array<string,mixed>
	 * @phpstan-return ItemTexts
	 */
	private static function item_texts( WP_Post $item ): array {
		$texts = array();

		foreach ( array_keys( self::TEXT_FIELDS ) as $field ) {
			$texts[ $field ] = self::stored_text( $item, $field );
		}

		return array(
			'item'   => (int) $item->ID,
			'texts'  => $texts,
			'label'  => self::label_of( $item ),
			'listed' => ! MenuItem::renders_switcher( $item ) && empty( get_object_vars( $item )['_invalid'] ),
		);
	}

	/**
	 * What people call a menu item: its label as menus show it, else its
	 * address, else its ID.
	 *
	 * @param WP_Post $item Menu item, with the fields wp_setup_nav_menu_item() added.
	 * @return string
	 */
	private static function label_of( WP_Post $item ): string {
		$fields = get_object_vars( $item );
		$label  = self::plain( (string) ( $fields['title'] ?? '' ) );

		if ( '' === $label ) {
			$label = trim( (string) ( $fields['url'] ?? '' ) );
		}

		return '' === $label ? '#' . $item->ID : $label;
	}

	/**
	 * What an item that is left off is called, as plain text: its own label,
	 * else its page's title or its term's name as runs and the content list
	 * give them, not as menus print them (curly quotes, `&#038;`). An item
	 * whose page has no title, or is gone, keeps the name WordPress gives it
	 * ("#88 (no title)").
	 *
	 * @param WP_Post   $item Menu item, with the fields wp_setup_nav_menu_item() added.
	 * @param ObjectRef $ref  The post or term it points to.
	 * @return string
	 */
	private static function left_off_title( WP_Post $item, ObjectRef $ref ): string {
		$title = Labels::plain_text( $item->post_title );

		if ( '' === $title ) {
			$title = (string) Labels::plain_title( $ref );
		}

		return '' === $title ? Labels::plain_text( (string) ( get_object_vars( $item )['title'] ?? '' ) ) : $title;
	}

	/**
	 * A text as plain words for sentences: without tags or entities.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function plain( string $text ): string {
		$plain = trim( wp_strip_all_tags( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );

		return '' === $plain ? trim( $text ) : $plain;
	}

	/**
	 * The published items of a menu in their order, with the fields
	 * wp_setup_nav_menu_item() adds.
	 *
	 * @param int    $menu   Menu term ID.
	 * @param string $status Post statuses, separated by commas.
	 * @return list<WP_Post>
	 */
	private static function items( int $menu, string $status = 'publish' ): array {
		$items = wp_get_nav_menu_items( $menu, array( 'post_status' => $status ) );

		return array_values( array_filter( is_array( $items ) ? $items : array(), static fn ( mixed $item ): bool => $item instanceof WP_Post ) );
	}

	/**
	 * The trimmed texts of menu items that are not empty, by field.
	 *
	 * @param WP_Post[] $items Menu items.
	 * @phpstan-param list<WP_Post> $items
	 * @return array<string,array<string,true>>
	 */
	private static function text_set( array $items ): array {
		$set = array_fill_keys( array_keys( self::TEXT_FIELDS ), array() );

		foreach ( $items as $item ) {
			foreach ( array_keys( self::TEXT_FIELDS ) as $field ) {
				$text = trim( self::stored_text( $item, $field ) );

				if ( '' !== $text ) {
					$set[ $field ][ $text ] = true;
				}
			}
		}

		return $set;
	}

	/**
	 * The trimmed texts of a main menu by field, read once per service.
	 *
	 * @param int $main Main menu term ID.
	 * @return array<string,array<string,true>>
	 */
	private function main_texts_of( int $main ): array {
		if ( ! isset( $this->main_texts[ $main ] ) ) {
			$this->main_texts[ $main ] = self::text_set( self::items( $main ) );
		}

		return $this->main_texts[ $main ];
	}

	/**
	 * The texts of a version that are still the same as in its main menu,
	 * read once per service.
	 *
	 * @param int $version Version menu term ID.
	 * @param int $main    Main menu term ID.
	 * @return list<LabelledText>
	 */
	private function untranslated_of( int $version, int $main ): array {
		if ( ! isset( $this->untranslated[ $version ] ) ) {
			$this->untranslated[ $version ] = self::same_texts( array_map( array( self::class, 'item_texts' ), self::items( $version ) ), $this->main_texts_of( $main ) );
		}

		return $this->untranslated[ $version ];
	}

	/**
	 * The texts of items that are still the main menu's: not empty after
	 * trimming, and the same as the same field of an item of the main menu.
	 * Switcher items are left out, because their labels never show, and so
	 * are items WordPress leaves out of menus.
	 *
	 * @param array<int,array<string,mixed>>   $items Items, in their order.
	 * @phpstan-param list<ItemTexts> $items
	 * @param array<string,array<string,true>> $main  The main menu's trimmed texts by field.
	 * @return list<LabelledText>
	 */
	private static function same_texts( array $items, array $main ): array {
		$same = array();

		foreach ( $items as $item ) {
			if ( ! $item['listed'] ) {
				continue;
			}

			foreach ( $item['texts'] as $field => $text ) {
				$text = trim( $text );

				if ( '' !== $text && isset( $main[ $field ][ $text ] ) ) {
					$same[] = array(
						'item'  => $item['item'],
						'field' => $field,
						'text'  => $text,
						'label' => $item['label'],
					);
				}
			}
		}

		return $same;
	}

	/**
	 * The published items of a version as they would be after a change of
	 * texts.
	 *
	 * @param array<int,WP_Post>                                    $items   The version's items by ID.
	 * @param array<int,array{item:int,texts:array<string,string>}> $changes New texts by item.
	 * @phpstan-param list<array{item:int,texts:array<string,string>}> $changes
	 * @return list<ItemTexts>
	 */
	private static function texts_after( array $items, array $changes ): array {
		$sent  = array_column( $changes, 'texts', 'item' );
		$after = array();

		foreach ( $items as $id => $item ) {
			if ( 'publish' !== $item->post_status ) {
				continue;
			}

			$texts          = self::item_texts( $item );
			$texts['texts'] = array_merge( $texts['texts'], $sent[ $id ] ?? array() );
			$after[]        = $texts;
		}

		return $after;
	}

	/**
	 * Untranslated texts as the API lists them.
	 *
	 * @param array<int,array<string,mixed>> $texts Texts with the labels of their items.
	 * @phpstan-param list<LabelledText> $texts
	 * @return list<MenuText>
	 */
	private static function without_labels( array $texts ): array {
		return array_map(
			static fn ( array $text ): array => array(
				'item'  => $text['item'],
				'field' => $text['field'],
				'text'  => $text['text'],
			),
			$texts
		);
	}

	/**
	 * A problem with a field of a request.
	 *
	 * @param string $field   Field.
	 * @param string $message Plain sentence.
	 * @return array{code:string,field:string,message:string}
	 */
	private static function problem( string $field, string $message ): array {
		return array(
			'code'    => 'sitechorus_invalid_parameter',
			'field'   => $field,
			'message' => $message,
		);
	}

	/**
	 * Create the version's items in order, each under its new parent.
	 *
	 * @param int                            $version Version menu term ID.
	 * @param array<int,array<string,mixed>> $items   Planned items with `source`, `parent` and `args`.
	 * @throws ServiceError When WordPress refuses an item.
	 */
	private function copy_items( int $version, array $items ): void {
		$created  = array();
		$position = 0;

		foreach ( $items as $item ) {
			$args                        = is_array( $item['args'] ) ? $item['args'] : array();
			$args['menu-item-position']  = ++$position;
			$args['menu-item-parent-id'] = $created[ (int) $item['parent'] ] ?? 0;

			$new = wp_update_nav_menu_item( $version, 0, wp_slash( $args ) );

			if ( $new instanceof WP_Error ) {
				wp_delete_nav_menu( $version );

				$refusal = ServiceError::refused(
					'sitechorus_copy_failed',
					__( 'WordPress could not copy a menu item, so the new menu was removed again. Nothing was changed.', 'sitechorus' ),
					array( 'reason' => $new->get_error_code() )
				);
				throw $refusal;
			}

			$created[ (int) $item['source'] ] = (int) $new;

			// A language switcher keeps its options in the version.
			MenuItem::copy_options( (int) $item['source'], (int) $new );
		}//end foreach
	}

	/**
	 * The object of an item, when it is a post or term of a translatable type.
	 *
	 * @param string $type      Item type.
	 * @param string $subtype   Post type or taxonomy.
	 * @param int    $object_id Object ID.
	 * @return ObjectRef|null
	 */
	private function translatable_ref( string $type, string $subtype, int $object_id ): ?ObjectRef {
		if ( $object_id <= 0 ) {
			return null;
		}

		if ( 'post_type' === $type && $this->types->is_post_type( $subtype ) ) {
			return ObjectRef::post( $object_id );
		}

		if ( 'taxonomy' === $type && $this->types->is_taxonomy( $subtype ) ) {
			return ObjectRef::term( $object_id );
		}

		return null;
	}

	/**
	 * The editions whose members a new version's items may link to, in
	 * order: the edition itself, then, for a language that shows market
	 * pages, the languages of its base language along its chain (hidden
	 * ones too, since a version outlives today's visibility). Shown there,
	 * such an item links the market page or the post's or term's own
	 * address, as MenuRendering decides for each request.
	 *
	 * @param Edition $edition Edition of the new version.
	 * @return list<string>
	 */
	private function linked_editions( Edition $edition ): array {
		$document = $this->registry->document();

		if ( ! MarketPages::uses_market_pages( $edition, $document ) ) {
			return array( $edition->id );
		}

		return array_merge( array( $edition->id ), MarketPages::stand_ins( $edition, $document, false ) );
	}

	/**
	 * The object's member in the first of the editions that has one,
	 * whatever its publication state (except trash), or null.
	 *
	 * @param ObjectRef $ref      Object.
	 * @param string[]  $editions Edition IDs, nearest first.
	 * @phpstan-param list<string> $editions
	 * @return int|null
	 */
	private function member_in( ObjectRef $ref, array $editions ): ?int {
		$item = $this->members->objects()->find( $ref );

		if ( null === $item ) {
			return null;
		}

		$member     = $this->members->of( $item );
		$candidates = array_merge( array( $member ), $this->members->group_of( $member ) );

		foreach ( $editions as $edition ) {
			foreach ( $candidates as $candidate ) {
				if ( $candidate->edition !== $edition ) {
					continue;
				}

				if ( ! $candidate->ref->is_post() || in_array( get_post_status( $candidate->ref->id ), self::LINKABLE_STATUSES, true ) ) {
					return $candidate->ref->id;
				}
			}
		}

		return null;
	}

	/**
	 * A menu name no other menu has: the name, else the name with a number.
	 *
	 * @param string $name Wanted name.
	 * @return string
	 */
	private function free_name( string $name ): string {
		$candidate = $name;
		$number    = 1;

		while ( get_term_by( 'name', $candidate, MenuVersions::TAXONOMY ) instanceof WP_Term ) {
			$candidate = $name . ' ' . ( ++$number );
		}

		return $candidate;
	}

	/**
	 * The dry run's sentences: the version, the items it leaves out, and the
	 * texts it copies that stay the same as in the main menu.
	 *
	 * @param WP_Term                                                                    $menu         Main menu.
	 * @param Edition                                                                    $edition      Edition.
	 * @param array{copied:int,mapped:int,custom:int,left_off:list<array<string,mixed>>} $items        Item report.
	 * @param array<int,array<string,mixed>>                                             $untranslated Texts the version keeps from the main menu.
	 * @phpstan-param list<LabelledText> $untranslated
	 * @return list<string>
	 */
	private function summary( WP_Term $menu, Edition $edition, array $items, array $untranslated ): array {
		$lines = array(
			sprintf(
				/* translators: 1: Language name, 2: Menu name, 3: Number of items. */
				_n( 'Make the %1$s version of "%2$s" with %3$d item.', 'Make the %1$s version of "%2$s" with %3$d items.', $items['copied'], 'sitechorus' ),
				$edition->name,
				$menu->name,
				$items['copied']
			),
		);

		foreach ( $items['left_off'] as $left ) {
			$lines[] = sprintf(
				/* translators: 1: Item title, 2: Language name. */
				__( 'Leave out "%1$s": it has no %2$s version yet.', 'sitechorus' ),
				(string) $left['title'],
				$edition->name
			);
		}

		if ( array() !== $untranslated ) {
			$lines[] = sprintf(
				/* translators: 1: Number of texts, 2: Main menu name, 3: The texts, such as ""Contact" and the description of "Help"". */
				_n( '%1$d text is the same as in "%2$s": %3$s.', '%1$d texts are the same as in "%2$s": %3$s.', count( $untranslated ), 'sitechorus' ),
				count( $untranslated ),
				$menu->name,
				wp_sprintf_l( '%l', self::text_phrases( $untranslated ) )
			);
		}

		return $lines;
	}

	/**
	 * Refuse the main edition: the main menu is its own version.
	 *
	 * @param Edition $edition Edition.
	 * @param int     $menu    Menu ID.
	 * @throws ServiceError Always for the main edition.
	 */
	private function refuse_main_edition( Edition $edition, int $menu ): void {
		if ( ! $this->registry->document()->is_main( $edition->id ) ) {
			return;
		}

		$refusal = ServiceError::refused(
			'sitechorus_main_edition_menu',
			/* translators: %s: Language name, such as "English". */
			sprintf( __( 'Menus are made in %s, the main language. Make versions for the other languages.', 'sitechorus' ), $edition->name ),
			array(
				'menu'    => $menu,
				'edition' => $edition->id,
			)
		);
		throw $refusal;
	}

	/**
	 * A menu by term ID.
	 *
	 * @param int $id Term ID.
	 * @return WP_Term
	 * @throws ServiceError When there is no such menu.
	 */
	private function menu( int $id ): WP_Term {
		$menu = $id > 0 ? get_term( $id, MenuVersions::TAXONOMY ) : null;

		if ( ! $menu instanceof WP_Term ) {
			$refusal = ServiceError::not_found(
				'sitechorus_menu_not_found',
				/* translators: %d: Menu ID. */
				sprintf( __( 'There is no menu with the ID %d.', 'sitechorus' ), $id ),
				array( 'menu' => $id )
			);
			throw $refusal;
		}

		return $menu;
	}

	/**
	 * An edition the actor may see.
	 *
	 * @param Actor  $actor Actor.
	 * @param string $id    Edition ID.
	 * @return Edition
	 * @throws ServiceError When there is no such edition, or it is hidden from the actor.
	 */
	private function edition( Actor $actor, string $id ): Edition {
		$document = $this->registry->document();
		$edition  = $document->find( $id );

		if ( null === $edition || ( ! $edition->is_live() && ! $document->is_main( $id ) && ! $this->policy->can_see_hidden_editions( $actor ) ) ) {
			$refusal = ServiceError::not_found(
				'sitechorus_edition_not_found',
				/* translators: %s: Language ID the request named. */
				sprintf( __( 'There is no language with the ID "%s".', 'sitechorus' ), $id ),
				array( 'edition' => $id )
			);
			throw $refusal;
		}

		return $edition;
	}
}
