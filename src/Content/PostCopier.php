<?php
/**
 * Adds a translation by copying a post.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use Closure;
use SiteChorus\Admin\Labels;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionContext;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Menus\NavigationLinks;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Security\Actor;
use SiteChorus\Security\HtmlFiltering;
use SiteChorus\Security\Policy;
use SiteChorus\Seo\Integrations\SeoPlugins;
use SiteChorus\Sync\SyncHooks;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ServiceError;
use SiteChorus\Support\SuccessNextStep;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\FormatDetector;
use SiteChorus\Sync\FormatWriter;
use SiteChorus\Sync\GithuberMarkdown;
use SiteChorus\Sync\LostHtml;
use SiteChorus\Sync\Tracking;
use WP_Error;
use WP_Post;
use WP_Term;

/**
 * Creates a copy of a post in another edition and adds it to the post's
 * group as a translation. Copies the title, content, excerpt, featured
 * image, page template, menu order and comment status, and the fields and
 * markers of the post's format (Githuber MD's Markdown and flags,
 * LiveCanvas's page marker), so the copy stays in its format. The parent
 * and the terms of translatable taxonomies are mapped to their translations
 * in the target edition; anything without a translation there is left off
 * and reported. Terms of other taxonomies are copied as they are. Other
 * custom fields are not copied. A template or template part keeps the
 * original's slug, because WordPress finds it by theme and slug; its theme
 * and area terms are copied as they are.
 *
 * The copy keeps the original's date, author and password, and is never
 * more public than the original: the copy of a draft is a draft, of a
 * scheduled post a post scheduled for the same moment, of a private post
 * a private post, and the copy of a protected post asks for the same
 * password. The password never appears in the report or the activity log.
 *
 * The copy is tracked from the start: every copied part counts as delivered
 * for the source's current version, because the person translates the copy
 * themselves.
 *
 * A copy is a translation, or an adapted version (`adaptation`): a version
 * whose text will differ on purpose, such as the Austrian one of a German
 * page. An adapted version starts from the version that stands in for the
 * language, the one a market page shows there, whichever member of the
 * group was named. It also takes the source's slug when the language has it
 * free, so once published it answers at the address where a market page
 * showed the source before.
 *
 * A translation in that language whose post is in the trash does not count:
 * once the copy is saved it leaves the group, right before the copy joins
 * it, and stays in the trash (`TrashedVersions`). The report names it in
 * `unlinked_id`, also on a dry run, which changes nothing. An adapted
 * version in the trash does count: it keeps the language until a person
 * restores it or deletes it permanently, so a copy there is refused with
 * `sitechorus_edition_taken`. It is nobody's parent and no link's target
 * while it is there, as every version in the trash.
 */
final class PostCopier {

	public const STATUSES = array( 'draft', 'publish' );

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Member loader.
	 *
	 * @var Members
	 */
	private Members $members;

	/**
	 * Edition assignment.
	 *
	 * @var EditionAssignments
	 */
	private EditionAssignments $assignments;

	/**
	 * Groups.
	 *
	 * @var TranslationGroups
	 */
	private TranslationGroups $groups;

	/**
	 * Translatable types.
	 *
	 * @var TranslatableTypes
	 */
	private TranslatableTypes $types;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Tracked translations.
	 *
	 * @var Tracking|null
	 */
	private ?Tracking $tracking;

	/**
	 * Create the service.
	 *
	 * @param EditionRegistry|null    $registry    Editions.
	 * @param Members|null            $members     Member loader.
	 * @param EditionAssignments|null $assignments Edition assignment.
	 * @param TranslationGroups|null  $groups      Groups.
	 * @param TranslatableTypes|null  $types       Translatable types.
	 * @param ActivityLog|null        $activity    Activity log.
	 * @param Policy|null             $policy      Permission policy.
	 * @param Tracking|null           $tracking    Tracked translations.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?Members $members = null, ?EditionAssignments $assignments = null, ?TranslationGroups $groups = null, ?TranslatableTypes $types = null, ?ActivityLog $activity = null, ?Policy $policy = null, ?Tracking $tracking = null ) {
		$this->registry    = $registry ?? new EditionRegistry();
		$this->members     = $members ?? new Members( null, null, $this->registry );
		$this->types       = $types ?? new TranslatableTypes();
		$this->activity    = $activity ?? new ActivityLog();
		$this->policy      = $policy ?? new Policy();
		$this->assignments = $assignments ?? new EditionAssignments( $this->registry, $this->members, null, $this->types, null, $this->activity, $this->policy );
		$this->groups      = $groups ?? new TranslationGroups( $this->registry, $this->members, $this->assignments, null, $this->activity, $this->policy );
		$this->tracking    = $tracking;
	}

	/**
	 * Copy a post into an edition.
	 *
	 * @param Actor        $actor      Actor.
	 * @param int          $source_id  Source post ID; an adapted version is made from the group's member that stands in for the language, when there is one.
	 * @param string       $edition_id Target edition ID.
	 * @param string       $status     `draft` (default) or `publish`; never more public than the original (`InheritedStatus`).
	 * @param bool         $dry_run    Only report.
	 * @param bool         $track      Whether the copy starts with a baseline; the segments workflow writes its own.
	 * @param string       $receipt    Receipt of the run item that copies it, carried by its baseline.
	 * @param string       $role       The copy's role: `translation`, or `adaptation` for an adapted version, whose answer says in `summary` what it does.
	 * @param Closure|null $write      Writes a new translation's texts into the saved copy before it joins the group; gets the copy's ID.
	 * @phpstan-param (Closure(int): void)|null $write
	 * @return array{action:string,dry_run:bool,post_id:?int,source_id:int,edition:string,role:string,status:string,group:?string,parent:array{source:int,copy:int,missing_translation:bool},terms:array{mapped:list<array<string,mixed>>,copied:list<array<string,mixed>>,left_off:list<array<string,mixed>>},next_step:array{text:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string}}|null,unlinked_id:?int,html_removed:array{code:string,message:string,tags:list<string>}|null,summary?:list<string>}
	 * @throws ServiceError When the copy is not allowed, or WordPress refuses to save it or its texts; nothing is changed then.
	 */
	public function copy( Actor $actor, int $source_id, string $edition_id, string $status = 'draft', bool $dry_run = false, bool $track = true, string $receipt = '', string $role = GroupMeta::ROLE_TRANSLATION, ?Closure $write = null ): array {
		self::require_status( $status );

		$source  = $this->members->objects()->get( ObjectRef::post( $source_id ) );
		$edition = $this->assignments->check( $source, $edition_id );
		$post    = get_post( $source_id );

		if ( ! $post instanceof WP_Post ) {
			$refusal = ServiceError::not_found( 'sitechorus_object_not_found', __( 'The post to copy no longer exists.', 'sitechorus' ) );
			throw $refusal;
		}

		$adapted = GroupMeta::ROLE_ADAPTATION === $role;

		if ( $adapted ) {
			// The named post needs the same rights as the one that takes its place below.
			$this->policy->require_copy( $actor, $source_id, $source->type, false );

			// The text the language's readers have now, also when a version in another language was named.
			Counterparts::forget();
			MarketPages::forget();
			$stand_in = ( new MarketPages() )->stand_in_of( $post, $edition );

			if ( null !== $stand_in && $stand_in->ID !== $source_id ) {
				$post      = $stand_in;
				$source_id = $post->ID;
				$source    = $this->members->objects()->get( ObjectRef::post( $source_id ) );
			}
		}

		// Never more public than the original: the copy of a draft stays a draft.
		$status = InheritedStatus::capped( $status, $post->post_status );

		// A scheduled or private copy needs the right to publish as a published one does.
		$this->policy->require_copy( $actor, $source_id, $source->type, InheritedStatus::needs_publish_right( $status ) );

		// A version in the trash does not count: the copy takes its place once it is saved. Until then this only checks.
		$member   = $this->members->of( $source );
		$versions = new TrashedVersions( $this->members, $this->groups, $this->policy );
		$trashed  = $versions->make_way( $actor, $member, $edition->id, true );
		$others   = array_filter( $this->members->group_of( $member ), static fn ( Member $other ): bool => null === $trashed || ! $other->ref->equals( $trashed->ref ) );
		GroupRules::check_edition_free( array_merge( array( $member ), array_values( $others ) ), $edition->id );

		$parent = $this->map_parent( $post, $edition->id );
		$terms  = $this->map_terms( $post, $edition->id );

		// The segments workflow, which writes the texts, says itself what WordPress takes from the copy.
		$lost   = null === $write ? LostHtml::names( LostHtml::of( $actor, $post ) ) : array();
		$status = array() === $lost ? $status : 'draft';

		$report = array(
			'action'       => 'copy',
			'dry_run'      => $dry_run,
			'post_id'      => null,
			'source_id'    => $source_id,
			'edition'      => $edition->id,
			'role'         => $role,
			'status'       => $status,
			'group'        => $member->group,
			'parent'       => $parent,
			'terms'        => array(
				'mapped'   => $terms['mapped'],
				'copied'   => $terms['copied'],
				'left_off' => $terms['left_off'],
			),
			'next_step'    => $adapted ? $this->adapted_next_step( $source, $edition->name, $status, null ) : $this->next_step( $source, $post, $edition->name, $edition->id, $status ),
			'unlinked_id'  => $trashed?->ref->id,
			'html_removed' => array() === $lost ? null : LostHtml::note( $lost, $edition->id, ! $dry_run, $adapted ),
		);

		if ( $adapted ) {
			$report['summary'] = $this->adapted_summary( $source, $post, $edition, $status, $parent, ! $dry_run );

			if ( null !== $trashed ) {
				// The adapted version takes the place of a translation in the trash; the answer of every copy says so.
				$report['summary'][] = TrashedVersions::summary_sentence( $edition->id, ObjectRef::post( $source_id ), ! $dry_run );
			}
		}

		// A post kept only in its own language has versions from now on.
		if ( $member->is_market_only() ) {
			$report['summary'] = array( ...( $report['summary'] ?? array() ), PostRoles::versions_sentence( $member->edition, ! $dry_run ) );
		}

		if ( null !== $report['html_removed'] ) {
			$report['summary'] = array( ...( $report['summary'] ?? array() ), $report['html_removed']['message'] );
		}

		if ( $dry_run ) {
			return $report;
		}

		$copy_id = $this->insert( $actor, $post, $edition->id, $status, $parent['copy'], $adapted ? self::free_slug( $post, $edition->id, $parent['copy'] ) : null );

		foreach ( $terms['assign'] as $taxonomy => $term_ids ) {
			wp_set_object_terms( $copy_id, $term_ids, $taxonomy, false );
		}

		// The terms left off wait: the copy gets each one as soon as it has a version in the copy's language.
		WaitingTerms::remember( $copy_id, $terms['left_off'] );

		$this->keep_fixed_slug( $post, $copy_id );

		$thumbnail = get_post_thumbnail_id( $post );
		if ( is_int( $thumbnail ) && $thumbnail > 0 ) {
			set_post_thumbnail( $copy_id, $thumbnail );
		}

		$template = get_page_template_slug( $post );
		if ( is_string( $template ) && '' !== $template ) {
			update_post_meta( $copy_id, '_wp_page_template', $template );
		}

		try {
			$this->carry_format( $actor, $post, $copy_id );
			$this->copy_seo( $post, $copy_id, $edition->id );
			$this->copy_fields( $post, $copy_id );

			$copy = $this->members->objects()->get( ObjectRef::post( $copy_id ) );

			// The copy was created in the target edition; make sure even if a filter interfered.
			if ( $this->members->edition_of( $copy ) !== $edition->id ) {
				$this->assignments->set( $copy, $edition );
			}

			if ( null !== $write ) {
				$write( $copy_id );
				$copy = $this->members->objects()->get( $copy->ref );
			}
		} catch ( ServiceError $error ) {
			// The answer says nothing was changed, so the copy, which is not linked yet, goes too.
			wp_delete_post( $copy_id, true );
			throw $error;
		}//end try

		// Joining the group takes back leaving the original untranslated in the language; a copy that goes again gives that back. A post kept only in its own language (`market_only`) has no group, so it has no version in the trash and never needs it.
		$marked = null === $trashed ? array() : $this->marked_originals( $member, $edition->id );

		// The copy joins the group before the version in the trash leaves it, so the group keeps its ID even when that version was the only translation, and the original is never without a group.
		$group = $this->groups->add_copy( $actor, $source, $copy, GroupMeta::ORIGIN_HUMAN, array(), $role );

		if ( null !== $trashed ) {
			try {
				$versions->make_way( $actor, $member, $edition->id, false );
			} catch ( ServiceError $error ) {
				// The answer says nothing was changed: the copy goes again, and with it its place in the group, without a line in Activity about a copy that none recorded.
				ActivityLog::without_translation_lines( static fn (): mixed => wp_delete_post( $copy_id, true ) );

				foreach ( $marked as $ref ) {
					LeftUntranslated::restore( $ref, $edition->id );
				}

				throw $error;
			}
		}

		// The copy's addresses are the original's: it takes their entries, so it needs no background work.
		( new LinkIndex() )->copy_entries( $source_id, $copy_id );

		if ( $track ) {
			( $this->tracking ?? new Tracking() )->track_copy( $actor, $copy_id, $receipt, array() === $lost ? null : LostHtml::as_saved( $actor, $post ) );
		}

		$this->activity->record(
			$actor,
			'copied',
			sprintf(
				$adapted
					/* translators: 1: Source post, such as "the page "Contact"", 2: Language name. */
					? __( 'Made an adapted version of %1$s for %2$s.', 'sitechorus' )
					/* translators: 1: Source post, such as "the page "Contact"", 2: Language name. */
					: __( 'Copied %1$s into %2$s.', 'sitechorus' ),
				Labels::object( $source->ref ),
				$edition->name
			),
			$copy->ref,
			$edition->id,
			$group,
			array(
				'source_id' => $source_id,
				'role'      => $role,
				'status'    => $status,
				'parent'    => $parent,
				'left_off'  => $terms['left_off'],
			)
		);

		$report['post_id'] = $copy_id;
		$report['group']   = $group;

		if ( $adapted ) {
			$report['next_step'] = $this->adapted_next_step( $source, $edition->name, $status, $copy_id );
		}

		return $report;
	}

	/**
	 * The originals of a post's group that are left untranslated in a
	 * language on purpose: a copy that joins the group takes that back
	 * (`TranslationGroups::add_copy()`).
	 *
	 * @param Member $member  The post the copy is made from.
	 * @param string $edition Edition ID.
	 * @return list<ObjectRef>
	 */
	private function marked_originals( Member $member, string $edition ): array {
		$refs = array( $member->ref );

		foreach ( $this->members->group_of( $member ) as $other ) {
			if ( $other->is_original() && ! $other->ref->equals( $member->ref ) ) {
				$refs[] = $other->ref;
			}
		}

		return array_values( array_filter( $refs, static fn ( ObjectRef $ref ): bool => in_array( $edition, LeftUntranslated::editions( $ref ), true ) ) );
	}

	/**
	 * What an adapted version is for, in sentences: that it was made, that
	 * changes of its source show on What changed and nothing updates it by
	 * itself, and, for a child page whose parent has no version in the
	 * language, where it answers instead.
	 *
	 * @param ContentObject                                       $source  The source.
	 * @param WP_Post                                             $post    The source's post.
	 * @param Edition                                             $edition The adapted version's language.
	 * @param string                                              $status  Its status.
	 * @param array{source:int,copy:int,missing_translation:bool} $above   Its parent.
	 * @param bool                                                $done    Whether it was made (the real call).
	 * @return list<string>
	 */
	private function adapted_summary( ContentObject $source, WP_Post $post, Edition $edition, string $status, array $above, bool $done ): array {
		$title = Labels::title( $source->ref );

		if ( 'draft' === $status ) {
			$made = $done
				/* translators: 1: Title of the original in quotes, such as ""Coffee grinders"", 2: Language name, such as "German (Austria)". */
				? sprintf( __( 'Made a draft adapted version of %1$s for %2$s.', 'sitechorus' ), $title, $edition->name )
				/* translators: 1: Title of the original in quotes, such as ""Coffee grinders"", 2: Language name, such as "German (Austria)". */
				: sprintf( __( 'Make a draft adapted version of %1$s for %2$s.', 'sitechorus' ), $title, $edition->name );
		} else {
			$made = $done
				/* translators: 1: Title of the original in quotes, such as ""Coffee grinders"", 2: Language name, such as "German (Austria)". */
				? sprintf( __( 'Made an adapted version of %1$s for %2$s.', 'sitechorus' ), $title, $edition->name )
				/* translators: 1: Title of the original in quotes, such as ""Coffee grinders"", 2: Language name, such as "German (Austria)". */
				: sprintf( __( 'Make an adapted version of %1$s for %2$s.', 'sitechorus' ), $title, $edition->name );
		}

		$language = Labels::language( $this->members->edition_of( $source ) );
		$changes  = match ( $post->post_type ) {
			/* translators: %s: Language of the original, such as "German". */
			'page'  => sprintf( __( 'Changes of the %s page will show on What changed, but nothing updates it automatically.', 'sitechorus' ), $language ),
			/* translators: %s: Language of the original, such as "German". */
			'post'  => sprintf( __( 'Changes of the %s post will show on What changed, but nothing updates it automatically.', 'sitechorus' ), $language ),
			/* translators: %s: Language of the original, such as "German". */
			default => sprintf( __( 'Changes of the %s original will show on What changed, but nothing updates it automatically.', 'sitechorus' ), $language ),
		};

		return array_values( array_filter( array( $made, $changes, $above['missing_translation'] ? $this->address_sentence( $post, $edition ) : '' ) ) );
	}

	/**
	 * Where a child page's adapted version answers when its parent has no
	 * version in the language: the copy has no parent there, so its address
	 * loses the parent's part. Names every page above it that needs a
	 * version first to keep the address, from the top. Empty on a site
	 * with plain addresses, which name no parent.
	 *
	 * @param WP_Post $post    The source's post.
	 * @param Edition $edition The adapted version's language.
	 * @return string
	 */
	private function address_sentence( WP_Post $post, Edition $edition ): string {
		if ( '' === (string) get_option( 'permalink_structure' ) ) {
			return '';
		}

		$missing = array();

		foreach ( get_post_ancestors( $post ) as $ancestor ) {
			if ( null === $this->translation_in( ObjectRef::post( (int) $ancestor ), $edition->id ) ) {
				array_unshift( $missing, Labels::title( ObjectRef::post( (int) $ancestor ) ) );
			}
		}

		// The address the page has there today, and the one without its parent, as if both were published.
		$kept               = clone $post;
		$kept->post_status  = 'publish';
		$kept->post_name    = '' === $post->post_name ? sanitize_title( $post->post_title ) : $post->post_name;
		$alone              = clone $kept;
		$alone->post_name   = self::free_slug( $kept, $edition->id, 0 );
		$alone->post_parent = 0;

		$urls  = EditionUrls::current();
		$names = wp_sprintf_l( '%l', $missing );

		return sprintf(
			/* translators: 1: Address without its host, such as "…/at/child/", 2: Titles of pages in quotes, such as ""Parent"", 3: Language name, such as "German (Austria)", 4: Address without its host, such as "…/at/parent/child/". */
			_n( 'Its address becomes %1$s, because %2$s has no %3$s version. Adapt %2$s first to keep %4$s.', 'Its address becomes %1$s, because %2$s have no %3$s version. Adapt %2$s first, in this order, to keep %4$s.', count( $missing ), 'sitechorus' ),
			Labels::short_address( $urls->post_in( $alone, $edition ) ),
			$names,
			$edition->name,
			Labels::short_address( $urls->post_in( $kept, $edition ) )
		);
	}

	/**
	 * The source's slug when no post of the language has it under the same
	 * parent, else the one WordPress's own rule makes of it. WordPress
	 * gives drafts no unique slug, so this asks as for a published post.
	 * Empty for a source without a slug (a draft never published), which
	 * gets one from its title when it is published, as any draft does.
	 *
	 * @param WP_Post $post      The source's post.
	 * @param string  $edition   Edition ID.
	 * @param int     $parent_id The copy's parent, 0 for none.
	 * @return string
	 */
	private static function free_slug( WP_Post $post, string $edition, int $parent_id ): string {
		if ( '' === $post->post_name ) {
			return '';
		}

		return EditionContext::creating_in(
			$edition,
			static fn (): string => wp_unique_post_slug( $post->post_name, 0, 'publish', $post->post_type, $parent_id )
		);
	}

	/**
	 * What to do after making an adapted version that is not published: it
	 * still has the source's text, so the person changes what differs and
	 * publishes it. Opens the copy once it exists. Null for a published one.
	 *
	 * @param ContentObject $source       The source.
	 * @param string        $edition_name Name of the adapted version's language.
	 * @param string        $status       Its status.
	 * @param int|null      $copy_id      Its post ID, null on a dry run.
	 * @return array{text:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string}}|null
	 */
	private function adapted_next_step( ContentObject $source, string $edition_name, string $status, ?int $copy_id ): ?array {
		if ( 'publish' === $status ) {
			return null;
		}

		$original = Labels::language( $this->members->edition_of( $source ) );
		$text     = 'draft' === $status
			/* translators: 1: Language of the adapted version, such as "German (Austria)", 2: Language of the original, such as "German". */
			? sprintf( __( 'The %1$s adapted version is a draft with the %2$s text. Change what differs, then publish it.', 'sitechorus' ), $edition_name, $original )
			/* translators: 1: Language of the adapted version, such as "German (Austria)", 2: Language of the original, such as "German". */
			: sprintf( __( 'The %1$s adapted version is not published yet and still has the %2$s text. Change what differs, then publish it.', 'sitechorus' ), $edition_name, $original );

		return null === $copy_id
			? SuccessNextStep::of( $text )
			: SuccessNextStep::of( $text, 'sitechorus content show post ' . $copy_id, 'wp post get ' . $copy_id, 'GET', '/content/post/' . $copy_id );
	}

	/**
	 * Refuse a status a copy cannot be asked for.
	 *
	 * @param string $status Status asked for.
	 * @throws ServiceError `sitechorus_invalid_status` unless it is `draft` or `publish`.
	 */
	public static function require_status( string $status ): void {
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			$refusal = ServiceError::invalid( 'sitechorus_invalid_status', __( 'A copy is saved as "draft" or "publish".', 'sitechorus' ), array( 'status' => $status ) );
			throw $refusal;
		}
	}

	/**
	 * What to do after a copy that is not published, whatever its status
	 * (a draft, or a pending, private or scheduled copy of an original that
	 * is not published): it still holds the original's text, so its parts
	 * are translated next, and published with them when the original is
	 * published. Null for a published copy.
	 *
	 * @param ContentObject $source       The original.
	 * @param WP_Post       $post         The original's post.
	 * @param string        $edition_name Name of the copy's language.
	 * @param string        $edition_id   ID of the copy's language.
	 * @param string        $status       The copy's status.
	 * @return array{text:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string}}|null
	 */
	private function next_step( ContentObject $source, WP_Post $post, string $edition_name, string $edition_id, string $status ): ?array {
		if ( 'publish' === $status ) {
			return null;
		}

		$original = Labels::language( $this->members->edition_of( $source ) );

		return SuccessNextStep::of(
			'publish' === $post->post_status
				/* translators: 1: Language of the copy, such as "German", 2: Language of the original, such as "English". */
				? sprintf( __( 'The %1$s copy is not published yet and still has the %2$s text. Translate its parts next, and publish it with them.', 'sitechorus' ), $edition_name, $original )
				/* translators: 1: Language of the copy, such as "German", 2: Language of the original, such as "English". */
				: sprintf( __( 'The %1$s copy is not published and still has the %2$s text. Translate its parts next.', 'sitechorus' ), $edition_name, $original ),
			'sitechorus segments get ' . $post->ID . ' --edition ' . $edition_id . ' --json',
			'wp sitechorus segments get ' . $post->ID . ' --edition=' . $edition_id,
			'GET',
			'/content/post/' . $post->ID . '/segments?edition=' . rawurlencode( $edition_id )
		);
	}

	/**
	 * The custom fields copied into new translations (`FieldRules`: the
	 * person's `copied_meta_keys`, then the copy rules of themes' and
	 * plugins' `wpml-config.xml`), every value of each key as it is.
	 *
	 * @param WP_Post $post    Source.
	 * @param int     $copy_id Copy.
	 */
	private function copy_fields( WP_Post $post, int $copy_id ): void {
		$keys = ( new FieldRules() )->copied_keys();

		if ( array() === $keys ) {
			return;
		}

		SyncHooks::without_tracking(
			$copy_id,
			static function () use ( $keys, $post, $copy_id ): void {
				foreach ( $keys as $key ) {
					foreach ( get_post_meta( $post->ID, $key, false ) as $value ) {
						add_post_meta( $copy_id, $key, wp_slash( $value ) );
					}
				}
			}
		);
	}

	/**
	 * The active SEO plugin's settings, as its copy rules say: the text
	 * fields (later translated as parts), robots settings and social images
	 * as they are, the primary term of each taxonomy mapped to its
	 * translation in the edition (left off without one, like the term
	 * itself in `terms.left_off`). Custom canonical addresses, redirects and
	 * focus keyphrases are never copied.
	 *
	 * @param WP_Post $post    Source.
	 * @param int     $copy_id Copy.
	 * @param string  $edition Edition ID.
	 */
	private function copy_seo( WP_Post $post, int $copy_id, string $edition ): void {
		$seo = SeoPlugins::active();

		if ( null === $seo ) {
			return;
		}

		SyncHooks::without_tracking(
			$copy_id,
			function () use ( $seo, $post, $copy_id, $edition ): void {
				$rules = $seo->post_copy_rules();

				foreach ( $rules['copied'] as $key ) {
					foreach ( get_post_meta( $post->ID, $key, false ) as $value ) {
						add_post_meta( $copy_id, $key, wp_slash( $value ) );
					}
				}

				foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
					$primary = (int) get_post_meta( $post->ID, $rules['primary_term'] . $taxonomy, true );
					$mapped  = $primary > 0 && $this->types->is_taxonomy( $taxonomy ) ? $this->translation_in( ObjectRef::term( $primary ), $edition ) : ( $primary > 0 ? $primary : null );

					if ( null !== $mapped ) {
						update_post_meta( $copy_id, $rules['primary_term'] . $taxonomy, $mapped );
					}
				}

				$seo->write_post( $copy_id, $seo->read_post( $post->ID ) );
			}
		);
	}

	/**
	 * Insert the copy in its edition.
	 *
	 * @param Actor       $actor   Actor.
	 * @param WP_Post     $post    Source.
	 * @param string      $edition Edition ID.
	 * @param string      $status  Status.
	 * @param int         $parent_id Parent ID.
	 * @param string|null $slug  Slug to save it with; null for the one WordPress gives it (a template keeps the source's).
	 * @return int
	 * @throws ServiceError When WordPress refuses the post.
	 */
	private function insert( Actor $actor, WP_Post $post, string $edition, string $status, int $parent_id, ?string $slug = null ): int {
		$format = ( new FormatDetector() )->declared( $post );

		// The translation keeps the original's date, author and password; who made it shows in Activity and its provenance.
		$data = array(
			'post_type'             => $post->post_type,
			'post_status'           => $status,
			'post_author'           => self::author( $actor, $post ),
			'post_date'             => $post->post_date,
			'post_date_gmt'         => $post->post_date_gmt,
			// At every status, so a draft of a protected original is protected as soon as someone publishes it.
			'post_password'         => $post->post_password,
			'post_title'            => $post->post_title,
			'post_content'          => 'wp_navigation' === $post->post_type ? $this->map_navigation_links( $post->post_content, $edition ) : $post->post_content,
			'post_content_filtered' => ContentFormat::Markdown === $format ? $post->post_content_filtered : '',
			'post_excerpt'          => $post->post_excerpt,
			'post_parent'           => $parent_id,
			'menu_order'            => $post->menu_order,
			'comment_status'        => $post->comment_status,
		);

		if ( TranslatableTypes::has_fixed_slug( $post->post_type ) ) {
			$data['post_name'] = $post->post_name;
		} elseif ( null !== $slug && '' !== $slug ) {
			$data['post_name'] = $slug;
		}

		// The HTML filtering WordPress gives the person the copy is for, whoever runs this request.
		$copy_id = HtmlFiltering::write(
			$actor,
			static fn () => EditionContext::creating_in(
				$edition,
				static fn () => GithuberMarkdown::without( static fn () => wp_insert_post( wp_slash( $data ), true ) )
			),
			$format->markdown_filter( (string) $post->post_content_filtered )
		);

		if ( $copy_id instanceof WP_Error ) {
			$refusal = ServiceError::refused(
				'sitechorus_copy_failed',
				__( 'WordPress could not save the copy. Nothing was changed.', 'sitechorus' ),
				array( 'reason' => $copy_id->get_error_code() )
			);
			throw $refusal;
		}

		return (int) $copy_id;
	}

	/**
	 * The author of a new translation: the original's. Only when the person
	 * copying may not edit other people's posts of the type (a contributor
	 * given the right to translate) is the copy theirs, so they can still
	 * translate it.
	 *
	 * @param Actor   $actor Who copies.
	 * @param WP_Post $post  The original.
	 * @return int
	 */
	private static function author( Actor $actor, WP_Post $post ): int {
		$original = (int) $post->post_author;
		$type     = get_post_type_object( $post->post_type );

		if ( $original < 1 || ( $actor->user_id > 0 && $actor->user_id !== $original && null !== $type && ! $actor->can( (string) $type->cap->edit_others_posts ) ) ) {
			return max( 0, $actor->user_id );
		}

		return $original;
	}

	/**
	 * Give a template or template part copy the original's slug when its
	 * insert had to choose another one: the slug is unique per edition and
	 * theme, and the theme is only known once the copy has its terms.
	 *
	 * @param WP_Post $post    Source.
	 * @param int     $copy_id Copy.
	 */
	private function keep_fixed_slug( WP_Post $post, int $copy_id ): void {
		global $wpdb;

		$copy = get_post( $copy_id );

		if ( ! TranslatableTypes::has_fixed_slug( $post->post_type ) || ! $copy instanceof WP_Post || $copy->post_name === $post->post_name || '' === $post->post_name ) {
			return;
		}

		$slug = wp_unique_post_slug( $post->post_name, $copy_id, $copy->post_status, $copy->post_type, (int) $copy->post_parent );

		if ( $slug !== $post->post_name ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Sets the slug WordPress just confirmed as free, without saving the copy again; the cache is cleared below.
		$wpdb->update( $wpdb->posts, array( 'post_name' => $slug ), array( 'ID' => $copy_id ) );
		clean_post_cache( $copy_id );
	}

	/**
	 * Carry the format's markers and its text of record to the copy, so it
	 * opens in the same editor. When WordPress filtered the Markdown while
	 * the copy was inserted, it is saved again with the HTML Githuber MD
	 * makes of it, so both show the same.
	 *
	 * @param Actor   $actor   Actor.
	 * @param WP_Post $post    Source.
	 * @param int     $copy_id Copy.
	 */
	private function carry_format( Actor $actor, WP_Post $post, int $copy_id ): void {
		$format = ( new FormatDetector() )->declared( $post );
		$writer = new FormatWriter();

		$writer->carry_markers( $post->ID, $copy_id, $format );

		if ( ContentFormat::Markdown !== $format ) {
			GithuberMarkdown::stay_out_of( $copy_id );
		}

		if ( ContentFormat::Markdown !== $format || ! GithuberMarkdown::is_active() ) {
			return;
		}

		if ( get_post( $copy_id )?->post_content_filtered !== $post->post_content_filtered ) {
			$writer->save( $actor, $copy_id, ContentFormat::Markdown, array( 'post_content_filtered' => (string) $post->post_content_filtered ) );
		} else {
			GithuberMarkdown::mark( $copy_id );
		}
	}

	/**
	 * A navigation post's links pointed at the target edition: each link or
	 * submenu to a post or term with a member there gets that member's ID
	 * and address. Links without one keep theirs; on the edition's pages
	 * they follow the visible-target rule when they render.
	 *
	 * @param string $content Navigation post content.
	 * @param string $edition Target edition ID.
	 * @return string
	 */
	private function map_navigation_links( string $content, string $edition ): string {
		if ( ! str_contains( $content, '"id"' ) ) {
			return $content;
		}

		$changed = false;
		$blocks  = $this->map_link_blocks( parse_blocks( $content ), $edition, $changed );

		return $changed ? serialize_blocks( $blocks ) : $content;
	}

	/**
	 * Link blocks pointed at an edition, at every depth.
	 *
	 * @param array<mixed> $blocks  Parsed blocks.
	 * @param string       $edition Target edition ID.
	 * @param bool         $changed Set when a block changed.
	 * @return list<array{blockName:string|null,attrs:array<string,mixed>,innerBlocks:list<array<mixed>>,innerHTML:string,innerContent:list<string|null>}>
	 */
	private function map_link_blocks( array $blocks, string $edition, bool &$changed ): array {
		$mapped = array();

		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) ) {
				continue;
			}

			$attrs = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			$inner = is_array( $block['innerBlocks'] ?? null ) ? $this->map_link_blocks( $block['innerBlocks'], $edition, $changed ) : array();
			$block = array(
				'blockName'    => is_string( $block['blockName'] ?? null ) ? $block['blockName'] : null,
				'attrs'        => $attrs,
				'innerBlocks'  => $inner,
				'innerHTML'    => is_string( $block['innerHTML'] ?? null ) ? $block['innerHTML'] : '',
				'innerContent' => array_values( array_map( static fn ( mixed $chunk ): ?string => is_string( $chunk ) ? $chunk : null, is_array( $block['innerContent'] ?? null ) ? $block['innerContent'] : array() ) ),
			);

			$ref    = NavigationLinks::linked( $block );
			$member = null === $ref ? null : $this->translation_in( $ref, $edition );

			if ( null !== $ref && null !== $member && $member !== $ref->id ) {
				$link = $ref->is_post() ? get_permalink( $member ) : get_term_link( $member );

				$block['attrs']['id'] = $member;

				if ( is_string( $link ) ) {
					$block['attrs']['url'] = $link;
				}

				$changed = true;
			}

			$mapped[] = $block;
		}//end foreach

		return $mapped;
	}

	/**
	 * The parent's translation in the target edition, or 0.
	 *
	 * @param WP_Post $post    Source.
	 * @param string  $edition Edition ID.
	 * @return array{source:int,copy:int,missing_translation:bool}
	 */
	private function map_parent( WP_Post $post, string $edition ): array {
		$parent_id = (int) $post->post_parent;

		if ( 0 === $parent_id ) {
			return array(
				'source'              => 0,
				'copy'                => 0,
				'missing_translation' => false,
			);
		}

		$translation = $this->translation_in( ObjectRef::post( $parent_id ), $edition );

		return array(
			'source'              => $parent_id,
			'copy'                => $translation ?? 0,
			'missing_translation' => null === $translation,
		);
	}

	/**
	 * The terms of translatable taxonomies a copy of the post into the
	 * edition leaves off, because they have no translation there.
	 *
	 * @param WP_Post $post    Source.
	 * @param string  $edition Edition ID.
	 * @return list<array<string,mixed>>
	 */
	public function terms_left_off( WP_Post $post, string $edition ): array {
		return $this->map_terms( $post, $edition )['left_off'];
	}

	/**
	 * Terms for the copy, per taxonomy.
	 *
	 * @param WP_Post $post    Source.
	 * @param string  $edition Edition ID.
	 * @return array{assign:array<string,list<int>>,mapped:list<array<string,mixed>>,copied:list<array<string,mixed>>,left_off:list<array<string,mixed>>}
	 */
	private function map_terms( WP_Post $post, string $edition ): array {
		$result = array(
			'assign'   => array(),
			'mapped'   => array(),
			'copied'   => array(),
			'left_off' => array(),
		);

		foreach ( get_object_taxonomies( $post->post_type ) as $taxonomy ) {
			if ( in_array( $taxonomy, array( EditionTerms::POST_TAXONOMY, EditionTerms::TERM_TAXONOMY ), true ) ) {
				continue;
			}

			$terms = wp_get_object_terms( $post->ID, $taxonomy );
			if ( ! is_array( $terms ) || array() === $terms ) {
				continue;
			}

			$translatable = $this->types->is_taxonomy( $taxonomy );
			$assign       = array();

			foreach ( $terms as $term ) {
				if ( ! $term instanceof WP_Term ) {
					continue;
				}

				$term_id = (int) $term->term_id;

				if ( ! $translatable ) {
					$assign[]           = $term_id;
					$result['copied'][] = array(
						'taxonomy' => $taxonomy,
						'term'     => $term_id,
					);
					continue;
				}

				$translation = $this->translation_in( ObjectRef::term( $term_id ), $edition );

				if ( null === $translation ) {
					$result['left_off'][] = array(
						'taxonomy' => $taxonomy,
						'term'     => $term_id,
						'name'     => $term->name,
					);
					continue;
				}

				$assign[]           = $translation;
				$result['mapped'][] = array(
					'taxonomy' => $taxonomy,
					'source'   => $term_id,
					'term'     => $translation,
				);
			}//end foreach

			$result['assign'][ $taxonomy ] = $assign;
		}//end foreach

		return $result;
	}

	/**
	 * The object itself when it is in the edition, else its group member
	 * there. A version in the trash does not count, whatever its role
	 * (`TrashedVersions::unusable()`): it becomes nobody's parent, and no
	 * link of a navigation leads to it. That holds for an adapted version in
	 * the trash too, although nothing takes its place.
	 *
	 * @param ObjectRef $ref     Object.
	 * @param string    $edition Edition ID.
	 * @return int|null
	 */
	private function translation_in( ObjectRef $ref, string $edition ): ?int {
		$item = $this->members->objects()->find( $ref );

		if ( null === $item ) {
			return null;
		}

		$member = $this->members->of( $item );

		if ( $member->edition === $edition ) {
			return $ref->id;
		}

		foreach ( $this->members->group_of( $member ) as $other ) {
			if ( $other->edition === $edition && ! TrashedVersions::unusable( $other ) ) {
				return $other->ref->id;
			}
		}

		return null;
	}
}
