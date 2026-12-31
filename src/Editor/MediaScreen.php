<?php
/**
 * The texts of a media file per language, on its edit screen.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editor;

use SiteChorus\Admin\Ui;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Media\MediaTexts;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Media\MediaVersionsService;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Support\ServiceError;
use WP_Post;

/**
 * A "Languages" section on the attachment edit screen (`ux.md` 5.9): alt
 * text, caption, title and description for each language other than the
 * main one, with the main language's texts as placeholders. An empty field
 * shows the main language's text. For images, each language also gets
 * "Image for … pages": the image version that language's pages show
 * wherever this image appears, chosen from the media library (a number
 * field without JavaScript). It saves with the file's own "Update" through
 * `MediaTextsService` (`PUT /media/{id}/texts/{edition}`) and
 * `MediaVersionsService` (`PUT|DELETE /media/{id}/versions/{edition}`),
 * after checking its nonce and the capability.
 */
final class MediaScreen {

	/**
	 * Name of the fields' array.
	 */
	public const FIELD = 'sitechorus_media_texts';

	/**
	 * Name of the image versions' fields: the version's attachment ID per
	 * language, empty for the image itself.
	 */
	public const VERSIONS = 'sitechorus_media_versions';

	/**
	 * Nonce action and field.
	 */
	public const NONCE = 'sitechorus_media_texts_nonce';

	/**
	 * Handle of the script that opens the media library for a version.
	 */
	public const SCRIPT = 'sitechorus-media-versions';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'add_meta_boxes_attachment', array( self::class, 'add' ), 10, 1 );
		add_action( 'edit_attachment', array( self::class, 'save' ), 10, 1 );
	}

	/**
	 * Add the section for people who can translate, on a site with more
	 * than one language.
	 *
	 * @param mixed $post Attachment.
	 */
	public static function add( mixed $post ): void {
		if ( ! $post instanceof WP_Post || ! current_user_can( Capabilities::TRANSLATE ) ) {
			return;
		}

		add_meta_box( 'sitechorus-media-texts', __( 'Languages', 'sitechorus' ), array( self::class, 'render' ), 'attachment', 'normal', 'high' );
		Ui::enqueue_stylesheet();

		if ( wp_attachment_is_image( $post ) && count( ( new EditionRegistry() )->all() ) > 1 ) {
			self::enqueue_picker();
		}
	}

	/**
	 * The media library and the small script that opens it to choose an
	 * image version. Every text it shows comes from the box's markup.
	 */
	private static function enqueue_picker(): void {
		$asset_file = SITECHORUS_DIR . '/assets/build/media-versions.asset.php';
		$asset      = is_readable( $asset_file ) ? require $asset_file : array();
		$asset      = is_array( $asset ) ? $asset : array();

		wp_enqueue_media();
		wp_enqueue_script(
			self::SCRIPT,
			plugins_url( 'assets/build/media-versions.js', SITECHORUS_FILE ),
			array_values( array_unique( array_merge( is_array( $asset['dependencies'] ?? null ) ? $asset['dependencies'] : array(), array( 'media-views' ) ) ) ),
			is_string( $asset['version'] ?? null ) ? $asset['version'] : SITECHORUS_VERSION,
			array( 'in_footer' => true )
		);
	}

	/**
	 * Render the section.
	 *
	 * @param mixed $post Attachment.
	 */
	public static function render( mixed $post ): void {
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		try {
			$media = ( new MediaTextsService() )->get( Actor::current(), $post->ID );
		} catch ( ServiceError $error ) {
			echo '<p>' . esc_html( $error->getMessage() ) . '</p>';
			return;
		}

		$editions = (array) $media['editions'];

		echo '<div class="sitechorus-admin sitechorus-media-texts">';
		EditorForms::render_notice();

		if ( array() === $editions ) {
			echo '<p class="sc-muted">' . esc_html__( 'Add a second language to give this file texts in it.', 'sitechorus' ) . '</p></div>';
			return;
		}

		echo '<p class="sc-help">' . esc_html__( 'Texts for this file in your other languages. An empty field shows the main language\'s text, which you see in grey.', 'sitechorus' ) . '</p>';
		wp_nonce_field( self::NONCE . '|' . $post->ID, self::NONCE, false );

		$registry = new EditionRegistry();
		$image    = wp_attachment_is_image( $post );
		$versions = null;

		if ( $image ) {
			try {
				$versions = ( new MediaVersionsService() )->get( Actor::current(), $post->ID );
			} catch ( ServiceError $error ) {
				unset( $error );
			}
		}

		foreach ( $editions as $id => $texts ) {
			$edition = $registry->find( (string) $id );

			if ( null === $edition ) {
				continue;
			}

			echo '<fieldset class="sc-media-edition" lang="' . esc_attr( $edition->language ) . '" dir="' . esc_attr( $edition->direction ) . '"><legend class="sc-label">' . esc_html( $edition->name ) . '</legend>';

			foreach ( self::fields( $image ) as $field => $label ) {
				$name  = self::FIELD . '[' . $edition->id . '][' . $field . ']';
				$input = 'sitechorus-media-' . $edition->id . '-' . $field;
				$value = is_string( ( (array) $texts )[ $field ] ?? null ) ? ( (array) $texts )[ $field ] : '';
				$main  = (string) ( $media['main'][ $field ] ?? '' );

				echo '<p><label for="' . esc_attr( $input ) . '">' . esc_html( $label ) . '</label><br />';

				if ( in_array( $field, array( MediaTexts::CAPTION, MediaTexts::DESCRIPTION ), true ) ) {
					echo '<textarea class="widefat" rows="2" id="' . esc_attr( $input ) . '" name="' . esc_attr( $name ) . '" maxlength="' . esc_attr( (string) MediaTexts::MAX_LENGTH ) . '" placeholder="' . esc_attr( wp_strip_all_tags( $main ) ) . '">' . esc_textarea( $value ) . '</textarea></p>';
				} else {
					echo '<input type="text" class="widefat" id="' . esc_attr( $input ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" maxlength="' . esc_attr( (string) MediaTexts::MAX_LENGTH ) . '" placeholder="' . esc_attr( $main ) . '" /></p>';
				}
			}

			if ( null !== $versions ) {
				self::render_version( $edition, $versions );
			}

			echo '</fieldset>';
		}//end foreach

		echo '</div>';
	}

	/**
	 * "Image for … pages" in a language's group: the version with its
	 * thumbnail, title, "Change" and "Remove", or "The same image" with
	 * "Choose another image", which open the media library; the number
	 * field "ID of the image to show" does the same without JavaScript. An
	 * image that is itself a version says which image it stands in for.
	 *
	 * @param Edition             $edition  Language.
	 * @param array<string,mixed> $versions The image's versions, as `MediaVersionsService::get()` gives them.
	 */
	private static function render_version( Edition $edition, array $versions ): void {
		foreach ( is_array( $versions['version_of'] ?? null ) ? $versions['version_of'] : array() as $entry ) {
			if ( ! isset( $entry['edition'] ) || $edition->id !== $entry['edition'] ) {
				continue;
			}

			$of = (int) ( $entry['image']['id'] ?? 0 );

			echo '<p class="sc-media-version-of">';
			echo esc_html(
				/* translators: 1: Language name, such as "English", 2: Title of the image this one stands in for. */
				sprintf( __( '%1$s pages show this image instead of "%2$s".', 'sitechorus' ), $edition->name, (string) ( $entry['image']['title'] ?? '' ) )
			);
			echo ' <a href="' . esc_url( admin_url( 'post.php?post=' . $of . '&action=edit' ) ) . '">' . esc_html__( 'Open that image', 'sitechorus' ) . '</a></p>';
		}

		if ( array() !== ( is_array( $versions['version_of'] ?? null ) ? $versions['version_of'] : array() ) ) {
			// A version has no versions of its own.
			return;
		}

		$current = null;

		foreach ( is_array( $versions['versions'] ?? null ) ? $versions['versions'] : array() as $entry ) {
			if ( isset( $entry['edition'] ) && $edition->id === $entry['edition'] && is_array( $entry['image'] ?? null ) ) {
				$current = $entry['image'];
			}
		}

		$base      = 'sitechorus-media-version-' . $edition->id;
		$thumbnail = null === $current ? false : wp_get_attachment_image_url( (int) $current['id'], 'thumbnail' );
		/* translators: %s: Language name, such as "English". */
		$label = sprintf( __( 'Image for %s pages', 'sitechorus' ), $edition->name );

		echo '<div class="sc-media-version" data-sitechorus-media-version';
		echo ' data-title="' . esc_attr( $label ) . '"';
		echo ' data-use="' . esc_attr__( 'Use this image', 'sitechorus' ) . '"';
		echo ' data-change="' . esc_attr__( 'Change', 'sitechorus' ) . '"';
		echo ' data-choose="' . esc_attr__( 'Choose another image', 'sitechorus' ) . '"';
		echo ' data-same="' . esc_attr__( 'The same image', 'sitechorus' ) . '"';
		echo ' role="group" aria-labelledby="' . esc_attr( $base . '-label' ) . '" aria-describedby="' . esc_attr( $base . '-help' ) . '">';
		echo '<p class="sc-label" id="' . esc_attr( $base . '-label' ) . '">' . esc_html( $label ) . '</p>';
		echo '<p class="sc-media-version-shown" data-sitechorus-media-version-preview aria-live="polite">';

		if ( null === $current ) {
			echo esc_html__( 'The same image', 'sitechorus' );
		} else {
			if ( is_string( $thumbnail ) && '' !== $thumbnail ) {
				echo '<img src="' . esc_url( $thumbnail ) . '" alt="" width="48" height="48" /> ';
			}

			echo '<strong>' . esc_html( (string) $current['title'] ) . '</strong>';
		}

		echo '</p>';
		echo '<p class="sc-media-version-actions" data-sitechorus-media-version-actions hidden>';
		echo '<button type="button" class="button" data-sitechorus-media-version-choose>' . esc_html( null === $current ? __( 'Choose another image', 'sitechorus' ) : __( 'Change', 'sitechorus' ) ) . '</button> ';
		echo '<button type="button" class="button-link" data-sitechorus-media-version-remove' . ( null === $current ? ' hidden' : '' ) . '>' . esc_html__( 'Remove', 'sitechorus' ) . '</button>';
		echo '</p>';
		echo '<p class="sc-media-version-field" data-sitechorus-media-version-field><label for="' . esc_attr( $base ) . '">' . esc_html__( 'ID of the image to show', 'sitechorus' ) . '</label><br />';
		echo '<input type="number" min="1" step="1" class="small-text" id="' . esc_attr( $base ) . '" name="' . esc_attr( self::VERSIONS . '[' . $edition->id . ']' ) . '" value="' . esc_attr( null === $current ? '' : (string) $current['id'] ) . '" data-sitechorus-media-version-id /></p>';
		echo '<p class="sc-help" id="' . esc_attr( $base . '-help' ) . '">' . esc_html(
			/* translators: %s: Language name, such as "English". */
			sprintf( __( '%s pages show the image you choose here wherever this one appears, with this image\'s texts. Use it for images with words in them, such as a logo, a featured image with a headline or an infographic. For other images, their texts are enough.', 'sitechorus' ), $edition->name )
		) . '</p>';
		echo '</div>';
	}

	/**
	 * Save the texts and the image versions with the file. Each language is
	 * one change through the service the API calls; a refusal is shown on
	 * the next screen.
	 *
	 * @param int $post_id Attachment ID.
	 */
	public static function save( int $post_id ): void {
		if ( ! isset( $_POST[ self::NONCE ] ) ) {
			return;
		}

		if ( ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE ] ) ), self::NONCE . '|' . $post_id ) || ! current_user_can( Capabilities::TRANSLATE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		$posted  = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? wp_unslash( $_POST[ self::FIELD ] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each text is cleaned by MediaTextsService as WordPress cleans the field.
		$service = new MediaTextsService();
		$actor   = Actor::current();
		$image   = wp_attachment_is_image( $post_id );

		foreach ( $posted as $edition => $texts ) {
			if ( ! is_array( $texts ) ) {
				continue;
			}

			$changes = array();

			foreach ( array_keys( self::fields( $image ) ) as $field ) {
				if ( isset( $texts[ $field ] ) && is_string( $texts[ $field ] ) ) {
					$changes[ $field ] = '' === trim( $texts[ $field ] ) ? null : $texts[ $field ];
				}
			}

			try {
				$service->update( $actor, $post_id, sanitize_key( (string) $edition ), $changes );
			} catch ( ServiceError $error ) {
				EditorForms::flash( 'error', $error->getMessage() );
			}
		}

		if ( ! $image ) {
			return;
		}

		$chosen   = isset( $_POST[ self::VERSIONS ] ) && is_array( $_POST[ self::VERSIONS ] ) ? map_deep( wp_unslash( $_POST[ self::VERSIONS ] ), 'sanitize_text_field' ) : array();
		$versions = new MediaVersionsService();

		foreach ( is_array( $chosen ) ? $chosen : array() as $edition => $version ) {
			$version = is_string( $version ) ? trim( $version ) : '';

			try {
				if ( '' === $version ) {
					$versions->remove( $actor, $post_id, sanitize_key( (string) $edition ) );
				} else {
					$versions->set( $actor, $post_id, sanitize_key( (string) $edition ), $version );
				}
			} catch ( ServiceError $error ) {
				EditorForms::flash( 'error', $error->getMessage() );
			}
		}
	}

	/**
	 * The fields and their labels; the alt text only for images.
	 *
	 * @param bool $image Whether the file is an image.
	 * @return array<string,string>
	 */
	private static function fields( bool $image ): array {
		return ( $image ? array( MediaTexts::ALT => __( 'Alt text', 'sitechorus' ) ) : array() ) + array(
			MediaTexts::CAPTION     => __( 'Caption', 'sitechorus' ),
			MediaTexts::TITLE       => __( 'Title', 'sitechorus' ),
			MediaTexts::DESCRIPTION => __( 'Description', 'sitechorus' ),
		);
	}
}
