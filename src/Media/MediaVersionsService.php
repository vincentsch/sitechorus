<?php
/**
 * Reading and changing the image versions of a media file.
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
 * The image versions of one image, as the image's Languages box, the API
 * and WP-CLI show and change them: another image from the media library
 * that a language's front-end pages show wherever the image appears, with
 * the image's own texts in that language (`MediaVersionHooks`). Use it for
 * images with words in them, such as a logo, a featured image with a
 * headline or an infographic; for other images, their texts are enough.
 *
 * Changing a version needs the right to translate and `edit_post` on the
 * image, as its texts do, and the version must be an image the person may
 * read. The record (`MediaVersions`) follows deleted images, versions and
 * languages, and an image whose file changes.
 *
 * @phpstan-type VersionView array{edition:string,image:array{id:int,title:string,url:string,edit_url:string}}
 * @phpstan-type VersionOfView array{edition:string,image:array{id:int,title:string}}
 * @phpstan-type Versions array{id:int,title:string,versions:list<VersionView>,version_of:list<VersionOfView>,sentence:string}
 */
final class MediaVersionsService {

	public const SET = 'set_media_version';

	public const REMOVE = 'remove_media_version';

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
	 * Keep the record in step: a deleted image or version leaves it, and an
	 * image whose attached file changes keeps its new file. The file is
	 * followed through the meta hooks of `_wp_attached_file`, not through
	 * the `update_attached_file` filter, where a callback that returns
	 * nothing would make WordPress delete the file's meta.
	 */
	public static function register_hooks(): void {
		add_action( 'delete_attachment', array( self::class, 'attachment_deleted' ), 10, 1 );
		add_action( 'added_post_meta', array( self::class, 'file_changed' ), 10, 4 );
		add_action( 'updated_post_meta', array( self::class, 'file_changed' ), 10, 4 );
	}

	/**
	 * The image versions of an image and the images it is a version of, in
	 * every language the actor may see.
	 *
	 * @param Actor $actor Actor.
	 * @param int   $id    Attachment ID.
	 * @return array<string,mixed>
	 * @phpstan-return Versions
	 * @throws ServiceError When the file does not exist or the actor may not read it.
	 */
	public function get( Actor $actor, int $id ): array {
		$this->policy->require_read_content( $actor );

		$post = $this->attachment( $id );

		$this->policy->require_read( $actor, self::content_object( $post ) );

		return $this->view( $actor, $post, MediaVersions::current() );
	}

	/**
	 * Set the image a language's pages show instead of an image.
	 *
	 * @param Actor  $actor   Actor.
	 * @param int    $id      Attachment ID of the image.
	 * @param string $edition Edition ID, not the main one.
	 * @param mixed  $image   Attachment ID of the version.
	 * @param bool   $dry_run Only report.
	 * @return array<string,mixed> `{ action, dry_run, changed, versions, summary }`.
	 * @throws ServiceError When the image, the version or the language does not exist, a rule is broken, the record is full, or the actor may not.
	 */
	public function set( Actor $actor, int $id, string $edition, mixed $image, bool $dry_run = false ): array {
		$post = $this->attachment( $id );

		$this->policy->require_update_media_texts( $actor, $id );

		$target = $this->target( $actor, $edition, $id );

		if ( ! is_int( $image ) && ! ( is_string( $image ) && 1 === preg_match( '/^[1-9][0-9]*$/', $image ) ) ) {
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_parameter',
				__( 'Send the attachment ID of an image from the media library as "image".', 'sitechorus' ),
				array( 'params' => array( 'image' => __( 'The attachment ID of an image.', 'sitechorus' ) ) )
			);
			throw $refusal;
		}

		$version_id = (int) $image;
		$version    = $version_id > 0 ? get_post( $version_id ) : null;

		if ( ! wp_attachment_is_image( $post ) ) {
			$refusal = self::refusal( MediaVersions::NOT_IMAGE, $post, null, $target );
			throw $refusal;
		}

		if ( ! $version instanceof WP_Post || 'attachment' !== $version->post_type || ! wp_attachment_is_image( $version ) ) {
			$refusal = self::refusal( MediaVersions::NOT_IMAGE, $post, $version_id, $target );
			throw $refusal;
		}

		if ( $version->ID === $post->ID || self::file_of( $version->ID ) === self::file_of( $post->ID ) ) {
			$refusal = self::refusal( MediaVersions::SAME_IMAGE, $post, $version->ID, $target );
			throw $refusal;
		}

		if ( ! $this->policy->can_read( $actor, self::content_object( $version ) ) ) {
			$refusal = ServiceError::forbidden(
				'sitechorus_forbidden_objects',
				/* translators: %d: Attachment ID. */
				sprintf( __( 'You do not have permission to see the image with the ID %d, so it cannot be shown instead.', 'sitechorus' ), $version->ID ),
				array( 'objects' => array( ObjectRef::post( $version->ID )->to_array() ) )
			);
			throw $refusal;
		}

		$before  = MediaVersions::current();
		$problem = $before->problem( $post->ID, $target->id, $version->ID );

		if ( null !== $problem ) {
			$refusal = self::refusal( $problem['reason'], $post, $version->ID, $target, $problem );
			throw $refusal;
		}

		$after   = $before->with_version( $post->ID, $target->id, $version->ID, self::file_of( $post->ID ) );
		$changed = $before->version_of( $post->ID, $target->id ) !== $version->ID;

		if ( $changed && ! $after->fits() ) {
			$refusal = ServiceError::refused(
				'sitechorus_media_versions_full',
				/* translators: %d: Most kilobytes. */
				sprintf( __( 'The image versions of all languages together would be larger than %d KB. Remove versions that are no longer needed first.', 'sitechorus' ), (int) ( MediaVersions::MAX_BYTES / 1024 ) ),
				array( 'max_bytes' => MediaVersions::MAX_BYTES )
			);
			throw $refusal;
		}

		if ( $changed && ! $dry_run ) {
			self::save( $after );

			$this->activity->record(
				$actor,
				'media_version_changed',
				/* translators: 1: Language name, such as "English", 2: Image title. */
				sprintf( __( 'Set the %1$s version of the image "%2$s".', 'sitechorus' ), $target->name, $post->post_title ),
				ObjectRef::post( $post->ID ),
				$target->id,
				'',
				array( 'version' => $version->ID )
			);
		}

		if ( ! $changed ) {
			/* translators: 1: Title of the version, 2: Language name, such as "English", 3: Image title. */
			$summary = sprintf( __( '"%1$s" is already the %2$s version of the image "%3$s". Nothing changed.', 'sitechorus' ), $version->post_title, $target->name, $post->post_title );
		} elseif ( $dry_run ) {
			/* translators: 1: Title of the version, 2: Language name, such as "English", 3: Image title. */
			$summary = sprintf( __( 'Set "%1$s" as the %2$s version of the image "%3$s". %2$s pages then show it wherever "%3$s" appears, with the texts of "%3$s".', 'sitechorus' ), $version->post_title, $target->name, $post->post_title );
		} else {
			/* translators: 1: Title of the version, 2: Language name, such as "English", 3: Image title. */
			$summary = sprintf( __( 'Set "%1$s" as the %2$s version of the image "%3$s". %2$s pages now show it wherever "%3$s" appears, with the texts of "%3$s".', 'sitechorus' ), $version->post_title, $target->name, $post->post_title );
		}

		return array(
			'action'   => self::SET,
			'dry_run'  => $dry_run,
			'changed'  => $changed,
			'versions' => $this->view( $actor, $post, $changed ? $after : $before ),
			'summary'  => array( $summary ),
		);
	}

	/**
	 * Remove an image's version in a language, so that language's pages
	 * show the image itself again.
	 *
	 * @param Actor  $actor   Actor.
	 * @param int    $id      Attachment ID of the image.
	 * @param string $edition Edition ID, not the main one.
	 * @param bool   $dry_run Only report.
	 * @return array<string,mixed> `{ action, dry_run, changed, versions, summary }`.
	 * @throws ServiceError When the image or the language does not exist, or the actor may not.
	 */
	public function remove( Actor $actor, int $id, string $edition, bool $dry_run = false ): array {
		$post = $this->attachment( $id );

		$this->policy->require_update_media_texts( $actor, $id );

		$target  = $this->target( $actor, $edition, $id );
		$before  = MediaVersions::current();
		$version = $before->version_of( $post->ID, $target->id );
		$after   = $before->without_version( $post->ID, $target->id );

		if ( null !== $version && ! $dry_run ) {
			self::save( $after );

			$this->activity->record(
				$actor,
				'media_version_changed',
				/* translators: 1: Language name, such as "English", 2: Image title. */
				sprintf( __( 'Removed the %1$s version of the image "%2$s".', 'sitechorus' ), $target->name, $post->post_title ),
				ObjectRef::post( $post->ID ),
				$target->id,
				'',
				array( 'version' => null )
			);
		}

		if ( null === $version ) {
			/* translators: 1: Image title, 2: Language name, such as "English". */
			$summary = sprintf( __( 'The image "%1$s" has no %2$s version, so %2$s pages show it already. Nothing to remove.', 'sitechorus' ), $post->post_title, $target->name );
		} elseif ( $dry_run ) {
			/* translators: 1: Language name, such as "English", 2: Image title. */
			$summary = sprintf( __( 'Remove the %1$s version of the image "%2$s". %1$s pages then show "%2$s" again.', 'sitechorus' ), $target->name, $post->post_title );
		} else {
			/* translators: 1: Language name, such as "English", 2: Image title. */
			$summary = sprintf( __( 'Removed the %1$s version of the image "%2$s". %1$s pages now show "%2$s" again.', 'sitechorus' ), $target->name, $post->post_title );
		}

		return array(
			'action'   => self::REMOVE,
			'dry_run'  => $dry_run,
			'changed'  => null !== $version,
			'versions' => $this->view( $actor, $post, null === $version ? $before : $after ),
			'summary'  => array( $summary ),
		);
	}

	/**
	 * Forget a deleted language's versions.
	 *
	 * @param string $edition Edition ID.
	 */
	public static function forget_edition( string $edition ): void {
		$before = MediaVersions::current();

		if ( $before->has_edition( $edition ) ) {
			self::save( $before->without_edition( $edition ) );
		}
	}

	/**
	 * An attachment is deleted: it leaves the record, as an image and as a version.
	 *
	 * @param mixed $id Attachment ID.
	 */
	public static function attachment_deleted( mixed $id ): void {
		if ( ! is_numeric( $id ) ) {
			return;
		}

		$before = MediaVersions::current();

		if ( $before->is_empty() ) {
			return;
		}

		$after = $before->without_attachment( (int) $id );

		if ( $after->to_option() !== $before->to_option() ) {
			self::save( $after );
		}
	}

	/**
	 * An image's attached file was added or changed: its entry in `files`
	 * follows, so addresses of its new file are found.
	 *
	 * @param mixed $meta_id   Meta ID.
	 * @param mixed $object_id Post ID.
	 * @param mixed $meta_key  Meta key.
	 * @param mixed $value     New value.
	 */
	public static function file_changed( mixed $meta_id, mixed $object_id, mixed $meta_key, mixed $value ): void {
		unset( $meta_id );

		if ( '_wp_attached_file' !== $meta_key || ! is_numeric( $object_id ) || ! is_string( $value ) ) {
			return;
		}

		$before = MediaVersions::current();

		if ( null === $before->file( (int) $object_id ) || $before->file( (int) $object_id ) === $value ) {
			return;
		}

		self::save( $before->with_file( (int) $object_id, $value ) );
	}

	/**
	 * Store the record, or remove the option when no version is left.
	 *
	 * @param MediaVersions $versions Record.
	 */
	private static function save( MediaVersions $versions ): void {
		if ( $versions->is_empty() ) {
			delete_option( MediaVersions::OPTION );
		} else {
			update_option( MediaVersions::OPTION, $versions->to_option(), true );
		}

		MediaVersions::forget();
	}

	/**
	 * An image's versions and what it is the version of, in the languages
	 * the actor may see, in display order, with a sentence.
	 *
	 * @param Actor         $actor    Actor.
	 * @param WP_Post       $post     The image.
	 * @param MediaVersions $versions Record.
	 * @return array<string,mixed>
	 * @phpstan-return Versions
	 */
	private function view( Actor $actor, WP_Post $post, MediaVersions $versions ): array {
		$document  = $this->registry->document();
		$hidden    = $this->policy->can_see_hidden_editions( $actor );
		$own       = $versions->versions( $post->ID );
		$of        = $versions->originals( $post->ID );
		$shown     = array();
		$shown_of  = array();
		$sentences = array();
		$others    = 0;

		foreach ( $document->all() as $edition ) {
			if ( $document->is_main( $edition->id ) || ( ! $edition->is_live() && ! $hidden ) ) {
				continue;
			}

			$version = isset( $own[ $edition->id ] ) ? get_post( $own[ $edition->id ] ) : null;
			$image   = isset( $of[ $edition->id ] ) ? get_post( $of[ $edition->id ] ) : null;

			if ( $version instanceof WP_Post ) {
				$shown[] = array(
					'edition' => $edition->id,
					'image'   => array(
						'id'       => (int) $version->ID,
						'title'    => $version->post_title,
						'url'      => (string) wp_get_attachment_url( $version->ID ),
						'edit_url' => admin_url( 'post.php?post=' . $version->ID . '&action=edit' ),
					),
				);
				/* translators: 1: Language name, such as "English", 2: Title of the version. */
				$sentences[] = sprintf( __( '%1$s pages show "%2$s" instead of this image.', 'sitechorus' ), $edition->name, $version->post_title );
			} elseif ( $image instanceof WP_Post ) {
				$shown_of[] = array(
					'edition' => $edition->id,
					'image'   => array(
						'id'    => (int) $image->ID,
						'title' => $image->post_title,
					),
				);
				/* translators: 1: Language name, such as "English", 2: Title of the image this one stands in for. */
				$sentences[] = sprintf( __( '%1$s pages show this image instead of "%2$s".', 'sitechorus' ), $edition->name, $image->post_title );
			} else {
				++$others;
			}//end if
		}//end foreach

		if ( array() === $sentences ) {
			$sentence = __( 'Pages in every language show this image.', 'sitechorus' );
		} else {
			if ( array() !== $shown && $others > 0 ) {
				$sentences[] = __( 'Pages in the other languages show this image.', 'sitechorus' );
			}

			$sentence = implode( ' ', $sentences );
		}

		return array(
			'id'         => (int) $post->ID,
			'title'      => $post->post_title,
			'versions'   => $shown,
			'version_of' => $shown_of,
			'sentence'   => $sentence,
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
	 * The language a version is for: one the actor may see, not the main one.
	 *
	 * @param Actor  $actor Actor.
	 * @param string $id    Edition ID.
	 * @param int    $image Attachment ID, for the refusal's details.
	 * @return Edition
	 * @throws ServiceError When there is no such language, it is hidden from the actor, or it is the main one.
	 */
	private function target( Actor $actor, string $id, int $image ): Edition {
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

		if ( $document->is_main( $edition->id ) ) {
			$refusal = ServiceError::refused(
				'sitechorus_main_edition_media_versions',
				/* translators: %s: Language name, such as "German". */
				sprintf( __( '%s is the main language, so its pages always show the image itself. Give the version to another language.', 'sitechorus' ), $edition->name ),
				array(
					'id'       => $image,
					'edition'  => $edition->id,
					'edit_url' => admin_url( 'post.php?post=' . $image . '&action=edit' ),
				)
			);
			throw $refusal;
		}

		return $edition;
	}

	/**
	 * The refusal of a version that breaks a rule, with `details.reason`:
	 * 400 for `not_image` and `same_image`, 409 for `chained` and `taken`
	 * (which names the image the version belongs to).
	 *
	 * @param string                   $reason  Reason.
	 * @param WP_Post                  $post    The image.
	 * @param int|null                 $version The version's ID, when the image itself is fine.
	 * @param Edition                  $target  Language.
	 * @param array<string,string|int> $problem The rule's details: `image`, and `edition` for a chain.
	 * @return ServiceError
	 */
	private static function refusal( string $reason, WP_Post $post, ?int $version, Edition $target, array $problem = array() ): ServiceError {
		$details = array(
			'reason'  => $reason,
			'id'      => (int) $post->ID,
			'edition' => $target->id,
			'version' => $version,
		);

		if ( MediaVersions::NOT_IMAGE === $reason ) {
			$message = null === $version
				/* translators: %s: Media file title. */
				? sprintf( __( '"%s" is not an image. Only images can have a version for a language.', 'sitechorus' ), $post->post_title )
				/* translators: %d: Attachment ID. */
				: sprintf( __( 'The media library has no image with the ID %d. Choose an image as the version.', 'sitechorus' ), $version );

			return ServiceError::invalid( 'sitechorus_invalid_media_version', $message, $details );
		}

		if ( MediaVersions::SAME_IMAGE === $reason ) {
			/* translators: %s: Image title. */
			return ServiceError::invalid( 'sitechorus_invalid_media_version', sprintf( __( 'The version must be another image than "%s" itself.', 'sitechorus' ), $post->post_title ), $details );
		}

		if ( MediaVersions::TAKEN === $reason ) {
			$owner            = get_post( (int) ( $problem['image'] ?? 0 ) );
			$details['image'] = (int) ( $problem['image'] ?? 0 );

			return ServiceError::refused(
				'sitechorus_invalid_media_version',
				/* translators: 1: Language name, such as "English", 2: Title of the image it stands in for. */
				sprintf( __( 'This image is already the %1$s version of "%2$s". An image can stand in for one image in each language; choose another one.', 'sitechorus' ), $target->name, $owner instanceof WP_Post ? $owner->post_title : (string) ( $problem['image'] ?? '' ) ),
				$details
			);
		}

		if ( isset( $problem['image'] ) ) {
			$owner            = get_post( (int) $problem['image'] );
			$details['image'] = (int) $problem['image'];

			return ServiceError::refused(
				'sitechorus_invalid_media_version',
				/* translators: %s: Title of the image this one stands in for. */
				sprintf( __( 'This image is itself a version of "%1$s", so it cannot have versions of its own. Give "%1$s" the version instead.', 'sitechorus' ), $owner instanceof WP_Post ? $owner->post_title : (string) $problem['image'] ),
				$details
			);
		}

		return ServiceError::refused(
			'sitechorus_invalid_media_version',
			__( 'The image you chose has versions of its own, so it cannot be another image\'s version. Choose an image without versions.', 'sitechorus' ),
			$details
		);
	}

	/**
	 * An attachment's attached file.
	 *
	 * @param int $id Attachment ID.
	 * @return string
	 */
	private static function file_of( int $id ): string {
		$file = get_post_meta( $id, '_wp_attached_file', true );

		return is_string( $file ) ? $file : '';
	}

	/**
	 * An attachment for the read rule: published means its parent is, or it is not attached.
	 *
	 * @param WP_Post $post Attachment.
	 * @return ContentObject
	 */
	private static function content_object( WP_Post $post ): ContentObject {
		return new ContentObject( ObjectRef::post( $post->ID ), $post->post_type, $post->post_title, (string) get_post_status( $post ), $post->post_date );
	}
}
