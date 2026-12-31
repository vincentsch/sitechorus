<?php
/**
 * JSON schemas of menus and site texts.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Menus\MenuVersionService;
use SiteChorus\Options\SiteTexts;
use SiteChorus\Options\SiteTextsService;

/**
 * The schemas of menu versions and site texts, as JSON Schema 2020-12 for
 * OpenAPI 3.1. Part of `Schemas::components()`.
 */
final class MenuSchemas {

	/**
	 * The component schemas.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function components(): array {
		$id      = array(
			'type'    => 'integer',
			'minimum' => 1,
		);
		$edition = array(
			'type'        => 'string',
			'description' => 'Edition ID.',
		);
		$dry_run = array(
			'type'        => 'boolean',
			'default'     => false,
			'description' => 'Report what would happen without changing anything. Same as the `dry_run` query parameter.',
		);
		$changed = array(
			'type'        => 'boolean',
			'description' => 'Whether something changed, or for a dry run would change.',
		);
		$menu    = array(
			'type'       => 'object',
			'required'   => array( 'id', 'name', 'items', 'locations', 'edition', 'of', 'versions', 'untranslated' ),
			'properties' => array(
				'id'           => $id,
				'name'         => array( 'type' => 'string' ),
				'items'        => array(
					'type'        => 'integer',
					'minimum'     => 0,
					'description' => 'Number of items.',
				),
				'locations'    => array(
					'type'        => 'array',
					'description' => 'Theme locations the menu is assigned to. A version replaces its main menu at the main menu\'s locations on its edition\'s pages.',
					'items'       => array( 'type' => 'string' ),
				),
				'edition'      => $edition + array( 'description' => 'The main edition for a main menu, the edition of a version.' ),
				'of'           => array(
					'type'        => array( 'integer', 'null' ),
					'description' => 'For a version, its main menu\'s ID.',
				),
				'versions'     => array(
					'type'                 => array( 'object', 'null' ),
					'description'          => 'For a main menu, every other edition with its version\'s menu ID, or null when it has none. Null for a version.',
					'additionalProperties' => array( 'type' => array( 'integer', 'null' ) ),
				),
				'untranslated' => array(
					'type'        => array( 'array', 'null' ),
					'description' => 'For a version, its texts that are still the same as in the main menu, in the order of its items: each label (`title`), description and title attribute (`attr_title`) whose stored text, trimmed, is not empty and equals the same field of an item of the main menu. A text that is the same in both languages, such as "FAQ", stays listed. An item of a page, post or term without a label of its own shows its title, so it has no label to list, and switcher items are never listed. Set the texts with `PUT /menus/{id}/texts/{edition}`. Null for a main menu.',
					'items'       => array( '$ref' => '#/components/schemas/MenuText' ),
				),
			),
		);
		$text    = array(
			'type'       => 'object',
			'required'   => array( 'key', 'label', 'main', 'editions' ),
			'properties' => array(
				'key'      => array(
					'type'        => 'string',
					'description' => 'An option name, or an option name and a path into an array option, such as `autodescription-site-settings/homepage_title`.',
				),
				'label'    => array( 'type' => 'string' ),
				'main'     => array(
					'type'        => array( 'string', 'null' ),
					'description' => 'The main edition\'s text: the real option value, null when it is not a text.',
				),
				'editions' => array(
					'type'                 => 'object',
					'description'          => 'Every other edition\'s own text, null where the main text shows. Hidden editions only for callers who may see them.',
					'additionalProperties' => array( 'type' => array( 'string', 'null' ) ),
				),
			),
		);

		$menu_text = array(
			'type'       => 'object',
			'required'   => array( 'item', 'field', 'text' ),
			'properties' => array(
				'item'  => $id + array( 'description' => 'The menu item\'s ID in the version.' ),
				'field' => array(
					'type'        => 'string',
					'enum'        => array_keys( MenuVersionService::TEXT_FIELDS ),
					'description' => '`title` (the label), `description` or `attr_title` (the title attribute).',
				),
				'text'  => array(
					'type'        => 'string',
					'description' => 'The stored text, trimmed.',
				),
			),
		);
		$new_text  = array( 'type' => 'string' );

		return array(
			'Menu'                   => $menu,
			'MenuList'               => array(
				'type'       => 'object',
				'required'   => array( 'menus' ),
				'properties' => array(
					'menus' => array(
						'type'        => 'array',
						'description' => 'Every classic menu, by ID.',
						'items'       => array( '$ref' => '#/components/schemas/Menu' ),
					),
				),
			),
			'MenuTranslationRequest' => array(
				'type'                 => 'object',
				'required'             => array( 'edition' ),
				'additionalProperties' => false,
				'properties'           => array(
					'edition' => $edition + array( 'pattern' => '^[a-z0-9]+(?:-[a-z0-9]+)*$' ),
					'dry_run' => $dry_run,
				),
			),
			'MenuText'               => $menu_text,
			'MenuTranslated'         => array(
				'type'       => 'object',
				'required'   => array( 'action', 'dry_run', 'changed', 'menu', 'items', 'next_step' ),
				'properties' => array(
					'action'    => array(
						'type' => 'string',
						'enum' => array( MenuVersionService::TRANSLATE_ACTION ),
					),
					'dry_run'   => array( 'type' => 'boolean' ),
					'changed'   => $changed,
					'menu'      => array(
						'type'       => 'object',
						'required'   => array( 'id', 'name', 'edition', 'of' ),
						'properties' => array(
							'id'      => array(
								'type'        => array( 'integer', 'null' ),
								'description' => 'The new menu, null for a dry run.',
							),
							'name'    => array( 'type' => 'string' ),
							'edition' => $edition,
							'of'      => $id,
						),
					),
					'items'     => array(
						'type'       => 'object',
						'required'   => array( 'copied', 'mapped', 'custom', 'left_off', 'untranslated' ),
						'properties' => array(
							'copied'       => array(
								'type'        => 'integer',
								'description' => 'Items in the version.',
							),
							'mapped'       => array(
								'type'        => 'integer',
								'description' => 'Items that point to a post or term, pointed at its translation.',
							),
							'custom'       => array(
								'type'        => 'integer',
								'description' => 'Custom links, copied as they are.',
							),
							'left_off'     => array(
								'type'        => 'array',
								'description' => 'Items whose post or term has no translation in the edition.',
								'items'       => array(
									'type'       => 'object',
									'required'   => array( 'item', 'object', 'title', 'children_moved' ),
									'properties' => array(
										'item'           => $id + array( 'description' => 'Item ID in the main menu.' ),
										'object'         => array( '$ref' => '#/components/schemas/ObjectRef' ),
										'title'          => array( 'type' => 'string' ),
										'children_moved' => array(
											'type'        => 'integer',
											'description' => 'Children of the item that moved up to the nearest remaining item.',
										),
									),
								),
							),
							'untranslated' => array(
								'type'        => 'array',
								'description' => 'The texts the version copies that are still the same as in the main menu, as `untranslated` in `GET /menus` lists them. On the real call `item` is the version\'s item ID. On a dry run the version\'s items do not exist yet, so `item` is the ID of the main menu\'s item the text is copied from.',
								'items'       => array( '$ref' => '#/components/schemas/MenuText' ),
							),
						),
					),
					'next_step' => Schemas::success_next_step( 'When `items.untranslated` lists texts: change them under Appearance → Menus, or once the version is made with `PUT /menus/{id}/texts/{edition}` (`api`) or `sitechorus menus texts set` (`cli`, such as `sitechorus menus texts set 6 --edition de --set 72.title=<text>`). On the real call `cli` names the item and field of the first listed text; on a dry run, which makes no items, `<item>.<field>` stands for them. `<text>` stands for the text the person writes, and `text` says what goes in each placeholder. No `wp_cli`: WP-CLI has no command for menu texts. Null when nothing is listed.' ),
				),
			),
			'MenuUnlinked'           => array(
				'type'       => 'object',
				'required'   => array( 'action', 'dry_run', 'changed', 'menu', 'version', 'summary' ),
				'properties' => array(
					'action'  => array(
						'type' => 'string',
						'enum' => array( MenuVersionService::UNLINK_ACTION ),
					),
					'dry_run' => array( 'type' => 'boolean' ),
					'changed' => $changed,
					'menu'    => array(
						'$ref'        => '#/components/schemas/Menu',
						'description' => 'The main menu after the change.',
					),
					'version' => array(
						'$ref'        => '#/components/schemas/Menu',
						'description' => 'The former version, now an ordinary menu.',
					),
					'summary' => Schemas::summary_of_call(),
				),
			),
			'MenuTextsRequest'       => array(
				'type'                 => 'object',
				'required'             => array( 'items' ),
				'additionalProperties' => false,
				'properties'           => array(
					'items'   => array(
						'type'        => 'array',
						'maxItems'    => MenuVersionService::MAX_TEXT_ITEMS,
						'description' => 'The version\'s items to change, each named by its ID in `item` (as `untranslated` lists them) with the texts to change. Every item must be one of the version\'s; anything else is refused with 400 `sitechorus_invalid_parameter` naming the item in `details.errors`, before anything changes.',
						'items'       => array(
							'type'                 => 'object',
							'required'             => array( 'item' ),
							'additionalProperties' => false,
							'properties'           => array(
								'item'        => $id + array( 'description' => 'The menu item\'s ID in the version.' ),
								'title'       => $new_text + array( 'description' => 'The new label. Left out, it stays as it is. An empty label removes the label of its own from an item of a page, post or term, which then shows its title; a custom link needs a label.' ),
								'description' => $new_text + array( 'description' => 'The new description. Left out, it stays as it is.' ),
								'attr_title'  => $new_text + array( 'description' => 'The new title attribute. Left out, it stays as it is.' ),
							),
						),
					),
					'dry_run' => $dry_run,
				),
			),
			'MenuTextsChanged'       => array(
				'type'       => 'object',
				'required'   => array( 'action', 'dry_run', 'changed', 'menu', 'summary' ),
				'properties' => array(
					'action'  => array(
						'type' => 'string',
						'enum' => array( MenuVersionService::TEXTS_ACTION ),
					),
					'dry_run' => array( 'type' => 'boolean' ),
					'changed' => $changed,
					'menu'    => array(
						'$ref'        => '#/components/schemas/Menu',
						'description' => 'The version as `GET /menus` lists it after the change (for a dry run, as it would be), with the texts still the same as in the main menu in `untranslated`.',
					),
					'summary' => Schemas::summary_of_call(),
				),
			),
			'SiteText'               => $text,
			'SiteTexts'              => array(
				'type'       => 'object',
				'required'   => array( 'main_edition', 'texts' ),
				'properties' => array(
					'main_edition' => $edition,
					'texts'        => array(
						'type'  => 'array',
						'items' => array( '$ref' => '#/components/schemas/SiteText' ),
					),
				),
			),
			'SiteTextsRequest'       => array(
				'type'                 => 'object',
				'required'             => array( 'texts' ),
				'additionalProperties' => false,
				'properties'           => array(
					'texts'   => array(
						'type'                 => 'object',
						'description'          => 'Key => text. A text sets the edition\'s own; null or an empty text removes it, so the main text shows; keys left out stay as they are.',
						'additionalProperties' => array(
							'type'      => array( 'string', 'null' ),
							'maxLength' => SiteTexts::MAX_LENGTH,
						),
					),
					'dry_run' => $dry_run,
				),
			),
			'SiteTextsChanged'       => array(
				'type'       => 'object',
				'required'   => array( 'action', 'dry_run', 'changed', 'texts' ),
				'properties' => array(
					'action'  => array(
						'type' => 'string',
						'enum' => array( SiteTextsService::ACTION ),
					),
					'dry_run' => array( 'type' => 'boolean' ),
					'changed' => $changed,
					'texts'   => array(
						'type'  => 'array',
						'items' => array( '$ref' => '#/components/schemas/SiteText' ),
					),
				),
			),
		);
	}
}
