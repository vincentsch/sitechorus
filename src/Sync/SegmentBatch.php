<?php
/**
 * The segment exchange batch.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use SiteChorus\Admin\Labels;
use SiteChorus\Content\ObjectEditions;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\TranslationNotes;
use SiteChorus\Storage\Ulid;
use SiteChorus\Support\ServiceError;
use WP_Post;
use WP_Term;

/**
 * Builds the `sitechorus.segments.v1` document every translation source and
 * agent receives, and checks translated segments that come back.
 *
 * @phpstan-type Rejection array{key:string,code:string,message:string,details:array<string,mixed>}
 */
final class SegmentBatch {

	/**
	 * Format name of the document.
	 */
	public const FORMAT = 'sitechorus.segments.v1';

	/**
	 * Most characters of a neighbouring text in a segment's context.
	 */
	public const CONTEXT_LENGTH = 200;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Settings storage.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * Post editions.
	 *
	 * @var ObjectEditions
	 */
	private ObjectEditions $editions;

	/**
	 * Post segmenter.
	 *
	 * @var PostSegmenter
	 */
	private PostSegmenter $segmenter;

	/**
	 * Create the builder.
	 *
	 * @param EditionRegistry|null $registry  Editions.
	 * @param SettingsStore|null   $settings  Settings storage.
	 * @param ObjectEditions|null  $editions  Post editions.
	 * @param PostSegmenter|null   $segmenter Post segmenter.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?SettingsStore $settings = null, ?ObjectEditions $editions = null, ?PostSegmenter $segmenter = null ) {
		$this->registry  = $registry ?? new EditionRegistry();
		$this->settings  = $settings ?? new SettingsStore();
		$this->editions  = $editions ?? new ObjectEditions( null, null, $this->registry );
		$this->segmenter = $segmenter ?? new PostSegmenter( null, null, null, $this->settings );
	}

	/**
	 * The batch for translating a post into an edition.
	 *
	 * @param WP_Post $post         Source post.
	 * @param string  $target       Target edition ID.
	 * @param bool    $include_slug Whether the slug is a segment: only when a translation is created.
	 * @return array<string,mixed>
	 * @throws ServiceError When the target edition does not exist, or the post's format cannot be segmented.
	 */
	public function for_post( WP_Post $post, string $target, bool $include_slug = true ): array {
		$target_edition = $this->registry->find( $target );

		if ( null === $target_edition ) {
			$refusal = ServiceError::not_found(
				'sitechorus_edition_not_found',
				/* translators: %s: Language ID the request named. */
				sprintf( __( 'There is no language with the ID "%s".', 'sitechorus' ), $target ),
				array( 'edition' => $target )
			);
			throw $refusal;
		}

		return $this->for_segmented( $post, $this->segmenter->segment( $post, $include_slug ), $target_edition );
	}

	/**
	 * The batch for a post already segmented.
	 *
	 * @param WP_Post       $post      Source post.
	 * @param SegmentedPost $segmented The post segmented.
	 * @param Edition       $target    Target edition.
	 * @param string|null   $batch_id  Batch ID; a new ULID when null.
	 * @return array<string,mixed>
	 */
	public function for_segmented( WP_Post $post, SegmentedPost $segmented, Edition $target, ?string $batch_id = null ): array {
		$source_edition = $this->registry->find( (string) $this->editions->of_post( $post ) ) ?? $this->registry->main();
		$link           = get_permalink( $post );

		return self::document(
			$segmented,
			array(
				'kind'  => 'post',
				'id'    => $post->ID,
				'type'  => $post->post_type,
				'url'   => is_string( $link ) ? $link : '',
				'title' => (string) Labels::plain_title( ObjectRef::post( $post->ID ) ),
			),
			$source_edition,
			$target,
			$this->settings->get(),
			$this->registry->main()->id,
			$batch_id
		);
	}

	/**
	 * The batch for a term already segmented (`Sync\TermSegmenter`):
	 * `object` is `{ kind: "term", id, taxonomy, url, title }`.
	 *
	 * @param WP_Term       $term      Source term.
	 * @param SegmentedPost $segmented The term segmented.
	 * @param Edition       $target    Target edition.
	 * @param string|null   $batch_id  Batch ID; a new ULID when null.
	 * @return array<string,mixed>
	 */
	public function for_term( WP_Term $term, SegmentedPost $segmented, Edition $target, ?string $batch_id = null ): array {
		$source_edition = $this->registry->find( (string) $this->editions->of_term( $term ) ) ?? $this->registry->main();
		$link           = get_term_link( $term );

		return self::document(
			$segmented,
			array(
				'kind'     => 'term',
				'id'       => (int) $term->term_id,
				'taxonomy' => $term->taxonomy,
				'url'      => is_string( $link ) ? $link : '',
				'title'    => wp_strip_all_tags( html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ) ),
			),
			$source_edition,
			$target,
			$this->settings->get(),
			$this->registry->main()->id,
			$batch_id
		);
	}

	/**
	 * The batch document.
	 *
	 * @param SegmentedPost                                                                   $post     Segmented source post or term.
	 * @param array{kind:string,id:int,type?:string,taxonomy?:string,url:string,title:string} $subject  The source object.
	 * @param Edition                                                                         $source   Source edition.
	 * @param Edition                                                                         $target   Target edition.
	 * @param Settings                                                                        $settings Settings with the glossary and notes.
	 * @param string                                                                          $main     Main edition ID (the glossary's terms are in its language).
	 * @param string|null                                                                     $batch_id Batch ID; a new ULID when null.
	 * @return array<string,mixed>
	 */
	public static function document( SegmentedPost $post, array $subject, Edition $source, Edition $target, Settings $settings, string $main, ?string $batch_id = null ): array {
		$segments = $post->segments();
		$items    = array();

		foreach ( $segments as $index => $segment ) {
			$item                         = $segment->to_array();
			$item['context']['before']    = isset( $segments[ $index - 1 ] ) ? self::context( $segments[ $index - 1 ]->text ) : null;
			$item['context']['after']     = isset( $segments[ $index + 1 ] ) ? self::context( $segments[ $index + 1 ]->text ) : null;
			$item['existing_translation'] = null;
			$item['target_hash']          = null;
			$item['locked']               = false;
			$item['status']               = null;
			$items[]                      = $item;
		}

		$note = $settings->translation_note( $target->id );

		return array(
			'format'          => self::FORMAT,
			'batch_id'        => $batch_id ?? Ulid::generate()->to_string(),
			'source_language' => $source->language,
			'target_language' => $target->language,
			'source_edition'  => $source->id,
			'target_edition'  => $target->id,
			'content_format'  => $post->format->value,
			'object'          => $subject,
			'segments'        => $items,
			'glossary'        => self::glossary( $settings, $source->id, $target->id, $main ),
			'notes'           => array(
				'form_of_address'      => $note['form_of_address'],
				// For people and agents, in the site's language; never sent to a source.
				'form_of_address_text' => Labels::form_of_address_text( $note['form_of_address'], $target->name ),
				'instructions'         => $note['instructions'],
				// What every source gets, agents included: the English lines of the language's notes.
				'lines'                => TranslationNotes::lines( $note, $target ),
			),
		);
	}

	/**
	 * Glossary entries for a pair of editions: the source term (the main
	 * term, or its translation when the source is another edition), the
	 * target text and the note. Terms without a text for both are left out.
	 *
	 * @param Settings $settings Settings.
	 * @param string   $source   Source edition ID.
	 * @param string   $target   Target edition ID.
	 * @param string   $main     Main edition ID.
	 * @return list<array{source:string,target:string,note:string}>
	 */
	public static function glossary( Settings $settings, string $source, string $target, string $main ): array {
		$entries = array();

		foreach ( $settings->glossary as $entry ) {
			$from = $source === $main ? $entry['term'] : ( $entry['translations'][ $source ] ?? null );
			$to   = $target === $main ? $entry['term'] : ( $entry['translations'][ $target ] ?? null );

			if ( null === $from || null === $to ) {
				continue;
			}

			$entries[] = array(
				'source' => $from,
				'target' => $to,
				'note'   => $entry['note'],
			);
		}

		return $entries;
	}

	/**
	 * Check translated segments sent back for a post: `{ key, hash, text }`
	 * each, either as a list or as `{ "segments": [...] }`. A malformed
	 * request is refused as a whole; each well-formed segment is accepted or
	 * rejected on its own.
	 *
	 * @param SegmentedPost $post     The source post as segmented now.
	 * @param mixed         $returned Returned data.
	 * @return array{accepted:array<string,string>,rejected:list<Rejection>}
	 * @throws ServiceError `sitechorus_invalid_parameter` (with `details.errors`) for a malformed request.
	 */
	public static function parse( SegmentedPost $post, mixed $returned ): array {
		if ( is_array( $returned ) && array_key_exists( 'segments', $returned ) ) {
			$returned = $returned['segments'];
		}

		if ( ! is_array( $returned ) || ! array_is_list( $returned ) ) {
			$refusal = ServiceError::validation(
				array(
					array(
						'code'    => 'sitechorus_invalid_parameter',
						'field'   => 'segments',
						'message' => __( 'Send the translated parts as a list of objects with "key", "hash" and "text".', 'sitechorus' ),
					),
				)
			);
			throw $refusal;
		}

		$problems = array();
		$seen     = array();

		foreach ( $returned as $index => $item ) {
			$field = 'segments[' . $index . ']';

			if ( ! is_array( $item ) || ! is_string( $item['key'] ?? null ) || ! is_string( $item['hash'] ?? null ) || ! is_string( $item['text'] ?? null ) ) {
				$problems[] = array(
					'code'    => 'sitechorus_invalid_parameter',
					'field'   => $field,
					'message' => __( 'Each part needs "key", "hash" and "text" as text.', 'sitechorus' ),
				);
				continue;
			}

			if ( isset( $seen[ $item['key'] ] ) ) {
				$problems[] = array(
					'code'    => 'sitechorus_invalid_parameter',
					'field'   => $field . '.key',
					/* translators: %s: Segment key. */
					'message' => sprintf( __( 'The part "%s" is sent twice.', 'sitechorus' ), $item['key'] ),
				);
			}

			$seen[ $item['key'] ] = true;
		}//end foreach

		if ( array() !== $problems ) {
			$refusal = ServiceError::validation( $problems );
			throw $refusal;
		}

		$accepted = array();
		$rejected = array();

		foreach ( $returned as $item ) {
			$segment = $post->segment( $item['key'] );

			if ( null === $segment ) {
				$rejected[] = self::rejection(
					$item['key'],
					'sitechorus_unknown_segment',
					/* translators: %s: Segment key. */
					sprintf( __( 'The original has no part "%s". Fetch the parts again and use their keys.', 'sitechorus' ), $item['key'] )
				);
				continue;
			}

			if ( ! hash_equals( $segment->hash, $item['hash'] ) ) {
				$rejected[] = self::rejection(
					$item['key'],
					'sitechorus_source_changed',
					/* translators: %s: Segment key. */
					sprintf( __( 'The original part "%s" changed since it was fetched. Fetch it again and translate the new text.', 'sitechorus' ), $item['key'] ),
					array( 'current_hash' => $segment->hash )
				);
				continue;
			}

			try {
				Placeholders::check( $segment, $item['text'] );
			} catch ( ServiceError $error ) {
				$rejected[] = self::rejection( $item['key'], $error->error_code, $error->getMessage(), $error->details );
				continue;
			}

			$accepted[ $item['key'] ] = $item['text'];
		}//end foreach

		return array(
			'accepted' => $accepted,
			'rejected' => $rejected,
		);
	}

	/**
	 * A neighbouring text for context: without placeholders, shortened at a word.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function context( string $text ): string {
		$plain = SegmentHash::normalise( (string) preg_replace( '#</?[1-9][0-9]{0,3}/?>#', '', $text ) );

		if ( mb_strlen( $plain ) <= self::CONTEXT_LENGTH ) {
			return $plain;
		}

		$cut   = mb_substr( $plain, 0, self::CONTEXT_LENGTH );
		$space = mb_strrpos( $cut, ' ' );

		return ( false !== $space && $space > self::CONTEXT_LENGTH / 2 ? mb_substr( $cut, 0, $space ) : $cut ) . '…';
	}

	/**
	 * A rejected segment.
	 *
	 * @param string              $key     Segment key.
	 * @param string              $code    Error code.
	 * @param string              $message Plain sentence.
	 * @param array<string,mixed> $details Details.
	 * @return Rejection
	 */
	private static function rejection( string $key, string $code, string $message, array $details = array() ): array {
		return array(
			'key'     => $key,
			'code'    => $code,
			'message' => $message,
			'details' => $details,
		);
	}
}
