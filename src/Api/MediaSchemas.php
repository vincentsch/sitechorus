<?php
/**
 * JSON schemas of media texts.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Media\MediaTexts;
use SiteChorus\Media\MediaTextsService;
use SiteChorus\Media\MediaVersionsService;

/**
 * The schemas of the texts of media files per language, as JSON Schema
 * 2020-12 for OpenAPI 3.1. Part of `Schemas::components()`.
 */
final class MediaSchemas {

	/**
	 * The component schemas.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function components(): array {
		$text     = array( 'type' => 'string' );
		$own      = array(
			'type' => array( 'string', 'null' ),
		);
		$edition  = array();
		$request  = array();
		$from     = array(
			'type'        => 'array',
			'description' => 'The texts this language has none of its own for, so the main language\'s show.',
			'items'       => array(
				'type' => 'string',
				'enum' => MediaTexts::FIELDS,
			),
		);
		$describe = array(
			MediaTexts::ALT         => 'Alt text.',
			MediaTexts::CAPTION     => 'Caption (the attachment\'s excerpt).',
			MediaTexts::TITLE       => 'Title.',
			MediaTexts::DESCRIPTION => 'Description (the attachment\'s content).',
		);

		foreach ( MediaTexts::FIELDS as $field ) {
			$edition[ $field ] = $own + array( 'description' => $describe[ $field ] . ' Null when the language has none of its own.' );
			$request[ $field ] = array(
				'type'        => array( 'string', 'null' ),
				'maxLength'   => MediaTexts::MAX_LENGTH,
				'description' => $describe[ $field ] . ' Null or an empty text removes the language\'s own text.',
			);
		}

		$main = array( 'edition' => $text );
		foreach ( MediaTexts::FIELDS as $field ) {
			$main[ $field ] = $text + array( 'description' => $describe[ $field ] . ' WordPress\'s own field.' );
		}

		return array(
			'MediaTexts'        => array(
				'type'       => 'object',
				'required'   => array( 'id', 'main', 'editions' ),
				'properties' => array(
					'id'       => array(
						'type'    => 'integer',
						'minimum' => 1,
					),
					'main'     => array(
						'type'        => 'object',
						'description' => 'The texts of the main language: the media file\'s own fields, changed in the WordPress media library.',
						'required'    => array_keys( $main ),
						'properties'  => $main,
					),
					'editions' => array(
						'type'                 => 'object',
						'description'          => 'Every other language, by ID, in display order. Hidden languages only for callers who may see them.',
						'additionalProperties' => array(
							'type'       => 'object',
							'required'   => array_merge( MediaTexts::FIELDS, array( 'from_main' ) ),
							'properties' => $edition + array( 'from_main' => $from ),
						),
					),
				),
			),
			'MediaTextsRequest' => array(
				'type'                 => 'object',
				'description'          => 'Texts to change. A text sets the language\'s own; null or an empty text removes it, so the main language\'s shows; a field left out stays as it is. At most 1,000 characters each.',
				'additionalProperties' => false,
				'properties'           => $request + array(
					'dry_run' => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Report what would happen without changing anything. Same as the `dry_run` query parameter.',
					),
				),
			),
			'MediaTextsChanged' => array(
				'type'       => 'object',
				'required'   => array( 'action', 'dry_run', 'changed', 'media' ),
				'properties' => array(
					'action'  => array(
						'type' => 'string',
						'enum' => array( MediaTextsService::ACTION ),
					),
					'dry_run' => array( 'type' => 'boolean' ),
					'changed' => array(
						'type'        => 'boolean',
						'description' => 'Whether something changed, or for a dry run would change.',
					),
					'media'   => array( '$ref' => '#/components/schemas/MediaTexts' ),
				),
			),
		) + self::versions();
	}

	/**
	 * The schemas of image versions.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function versions(): array {
		$id    = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$text  = array( 'type' => 'string' );
		$image = array(
			'type'       => 'object',
			'required'   => array( 'id', 'title' ),
			'properties' => array(
				'id'    => $id,
				'title' => $text,
			),
		);

		return array(
			'MediaVersions'       => array(
				'type'        => 'object',
				'description' => 'The image versions of an image: another image from the media library that an edition\'s front-end pages show wherever this image appears (featured images, images in content by their `wp-image-<id>` class or their address, galleries, the custom logo, the site icon and the images SEO plugins print), with this image\'s own texts in that edition. Stored content, texts, the admin, the editors, REST and WP-CLI see the image as it is. Hidden editions appear only for callers who may see them.',
				'required'    => array( 'id', 'title', 'versions', 'version_of', 'sentence' ),
				'properties'  => array(
					'id'         => $id,
					'title'      => $text,
					'versions'   => array(
						'type'        => 'array',
						'description' => 'The editions whose pages show another image instead of this one, in display order. An edition not listed shows this image.',
						'items'       => array(
							'type'       => 'object',
							'required'   => array( 'edition', 'image' ),
							'properties' => array(
								'edition' => $text,
								'image'   => array(
									'type'        => 'object',
									'description' => 'The version: `url` is its own file\'s address, `edit_url` its screen in the media library.',
									'required'    => array( 'id', 'title', 'url', 'edit_url' ),
									'properties'  => array(
										'id'       => $id,
										'title'    => $text,
										'url'      => $text + array( 'format' => 'uri' ),
										'edit_url' => $text + array( 'format' => 'uri' ),
									),
								),
							),
						),
					),
					'version_of' => array(
						'type'        => 'array',
						'description' => 'The editions whose pages show this image instead of another one: this image is that image\'s version there, so it has no versions of its own.',
						'items'       => array(
							'type'       => 'object',
							'required'   => array( 'edition', 'image' ),
							'properties' => array(
								'edition' => $text,
								'image'   => $image,
							),
						),
					),
					'sentence'   => $text + array( 'description' => 'What each edition\'s pages show, in the site\'s language.' ),
				),
			),
			'MediaVersionRequest' => array(
				'type'                 => 'object',
				'description'          => 'The image the edition\'s pages show instead.',
				'additionalProperties' => false,
				'required'             => array( 'image' ),
				'properties'           => array(
					'image'   => $id + array( 'description' => 'Attachment ID of another image from the media library. It may not have versions of its own or be a version itself, and it can stand in for one image in each edition.' ),
					'dry_run' => array(
						'type'        => 'boolean',
						'default'     => false,
						'description' => 'Report what would happen without changing anything. Same as the `dry_run` query parameter.',
					),
				),
			),
			'MediaVersionChanged' => array(
				'type'       => 'object',
				'required'   => array( 'action', 'dry_run', 'changed', 'versions', 'summary' ),
				'properties' => array(
					'action'   => array(
						'type' => 'string',
						'enum' => array( MediaVersionsService::SET, MediaVersionsService::REMOVE ),
					),
					'dry_run'  => array( 'type' => 'boolean' ),
					'changed'  => array(
						'type'        => 'boolean',
						'description' => 'Whether something changed, or for a dry run would change.',
					),
					'versions' => array( '$ref' => '#/components/schemas/MediaVersions' ),
					'summary'  => array(
						'type'        => 'array',
						'description' => 'What was done, or for a dry run what would be done, in the site\'s language.',
						'items'       => $text,
					),
				),
			),
		);
	}
}
