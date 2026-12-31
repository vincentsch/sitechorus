<?php
/**
 * A translation and its original, part by part, for side by side and What changed.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Content\ContentCatalog;
use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Storage\JobItemsTable;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Baseline;
use SiteChorus\Sync\MarkupNames;
use SiteChorus\Sync\PartState;
use SiteChorus\Sync\Placeholder;
use SiteChorus\Sync\Record;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SegmentHash;
use SiteChorus\Sync\ShownMedia;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\SyncState;
use WP_Post;

/**
 * Everything the two screens show about one translation, read from the
 * services behind `GET …/segments` and `GET …/sync`: the sync state (the
 * parts with their change, lock and decision, the change set's `before`
 * texts), the pending update and the record. Rows come in the original's
 * order with the title and the address first; parts removed from the
 * original sit where they were. `waits` says whether a row's decision is
 * open: no update writes into an adapted version, so there a part its
 * person wrote is one of the changed parts. `links` are the addresses that
 * differ when the words of a changed part stayed: the original's now, and
 * those in the translation.
 *
 * @phpstan-type Row array{key:string,source_key:string,kind:string,field:string,number:int,state:string,moved:bool,decision:?string,waits:bool,lock:?string,locked_at:string,before:?string,after:?string,hash:?string,target_key:?string,translation:?string,target_hash:?string,markers:string,address:string,links:array{0:list<string>,1:list<string>},failed:bool}
 */
final class TranslationParts {

	public const FILTER_ALL      = 'all';
	public const FILTER_CHANGED  = 'changed';
	public const FILTER_DECISION = 'decision';
	public const FILTER_HAND     = 'hand';

	public const FILTERS = array( self::FILTER_ALL, self::FILTER_CHANGED, self::FILTER_DECISION, self::FILTER_HAND );

	/**
	 * Parts per page of a long post.
	 */
	public const PAGE_SIZE = 200;

	/**
	 * Longest post shown on one page.
	 */
	public const ONE_PAGE = 400;

	/**
	 * Create the view.
	 *
	 * @param WP_Post             $source         The original.
	 * @param WP_Post             $translation    The translation.
	 * @param Edition             $edition        The translation's language.
	 * @param Edition|null        $source_edition The original's language.
	 * @param SyncState           $state          Where the translation stands.
	 * @param Baseline|null       $pending        An update waiting under "Save updates as drafts".
	 * @param Record|null         $record         The tracking record.
	 * @param array               $rows           Rows in order.
	 * @phpstan-param list<Row> $rows
	 * @param array<string,mixed> $item           The original as `GET /content/post/{id}` describes it, with its members.
	 * @param string              $failed_run     The run whose failed item names the parts it could not translate; empty for none.
	 */
	public function __construct(
		public readonly WP_Post $source,
		public readonly WP_Post $translation,
		public readonly Edition $edition,
		public readonly ?Edition $source_edition,
		public readonly SyncState $state,
		public readonly ?Baseline $pending,
		public readonly ?Record $record,
		public readonly array $rows,
		public readonly array $item,
		public readonly string $failed_run = ''
	) {
	}

	/**
	 * Read a translation of a post. Null when the language has none yet.
	 *
	 * @param Actor                $actor     Who looks.
	 * @param int                  $source_id The original.
	 * @param string               $edition   The translation's language.
	 * @param Sync|null            $sync      Sync services.
	 * @param EditionRegistry|null $registry  Editions.
	 * @return self|null
	 * @throws ServiceError When the language or the post is unknown, or the person may not read it.
	 */
	public static function load( Actor $actor, int $source_id, string $edition, ?Sync $sync = null, ?EditionRegistry $registry = null ): ?self {
		$registry = $registry ?? new EditionRegistry();
		$sync     = $sync ?? new Sync( null, null, null, null, null, $registry );
		$language = $registry->get( $edition );

		try {
			$member    = $sync->member_for( $source_id, $edition );
			$target_id = $member?->ref->id;
		} catch ( ServiceError $error ) {
			// A translation made from another member is shown against that member.
			if ( 'sitechorus_tracks_other_source' !== $error->error_code || ! is_int( $error->details['post'] ?? null ) ) {
				throw $error;
			}

			$target_id = $error->details['post'];
		}

		if ( null === $target_id ) {
			return null;
		}

		$state       = $sync->state( $actor, $target_id );
		$source      = get_post( (int) $state->source->post_id );
		$translation = get_post( $target_id );

		if ( ! $source instanceof WP_Post || ! $translation instanceof WP_Post ) {
			$refusal = ServiceError::not_found( 'sitechorus_object_not_found', __( 'The original or its translation no longer exists.', 'sitechorus' ), array( 'post' => $source_id ) );
			throw $refusal;
		}

		$item = ( new ContentCatalog( $registry ) )->get( $actor, ObjectRef::post( $source->ID ) );

		// The parts the latest run could not translate, from its failed item; no part state is stored for them.
		$last   = ( new JobItemsTable() )->latest_ended( ObjectRef::POST, $source->ID, $language->id );
		$failed = JobItemsTable::failed_parts_of( $last );

		return new self(
			$source,
			$translation,
			$language,
			$registry->find( is_string( $item['edition'] ?? null ) ? $item['edition'] : '' ),
			$state,
			$sync->pending( $actor, $target_id ),
			$sync->tracking()->record( $target_id ),
			self::with_failed( self::rows( $state, $source, $translation ), $failed ),
			$item,
			array() === $failed || null === $last ? '' : $last->job_id
		);
	}

	/**
	 * The rows of a state: the original's parts in order, the address after
	 * the title, and parts removed from the original after the part that
	 * preceded them when the translation was made.
	 *
	 * @param SyncState $state       State.
	 * @param WP_Post   $source      The original.
	 * @param WP_Post   $translation The translation.
	 * @return list<Row>
	 */
	public static function rows( SyncState $state, WP_Post $source, WP_Post $translation ): array {
		$numbers = array();
		$rows    = array();
		$entries = array();

		foreach ( $state->parts as $part ) {
			$rows[] = self::row( $part, $state, $numbers );

			if ( null !== $part->entry ) {
				$entries[ $part->entry->id ] = count( $rows ) - 1;
			}

			if ( Segment::KIND_TITLE === $part->kind && 'title' === $part->field ) {
				$rows[] = self::address_row( $source, $translation );
			}
		}

		$title = array_search( 'slug', array_column( $rows, 'key' ), true );

		if ( false === $title ) {
			array_unshift( $rows, self::address_row( $source, $translation ) );
			$entries = array_map( static fn ( int $index ): int => $index + 1, $entries );
		}

		if ( array() === $state->removed ) {
			return $rows;
		}

		// Each removed part goes after the row of the entry before it.
		$after  = array();
		$anchor = null;
		$order  = array();

		foreach ( null === $state->baseline ? array() : $state->baseline->entries as $entry ) {
			$order[ $entry->id ] = $anchor;

			if ( isset( $entries[ $entry->id ] ) ) {
				$anchor = $entry->id;
			}
		}

		foreach ( $state->removed as $part ) {
			$previous          = null === $part->entry ? null : ( $order[ $part->entry->id ] ?? null );
			$index             = null === $previous ? 1 : $entries[ $previous ];
			$after[ $index ][] = self::row( $part, $state, $numbers );
		}

		$ordered = array();

		foreach ( $rows as $index => $row ) {
			$ordered[] = $row;

			foreach ( $after[ $index ] ?? array() as $removed ) {
				$ordered[] = $removed;
			}
		}

		return $ordered;
	}

	/**
	 * Mark the rows of parts the latest run could not translate. Only parts
	 * still outstanding count: once translated, a part is no longer failed.
	 *
	 * @param array    $rows   Rows.
	 * @phpstan-param list<Row> $rows
	 * @param string[] $failed Keys of the parts that failed.
	 * @phpstan-param list<string> $failed
	 * @return list<Row>
	 */
	public static function with_failed( array $rows, array $failed ): array {
		if ( array() === $failed ) {
			return $rows;
		}

		$failed = array_flip( $failed );

		foreach ( $rows as $index => $row ) {
			$rows[ $index ]['failed'] = isset( $failed[ $row['source_key'] ] ) && null === $row['decision'] && in_array( $row['state'], array( PartState::ADDED, PartState::CHANGED ), true );
		}

		return $rows;
	}

	/**
	 * Parts the latest run could not translate.
	 *
	 * @return int
	 */
	public function failed(): int {
		return count( array_filter( $this->rows, static fn ( array $row ): bool => $row['failed'] ) );
	}

	/**
	 * A row of one part.
	 *
	 * @param PartState         $part    Part.
	 * @param SyncState         $state   State.
	 * @param array<string,int> $numbers Parts counted per kind so far.
	 * @return Row
	 */
	private static function row( PartState $part, SyncState $state, array &$numbers ): array {
		$group             = $part->kind . '|' . ( str_starts_with( $part->field, 'seo/' ) ? $part->field : '' );
		$numbers[ $group ] = ( $numbers[ $group ] ?? 0 ) + 1;
		$segment           = PartState::REMOVED === $part->state ? null : $state->source->segment( $part->key );
		$current           = null === $part->target || null === $state->target ? null : $state->target->segment( $part->target );

		return array(
			// A part removed from the original keeps the key it had, which a current part may hold now.
			'key'         => PartState::REMOVED === $part->state ? PartState::REMOVED_KEY_PREFIX . $part->key : $part->decision_key(),
			'source_key'  => $part->key,
			'kind'        => $part->kind,
			'field'       => $part->field,
			'number'      => $numbers[ $group ],
			'state'       => $part->state,
			'moved'       => $part->moved || PartState::MOVED === $part->state,
			'decision'    => $part->decision,
			'waits'       => null !== $part->decision && ! $state->adapted,
			'lock'        => $part->lock,
			'locked_at'   => $part->locked_at,
			'before'      => $part->before,
			'after'       => null === $segment ? $part->after : $segment->text,
			'hash'        => $segment?->hash,
			'target_key'  => $part->target,
			'translation' => $current?->text,
			'target_hash' => null === $current ? null : SegmentHash::of( $current->text ),
			'markers'     => null === $segment ? '' : Labels::markers_sentence( $segment ),
			'address'     => '',
			'links'       => self::links_of( $part, $segment, $current ),
			'failed'      => false,
		);
	}

	/**
	 * The addresses that differ when only the markup in a changed part is
	 * new, so its texts before and now read the same.
	 *
	 * @param PartState    $part    Part.
	 * @param Segment|null $ours    The original's part now.
	 * @param Segment|null $current The translation's.
	 * @return array{0:list<string>,1:list<string>} The original's and the translation's.
	 */
	private static function links_of( PartState $part, ?Segment $ours, ?Segment $current ): array {
		if ( PartState::CHANGED !== $part->state || null === $ours || null === $current || null === $part->before || SegmentHash::normalise( $part->before ) !== SegmentHash::normalise( $ours->text ) ) {
			return array( array(), array() );
		}

		$links = static fn ( Segment $segment ): array => array_map(
			static fn ( string $link ): string => html_entity_decode( substr( $link, strlen( 'link:' ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
			ShownMedia::links( implode( '', array_map( static fn ( Placeholder $placeholder ): string => $placeholder->markup, $segment->placeholders ) ) )
		);

		return array( array_values( array_diff( $links( $ours ), $links( $current ) ) ), array_values( array_diff( $links( $current ), $links( $ours ) ) ) );
	}

	/**
	 * The address row: the slugs of both posts, with the translation's full
	 * address as help. Updates never change a slug, so it is shown, not edited.
	 *
	 * @param WP_Post $source      The original.
	 * @param WP_Post $translation The translation.
	 * @return Row
	 */
	private static function address_row( WP_Post $source, WP_Post $translation ): array {
		$link = self::address_of( $translation );

		return array(
			'key'         => 'slug',
			'source_key'  => 'slug',
			'kind'        => Segment::KIND_SLUG,
			'field'       => 'slug',
			'number'      => 1,
			'state'       => PartState::UNCHANGED,
			'moved'       => false,
			'decision'    => null,
			'waits'       => false,
			'lock'        => null,
			'locked_at'   => '',
			'before'      => null,
			'after'       => urldecode( $source->post_name ),
			'hash'        => null,
			'target_key'  => null,
			'translation' => urldecode( $translation->post_name ),
			'target_hash' => null,
			'markers'     => '',
			'address'     => '' === $link ? '' : Labels::readable_address( urldecode( $link ) ),
			'links'       => array( array(), array() ),
			'failed'      => false,
		);
	}

	/**
	 * A post's address for people. A post that is not published yet has
	 * only its `?p=` address, so it gets the pretty address it will have
	 * once published, as the editor previews it; empty when the site has
	 * no pretty addresses.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	public static function address_of( WP_Post $post ): string {
		if ( ! in_array( $post->post_status, array( 'draft', 'pending', 'auto-draft', 'future' ), true ) ) {
			$link = get_permalink( $post );

			return false === $link ? '' : $link;
		}

		if ( ! function_exists( 'get_sample_permalink' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}

		list( $template, $name ) = get_sample_permalink( $post );

		if ( '' === $name || ( ! str_contains( $template, '%postname%' ) && ! str_contains( $template, '%pagename%' ) ) ) {
			return '';
		}

		return str_replace( array( '%pagename%', '%postname%' ), $name, $template );
	}

	/**
	 * Whether a row belongs to a filter.
	 *
	 * @param array  $row    Row.
	 * @phpstan-param Row $row
	 * @param string $filter One of `FILTERS`.
	 * @return bool
	 */
	public static function matches( array $row, string $filter ): bool {
		return match ( $filter ) {
			self::FILTER_CHANGED  => self::is_changed( $row ),
			self::FILTER_DECISION => $row['waits'],
			self::FILTER_HAND     => null !== $row['lock'],
			default               => true,
		};
	}

	/**
	 * Whether a row changed in the original without waiting for a decision:
	 * changed, new or removed. Moves never count as changes.
	 *
	 * @param array $row Row.
	 * @phpstan-param Row $row
	 * @return bool
	 */
	public static function is_changed( array $row ): bool {
		return ! $row['waits'] && in_array( $row['state'], array( PartState::CHANGED, PartState::ADDED, PartState::REMOVED ), true );
	}

	/**
	 * Rows of a filter.
	 *
	 * @param string $filter One of `FILTERS`.
	 * @return list<Row>
	 */
	public function filtered( string $filter ): array {
		return array_values( array_filter( $this->rows, static fn ( array $row ): bool => self::matches( $row, $filter ) ) );
	}

	/**
	 * What What changed shows a card for: the changed parts and those that
	 * wait for a decision. A text written anew is one card with the text
	 * before, the text now and the translation of the one before.
	 *
	 * @return list<Row>
	 */
	public function cards(): array {
		$rewritten = $this->state->rewritten();
		$gone      = array();
		$cards     = array();

		foreach ( $rewritten as $part ) {
			$gone[ PartState::REMOVED_KEY_PREFIX . $part->key ] = $part;
		}

		foreach ( $this->rows as $row ) {
			$before = $rewritten[ $row['key'] ] ?? null;

			if ( null !== $before ) {
				$row['state']       = PartState::CHANGED;
				$row['before']      = $before->before;
				$row['translation'] = $this->state->target?->segment( (string) $before->target )?->text;
			}

			if ( ! isset( $gone[ $row['key'] ] ) && ( self::is_changed( $row ) || $row['waits'] ) ) {
				$cards[] = $row;
			}
		}

		return $cards;
	}

	/**
	 * How many parts each filter is about. A text written anew has two rows
	 * and counts once.
	 *
	 * @return array<string,int>
	 */
	public function counts(): array {
		$counts = array_fill_keys( self::FILTERS, 0 );

		foreach ( $this->rows as $row ) {
			foreach ( self::FILTERS as $filter ) {
				$counts[ $filter ] += self::matches( $row, $filter ) ? 1 : 0;
			}
		}

		$counts[ self::FILTER_CHANGED ] -= count( $this->state->rewritten() );

		return $counts;
	}

	/**
	 * Parts an update would work on, as the chip counts them: changed, new
	 * and removed parts without a decision, a text written anew once, and
	 * one for everything that changed outside the texts.
	 *
	 * @return int
	 */
	public function outstanding(): int {
		return $this->counts()[ self::FILTER_CHANGED ] + ( array() === $this->state->markup ? 0 : 1 );
	}

	/**
	 * Parts an update would work on, each once: changed, new and removed
	 * parts without a decision, moved parts, and one for everything that
	 * changed outside the texts.
	 *
	 * @return int
	 */
	public function update_work(): int {
		return count( array_filter( $this->rows, static fn ( array $row ): bool => $row['moved'] || self::is_changed( $row ) ) ) - count( $this->state->rewritten() ) + ( array() === $this->state->markup ? 0 : 1 );
	}

	/**
	 * Whether something outside the texts changed and no text did.
	 *
	 * @return bool
	 */
	public function only_markup(): bool {
		return array() !== $this->state->markup && 1 === $this->outstanding() && 0 === $this->decisions();
	}

	/**
	 * Whether an update can be carried out without a new text, and so
	 * without a translation source.
	 *
	 * @return bool
	 */
	public function needs_no_text(): bool {
		return $this->update_work() > 0 && ! $this->adapted() && array() === array_filter( $this->rows, static fn ( array $row ): bool => ! $row['waits'] && in_array( $row['state'], array( PartState::CHANGED, PartState::ADDED ), true ) );
	}

	/**
	 * What the original changed outside its texts, each with something to
	 * find it by.
	 *
	 * @return list<array{change:string,what:string,about:string,words:bool}>
	 */
	public function markup(): array {
		return MarkupNames::of( $this->state );
	}

	/**
	 * The label of the update action: "Update 3 parts", counting the parts
	 * the chip counts, so moves never count. An update that only puts
	 * moved parts in their new place says so.
	 *
	 * @return string
	 */
	public function update_label(): string {
		$count = $this->outstanding();

		if ( 0 === $count ) {
			/* translators: Button that updates a translation whose original only had parts moved. */
			return __( 'Update the order of parts', 'sitechorus' );
		}

		/* translators: %s: Number of parts. */
		return sprintf( _n( 'Update %s part', 'Update %s parts', $count, 'sitechorus' ), number_format_i18n( $count ) );
	}

	/**
	 * Parts per change: `changed`, `added`, `removed` and `moved`. A text
	 * written anew counts as changed.
	 *
	 * @return array{changed:int,added:int,removed:int,moved:int}
	 */
	public function change_counts(): array {
		$rewritten = count( $this->state->rewritten() );
		$counts    = array(
			'changed' => $rewritten,
			'added'   => -$rewritten,
			'removed' => -$rewritten,
			'moved'   => 0,
		);

		foreach ( $this->rows as $row ) {
			if ( $row['moved'] ) {
				++$counts['moved'];
			}

			if ( PartState::CHANGED === $row['state'] || PartState::DECISION_CHANGED === $row['decision'] || PartState::DECISION_REMOVED_BY_HAND === $row['decision'] ) {
				++$counts['changed'];
			} elseif ( PartState::ADDED === $row['state'] ) {
				++$counts['added'];
			} elseif ( PartState::REMOVED === $row['state'] ) {
				++$counts['removed'];
			}
		}

		return $counts;
	}

	/**
	 * Open decisions.
	 *
	 * @return int
	 */
	public function decisions(): int {
		return count( $this->filtered( self::FILTER_DECISION ) );
	}

	/**
	 * Whether the translation is Not checked yet.
	 *
	 * @return bool
	 */
	public function unchecked(): bool {
		return null === $this->state->baseline;
	}

	/**
	 * Whether it is an adapted version: its text differs from the original
	 * on purpose, so no run updates it and a person keeps it in step.
	 *
	 * @return bool
	 */
	public function adapted(): bool {
		return $this->state->adapted;
	}

	/**
	 * That runs do nothing about an outdated adapted version, for the
	 * intros of both screens; empty for any other.
	 *
	 * @return string
	 */
	public function left_to_you(): string {
		return $this->state->needs_update && $this->adapted() ? __( 'Runs leave adapted versions to you.', 'sitechorus' ) : '';
	}

	/**
	 * Whether nothing is left to do: no change, move or decision.
	 *
	 * @return bool
	 */
	public function settled(): bool {
		return ! $this->unchecked() && ! $this->state->needs_update;
	}

	/**
	 * The status chip of the header: its tone and words, such as
	 * "Outdated · 3 parts" or "Needs a decision".
	 *
	 * @return array{0:string,1:string}
	 */
	public function chip(): array {
		if ( $this->decisions() > 0 ) {
			return array( 'bad', __( 'Needs a decision', 'sitechorus' ) );
		}

		$status = $this->state->status;

		if ( SyncState::STATUS_OUTDATED === $status && $this->outstanding() > 0 ) {
			/* translators: %s: Number of parts. */
			return array( 'warn', sprintf( _n( 'Outdated · %s part', 'Outdated · %s parts', $this->outstanding(), 'sitechorus' ), number_format_i18n( $this->outstanding() ) ) );
		}

		return array(
			match ( $status ) {
				SyncState::STATUS_UP_TO_DATE       => 'ok',
				SyncState::STATUS_OUTDATED         => 'warn',
				SyncState::STATUS_DRAFT            => 'info',
				SyncState::STATUS_UNKNOWN_BASELINE => 'dashed',
				default                            => 'idle',
			},
			Labels::status( $status ),
		);
	}

	/**
	 * Who made the translation (its origin, which edits and decisions
	 * never change) and who changed the original since, as the header line
	 * says it: "English version of "Tomaten richtig gießen". Translated by
	 * UnSpar on 3 November. Lena Hartmann changed the original on 6
	 * November." An adapted version says so: "Adapted by hand on 3
	 * November."
	 *
	 * @return string
	 */
	public function provenance(): string {
		/* translators: 1: Language name, 2: Title of the original. */
		$sentences = array( sprintf( __( '%1$s version of "%2$s".', 'sitechorus' ), $this->edition->name, self::title_of( $this->source ) ) );
		$baseline  = $this->state->baseline;

		if ( null !== $baseline ) {
			$day    = self::day( $baseline->created_at );
			$origin = GroupMeta::read( ObjectRef::post( $this->translation->ID ) )['origin'];
			$by     = Labels::source( GroupMeta::source_of( $origin ) );

			$adapted     = $this->adapted();
			$sentences[] = match ( true ) {
				/* translators: %s: Date. */
				$adapted && '' === $by => sprintf( __( 'Adapted by hand on %s.', 'sitechorus' ), $day ),
				/* translators: 1: Translation source, such as "WordPress AI", 2: Date. */
				$adapted               => sprintf( __( 'Adapted version, translated by %1$s on %2$s.', 'sitechorus' ), $by, $day ),
				/* translators: %s: Date. */
				'' === $by             => sprintf( __( 'Translated by hand on %s.', 'sitechorus' ), $day ),
				/* translators: 1: Translation source, such as "WordPress AI", 2: Date. */
				default                => sprintf( __( 'Translated by %1$s on %2$s.', 'sitechorus' ), $by, $day ),
			};
		}

		$failed = $this->failed();

		if ( $failed > 0 ) {
			/* translators: %s: Number of parts. */
			$sentences[] = sprintf( _n( 'The last run could not translate %s part.', 'The last run could not translate %s parts.', $failed, 'sitechorus' ), number_format_i18n( $failed ) );
		}

		// Parts that failed are not a change of the original.
		if ( $this->state->needs_update && null !== $baseline && $this->outstanding_changes() > $failed ) {
			$sentences[] = $this->original_changed();
		}

		return implode( ' ', $sentences );
	}

	/**
	 * What is outstanding: changed, new or removed parts, moves, and what
	 * changed outside the texts.
	 *
	 * @return int
	 */
	private function outstanding_changes(): int {
		return $this->update_work();
	}

	/**
	 * "Lena Hartmann changed the original on 6 November."
	 *
	 * @return string
	 */
	public function original_changed(): string {
		$day  = self::day( $this->source->post_modified_gmt );
		$user = $this->changed_by();

		return null === $user
			/* translators: %s: Date. */
			? sprintf( __( 'The original changed on %s.', 'sitechorus' ), $day )
			/* translators: 1: Person's name, 2: Date. */
			: sprintf( __( '%1$s changed the original on %2$s.', 'sitechorus' ), $user->display_name, $day );
	}

	/**
	 * The person who last changed the original. The classic editor and
	 * wp-admin record them in `_edit_last`; the block editor saves over the
	 * REST API, which leaves it empty, so the author of the original's
	 * latest revision names them then. Null when neither names a person.
	 *
	 * @return \WP_User|null
	 */
	public function changed_by(): ?\WP_User {
		$user = get_userdata( (int) get_post_meta( $this->source->ID, '_edit_last', true ) );

		if ( false !== $user ) {
			return $user;
		}

		foreach ( wp_get_post_revisions( $this->source->ID, array( 'posts_per_page' => 3 ) ) as $revision ) {
			if ( ! $revision instanceof WP_Post || wp_is_post_autosave( $revision ) ) {
				continue;
			}

			$user = get_userdata( (int) $revision->post_author );

			return false === $user ? null : $user;
		}

		return null;
	}

	/**
	 * When the translation was made, for "Since the English version was
	 * made on 3 November"; empty without a baseline.
	 *
	 * @return string
	 */
	public function made_on(): string {
		return null === $this->state->baseline ? '' : self::day( $this->state->baseline->created_at );
	}

	/**
	 * The arguments that address this translation on both screens.
	 *
	 * @return array<string,string>
	 */
	public function args(): array {
		return array(
			'kind'    => ObjectRef::POST,
			'id'      => (string) $this->source->ID,
			'edition' => $this->edition->id,
		);
	}

	/**
	 * A post's title for people.
	 *
	 * @param WP_Post $post Post.
	 * @return string
	 */
	public static function title_of( WP_Post $post ): string {
		// Plain text: screens print it escaped, and the Translate dialog shows it as it is.
		$title = Labels::plain_text( $post->post_title );

		return '' === $title ? __( '(no title)', 'sitechorus' ) : $title;
	}

	/**
	 * A day for people, in the site's date format.
	 *
	 * @param string $gmt UTC time, `Y-m-d H:i:s` or ISO 8601.
	 * @return string
	 */
	public static function day( string $gmt ): string {
		$timestamp = strtotime( str_contains( $gmt, 'T' ) ? $gmt : $gmt . ' UTC' );

		return false === $timestamp ? '' : (string) wp_date( (string) get_option( 'date_format' ), $timestamp );
	}
}
