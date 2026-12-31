<?php
/**
 * The texts of an image as parts for a translation source.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Media;

use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\TranslationBatch;
use SiteChorus\Sources\TranslationNotes;
use SiteChorus\Storage\Ulid;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SegmentBatch;
use SiteChorus\Sync\SegmentedContent;
use SiteChorus\Sync\Segmenters\HtmlSegmenter;
use WP_Post;

/**
 * Turns an attachment's own texts in the main language into the parts a
 * run sends for one edition: the alt text (images only) and the title as
 * plain text, the caption and the description through the HTML segmenter
 * with its usual protection rules. Only fields that have words in the main
 * language and no text of the edition's own are taken (`to_fill()`), so a
 * run never sends what it would not write. A field whose text is longer
 * than an image text can be (`MediaTexts::MAX_LENGTH`) is never taken
 * either: a translation of about that length could not be kept, so every
 * run would pay for it again (`too_long()` names such fields).
 *
 * Part keys are the field names (`alt`, `title`, `caption`, `caption/1`,
 * `description`, …), so a text is matched back to its field.
 */
final class MediaParts {

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Settings, for the glossary and the translation notes.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * Post segmenter, for the HTML fields.
	 *
	 * @var PostSegmenter|null
	 */
	private ?PostSegmenter $segmenter = null;

	/**
	 * Create the parts builder.
	 *
	 * @param EditionRegistry|null $registry Editions.
	 * @param SettingsStore|null   $settings Settings.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?SettingsStore $settings = null ) {
		$this->registry = $registry ?? new EditionRegistry();
		$this->settings = $settings ?? new SettingsStore();
	}

	/**
	 * An attachment's own texts, the main language's, by field: the alt
	 * text of an image, the caption, the title and the description. Fields
	 * without words are left out.
	 *
	 * @param WP_Post $attachment Attachment.
	 * @return array<string,string>
	 */
	public static function main_texts( WP_Post $attachment ): array {
		$alt   = get_post_meta( $attachment->ID, '_wp_attachment_image_alt', true );
		$texts = array(
			MediaTexts::ALT         => wp_attachment_is_image( $attachment ) && is_string( $alt ) ? $alt : '',
			MediaTexts::CAPTION     => (string) $attachment->post_excerpt,
			MediaTexts::TITLE       => (string) $attachment->post_title,
			MediaTexts::DESCRIPTION => (string) $attachment->post_content,
		);

		return array_filter( $texts, static fn ( string $text ): bool => HtmlSegmenter::has_words( wp_strip_all_tags( $text ) ) );
	}

	/**
	 * The fields an item fills in an edition: those with words in the main
	 * language, no text of the edition's own and at most
	 * `MediaTexts::MAX_LENGTH` characters, in the order of
	 * `MediaTexts::FIELDS`.
	 *
	 * @param WP_Post         $attachment Attachment.
	 * @param string          $edition    Edition ID.
	 * @param MediaTexts|null $stored     Its stored texts, null to read them.
	 * @return list<string>
	 */
	public static function to_fill( WP_Post $attachment, string $edition, ?MediaTexts $stored = null ): array {
		return array_keys( array_filter( self::without_text( $attachment, $edition, $stored ), static fn ( string $text ): bool => ! self::exceeds( $text ) ) );
	}

	/**
	 * The fields without a text of the edition's own that no run fills,
	 * because their text in the main language is longer than an image text
	 * can be, in the order of `MediaTexts::FIELDS`.
	 *
	 * @param WP_Post         $attachment Attachment.
	 * @param string          $edition    Edition ID.
	 * @param MediaTexts|null $stored     Its stored texts, null to read them.
	 * @return list<string>
	 */
	public static function too_long( WP_Post $attachment, string $edition, ?MediaTexts $stored = null ): array {
		return array_keys( array_filter( self::without_text( $attachment, $edition, $stored ), static fn ( string $text ): bool => self::exceeds( $text ) ) );
	}

	/**
	 * The main language's texts of the fields without a text of the
	 * edition's own.
	 *
	 * @param WP_Post         $attachment Attachment.
	 * @param string          $edition    Edition ID.
	 * @param MediaTexts|null $stored     Its stored texts, null to read them.
	 * @return array<string,string>
	 */
	private static function without_text( WP_Post $attachment, string $edition, ?MediaTexts $stored ): array {
		// The main language's texts are the attachment's own, which runs never write.
		if ( ( new EditionRegistry() )->document()->is_main( $edition ) ) {
			return array();
		}

		$stored ??= MediaTextsService::stored( (int) $attachment->ID );

		return array_filter( self::main_texts( $attachment ), static fn ( string $field ): bool => null === $stored->text( $edition, $field ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * Whether a text is longer than an image text can be.
	 *
	 * @param string $text Text.
	 * @return bool
	 */
	private static function exceeds( string $text ): bool {
		return mb_strlen( $text ) > MediaTexts::MAX_LENGTH;
	}

	/**
	 * The fields' texts in the main language as segmented content, by field.
	 * A field whose text yields no part is left out.
	 *
	 * @param WP_Post $attachment Attachment.
	 * @param array   $fields     Fields.
	 * @phpstan-param list<string> $fields
	 * @return array<string,SegmentedContent>
	 */
	public function fields( WP_Post $attachment, array $fields ): array {
		$main     = self::main_texts( $attachment );
		$segments = array();

		foreach ( MediaTexts::FIELDS as $field ) {
			if ( ! in_array( $field, $fields, true ) || ! isset( $main[ $field ] ) ) {
				continue;
			}

			$this->segmenter ??= new PostSegmenter();

			$content = match ( $field ) {
				MediaTexts::ALT, MediaTexts::TITLE => PostSegmenter::plain_field( $main[ $field ], $field, MediaTexts::ALT === $field ? Segment::KIND_IMAGE_TEXT : Segment::KIND_TITLE, MediaTexts::MAX_LENGTH ),
				MediaTexts::CAPTION => $this->segmenter->inline_field( $main[ $field ], $field, Segment::KIND_CAPTION ),
				default => $this->segmenter->inline_field( $main[ $field ], $field, Segment::KIND_PARAGRAPH ),
			};

			if ( array() !== $content->segments() ) {
				$segments[ $field ] = $content;
			}
		}

		return $segments;
	}

	/**
	 * Every part of some fields, in field order.
	 *
	 * @param WP_Post $attachment Attachment.
	 * @param array   $fields     Fields.
	 * @phpstan-param list<string> $fields
	 * @return list<Segment>
	 */
	public function segments( WP_Post $attachment, array $fields ): array {
		$segments = array();

		foreach ( $this->fields( $attachment, $fields ) as $content ) {
			$segments = array_merge( $segments, $content->segments() );
		}

		return $segments;
	}

	/**
	 * The batch of some parts of an image for an edition, with the context
	 * every source gets. The object is `{ kind: "media", id, type:
	 * "attachment", url, title }`: WordPress AI's prompt reads the title,
	 * and UnSpar echoes the fields its contract names.
	 *
	 * @param WP_Post $attachment Attachment.
	 * @param string  $edition    Edition ID.
	 * @param array   $segments   Parts to send.
	 * @phpstan-param list<Segment> $segments
	 * @return TranslationBatch
	 */
	public function batch( WP_Post $attachment, string $edition, array $segments ): TranslationBatch {
		$main     = $this->registry->main();
		$target   = $this->registry->get( $edition );
		$settings = $this->settings->get();
		$items    = array();

		foreach ( $segments as $segment ) {
			$item                         = $segment->to_array();
			$item['context']['before']    = null;
			$item['context']['after']     = null;
			$item['existing_translation'] = null;
			$item['target_hash']          = null;
			$item['locked']               = false;
			$item['status']               = null;
			$items[]                      = $item;
		}

		$url      = wp_get_attachment_url( (int) $attachment->ID );
		$document = array(
			'format'          => SegmentBatch::FORMAT,
			'batch_id'        => Ulid::generate()->to_string(),
			'source_language' => $main->language,
			'target_language' => $target->language,
			'source_edition'  => $main->id,
			'target_edition'  => $target->id,
			'content_format'  => 'html',
			'object'          => array(
				'kind'  => 'media',
				'id'    => (int) $attachment->ID,
				'type'  => 'attachment',
				'url'   => is_string( $url ) ? $url : '',
				'title' => (string) $attachment->post_title,
			),
			'segments'        => $items,
			'glossary'        => SegmentBatch::glossary( $settings, $main->id, $target->id, $main->id ),
			'notes'           => TranslationNotes::of_note( $settings->translation_note( $target->id ), $target ),
		);

		return TranslationBatch::of( $document, $segments );
	}

	/**
	 * The new texts of the fields from the received texts of their parts.
	 * A field misses when one of its parts has no text yet; a field whose
	 * text does not fit its parts (markers lost) fails with the code of the
	 * marker check.
	 *
	 * @param WP_Post              $attachment Attachment.
	 * @param array                $fields     Fields.
	 * @phpstan-param list<string> $fields
	 * @param array<string,string> $received   Texts by part key.
	 * @return array{texts:array<string,string>,missing:list<string>,failed:list<array{field:string,code:string,message:string}>}
	 */
	public function texts( WP_Post $attachment, array $fields, array $received ): array {
		$result = array(
			'texts'   => array(),
			'missing' => array(),
			'failed'  => array(),
		);

		foreach ( $this->fields( $attachment, $fields ) as $field => $content ) {
			$texts = array();

			foreach ( $content->segments() as $segment ) {
				if ( ! isset( $received[ $segment->key ] ) ) {
					$result['missing'][] = $field;
					continue 2;
				}

				$texts[ $segment->key ] = $received[ $segment->key ];
			}

			try {
				$result['texts'][ $field ] = $content->rebuild( $texts );
			} catch ( ServiceError $error ) {
				$result['failed'][] = array(
					'field'   => $field,
					'code'    => $error->error_code,
					'message' => $error->getMessage(),
				);
			}
		}//end foreach

		return $result;
	}

	/**
	 * The state of an image's texts in the main language for an estimate's
	 * binding: what changed since the run was planned changes it.
	 *
	 * @param WP_Post $attachment Attachment.
	 * @param array   $fields     Fields an item fills.
	 * @phpstan-param list<string> $fields
	 * @return string
	 */
	public static function fingerprint( WP_Post $attachment, array $fields ): string {
		$main = self::main_texts( $attachment );
		$data = array();

		foreach ( $fields as $field ) {
			$data[ $field ] = $main[ $field ] ?? '';
		}

		return 'sha256:' . hash( 'sha256', (string) wp_json_encode( $data ) );
	}
}
