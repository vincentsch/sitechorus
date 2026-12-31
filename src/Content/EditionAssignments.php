<?php
/**
 * Changes the edition of posts and terms.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Content;

use SiteChorus\Admin\Labels;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ServiceError;

/**
 * The edition assignment service. It checks that the type is translatable
 * and the edition exists, refuses to change the edition of an object that
 * is linked to other members, so a group never has two members in one
 * edition, and refuses a move that would give the object the same address
 * as another one in the target edition (`AddressConflicts`). A site part has
 * no address: it gets a free slug there instead (`SitePartMoves`).
 */
final class EditionAssignments {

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
	 * Edition taxonomies.
	 *
	 * @var EditionTerms
	 */
	private EditionTerms $terms;

	/**
	 * Translatable types.
	 *
	 * @var TranslatableTypes
	 */
	private TranslatableTypes $types;

	/**
	 * Index.
	 *
	 * @var Index
	 */
	private Index $index;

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
	 * Create the service.
	 *
	 * @param EditionRegistry|null   $registry Editions.
	 * @param Members|null           $members  Member loader.
	 * @param EditionTerms|null      $terms    Edition taxonomies.
	 * @param TranslatableTypes|null $types    Translatable types.
	 * @param Index|null             $index    Index.
	 * @param ActivityLog|null       $activity Activity log.
	 * @param Policy|null            $policy   Permission policy.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?Members $members = null, ?EditionTerms $terms = null, ?TranslatableTypes $types = null, ?Index $index = null, ?ActivityLog $activity = null, ?Policy $policy = null ) {
		$this->registry = $registry ?? new EditionRegistry();
		$this->terms    = $terms ?? new EditionTerms();
		$this->types    = $types ?? new TranslatableTypes();
		$this->members  = $members ?? new Members( null, $this->terms, $this->registry );
		$this->activity = $activity ?? new ActivityLog();
		$this->policy   = $policy ?? new Policy();
		$this->index    = $index ?? new Index( null, $this->terms, $this->types, $this->policy, $this->activity );
	}

	/**
	 * Change one object's edition. An object with more than one language
	 * term (two requests gave it one each) keeps only the one asked for,
	 * also when the language it reads as stays the same, with one Activity
	 * line that says so, as a move when visitors saw another language
	 * (`keep_one()`).
	 *
	 * @param Actor     $actor      Actor.
	 * @param ObjectRef $ref        Object.
	 * @param string    $edition_id Edition ID.
	 * @param bool      $dry_run    Only report.
	 * @return array{action:string,dry_run:bool,changed:bool,object:array{kind:string,id:int},from:string,to:string,new_slug?:string}
	 */
	public function assign( Actor $actor, ObjectRef $ref, string $edition_id, bool $dry_run = false ): array {
		$item    = $this->members->objects()->get( $ref );
		$edition = $this->check( $item, $edition_id );
		$member  = $this->members->of( $item );

		$this->policy->require_assign( $actor, $ref );
		GroupRules::check_assignment( $member, $this->members->group_of( $member ), $edition->id );

		$stored  = $this->terms->editions_of( $item );
		$several = count( $stored ) > 1;
		$changed = $member->edition !== $edition->id || array() === $stored || $several;
		$move    = array(
			'item'    => $item,
			'edition' => $edition->id,
		);
		$fields  = array();

		if ( $member->edition !== $edition->id ) {
			$this->refuse_collisions( array( $move ) );
			$fields = $this->site_part_changes( array( $move ) )[ $ref->key() ] ?? array();
		}

		if ( ! $dry_run && $several ) {
			$this->keep_one( $actor, $item, $edition );
		} elseif ( ! $dry_run && $changed ) {
			$this->apply( $actor, $item, $edition, $member->edition, $fields );
		}

		return array(
			'action'  => 'assign_edition',
			'dry_run' => $dry_run,
			'changed' => $changed,
			'object'  => $ref->to_array(),
			'from'    => $member->edition,
			'to'      => $edition->id,
		) + self::new_slug( $fields );
	}

	/**
	 * Change the language of an object that is not linked to translations,
	 * as `PATCH /content/{kind}/{id}` and `wp sitechorus set-language` do.
	 * A linked object is refused even when the language would stay, so the
	 * answer never depends on which language was asked for.
	 *
	 * @param Actor     $actor      Actor.
	 * @param ObjectRef $ref        Object.
	 * @param string    $edition_id Edition ID.
	 * @param bool      $dry_run    Only report.
	 * @return array{action:string,dry_run:bool,changed:bool,object:array{kind:string,id:int},from:string,to:string,new_slug?:string}
	 * @throws ServiceError `sitechorus_object_linked` when the object is linked.
	 */
	public function change_unlinked( Actor $actor, ObjectRef $ref, string $edition_id, bool $dry_run = false ): array {
		$item   = $this->members->objects()->get( $ref );
		$member = $this->members->of( $item );

		$this->policy->require_assign( $actor, $ref );

		if ( null !== $member->group && count( $this->members->group_of( $member ) ) > 1 ) {
			$refusal = GroupRules::grouped_assignment_error( $member );
			throw $refusal;
		}

		return $this->assign( $actor, $ref, $edition_id, $dry_run );
	}

	/**
	 * Refuse moves that would put two objects at the same address in an
	 * edition. Dry runs are refused the same way.
	 *
	 * @param list<array{item:ContentObject,edition:string}> $moves Objects and the editions they move to.
	 * @throws ServiceError When an object would share an address with another in its new edition.
	 */
	public function refuse_collisions( array $moves ): void {
		( new AddressConflicts( $this->registry ) )->refuse_collisions( $moves );
	}

	/**
	 * What the site parts among a set of moves need to change with their
	 * edition, such as a free slug (`SitePartMoves::plan()`). Ask before
	 * anything moves, and give `move()` or `apply()` each object's fields.
	 *
	 * @param list<array{item:ContentObject,edition:string}> $moves     Objects and the editions they move to.
	 * @param bool                                           $set_aside Whether the target editions go on showing the site parts they show today.
	 * @return array<string,array<string,string>> Post fields by object key.
	 */
	public function site_part_changes( array $moves, bool $set_aside = false ): array {
		return ( new SitePartMoves( $this->registry, $this->members ) )->plan( $moves, $set_aside );
	}

	/**
	 * What an answer says about an object's site part changes: the free slug
	 * it gets, and nothing for everything that keeps its slug.
	 *
	 * @param array<string,string> $fields The object's fields from `site_part_changes()`.
	 * @return array{new_slug?:string}
	 */
	public static function new_slug( array $fields ): array {
		return isset( $fields['post_name'] ) ? array( 'new_slug' => $fields['post_name'] ) : array();
	}

	/**
	 * Check that an object can be in an edition at all.
	 *
	 * @param ContentObject $item     Object.
	 * @param string        $edition_id Edition ID.
	 * @return Edition
	 * @throws ServiceError When the type is not translatable or the edition does not exist.
	 */
	public function check( ContentObject $item, string $edition_id ): Edition {
		$this->require_translatable( $item );

		return $this->registry->get( $edition_id );
	}

	/**
	 * Refuse objects whose type is not translatable.
	 *
	 * @param ContentObject $item Object.
	 * @throws ServiceError When the type is not translatable.
	 */
	public function require_translatable( ContentObject $item ): void {
		if ( $this->types->includes( $item ) ) {
			return;
		}

		$refusal = ServiceError::refused(
			'sitechorus_type_not_translatable',
			$item->ref->is_post()
				/* translators: %s: Post type name. */
				? sprintf( __( 'Posts of the type "%s" are not translated. Add the type to the translated content in the SiteChorus settings first.', 'sitechorus' ), $item->type )
				/* translators: %s: Taxonomy name. */
				: sprintf( __( 'Terms of the taxonomy "%s" are not translated. Add the taxonomy to the translated content in the SiteChorus settings first.', 'sitechorus' ), $item->type ),
			$item->ref->to_array() + array( 'type' => $item->type )
		);
		throw $refusal;
	}

	/**
	 * Set the edition after the checks passed, update the index and record
	 * it. A post changes WordPress's default category with it.
	 *
	 * @param Actor                $actor   Actor.
	 * @param ContentObject        $item    Object.
	 * @param Edition              $edition Edition.
	 * @param string               $from    Previous edition ID.
	 * @param array<string,string> $fields  The object's fields from `site_part_changes()`.
	 */
	public function apply( Actor $actor, ContentObject $item, Edition $edition, string $from, array $fields ): void {
		SitePartMoves::apply( $item->ref->id, $fields );
		$this->set( $item, $edition );
		DefaultCategory::language_changed( $item->ref );

		$this->activity->record(
			$actor,
			'edition_assigned',
			sprintf(
				/* translators: 1: Post or term, such as "the page "Contact"", 2: Language name, 3: Previous language name. */
				__( 'Moved %1$s to %2$s (it was in %3$s).', 'sitechorus' ),
				Labels::object( $item->ref ),
				$edition->name,
				$this->registry->find( $from )->name ?? $from
			),
			$item->ref,
			$edition->id,
			GroupMeta::read( $item->ref )['group'] ?? '',
			array(
				'from' => $from,
				'to'   => $edition->id,
			)
		);
	}

	/**
	 * Leave an object with more than one language term only one, with its
	 * index row, and say so in one Activity line, with the language visitors
	 * saw, the first in alphabetical order, in its `details` as `from`:
	 * "The post "Pricking out" had two languages. It is now in German
	 * only.", or, when it keeps another language than the one visitors saw,
	 * as a move: "Moved the post "Pricking out" to German (it was in
	 * English). It had two languages." The callers checked everything else.
	 *
	 * @param Actor         $actor   Who leaves it one language.
	 * @param ContentObject $item    Object.
	 * @param Edition       $edition The language it keeps.
	 */
	public function keep_one( Actor $actor, ContentObject $item, Edition $edition ): void {
		$from   = $this->terms->edition_of( $item ) ?? $edition->id;
		$fields = $from === $edition->id ? array() : $this->site_part_changes(
			array(
				array(
					'item'    => $item,
					'edition' => $edition->id,
				),
			)
		);

		$this->move( $item, $edition, $fields[ $item->ref->key() ] ?? array() );

		$this->activity->record(
			$actor,
			'extra_language_removed',
			$from === $edition->id
				? sprintf(
					/* translators: 1: Post or term, such as "The post "Pricking out"", 2: Language name. */
					__( '%1$s had two languages. It is now in %2$s only.', 'sitechorus' ),
					ucfirst( Labels::object( $item->ref ) ),
					$edition->name
				)
				: sprintf(
					/* translators: 1: Post or term, such as "the post "Pricking out"", 2: Language name, 3: Name of the language visitors saw before. */
					__( 'Moved %1$s to %2$s (it was in %3$s). It had two languages.', 'sitechorus' ),
					Labels::object( $item->ref ),
					$edition->name,
					$this->registry->find( $from )->name ?? $from
				),
			$item->ref,
			$edition->id,
			GroupMeta::read( $item->ref )['group'] ?? '',
			array(
				'from' => $from,
				'to'   => $edition->id,
			)
		);
	}

	/**
	 * Store the main edition for an object the background assignment has not
	 * reached yet. Such an object already counts as the main edition; once it
	 * joins a group it needs its index row, so lookups through the index
	 * (content lists, front pages) find it as a member.
	 *
	 * @param ContentObject $item Object.
	 */
	public function ensure_assigned( ContentObject $item ): void {
		if ( null === $this->terms->edition_of( $item ) ) {
			$this->set( $item, $this->registry->main() );
		}
	}

	/**
	 * Move an object that has an edition to another one, without checks or
	 * activity: a site part gets what `site_part_changes()` found for it
	 * first, so no two of an edition ever share a slug.
	 *
	 * @param ContentObject        $item    Object.
	 * @param Edition              $edition Edition.
	 * @param array<string,string> $fields  The object's fields from `site_part_changes()`.
	 */
	public function move( ContentObject $item, Edition $edition, array $fields ): void {
		SitePartMoves::apply( $item->ref->id, $fields );
		$this->set( $item, $edition );
	}

	/**
	 * Set the edition and the index row without checks or activity, for
	 * new objects and the import.
	 *
	 * @param ContentObject $item  Object.
	 * @param Edition       $edition Edition.
	 */
	public function set( ContentObject $item, Edition $edition ): void {
		$this->terms->set( $item, $edition );
		$this->index->sync( $item );
	}

	/**
	 * Give an object an edition and its index row only while it has no
	 * edition, without checks or activity, for the background assignment
	 * (`EditionTerms::add_if_none()`): a language another request set since
	 * the batch read its list stays as it is, and nothing else happens.
	 *
	 * @param ContentObject $item    Object.
	 * @param Edition       $edition Edition.
	 * @return bool Whether the object got the edition.
	 */
	public function set_if_none( ContentObject $item, Edition $edition ): bool {
		if ( ! $this->terms->add_if_none( $item, $edition ) ) {
			return false;
		}

		$this->index->sync( $item );

		return true;
	}
}
