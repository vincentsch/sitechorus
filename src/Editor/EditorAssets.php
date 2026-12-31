<?php
/**
 * The block editor's Translations panel.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Editor;

use SiteChorus\Admin\Labels;
use SiteChorus\Admin\NotInMarket;
use SiteChorus\Admin\Screens;
use SiteChorus\Admin\TranslateDialog;
use SiteChorus\Admin\Ui;
use SiteChorus\Content\EditionTerms;
use SiteChorus\Content\ContentObjects;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Content\PostTerms;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\Registry;
use WP_Post;
use WP_Taxonomy;

/**
 * Loads the `editor` script (`assets/src/editor`: the "Translations"
 * panel, the pre-publish check and the canvas language, `ux.md` 5.8) with
 * the Translate dialog and the facts the panel does not ask the API for:
 * the languages in display order with their update rules, the sources'
 * names, the screens' addresses and, for people without SiteChorus
 * rights, the rows to show without actions.
 */
final class EditorAssets {

	/**
	 * Handle of the script.
	 */
	public const SCRIPT = 'sitechorus-editor';

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'enqueue_block_editor_assets', array( self::class, 'enqueue' ), 10, 0 );
	}

	/**
	 * Load the panel when a post of a translatable type is edited.
	 */
	public static function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post   = get_post();

		if ( null === $screen || 'post' !== $screen->base || ! $post instanceof WP_Post || ! ( new TranslatableTypes() )->is_post_type( $post->post_type ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}

		$asset_file = SITECHORUS_DIR . '/assets/build/editor.asset.php';
		$asset      = is_readable( $asset_file ) ? require $asset_file : array();
		$asset      = is_array( $asset ) ? $asset : array();

		Ui::enqueue_stylesheet();
		wp_enqueue_style( 'sitechorus-editor', plugins_url( 'assets/admin/editor.css', SITECHORUS_FILE ), array( 'sitechorus-admin' ), SITECHORUS_VERSION );
		TranslateDialog::enqueue();

		wp_enqueue_script(
			self::SCRIPT,
			plugins_url( 'assets/build/editor.js', SITECHORUS_FILE ),
			is_array( $asset['dependencies'] ?? null ) ? $asset['dependencies'] : array( 'wp-api-fetch', 'wp-components', 'wp-data', 'wp-editor', 'wp-element', 'wp-i18n', 'wp-plugins' ),
			is_string( $asset['version'] ?? null ) ? $asset['version'] : SITECHORUS_VERSION,
			true
		);
		wp_add_inline_script( self::SCRIPT, 'window.sitechorusEditorConfig = ' . (string) wp_json_encode( self::config( $post ), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		wp_set_script_translations( self::SCRIPT, 'sitechorus', SITECHORUS_DIR . '/languages' );
	}

	/**
	 * What the panel needs to know besides the API.
	 *
	 * @param WP_Post              $post     The post being edited.
	 * @param EditionRegistry|null $registry Editions.
	 * @return array<string,mixed>
	 */
	public static function config( WP_Post $post, ?EditionRegistry $registry = null ): array {
		$registry = $registry ?? new EditionRegistry();
		$document = $registry->document();
		$editions = array();

		foreach ( $registry->all() as $edition ) {
			$editions[] = array(
				'id'        => $edition->id,
				'name'      => $edition->name,
				'language'  => $edition->language,
				'direction' => $edition->direction,
				'live'      => $edition->is_live(),
				'main'      => $document->is_main( $edition->id ),
				'rule'      => $edition->update_rule,
				// With market details: a page can be adapted for it.
				'market'    => null !== $edition->market,
			);
		}

		$sources = array();
		foreach ( ( new Registry() )->all() as $source ) {
			$name                     = Labels::source( $source->id() );
			$sources[ $source->id() ] = '' === $name ? $source->label() : $name;
		}

		$can     = current_user_can( Capabilities::TRANSLATE );
		$item    = ( new ContentObjects() )->find( ObjectRef::post( $post->ID ) );
		$markets = array_map( static fn ( Edition $edition ): string => $edition->id, MarketPages::markets( $document ) );

		return array(
			'postId'       => $post->ID,
			'postType'     => $post->post_type,
			'postEdition'  => null === $item ? $registry->main()->id : ( ( new EditionTerms() )->edition_of( $item ) ?? $registry->main()->id ),
			'canTranslate' => $can,
			'editions'     => $editions,
			'sources'      => (object) $sources,
			'autoUpdates'  => ( new SettingsStore() )->get()->auto_update_sources(),
			// The languages that show market pages, and the post type's name for the line that says why one does not show it.
			'markets'      => $markets,
			'typeName'     => Labels::content_type( ObjectRef::POST, $post->post_type ),
			// The post's address in core REST and its translatable taxonomies, whose terms the editor asks for in the post's language.
			'route'        => rest_get_route_for_post( $post ),
			'taxonomies'   => null === PostTerms::edition_for( $post ) ? array() : self::rest_taxonomies( $post->post_type ),
			// Whether a language has market details: only then the panel offers the roles and equivalents.
			'hasMarkets'   => MarketPages::site_has_markets( $document ),
			'urls'         => array(
				// "from=editor" makes the way back read "Back to the editor".
				'compare'     => Screens::url( Screens::COMPARE ) . '&kind=post&id={id}&edition={edition}&from=editor',
				'changes'     => Screens::url( Screens::CHANGES ) . '&kind=post&id={id}&edition={edition}&from=editor',
				'edit'        => admin_url( 'post.php?action=edit&post={id}' ),
				// Where the kinds of market pages are chosen, for people who may change settings.
				'marketPages' => array() !== $markets && current_user_can( Capabilities::MANAGE ) ? NotInMarket::card() : '',
			),
			'readOnly'     => $can ? null : self::read_only_rows( $post, $registry ),
		);
	}

	/**
	 * The translatable taxonomies of a post type that the block editor shows.
	 *
	 * @param string $post_type Post type.
	 * @return list<array{slug:string,field:string,route:string}> The name, the posts' field with its terms, and the address of its terms.
	 */
	private static function rest_taxonomies( string $post_type ): array {
		$list = array();

		foreach ( PostTerms::taxonomies( $post_type ) as $name ) {
			$taxonomy = get_taxonomy( $name );
			$route    = rest_get_route_for_taxonomy_items( $name );

			if ( $taxonomy instanceof WP_Taxonomy && '' !== $route ) {
				$list[] = array(
					'slug'  => $name,
					'field' => is_string( $taxonomy->rest_base ) && '' !== $taxonomy->rest_base ? $taxonomy->rest_base : $name,
					'route' => $route,
				);
			}
		}

		return $list;
	}

	/**
	 * The rows people without SiteChorus rights see: each other language
	 * with its chip, the role of an adapted version and why a market does not
	 * show the post, nothing else.
	 *
	 * @param WP_Post         $post     Post.
	 * @param EditionRegistry $registry Editions.
	 * @return array{rows:list<array{edition:string,status:string,role:?string,reason:string,original:string}>}
	 */
	private static function read_only_rows( WP_Post $post, EditionRegistry $registry ): array {
		$rows = 'auto-draft' === $post->post_status ? null : TranslationRows::for_current_user( ObjectRef::post( $post->ID ), $registry );
		$list = array();

		if ( null === $rows ) {
			return array( 'rows' => $list );
		}

		foreach ( $rows->rows as $row ) {
			$member = (array) ( ( (array) $rows->item['members'] )[ $row['edition']->id ] ?? array() );
			$list[] = array(
				'edition'  => $row['edition']->id,
				'status'   => $row['chip'],
				'role'     => is_string( $member['role'] ?? null ) ? $member['role'] : null,
				'reason'   => $rows->market_reason( $row['edition'] ),
				// The post's own language, for a page left or kept only in it.
				'original' => $rows->edition->name,
			);
		}

		return array( 'rows' => $list );
	}
}
