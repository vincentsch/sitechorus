<?php
/**
 * The Translate dialog's script and what it needs to know.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionService;
use SiteChorus\Jobs\RunChoices;
use SiteChorus\Security\Capabilities;
use SiteChorus\Sources\UnSpar\PendingResume;
use WP_Post;
use WP_Term;

/**
 * Loads the Translate dialog (`assets/src/translate`, a React component on
 * `@wordpress/components`, `@wordpress/api-fetch` and `wp.i18n`) on every
 * SiteChorus screen, with the facts it does not ask the API for: the
 * languages with their state, update rule and automatic translation of new
 * pages and posts (`autoTranslate`: `on`, `source` and its `sentence`),
 * whether the person may turn that on (`canAutoTranslate`: may manage
 * languages and start runs), the main language's name, the person's last source and
 * publish choice per language, the addresses of the screens it links to,
 * the number of copies By hand makes in the dialog itself, and the screen
 * it is on (`screen`, with the editor's `postId` and the Translations
 * `filter`), which "Connect UnSpar" names as the place to come back to.
 *
 * Back from connecting UnSpar, the screen's address carries
 * `resume=<state>` (the editor: `sitechorus_resume=<state>`). The dialog
 * stored under it (`PendingResume`) is taken once, for the current user,
 * and passed as `resume: { selection, editions, options, cancelled, counts }`, so
 * the script reopens the dialog with UnSpar chosen, or, after "Cancel" on
 * UnSpar's consent page, with the sentence that nothing was connected.
 * The dialog's page without JavaScript (`view=translate`) reads it itself.
 *
 * Links made by `TranslateButton` open it; other places (the block editor,
 * Strings) call `window.sitechorus.translate.open( { selection, editions } )`.
 */
final class TranslateDialog {

	/**
	 * Handle of the script.
	 */
	public const SCRIPT = 'sitechorus-translate';

	/**
	 * Most items and languages By hand copies in the request (or the
	 * dialog) itself; a larger selection becomes a run.
	 */
	public const DIRECT_COPIES = 20;

	/**
	 * Load the script with its facts.
	 */
	public static function enqueue(): void {
		if ( ! current_user_can( Capabilities::TRANSLATE ) ) {
			return;
		}

		$asset_file = SITECHORUS_DIR . '/assets/build/translate.asset.php';
		$asset      = is_readable( $asset_file ) ? require $asset_file : array();
		$asset      = is_array( $asset ) ? $asset : array();

		wp_enqueue_style( 'wp-components' );
		wp_enqueue_script(
			self::SCRIPT,
			plugins_url( 'assets/build/translate.js', SITECHORUS_FILE ),
			is_array( $asset['dependencies'] ?? null ) ? $asset['dependencies'] : array( 'wp-api-fetch', 'wp-components', 'wp-element', 'wp-i18n' ),
			is_string( $asset['version'] ?? null ) ? $asset['version'] : SITECHORUS_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		wp_add_inline_script( self::SCRIPT, 'window.sitechorusTranslateConfig = ' . (string) wp_json_encode( self::config(), JSON_HEX_TAG | JSON_HEX_AMP ) . ';', 'before' );
		wp_set_script_translations( self::SCRIPT, 'sitechorus', SITECHORUS_DIR . '/languages' );
	}

	/**
	 * What the dialog needs to know besides the API.
	 *
	 * @param EditionRegistry|null $registry Editions.
	 * @return array<string,mixed>
	 */
	public static function config( ?EditionRegistry $registry = null ): array {
		$registry = $registry ?? new EditionRegistry();
		$document = $registry->document();
		$editions = array();

		foreach ( $document->all() as $edition ) {
			$auto = EditionService::auto_translate_view( $document, $edition );

			$editions[ $edition->id ] = array(
				'name'          => $edition->name,
				'language'      => $edition->language,
				'direction'     => $edition->direction,
				'live'          => $edition->is_live(),
				'rule'          => $edition->update_rule,
				'autoTranslate' => array(
					'on'       => $auto['on'],
					'source'   => $auto['source'],
					'sentence' => $auto['sentence'],
				),
			);
		}

		$screen = self::screen( $registry );

		return array(
			'screen'           => $screen['screen'],
			'postId'           => $screen['post_id'],
			'filter'           => (object) $screen['filter'],
			'resume'           => self::resume( $registry ),
			'editions'         => (object) $editions,
			'main'             => $document->main()->id,
			'mainName'         => $document->main()->name,
			'canAutoTranslate' => current_user_can( Capabilities::MANAGE ) && current_user_can( Capabilities::TRANSLATE ),
			'choices'          => RunChoices::of( get_current_user_id() ),
			'directCopies'     => self::DIRECT_COPIES,
			'canManage'        => current_user_can( Capabilities::MANAGE ),
			'urls'             => array(
				'jobs'         => Screens::url( Screens::JOBS ),
				'job'          => Screens::url( Screens::JOBS ) . '&job=',
				'translations' => Screens::url( Screens::TRANSLATIONS ),
				'settings'     => current_user_can( Capabilities::MANAGE ) ? Screens::url( Screens::SETTINGS, array( 'tab' => 'sources' ) ) : '',
				// WordPress 7.0's Connectors screen holds the AI providers' keys.
				'aiSettings'   => current_user_can( 'manage_options' ) && file_exists( ABSPATH . 'wp-admin/options-connectors.php' ) ? admin_url( 'options-connectors.php' ) : '',
				'editPost'     => admin_url( 'post.php?action=edit&post=' ),
				'editTerm'     => admin_url( 'term.php' ),
			),
		);
	}

	/**
	 * The screen the dialog is on, as "Connect UnSpar" names it to come
	 * back to: `overview`, `translations` (with its filter), `strings`,
	 * `editor` (with the post), or empty for every other screen.
	 *
	 * @param EditionRegistry $registry Editions.
	 * @return array{screen:string,post_id:int|null,filter:array<string,string>}
	 */
	private static function screen( EditionRegistry $registry ): array {
		$found = array(
			'screen'  => '',
			'post_id' => null,
			'filter'  => array(),
		);

		if ( Ui::is_sitechorus_screen() ) {
			$page = Ui::query_arg( 'page' );

			if ( Screens::TRANSLATIONS === $page && '' === Ui::query_arg( 'view' ) ) {
				$found['screen'] = 'translations';
				$found['filter'] = TranslationsFilter::from_args( Ui::query_args( TranslationsFilter::ARGS ), $registry, get_current_user_id() )->args();
			} elseif ( Screens::OVERVIEW === $page && '' === Ui::query_arg( 'view' ) ) {
				$found['screen'] = 'overview';
			} elseif ( Screens::STRINGS === $page ) {
				$found['screen'] = 'strings';
			}

			return $found;
		}

		$current = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$post    = get_post();

		if ( null !== $current && 'post' === $current->base && $post instanceof WP_Post && $post->ID > 0 ) {
			$found['screen']  = 'editor';
			$found['post_id'] = $post->ID;
		}

		return $found;
	}

	/**
	 * The dialog to reopen after connecting UnSpar, taken once for the
	 * current user from the address's `resume` (on SiteChorus screens) or
	 * `sitechorus_resume`; null when there is none, it is used, too old or
	 * another person's. The dialog's page without JavaScript takes its own.
	 *
	 * @param EditionRegistry $registry Editions.
	 * @return array{selection:array<mixed>,editions:list<string>,options:array<mixed>,cancelled:bool,counts:array{posts:int,terms:int,post_types:array<string,int>,taxonomies:array<string,int>}|null}|null
	 */
	private static function resume( EditionRegistry $registry ): ?array {
		$state = Ui::query_arg( 'sitechorus_resume' );

		if ( '' === $state && Ui::is_sitechorus_screen() && 'translate' !== Ui::query_arg( 'view' ) ) {
			$state = Ui::query_arg( 'resume' );
		}

		if ( '' === $state || ! current_user_can( Capabilities::TRANSLATE ) ) {
			return null;
		}

		$resume = ( new PendingResume() )->take( $state, get_current_user_id() );

		if ( null === $resume ) {
			return null;
		}

		$editions = is_array( $resume['options']['editions'] ?? null ) ? $resume['options']['editions'] : array();

		return array(
			'selection' => $resume['selection'],
			'editions'  => array_values( array_filter( $editions, static fn ( mixed $id ): bool => is_string( $id ) && $registry->has( $id ) ) ),
			'options'   => $resume['options'],
			'cancelled' => $resume['cancelled'],
			'counts'    => self::counts_of( $resume['selection'] ),
		);
	}

	/**
	 * What a selection of pages, posts and terms is, in the estimate's
	 * shape, so the reopened dialog names their types ("2 posts") before
	 * its estimate answers, as the Translations list tells it when it opens
	 * the dialog. Null for a selection by filter, or when an object is gone.
	 *
	 * @param array<mixed> $selection The stored selection.
	 * @return array{posts:int,terms:int,post_types:array<string,int>,taxonomies:array<string,int>}|null
	 */
	private static function counts_of( array $selection ): ?array {
		$objects = $selection['objects'] ?? null;

		if ( ! is_array( $objects ) || array() === $objects ) {
			return null;
		}

		$counts = array(
			'posts'      => 0,
			'terms'      => 0,
			'post_types' => array(),
			'taxonomies' => array(),
		);

		foreach ( $objects as $object ) {
			$kind = is_array( $object ) && is_string( $object['kind'] ?? null ) ? $object['kind'] : '';
			$id   = is_array( $object ) && is_numeric( $object['id'] ?? null ) ? (int) $object['id'] : 0;
			$type = self::type_of( $kind, $id );

			if ( '' === $type ) {
				return null;
			}

			if ( ObjectRef::POST === $kind ) {
				++$counts['posts'];
				$counts['post_types'][ $type ] = ( $counts['post_types'][ $type ] ?? 0 ) + 1;
			} else {
				++$counts['terms'];
				$counts['taxonomies'][ $type ] = ( $counts['taxonomies'][ $type ] ?? 0 ) + 1;
			}
		}

		return $counts;
	}

	/**
	 * The post type of a post or the taxonomy of a term; empty when it is
	 * gone or of another kind.
	 *
	 * @param string $kind `post` or `term`.
	 * @param int    $id   ID.
	 * @return string
	 */
	private static function type_of( string $kind, int $id ): string {
		if ( ObjectRef::POST === $kind ) {
			return (string) get_post_type( $id );
		}

		$term = ObjectRef::TERM === $kind && $id > 0 ? get_term( $id ) : null;

		return $term instanceof WP_Term ? $term->taxonomy : '';
	}
}
