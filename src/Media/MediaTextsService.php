<?php
/**
 * Reading and changing the texts of media files per language.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Media;

use SiteChorus\Content\ContentObject;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ServiceError;
use WP_Post;

/**
 * The texts of one attachment in every edition, as the API and WP-CLI show
 * and change them. The main edition's texts are WordPress's own fields (alt
 * text meta, caption, title, description) and are changed in WordPress's
 * media library; the other editions' texts live in `MediaTexts::META`.
 *
 * Texts are cleaned as WordPress cleans these fields: the alt text and the
 * title are plain text (`sanitize_text_field()`, as the REST API does for
 * the alt text); the caption and the description keep the HTML allowed in
 * posts (`wp_kses_post()`), unless the person may post unfiltered HTML.
 *
 * @phpstan-type Texts array{alt:string|null,caption:string|null,title:string|null,description:string|null}
 * @phpstan-type Media array{id:int,main:array{edition:string,alt:string,caption:string,title:string,description:string},editions:array<string,array<string,mixed>>}
 */
final class MediaTextsService {

	public const ACTION = 'update_media_texts';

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
	 * Create the service.
	 *
	 * @param EditionRegistry|null $registry Edition registry.
	 * @param Policy|null          $policy   Permission policy.
	 * @param ActivityLog|null     $activity Activity log.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?Policy $policy = null, ?ActivityLog $activity = null ) {
		$this->registry = $registry ?? new EditionRegistry();
		$this->policy   = $policy ?? new Policy();
		$this->activity = $activity ?? new ActivityLog();
	}

	/**
	 * The texts of a media file in every edition the actor may see.
	 *
	 * @param Actor $actor Actor.
	 * @param int   $id    Attachment ID.
	 * @return array<string,mixed>
	 * @phpstan-return Media
	 * @throws ServiceError When the file does not exist or the actor may not read it.
	 */
	public function get( Actor $actor, int $id ): array {
		$this->policy->require_read_content( $actor );

		$post = $this->attachment( $id );

		$this->policy->require_read(
			$actor,
			new ContentObject( ObjectRef::post( $id ), $post->post_type, $post->post_title, (string) get_post_status( $post ), $post->post_date )
		);

		return $this->view( $actor, $post, self::stored( $id ) );
	}

	/**
	 * Change the texts of a media file in an edition other than the main
	 * one. A text sets the field, null or an empty text removes it (the main
	 * edition's text shows instead), and fields not named stay as they are.
	 *
	 * @param Actor               $actor   Actor.
	 * @param int                 $id      Attachment ID.
	 * @param string              $edition Edition ID.
	 * @param array<string,mixed> $changes Texts by field: `alt`, `caption`, `title`, `description`.
	 * @param bool                $dry_run Only report.
	 * @return array<string,mixed> `{ action, dry_run, changed, media }`, with `summary` for a dry run.
	 * @throws ServiceError When the file or edition does not exist, the edition is the main one, a text is not valid, or the actor may not edit the file.
	 */
	public function update( Actor $actor, int $id, string $edition, array $changes, bool $dry_run = false ): array {
		$post = $this->attachment( $id );

		$this->policy->require_update_media_texts( $actor, $id );

		$target = $this->edition( $actor, $edition );

		if ( $this->registry->document()->is_main( $target->id ) ) {
			$refusal = ServiceError::refused(
				'sitechorus_main_edition_media_texts',
				/* translators: %s: Language name, such as "English". */
				sprintf( __( 'The %s texts of a media file are its own alt text, caption, title and description. Change them in the WordPress media library.', 'sitechorus' ), $target->name ),
				array(
					'id'       => $id,
					'edition'  => $target->id,
					'edit_url' => admin_url( 'post.php?post=' . $id . '&action=edit' ),
				)
			);
			throw $refusal;
		}

		$texts  = $this->clean( $actor, $changes );
		$before = self::stored( $id );
		$after  = $before->with( $target->id, $texts );
		$fields = $after->changed_fields( $before, $target->id );

		if ( ! $dry_run && array() !== $fields ) {
			self::store( $id, $after );

			$this->activity->record(
				$actor,
				'media_texts_updated',
				/* translators: 1: Media file title, 2: Language name, such as "German". */
				sprintf( __( 'Changed the texts of the media file "%1$s" in %2$s.', 'sitechorus' ), $post->post_title, $target->name ),
				ObjectRef::post( $id ),
				$target->id,
				'',
				array( 'fields' => $fields )
			);
		}

		$report = array(
			'action'  => self::ACTION,
			'dry_run' => $dry_run,
			'changed' => array() !== $fields,
			'media'   => $this->view( $actor, $post, $after ),
		);

		if ( $dry_run ) {
			$report['summary'] = array() === $fields
				? array( __( 'Nothing would change.', 'sitechorus' ) )
				: array(
					/* translators: 1: Changed texts, such as "alt text and caption", 2: Media file title, 3: Language name. */
					sprintf( __( 'Change the %1$s of the media file "%2$s" in %3$s.', 'sitechorus' ), wp_sprintf_l( '%l', array_map( array( self::class, 'label' ), $fields ) ), $post->post_title, $target->name ),
				);
		}

		return $report;
	}

	/**
	 * Write the texts a run translated for an image in an edition: only
	 * fields that are still empty there, read again right before the write,
	 * so a text a person, an import or another run stored in the meantime
	 * is kept. Texts are cleaned as `update()` cleans a person's, by the
	 * rights of the person the run is for; a text longer than 1,000
	 * characters fails its field with `sitechorus_text_too_long`. Writes no
	 * Activity line of its own: the run's line counts the item.
	 *
	 * @param Actor                $actor   Who the run is for.
	 * @param int                  $id      Attachment ID.
	 * @param string               $edition Edition ID, not the main one.
	 * @param array<string,string> $texts   Texts by field.
	 * @return array{written:list<string>,kept:list<string>,failed:list<array{field:string,code:string,message:string}>}
	 */
	public function apply_run( Actor $actor, int $id, string $edition, array $texts ): array {
		$result = array(
			'written' => array(),
			'kept'    => array(),
			'failed'  => array(),
		);

		// Read again now: the meta cache may hold what an earlier read of this request found.
		wp_cache_delete( $id, 'post_meta' );

		$stored  = self::stored( $id );
		$changes = array();

		foreach ( MediaTexts::FIELDS as $field ) {
			if ( ! isset( $texts[ $field ] ) ) {
				continue;
			}

			if ( null !== $stored->text( $edition, $field ) ) {
				$result['kept'][] = $field;
				continue;
			}

			if ( mb_strlen( $texts[ $field ] ) > MediaTexts::MAX_LENGTH ) {
				$result['failed'][] = array(
					'field'   => $field,
					'code'    => 'sitechorus_text_too_long',
					/* translators: 1: Text name, such as "alt text", 2: Maximum number of characters. */
					'message' => sprintf( __( 'The %1$s is longer than %2$d characters.', 'sitechorus' ), self::label( $field ), MediaTexts::MAX_LENGTH ),
				);
				continue;
			}

			$text = $this->sanitize( $actor, $field, $texts[ $field ] );

			if ( '' !== trim( $text ) ) {
				$changes[ $field ]   = $text;
				$result['written'][] = $field;
			}
		}//end foreach

		if ( array() !== $changes ) {
			self::store( $id, $stored->with( $edition, $changes ) );
		}

		return $result;
	}

	/**
	 * The texts stored for an attachment, from its meta cache.
	 *
	 * @param int $id Attachment ID.
	 * @return MediaTexts
	 */
	public static function stored( int $id ): MediaTexts {
		return MediaTexts::from_meta( get_post_meta( $id, MediaTexts::META, true ) );
	}

	/**
	 * A language is deleted: its texts leave every image, and an image left
	 * without texts loses the meta. Finds the images by the language's key in
	 * the stored meta, in pages of IDs, and writes as `update()` does, so
	 * caches stay right. Checks no rights per image and writes no Activity
	 * line: the delete checked the rights and writes its own line.
	 *
	 * @param string $edition Edition ID.
	 * @return int Number of images whose texts in the language were deleted.
	 */
	public static function forget_edition( string $edition ): int {
		global $wpdb;

		$like    = self::key_pattern( $edition );
		$page    = 500;
		$after   = 0;
		$removed = 0;
		$more    = true;

		while ( $more ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cleanup of a deleted language, in pages of IDs.
			$ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT post_id FROM %i WHERE meta_key = %s AND meta_value LIKE %s AND post_id > %d ORDER BY post_id LIMIT %d', $wpdb->postmeta, MediaTexts::META, $like, $after, $page ) ) );

			if ( array() === $ids ) {
				break;
			}

			update_meta_cache( 'post', $ids );

			foreach ( $ids as $id ) {
				$texts = self::stored( $id );

				if ( array() !== $texts->of( $edition ) ) {
					self::store( $id, $texts->with( $edition, array_fill_keys( MediaTexts::FIELDS, null ) ) );
					++$removed;
				}
			}

			$after = max( $ids );
			$more  = count( $ids ) === $page;
		}//end while

		return $removed;
	}

	/**
	 * How many images have texts in a language, with one query.
	 *
	 * @param string $edition Edition ID.
	 * @return int
	 */
	public static function images_with_texts_in( string $edition ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Prepared by images_with_texts_query(); counted once, before a language is deleted. The cast lets Plugin Check's scan see that, it cannot follow it.
		return (int) $wpdb->get_var( (string) self::images_with_texts_query( $edition ) );
	}

	/**
	 * The prepared query that counts the images with texts in a language,
	 * so `EditionService::deleted_with()` can count them together with the
	 * language's other leftovers in one query.
	 *
	 * @param string $edition Edition ID.
	 * @return string SQL that answers one number.
	 */
	public static function images_with_texts_query( string $edition ): string {
		global $wpdb;

		return (string) $wpdb->prepare( 'SELECT COUNT(DISTINCT post_id) FROM %i WHERE meta_key = %s AND meta_value LIKE %s', $wpdb->postmeta, MediaTexts::META, self::key_pattern( $edition ) );
	}

	/**
	 * A text's name for people.
	 *
	 * @param string $field Field.
	 * @return string
	 */
	public static function label( string $field ): string {
		return match ( $field ) {
			MediaTexts::ALT => __( 'alt text', 'sitechorus' ),
			MediaTexts::CAPTION => __( 'caption', 'sitechorus' ),
			MediaTexts::TITLE => __( 'title', 'sitechorus' ),
			default => __( 'description', 'sitechorus' ),
		};
	}

	/**
	 * The texts in every edition the actor may see.
	 *
	 * @param Actor      $actor Actor.
	 * @param WP_Post    $post  Attachment.
	 * @param MediaTexts $texts Texts of the other editions.
	 * @return array<string,mixed>
	 * @phpstan-return Media
	 */
	private function view( Actor $actor, WP_Post $post, MediaTexts $texts ): array {
		$document = $this->registry->document();
		$hidden   = $this->policy->can_see_hidden_editions( $actor );
		$editions = array();

		foreach ( $document->all() as $edition ) {
			if ( $document->is_main( $edition->id ) || ( ! $edition->is_live() && ! $hidden ) ) {
				continue;
			}

			$entry = array();
			foreach ( MediaTexts::FIELDS as $field ) {
				$entry[ $field ] = $texts->text( $edition->id, $field );
			}

			$entry['from_main']       = array_keys( array_filter( $entry, 'is_null' ) );
			$editions[ $edition->id ] = $entry;
		}

		$alt = get_post_meta( $post->ID, '_wp_attachment_image_alt', true );

		return array(
			'id'       => (int) $post->ID,
			'main'     => array(
				'edition'     => $document->main()->id,
				'alt'         => is_string( $alt ) ? $alt : '',
				'caption'     => $post->post_excerpt,
				'title'       => $post->post_title,
				'description' => $post->post_content,
			),
			'editions' => $editions,
		);
	}

	/**
	 * The attachment with the ID.
	 *
	 * @param int $id Attachment ID.
	 * @return WP_Post
	 * @throws ServiceError When there is no attachment with the ID.
	 */
	private function attachment( int $id ): WP_Post {
		$post = $id > 0 ? get_post( $id ) : null;

		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type ) {
			$refusal = ServiceError::not_found(
				'sitechorus_object_not_found',
				/* translators: %d: Attachment ID. */
				sprintf( __( 'There is no media file with the ID %d.', 'sitechorus' ), $id ),
				ObjectRef::post( max( 1, $id ) )->to_array() + array(
					'next_step' => array( 'text' => __( 'Use the ID of a file in the WordPress media library.', 'sitechorus' ) ),
				)
			);
			throw $refusal;
		}

		return $post;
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

	/**
	 * Check and clean the texts of a request.
	 *
	 * @param Actor               $actor   Actor.
	 * @param array<string,mixed> $changes Texts by field.
	 * @return array<string,string|null> Cleaned texts by field; null removes.
	 * @throws ServiceError Listing every problem in `details.errors`.
	 */
	private function clean( Actor $actor, array $changes ): array {
		$errors = array();
		$texts  = array();

		foreach ( $changes as $field => $text ) {
			$field = (string) $field;

			if ( ! in_array( $field, MediaTexts::FIELDS, true ) ) {
				$errors[] = array(
					'code'    => 'sitechorus_invalid_parameter',
					'field'   => $field,
					/* translators: %s: Field name the request sent. */
					'message' => sprintf( __( 'A media file has no text called "%s". Use alt, caption, title or description.', 'sitechorus' ), $field ),
				);
				continue;
			}

			if ( null === $text ) {
				$texts[ $field ] = null;
				continue;
			}

			if ( ! is_string( $text ) ) {
				$errors[] = array(
					'code'    => 'sitechorus_invalid_parameter',
					'field'   => $field,
					/* translators: %s: Field name, such as "alt". */
					'message' => sprintf( __( 'The %s must be a text. Send it without a value to use the main language\'s text again.', 'sitechorus' ), self::label( $field ) ),
				);
				continue;
			}

			if ( mb_strlen( $text ) > MediaTexts::MAX_LENGTH ) {
				$errors[] = array(
					'code'    => 'sitechorus_text_too_long',
					'field'   => $field,
					/* translators: 1: Text name, such as "alt text", 2: Maximum number of characters. */
					'message' => sprintf( __( 'The %1$s is longer than %2$d characters.', 'sitechorus' ), self::label( $field ), MediaTexts::MAX_LENGTH ),
				);
				continue;
			}

			$text            = $this->sanitize( $actor, $field, $text );
			$texts[ $field ] = '' === trim( $text ) ? null : $text;
		}//end foreach

		if ( array() !== $errors ) {
			$refusal = ServiceError::validation( $errors );
			throw $refusal;
		}

		return $texts;
	}

	/**
	 * Clean a text as WordPress cleans the field it stands in for.
	 *
	 * @param Actor  $actor Actor.
	 * @param string $field Field.
	 * @param string $text  Text.
	 * @return string
	 */
	public function sanitize( Actor $actor, string $field, string $text ): string {
		if ( MediaTexts::ALT === $field || MediaTexts::TITLE === $field ) {
			return sanitize_text_field( $text );
		}

		return $actor->can( 'unfiltered_html' ) ? $text : wp_kses_post( $text );
	}

	/**
	 * The `LIKE` pattern that finds a language's key in the stored meta. The
	 * meta is a serialized array keyed by language ID, so the key of French
	 * with its texts reads `s:2:"fr";a:`.
	 *
	 * @param string $edition Edition ID.
	 * @return string
	 */
	private static function key_pattern( string $edition ): string {
		global $wpdb;

		return '%' . $wpdb->esc_like( 's:' . strlen( $edition ) . ':"' . $edition . '";a:' ) . '%';
	}

	/**
	 * Store the texts, or remove the meta when no edition has one.
	 *
	 * @param int        $id    Attachment ID.
	 * @param MediaTexts $texts Texts.
	 */
	private static function store( int $id, MediaTexts $texts ): void {
		if ( $texts->is_empty() ) {
			delete_post_meta( $id, MediaTexts::META );
			return;
		}

		update_post_meta( $id, MediaTexts::META, wp_slash( $texts->to_meta() ) );
	}
}
