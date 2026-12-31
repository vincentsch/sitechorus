<?php
/**
 * JSON schemas of the switcher routes.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

/**
 * The schemas of `/switcher/placements`, as JSON Schema 2020-12 for
 * OpenAPI 3.1. Part of `Schemas::components()`.
 */
final class SwitcherSchemas {

	/**
	 * The component schemas.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function components(): array {
		$id       = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$edition  = array(
			'type'        => array( 'string', 'null' ),
			'description' => 'The language that owns this saved copy of the template or part, not a language the switcher lists. Null for a theme file.',
		);
		$template = array(
			'type'        => 'string',
			'description' => 'Slug of the template or template part, such as `header`.',
		);

		return array(
			'SwitcherPlacement'        => array(
				'type'        => 'object',
				'required'    => array( 'kind' ),
				'description' => 'One switcher on the site. `block` names the template (`template`) or template part (`template_part`) with its saved post `id` or its theme `file`, or the published post (`post`) holding the block; `menu_item` names the menu and the item; `shortcode` the published post.',
				'properties'  => array(
					'kind'          => array(
						'type'        => 'string',
						'enum'        => array( 'block', 'menu_item', 'shortcode' ),
						'description' => '`block`: the switcher block in a template, a template part or a published post; `menu_item`: the switcher item in a menu; `shortcode`: `[sitechorus_switcher]` in a published post.',
					),
					'template'      => $template,
					'template_part' => $template,
					'id'            => array(
						'type'        => array( 'integer', 'null' ),
						'description' => 'Post ID of a saved template or part; null for a theme file.',
					),
					'file'          => array(
						'type'        => array( 'string', 'null' ),
						'description' => 'The theme file, such as `parts/header.html`; null for a saved template or part.',
					),
					'edition'       => $edition,
					'menu'          => $id + array( 'description' => 'For `menu_item`: the menu (its term ID) that holds the item, the main menu or one of its versions. A language\'s pages show its version of the main menu when it has one (`GET /menus`), else the main menu.' ),
					'item'          => $id + array( 'description' => 'For `menu_item`: the menu item\'s ID.' ),
					'post'          => $id + array( 'description' => 'For `block` and `shortcode` in a published post (also a navigation menu or a synced pattern): its ID. The switcher shows only where that post is shown.' ),
				),
			),
			'SwitcherPlacements'       => array(
				'type'       => 'object',
				'required'   => array( 'found', 'seen', 'sentences', 'placed', 'suggested', 'theme' ),
				'properties' => array(
					'found'     => array(
						'type'        => 'array',
						'description' => 'Every place that holds the switcher. A template or template part is listed once per saved copy, under the language that owns the copy (`edition`). That is not the list of languages the switcher offers, which is every live language. A language without its own copy shows the main language\'s copy (and without one, the theme\'s file), so its pages show the switcher when that copy holds it. A menu item names its menu: a language\'s pages show its version of the menu when it has one (`GET /menus`), else the main menu. Only what is stored is listed; a switcher a theme or a plugin prints from PHP is `seen`.',
						'items'       => array( '$ref' => '#/components/schemas/SwitcherPlacement' ),
					),
					'seen'      => array(
						'type'        => array( 'object', 'null' ),
						'description' => 'The last front-end page that asked for the switcher from PHP, while it counts: written at most once a day, it counts while its theme is the active theme and for 30 days after it was last written. A page counts when it asks, also when the switcher shows that visitor nothing because they can see only one language (before a language goes live). Feeds, embeds, the admin, REST requests (the block editor\'s preview), WP-Cron and WP-CLI never count. Null when no page asked within that time.',
						'required'    => array( 'how', 'url', 'at' ),
						'properties'  => array(
							'how' => array(
								'type'        => 'string',
								'enum'        => array( 'template_function', 'polylang', 'shortcode', 'block' ),
								'description' => 'How the page asked: `template_function` is `sitechorus_switcher()` in a theme or plugin, `polylang` is `pll_the_languages()` (any mode, also `raw`) through the Polylang layer, `shortcode` and `block` are the shortcode or the block printed from code, a widget or `do_shortcode()`.',
							),
							'url' => array(
								'type'        => 'string',
								'format'      => 'uri',
								'description' => 'The page\'s address, without its query string.',
							),
							'at'  => array(
								'type'        => 'string',
								'format'      => 'date-time',
								'description' => 'When the record was last written (UTC).',
							),
						),
					),
					'sentences' => array(
						'type'        => 'array',
						'description' => 'Which languages\' pages show the switcher and through which header, template or menu, and which do not, in sentences in the site\'s language. Every language, hidden ones included. With `seen`, one sentence says that the theme or a plugin shows the switcher and where and when SiteChorus last saw it: after the sentences about what was found, or, when nothing was found, instead of the sentence that the switcher is not on the site yet.',
						'items'       => array( 'type' => 'string' ),
					),
					'placed'    => array(
						'type'        => 'boolean',
						'description' => 'Whether the switcher is placed: found anywhere, or seen on a page within the last 30 days (`seen`). The setup checklist\'s switcher step and the launch facts\' `switcher_placed` follow it.',
					),
					'suggested' => array(
						'type'       => 'object',
						'required'   => array( 'placement', 'menu_id' ),
						'properties' => array(
							'placement' => array(
								'type'        => 'string',
								'enum'        => array( 'header', 'menu', 'none' ),
								'description' => '`header` on a block theme with a header template part, `menu` on a classic theme with a menu at its first menu location, else `none` (place it yourself).',
							),
							'menu_id'   => array(
								'type'        => array( 'integer', 'null' ),
								'description' => 'The menu `menu` adds the switcher to.',
							),
						),
					),
					'theme'     => array(
						'type'        => 'object',
						'required'    => array( 'kind' ),
						'description' => 'The active theme.',
						'properties'  => array(
							'kind' => array(
								'type'        => 'string',
								'enum'        => array( 'block', 'classic' ),
								'description' => '`block` for a block theme (templates and template parts, such as the header), `classic` for a classic theme (menus at menu locations).',
							),
						),
					),
				),
			),
			'SwitcherPlacementRequest' => array(
				'type'                 => 'object',
				'required'             => array( 'placement' ),
				'additionalProperties' => false,
				'properties'           => array(
					'placement' => array(
						'type'        => 'string',
						'enum'        => array( 'header', 'menu' ),
						'description' => '`header` adds the block to the header template part of a block theme, `menu` the menu item to a classic menu.',
					),
					'menu_id'   => $id + array( 'description' => 'For `menu`: the menu. Default: the menu at the theme\'s first menu location.' ),
					'dry_run'   => array( 'type' => 'boolean' ),
				),
			),
			'SwitcherPlacementReport'  => array(
				'type'       => 'object',
				'required'   => array( 'action', 'dry_run', 'changed', 'placement', 'changes', 'message', 'links' ),
				'properties' => array(
					'action'    => array(
						'type'  => 'string',
						'const' => 'place_switcher',
					),
					'dry_run'   => array( 'type' => 'boolean' ),
					'changed'   => array( 'type' => 'boolean' ),
					'placement' => array(
						'type' => 'string',
						'enum' => array( 'header', 'menu' ),
					),
					'changes'   => array(
						'type'  => 'array',
						'items' => array( '$ref' => '#/components/schemas/SwitcherPlacementChange' ),
					),
					'message'   => array( 'type' => 'string' ),
					'links'     => array(
						'type'        => 'object',
						'description' => '`site_editor` for the header, `menus` for a menu.',
						'properties'  => array(
							'site_editor' => array(
								'type'   => 'string',
								'format' => 'uri',
							),
							'menus'       => array(
								'type'   => 'string',
								'format' => 'uri',
							),
						),
					),
					'summary'   => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
				),
			),
			'SwitcherPlacementChange'  => array(
				'type'        => 'object',
				'required'    => array( 'kind', 'edition', 'created' ),
				'description' => 'A header part (`template_part`, with its post `id`, null in a dry run of a new part, and `slug`) or a menu (`menu_item`, with the `menu` and the new `item`, null in a dry run) that got the switcher.',
				'properties'  => array(
					'kind'    => array(
						'type' => 'string',
						'enum' => array( 'template_part', 'menu_item' ),
					),
					'id'      => array( 'type' => array( 'integer', 'null' ) ),
					'slug'    => array( 'type' => 'string' ),
					'menu'    => $id,
					'item'    => array( 'type' => array( 'integer', 'null' ) ),
					'edition' => array(
						'type'        => 'string',
						'description' => 'The edition of the part or menu.',
					),
					'created' => array(
						'type'        => 'boolean',
						'description' => 'Whether the part was saved for the first time (it was still the theme\'s file), or the item is new.',
					),
				),
			),
		);
	}
}
