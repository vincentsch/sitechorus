<?php
/**
 * Settings → Addresses.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Routing\Bases;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Seo\Indexability;
use SiteChorus\Seo\IndexNow;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsService;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Switcher\VisitorTexts;

/**
 * The Addresses tab: "Default version for search engines" (`x_default`),
 * "Tell search engines about changes" (`indexnow`, with the last send, the
 * key file and why nothing or only launches are sent), "Translated address
 * parts" per language (`bases`, with the main language's values as
 * placeholders) and "Suggest the visitor's language" (`suggestion`: on or
 * off, the position and each language's sentence with a preview).
 */
final class SettingsAddresses {

	public const TAB = 'addresses';

	/**
	 * The `x_default` choice that stands for the main language (null).
	 */
	private const MAIN = 'main';

	/**
	 * Handle the tab's form: "Default version for search engines", "Tell
	 * search engines about changes", "Translated address parts" (the whole
	 * entry of every language on the form, only the parts with a value) and
	 * "Suggest the visitor's language" (each language's sentence; empty goes
	 * back to the default), in one change. The nonce and the capability are
	 * checked before the form is read.
	 *
	 * @return string|null Address to redirect to, null to render the screen.
	 */
	public static function handle(): ?string {
		if ( ! isset( $_POST[ SettingsForm::nonce_field( self::TAB ) ] ) ) {
			return null;
		}

		check_admin_referer( SettingsForm::nonce_action( self::TAB ), SettingsForm::nonce_field( self::TAB ) );

		if ( ! current_user_can( Capabilities::MANAGE ) ) {
			SettingsForm::refuse();
		}

		$choice    = isset( $_POST['x_default'] ) && is_string( $_POST['x_default'] ) ? sanitize_key( wp_unslash( $_POST['x_default'] ) ) : self::MAIN;
		$indexnow  = array( 'enabled' => isset( $_POST['indexnow_enabled'] ) );
		$changes   = array(
			'x_default' => self::MAIN === $choice ? null : $choice,
			'indexnow'  => $indexnow,
		);
		$submitted = array(
			'x_default' => $choice,
			'indexnow'  => $indexnow,
		);

		if ( isset( $_POST['bases'] ) && is_array( $_POST['bases'] ) ) {
			$posted = map_deep( wp_unslash( $_POST['bases'] ), 'sanitize_text_field' );
			$bases  = array();

			foreach ( is_array( $posted ) ? $posted : array() as $edition => $values ) {
				$values = is_array( $values ) ? $values : array();
				$entry  = array();

				foreach ( Settings::TYPE_BASES as $group ) {
					foreach ( is_array( $values[ $group ] ?? null ) ? $values[ $group ] : array() as $name => $value ) {
						$value = is_string( $value ) ? trim( $value ) : '';

						if ( '' !== $value ) {
							$entry[ $group ][ (string) $name ] = $value;
						}
					}
				}

				foreach ( Settings::SINGLE_BASES as $single ) {
					$value = is_string( $values[ $single ] ?? null ) ? trim( $values[ $single ] ) : '';

					if ( '' !== $value ) {
						$entry[ $single ] = $value;
					}
				}

				$bases[ (string) $edition ] = $entry;
			}//end foreach

			$changes['bases']   = $bases;
			$submitted['bases'] = $bases;
		}//end if

		$position = isset( $_POST['suggestion_position'] ) && is_string( $_POST['suggestion_position'] ) ? sanitize_key( wp_unslash( $_POST['suggestion_position'] ) ) : 'bottom';
		$posted   = isset( $_POST['suggestion_texts'] ) && is_array( $_POST['suggestion_texts'] ) ? map_deep( wp_unslash( $_POST['suggestion_texts'] ), 'sanitize_text_field' ) : array();
		$texts    = array();

		foreach ( is_array( $posted ) ? $posted : array() as $edition => $message ) {
			$message = is_string( $message ) ? trim( $message ) : '';

			$texts[ (string) $edition ] = array( 'message' => '' === $message ? null : $message );
		}

		$changes['suggestion']   = array(
			'enabled'  => isset( $_POST['suggestion_enabled'] ),
			'position' => $position,
			'texts'    => $texts,
		);
		$submitted['suggestion'] = $changes['suggestion'];

		if ( ! SettingsForm::complete( self::TAB, $submitted, isset( $_POST['settings_complete'] ) ) ) {
			return null;
		}

		return SettingsForm::save( self::TAB, $changes, $submitted );
	}

	/**
	 * Render the tab.
	 */
	public static function render(): void {
		$settings = ( new SettingsService() )->get( Actor::current() );
		$registry = new EditionRegistry();
		$main     = $registry->main();
		$others   = array_values( array_filter( $registry->all(), static fn ( Edition $edition ): bool => $edition->id !== $main->id ) );

		SettingsForm::open( self::TAB );
		self::render_x_default( $settings, $main, $others );
		self::render_indexnow( $settings );
		self::render_bases( $settings, $others );
		self::render_suggestion( $settings, $registry->all() );
		SettingsForm::close( self::TAB );
	}

	/**
	 * "Default version for search engines": the main language, any live
	 * language, any hidden language (after the live ones, applying once it
	 * goes live), or none.
	 *
	 * @param array<string,mixed> $settings Settings as `GET /settings` returns them.
	 * @param Edition             $main     Main language.
	 * @param array               $others Other languages.
	 * @phpstan-param list<Edition> $others
	 */
	private static function render_x_default( array $settings, Edition $main, array $others ): void {
		$submitted = SettingsForm::submitted( self::TAB );
		$stored    = is_string( $settings['x_default'] ?? null ) ? $settings['x_default'] : self::MAIN;
		$selected  = is_string( $submitted['x_default'] ?? null ) ? $submitted['x_default'] : $stored;
		$choices   = array(
			array(
				'value' => self::MAIN,
				/* translators: %s: Main language name, such as "German". */
				'title' => sprintf( __( '%s (main language)', 'sitechorus' ), $main->name ),
			),
		);

		foreach ( $others as $edition ) {
			if ( $edition->is_live() ) {
				$choices[] = array(
					'value' => $edition->id,
					'title' => $edition->name,
				);
			}
		}

		// Hidden languages after the live ones: links name only live versions, so the choice applies at the launch.
		foreach ( $others as $edition ) {
			if ( ! $edition->is_live() ) {
				$choices[] = array(
					'value' => $edition->id,
					/* translators: %s: Language name, such as "English". */
					'title' => sprintf( __( '%s (hidden)', 'sitechorus' ), $edition->name ),
					/* translators: %s: Language name, such as "English". */
					'help'  => sprintf( __( 'Applies when %1$s goes live. Until then, pages have no x-default link.', 'sitechorus' ), $edition->name ),
				);
			}
		}

		$choices[] = array(
			'value' => Settings::X_DEFAULT_NONE,
			'title' => __( 'None', 'sitechorus' ),
			'help'  => __( 'Search engines choose a version themselves.', 'sitechorus' ),
		);

		Ui::padded_card_start( __( 'Default version for search engines', 'sitechorus' ), 'sitechorus-settings-x-default-title' );
		echo '<div class="sc-stack">';
		SettingsForm::choices(
			'x_default',
			__( 'Default version for search engines', 'sitechorus' ),
			$choices,
			$selected,
			__( 'Which version search engines show to people whose language you do not have (x-default).', 'sitechorus' ),
			SettingsForm::error( self::TAB, 'x_default' )
		);
		echo '</div>';
		Ui::card_end();
	}

	/**
	 * "Tell search engines about changes": the IndexNow setting and, while
	 * it is on, the last send (or "Nothing sent yet."), the key file and
	 * why SiteChorus sends nothing or only launches.
	 *
	 * @param array<string,mixed> $settings Settings as `GET /settings` returns them.
	 */
	private static function render_indexnow( array $settings ): void {
		$submitted = SettingsForm::submitted( self::TAB );
		$state     = is_array( $settings['indexnow'] ?? null ) ? $settings['indexnow'] : array();
		$checked   = is_array( $submitted['indexnow'] ?? null ) ? true === ( $submitted['indexnow']['enabled'] ?? false ) : true === ( $state['enabled'] ?? false );

		Ui::padded_card_start( __( 'Tell search engines about changes', 'sitechorus' ), 'sitechorus-settings-indexnow-title' );
		echo '<div class="sc-stack">';
		SettingsForm::checkbox(
			'indexnow_enabled',
			'sitechorus-indexnow-enabled',
			__( 'Tell search engines about new and changed pages (IndexNow)', 'sitechorus' ),
			$checked,
			__( 'Bing and other search engines that use IndexNow learn about new and changed pages within minutes instead of on their next visit. SiteChorus sends only the addresses of public pages in live languages.', 'sitechorus' ),
			SettingsForm::error( self::TAB, 'indexnow' )
		);

		if ( true === ( $state['enabled'] ?? false ) ) {
			$last = is_array( $state['last'] ?? null ) ? $state['last'] : null;

			echo '<p>' . esc_html( is_string( $last['sentence'] ?? null ) ? $last['sentence'] : __( 'Nothing sent yet.', 'sitechorus' ) ) . '</p>';

			if ( is_string( $state['key_url'] ?? null ) && IndexNow::can_serve_key_file() ) {
				/* translators: %s: Address of the key file, as a link. */
				echo '<p class="sc-muted sc-key-file">' . wp_kses( sprintf( __( 'Key file: %s', 'sitechorus' ), '<a href="' . esc_url( $state['key_url'] ) . '">' . esc_html( $state['key_url'] ) . '</a>' ), array( 'a' => array( 'href' => array() ) ) ) . '</p>';
			}

			if ( Indexability::discouraged() ) {
				Ui::callout( 'warn', IndexNow::discouraged_sentence(), admin_url( 'options-reading.php' ), __( 'Open reading settings', 'sitechorus' ) );
			} elseif ( ! IndexNow::can_serve_key_file() ) {
				Ui::callout( 'warn', IndexNow::plain_addresses_sentence(), admin_url( 'options-permalink.php' ), __( 'Open permalink settings', 'sitechorus' ) );
			} elseif ( is_string( $state['other_sender'] ?? null ) ) {
				Ui::callout( 'subtle', IndexNow::sender_sentence( $state['other_sender'] ) );
			}
		}//end if

		echo '</div>';
		Ui::card_end();
	}

	/**
	 * "Translated address parts" per language other than the main one.
	 *
	 * @param array<string,mixed> $settings Settings as `GET /settings` returns them.
	 * @param array               $others Other languages.
	 * @phpstan-param list<Edition> $others
	 */
	private static function render_bases( array $settings, array $others ): void {
		$submitted = SettingsForm::submitted( self::TAB );
		$stored    = (array) ( $settings['bases'] ?? array() );
		$main      = ( new Bases( ( new SettingsStore() )->get(), true ) )->main_bases();

		Ui::padded_card_start( __( 'Translated address parts', 'sitechorus' ), 'sitechorus-settings-bases-title' );

		if ( array() === $others ) {
			SettingsGeneral::no_languages( __( 'Each language you add can have its own words in addresses here.', 'sitechorus' ) );
			Ui::card_end();
			return;
		}

		$example = Labels::example_prefix();
		/* translators: 1: An address, such as "/de/category/", 2: The same address with a translated word, such as "/de/topics/". */
		echo '<p class="sc-muted">' . esc_html( sprintf( __( '%1$s becomes %2$s for example. Old addresses redirect.', 'sitechorus' ), $example . 'category/', $example . 'topics/' ) ) . '</p>';

		if ( false === ( $settings['bases_active'] ?? true ) ) {
			Ui::callout( 'subtle', __( 'Readable addresses are off, so these words do nothing until you turn them on.', 'sitechorus' ), admin_url( 'options-permalink.php' ), __( 'Open permalink settings', 'sitechorus' ) );
		}

		echo '<div class="sc-stack">';

		foreach ( $others as $edition ) {
			$values = is_array( $submitted['bases'] ?? null ) ? (array) ( $submitted['bases'][ $edition->id ] ?? array() ) : self::to_array( $stored[ $edition->id ] ?? array() );
			$path   = 'bases.' . $edition->id;

			echo '<fieldset class="sc-settings-group"><legend class="sc-label">' . esc_html( $edition->name ) . '</legend>';

			$problem = SettingsForm::error( self::TAB, $path );

			if ( '' !== $problem ) {
				echo '<p class="sc-error">' . esc_html( $problem ) . '</p>';
			}

			self::render_front( $edition, is_string( $values['front'] ?? null ) ? $values['front'] : '', $main['front'] ?? array() );

			echo '<div class="sc-field-row">';

			foreach ( $main as $key => $paths ) {
				if ( 'front' === $key ) {
					continue;
				}

				$parts = explode( '.', $key, 2 );
				$name  = 'bases[' . $edition->id . '][' . implode( '][', $parts ) . ']';
				$value = 2 === count( $parts ) ? ( $values[ $parts[0] ][ $parts[1] ] ?? '' ) : ( $values[ $parts[0] ] ?? '' );

				SettingsForm::input(
					$name,
					SettingsForm::id( 'bases', $edition->id, ...$parts ),
					self::base_label( $parts[0], $parts[1] ?? '' ),
					is_string( $value ) ? $value : '',
					array(
						'error'      => SettingsForm::error( self::TAB, $path . '.' . $key ),
						'attributes' => array(
							'placeholder' => (string) ( $paths[0] ?? '' ),
							'maxlength'   => '100',
						),
					)
				);
			}//end foreach

			echo '</div></fieldset>';
		}//end foreach

		echo '</div>';
		Ui::card_end();
	}

	/**
	 * "Suggest the visitor's language": on or off, the position, and the
	 * sentence of every language with its preview.
	 *
	 * @param array<string,mixed> $settings Settings as `GET /settings` returns them.
	 * @param array               $editions Every language.
	 * @phpstan-param list<Edition> $editions
	 */
	private static function render_suggestion( array $settings, array $editions ): void {
		$submitted    = SettingsForm::submitted( self::TAB );
		$stored       = is_array( $settings['suggestion'] ?? null ) ? $settings['suggestion'] : array();
		$values       = is_array( $submitted['suggestion'] ?? null ) ? $submitted['suggestion'] : $stored;
		$texts        = (array) ( $values['texts'] ?? array() );
		$stored_texts = (array) ( $stored['texts'] ?? array() );

		Ui::padded_card_start( __( 'Suggest the visitor\'s language', 'sitechorus' ), 'sitechorus-settings-suggestion-title' );
		echo '<p class="sc-muted">' . esc_html__( 'Shown once after the page loads to visitors whose browser prefers another of your languages. Never a redirect, never for search engines.', 'sitechorus' ) . '</p>';
		echo '<div class="sc-stack">';
		SettingsForm::checkbox( 'suggestion_enabled', 'sitechorus-suggestion-enabled', __( 'Suggest the visitor\'s language', 'sitechorus' ), true === ( $values['enabled'] ?? false ), '', SettingsForm::error( self::TAB, 'suggestion.enabled' ) );
		SettingsForm::select(
			'suggestion_position',
			'sitechorus-suggestion-position',
			__( 'Position', 'sitechorus' ),
			array(
				'top'    => __( 'Top', 'sitechorus' ),
				'bottom' => __( 'Bottom', 'sitechorus' ),
			),
			is_string( $values['position'] ?? null ) ? $values['position'] : 'bottom',
			'',
			SettingsForm::error( self::TAB, 'suggestion.position' )
		);

		if ( count( $editions ) > 1 ) {
			echo '<fieldset class="sc-settings-group"><legend class="sc-label">' . esc_html__( 'Sentence per language', 'sitechorus' ) . '</legend><div class="sc-stack">';

			foreach ( $editions as $edition ) {
				$own     = (array) ( $texts[ $edition->id ] ?? array() );
				$message = is_string( $own['message'] ?? null ) ? $own['message'] : '';
				$default = VisitorTexts::defaults( $edition );
				$saved   = (array) ( $stored_texts[ $edition->id ] ?? array() );
				$changed = is_string( $saved['message'] ?? null ) && '' !== $saved['message'];
				$preview = $changed ? (string) $saved['message'] : (string) ( $default['message'] ?? '' );
				$lang    = $changed ? $edition->language : (string) ( $default['lang'] ?? $edition->language );
				$dir     = $changed ? $edition->direction : (string) ( $default['dir'] ?? $edition->direction );
				$id      = SettingsForm::id( 'suggestion', $edition->id, 'message' );

				SettingsForm::input(
					'suggestion_texts[' . $edition->id . ']',
					$id,
					/* translators: %s: Language name, such as "English". */
					sprintf( __( 'Suggesting %s', 'sitechorus' ), $edition->name ),
					$message,
					array(
						'error'      => trim( SettingsForm::error( self::TAB, 'suggestion.texts.' . $edition->id . '.message' ) . ' ' . SettingsForm::error( self::TAB, 'suggestion.texts.' . $edition->id ) ),
						'attributes' => array(
							'placeholder' => (string) ( $default['message'] ?? '' ),
							'maxlength'   => (string) Settings::SUGGESTION_TEXT_LIMIT,
							'lang'        => $edition->language,
							'dir'         => $edition->direction,
						),
					)
				);
				echo '<p class="sc-suggestion-preview"><span class="sc-kind">' . esc_html__( 'Preview', 'sitechorus' ) . '</span> <span lang="' . esc_attr( $lang ) . '" dir="' . esc_attr( $dir ) . '">' . esc_html( $preview ) . '</span></p>';
			}//end foreach

			echo '</div></fieldset>';
		}//end if

		echo '</div>';
		Ui::card_end();
	}

	/**
	 * A language's first row, "Start of post addresses": the translation of
	 * the fixed words at the start of the permalink structure, with the main
	 * words as placeholder and an example from the site's own structure and
	 * the language's own address. Shown only when the structure starts with
	 * fixed words and readable addresses are on; otherwise the stored value
	 * is posted in a hidden field, because saving rebuilds the language's
	 * whole entry from the form.
	 *
	 * @param Edition $edition Language.
	 * @param string  $value   The value to show: submitted, else stored.
	 * @param array   $main    The main front, a list of one or none.
	 * @phpstan-param list<string> $main
	 */
	private static function render_front( Edition $edition, string $value, array $main ): void {
		$name  = 'bases[' . $edition->id . '][front]';
		$front = (string) ( $main[0] ?? '' );

		if ( '' === $front || ! Bases::current()->active() ) {
			if ( '' !== $value ) {
				echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" />';
			}

			return;
		}

		$urls  = EditionUrls::current();
		$slash = str_ends_with( (string) get_option( 'permalink_structure' ), '/' ) ? '/' : '';
		$word  = '' !== $value ? $value : ( 'topic' === $front ? 'subject' : 'topic' );
		$from  = trailingslashit( EditionUrls::path_of( $urls->home( $urls->document()->main() ) ) ) . $front . '/my-post' . $slash;
		$to    = trailingslashit( EditionUrls::path_of( $urls->home( $edition ) ) ) . $word . '/my-post' . $slash;

		echo '<div class="sc-field-row">';
		SettingsForm::input(
			$name,
			SettingsForm::id( 'bases', $edition->id, 'front' ),
			self::base_label( 'front', '' ),
			$value,
			array(
				/* translators: 1: A post address, such as "/thema/my-post/", 2: The same address in a language, such as "/en/topic/my-post/". */
				'help'       => sprintf( __( '%1$s becomes %2$s for example. Archives whose addresses start with it follow. Old addresses redirect.', 'sitechorus' ), $from, $to ),
				'error'      => SettingsForm::error( self::TAB, 'bases.' . $edition->id . '.front' ),
				'attributes' => array(
					'placeholder' => $front,
					'maxlength'   => '100',
				),
			)
		);
		echo '</div>';
	}

	/**
	 * The label of an address part: "Category base", "Author base",
	 * "Search word", "Page word", "Start of post addresses".
	 *
	 * @param string $group `taxonomies`, `post_types`, `author`, `search`, `page` or `front`.
	 * @param string $name  Taxonomy or post type.
	 * @return string
	 */
	private static function base_label( string $group, string $name ): string {
		if ( 'taxonomies' === $group || 'post_types' === $group ) {
			$object = 'taxonomies' === $group ? get_taxonomy( $name ) : get_post_type_object( $name );
			$label  = is_object( $object ) && is_string( $object->labels->singular_name ?? null ) ? $object->labels->singular_name : $name;

			/* translators: %s: Name of a category kind or content type, such as "Category" or "Product". */
			return sprintf( __( '%s base', 'sitechorus' ), $label );
		}

		return match ( $group ) {
			'author' => __( 'Author base', 'sitechorus' ),
			'search' => __( 'Search word', 'sitechorus' ),
			'front'  => __( 'Start of post addresses', 'sitechorus' ),
			default  => __( 'Page word', 'sitechorus' ),
		};
	}

	/**
	 * An edition's bases from `GET /settings` (objects) as arrays.
	 *
	 * @param mixed $entry Bases of an edition.
	 * @return array<string,mixed>
	 */
	private static function to_array( mixed $entry ): array {
		$entry = (array) $entry;

		foreach ( Settings::TYPE_BASES as $group ) {
			if ( isset( $entry[ $group ] ) ) {
				$entry[ $group ] = (array) $entry[ $group ];
			}
		}

		return $entry;
	}
}
