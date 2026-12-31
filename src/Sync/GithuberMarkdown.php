<?php
/**
 * Works with WP Githuber MD while a post is saved.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sync;

use Githuber\Controller\Markdown as Controller;
use Githuber\Markdown\Converter;
use Githuber\Markdown\Feature_Detector;
use Githuber\Post\Post_Meta;
use Githuber\Post\Save_Handler;
use Githuber\Settings;
use SiteChorus\Security\Actor;
use SiteChorus\Security\HtmlFiltering;
use SiteChorus\Support\ServiceError;
use WP_Post;

/**
 * Markdown posts of Githuber MD: `post_content_filtered` holds the Markdown,
 * `post_content` the HTML that Githuber MD makes of it.
 *
 * Githuber MD does that with hooks on the save of a post. They are there
 * only in wp-admin, and there they take the text of every save for
 * Markdown, also the HTML of a post that only gets a new status and the
 * blocks of a copy. So SiteChorus does without them: it asks Githuber MD's
 * converter for the HTML (`fields()`) and saves both itself, with the hooks
 * away for that long (`without()`). The revisions WordPress makes of a
 * Markdown post meanwhile hold its Markdown.
 *
 * Versions 1 and 2 store a post in the same fields but have different
 * classes.
 */
final class GithuberMarkdown {

	/** WordPress's hooks on which Githuber MD changes or marks a post that is saved. */
	private const SAVE_HOOKS = array( 'content_save_pre', 'wp_insert_post_data', 'wp_insert_attachment_data', 'wp_insert_post' );

	/** How a character is written in a block of code that Githuber MD keeps, apart from its `&`. */
	private const ENCODED = array(
		'<' => '&lt;',
		'>' => '&gt;',
		'"' => '&quot;',
		"'" => '&#039;',
		'`' => '&#x60;',
	);

	/** What Githuber MD takes for a block of code, as in its parsers. */
	private const FENCE = '/^(\t*(?:`{3}|~{3}))([^`\n]+)?\n([\s\S]*?)\n(\\1)/m';

	/**
	 * The active version of Githuber MD, empty when it is not active.
	 *
	 * @return string
	 */
	public static function version(): string {
		$version = defined( 'GITHUBER_PLUGIN_VERSION' ) ? constant( 'GITHUBER_PLUGIN_VERSION' ) : '';

		return is_string( $version ) ? $version : '';
	}

	/**
	 * Whether Githuber MD is active, in a version whose classes SiteChorus
	 * knows.
	 *
	 * @return bool
	 */
	public static function is_active(): bool {
		return '' !== self::version() && ( class_exists( Converter::class ) || class_exists( Controller::class ) );
	}

	/**
	 * Whether posts of a type are edited in Markdown, as Githuber MD is set
	 * up. When someone takes a type out there, its posts are edited by their
	 * HTML from then on, and their Markdown stays behind.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function edits( string $post_type ): bool {
		if ( class_exists( Post_Meta::class ) ) {
			return in_array( $post_type, Post_Meta::supported_post_types( new Settings() ), true );
		}

		$types = githuber_get_option( 'enable_markdown_for_post_types', 'githuber_markdown' );

		/** This filter is documented in Githuber MD, src/Controllers/Markdown.php */
		return in_array( $post_type, (array) apply_filters( 'githuber_md_suppot_post_types', empty( $types ) ? array( 'post', 'page' ) : array_values( (array) $types ) ), true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Githuber MD's own list, with its spelling.
	}

	/**
	 * Have WordPress's own editor open a page that is not written in
	 * Markdown. Githuber MD's would take its blocks or its HTML for
	 * Markdown, or open the Markdown the page had long ago, and save that
	 * over it. A page without a text yet can be written in either.
	 *
	 * @param int $post_id The post.
	 */
	public static function stay_out_of( int $post_id ): void {
		$post = get_post( $post_id );

		if ( $post instanceof WP_Post && self::is_active() && '' !== trim( $post->post_content ) && self::edits( $post->post_type ) && 'no' !== get_post_meta( $post_id, ContentFormat::MARKDOWN_EDITOR_META, true ) ) {
			update_post_meta( $post_id, ContentFormat::MARKDOWN_EDITOR_META, 'no' );
		}
	}

	/**
	 * Run a save that Githuber MD must leave as it is. A revision that
	 * WordPress makes of a Markdown post gets the Markdown and Githuber MD's
	 * flag: without them, restoring it would make its HTML the post's
	 * Markdown.
	 *
	 * @template T
	 * @param callable():T $save The save.
	 * @return T What the save returned.
	 */
	public static function without( callable $save ): mixed {
		if ( ! self::is_active() ) {
			return $save();
		}

		$taken  = self::callbacks();
		$fields = static fn ( mixed $fields ): array => ( is_array( $fields ) ? $fields : array() ) + array( 'post_content_filtered' => 'Markdown' );
		$flag   = static function ( mixed $revision, mixed $post_id ): void {
			$post = get_post( (int) $post_id );
			$made = get_post( (int) $revision );

			// Not without Markdown in it: Githuber MD would restore an empty text.
			if ( $post instanceof WP_Post && ContentFormat::Markdown === ( new FormatDetector() )->declared( $post ) && '' !== (string) $made?->post_content_filtered ) {
				// Not update_post_meta(), which would write to the post itself.
				update_metadata( 'post', (int) $revision, ContentFormat::MARKDOWN_META, '1' );
			}
		};

		foreach ( $taken as list( $hook, $priority, $callback ) ) {
			remove_filter( $hook, $callback['function'], $priority );
		}

		add_filter( '_wp_post_revision_fields', $fields );
		add_action( '_wp_put_post_revision', $flag, 10, 2 );

		try {
			return $save();
		} finally {
			remove_filter( '_wp_post_revision_fields', $fields );
			remove_action( '_wp_put_post_revision', $flag );

			foreach ( $taken as list( $hook, $priority, $callback, $order ) ) {
				self::put_back( $hook, $priority, $callback, $order );
			}
		}
	}

	/**
	 * What a post gets for a Markdown text: the Markdown as Githuber MD
	 * keeps it, and the HTML Githuber MD makes of it.
	 *
	 * @param int    $post_id  The post.
	 * @param string $markdown Markdown.
	 * @param Actor  $actor    Who the save is for.
	 * @return array{post_content:string,post_content_filtered:string}
	 * @throws ServiceError `sitechorus_save_failed` when Githuber MD makes nothing of it, such as of a text too long for its patterns.
	 */
	public static function fields( int $post_id, string $markdown, Actor $actor ): array {
		$markdown = self::kept( $markdown );
		$html     = self::html( $markdown );

		if ( '' === trim( $html ) && '' !== trim( $markdown ) ) {
			$refusal = ServiceError::refused(
				'sitechorus_save_failed',
				/* translators: %d: Post ID. */
				sprintf( __( 'Githuber MD could not turn the Markdown of post %d into HTML. Nothing was changed.', 'sitechorus' ), $post_id ),
				array( 'reason' => 'markdown_not_rendered' )
			);
			throw $refusal;
		}

		return array(
			'post_content'          => ! HtmlFiltering::filters( $actor ) && self::filters_for_author( $post_id ) ? wp_kses_post( $html ) : $html,
			'post_content_filtered' => $markdown,
		);
	}

	/**
	 * Mark a post as Markdown that `fields()` were saved to, and have
	 * Githuber MD note what its page has to load, such as the colours of the
	 * languages in its code.
	 *
	 * @param int $post_id The post.
	 */
	public static function mark( int $post_id ): void {
		$html = (string) get_post( $post_id )?->post_content;

		if ( ! get_post_meta( $post_id, ContentFormat::MARKDOWN_META, true ) ) {
			update_post_meta( $post_id, ContentFormat::MARKDOWN_META, '1' );
		}

		if ( class_exists( Feature_Detector::class ) ) {
			Post_Meta::store_features( $post_id, ( new Feature_Detector( new Settings() ) )->detect( $html ) );
		} elseif ( class_exists( Controller::class ) ) {
			( new Controller() )->detect_code_languages( $post_id, $html );
		}
	}

	/**
	 * Markdown as Githuber MD keeps it: what stands in a block of code as
	 * HTML writes it, so WordPress's filters leave it alone. A text from
	 * `post_content_filtered` is written like that already and stays as it is.
	 *
	 * @param string $markdown Markdown.
	 * @return string
	 */
	public static function kept( string $markdown ): string {
		$converter = self::converter();

		if ( null === $converter ) {
			return $markdown;
		}

		$kept = preg_replace_callback(
			self::FENCE,
			static function ( array $block ) use ( $converter ): string {
				if ( false === strpbrk( $block[3], implode( '', array_keys( self::ENCODED ) ) ) ) {
					return $block[0];
				}

				// A block that is written like that in part keeps what is: Githuber MD would write its `&#039;` once more.
				if ( 1 === preg_match( '/&(?:lt|gt|quot|amp|#0?39|#x60);/', $block[3] ) ) {
					return $block[1] . $block[2] . "\n" . strtr( $block[3], self::ENCODED ) . "\n" . $block[4];
				}

				$kept = $converter->preserve_code_blocks( wp_slash( $block[0] ) );

				// Null for a block too long for the pattern, which then stays as it is.
				return is_string( $kept ) ? wp_unslash( $kept ) : $block[0];
			},
			$markdown
		);

		return is_string( $kept ) ? $kept : $markdown;
	}

	/**
	 * The HTML Githuber MD makes of a Markdown text, as its own save does.
	 *
	 * @param string $markdown Markdown as `kept()` gives it.
	 * @return string
	 */
	private static function html( string $markdown ): string {
		$converter = self::converter();

		if ( $converter instanceof Converter ) {
			// The parser is shared, and would go on counting the footnotes of the text before.
			Converter::reset();
			$html = $converter->to_html(
				$markdown,
				array(
					'unslash'            => false,
					'decode_code_blocks' => true,
				)
			);
			Converter::reset();
		} else {
			// Version 1 writes a block of code into the page as it stands, so it must not decode it, whatever its settings say.
			$html = $converter?->transform(
				$markdown,
				array(
					'unslash'            => false,
					'decode_code_blocks' => false,
				)
			);
		}//end if

		// How Githuber MD writes the `&#` of a code block until it has its HTML.
		return str_replace( '_!_!_', '&amp;#', (string) $html );
	}

	/**
	 * Githuber MD's converter, null without one that SiteChorus knows.
	 *
	 * @return Converter|Controller|null
	 */
	private static function converter(): Converter|Controller|null {
		return match ( true ) {
			! self::is_active() => null,
			class_exists( Converter::class ) => new Converter( new Settings() ),
			default => new Controller(),
		};
	}

	/**
	 * Whether version 2 takes HTML from a post that its author may not
	 * publish, whoever saves it: the Markdown is the author's, and could
	 * turn into HTML that WordPress never saw.
	 *
	 * @param int $post_id The post.
	 * @return bool
	 */
	private static function filters_for_author( int $post_id ): bool {
		$author = (int) get_post( $post_id )?->post_author;

		if ( ! class_exists( Converter::class ) || $author <= 0 || false === get_userdata( $author ) ) {
			return false;
		}

		/** This filter is documented in Githuber MD, src/post/class-save-handler.php */
		return (bool) apply_filters( 'githuber_md_filter_html_for_author', ! user_can( $author, 'unfiltered_html' ), $post_id, $author ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Githuber MD's own question.
	}

	/**
	 * Githuber MD's callbacks on the hooks of a save in this request.
	 *
	 * @return list<array{0:string,1:int,2:array{function:callable,accepted_args:int},3:list<string>}> Hook, priority, callback, and the names of all callbacks of that priority in their order.
	 */
	private static function callbacks(): array {
		global $wp_filter;

		$found = array();

		foreach ( self::SAVE_HOOKS as $hook ) {
			foreach ( isset( $wp_filter[ $hook ] ) ? $wp_filter[ $hook ]->callbacks : array() as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$function = $callback['function'];
					$object   = is_array( $function ) ? $function[0] : null;

					if ( ( $object instanceof Controller || $object instanceof Save_Handler ) && is_callable( $function ) ) {
						$found[] = array(
							$hook,
							(int) $priority,
							array(
								'function'      => $function,
								'accepted_args' => (int) $callback['accepted_args'],
							),
							array_map( 'strval', array_keys( $callbacks ) ),
						);
					}
				}
			}
		}

		return $found;
	}

	/**
	 * Add a callback again in the place it had among those of its priority.
	 *
	 * @param string   $hook     Hook.
	 * @param int      $priority Priority.
	 * @param array    $callback The callback and its number of arguments.
	 * @phpstan-param array{function:callable,accepted_args:int} $callback
	 * @param string[] $order    The names of all callbacks of the priority as they were.
	 */
	private static function put_back( string $hook, int $priority, array $callback, array $order ): void {
		global $wp_filter;

		add_filter( $hook, $callback['function'], $priority, $callback['accepted_args'] );

		$now = $wp_filter[ $hook ]->callbacks[ $priority ];

		$wp_filter[ $hook ]->callbacks[ $priority ] = array_replace( array_intersect_key( array_flip( $order ), $now ), $now );
	}
}
