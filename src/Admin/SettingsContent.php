<?php
/**
 * Settings → Content.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Admin;

use SiteChorus\Content\FieldRules;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Markets\MarketTerms;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Settings\SettingsService;
use WP_Error;

/**
 * The Content tab: "What gets translated" (`translatable_post_types` and
 * `translatable_taxonomies`, every public kind with its count, and under
 * their own heading "Site parts", the templates, template parts, synced
 * patterns and navigation menus that are translated but not counted as
 * content; WooCommerce's products and their categories, tags, brands and
 * attributes come last, not checked by default, with the sentence on what a
 * translation of them does not get; a choice equal to the defaults is saved
 * as the defaults, so kinds a plugin adds later are translated too), "Market pages"
 * (`market_page_post_types` and `market_page_taxonomies`, while a language
 * has market details: the kinds of pages and the archives market languages
 * show at their own address until they have their own version) and
 * "Custom fields" (`translatable_meta_keys`,
 * `copied_meta_keys` and `ignored_meta_keys` in one change: each field is
 * translated, copied to translations, or left alone).
 *
 * Rules a theme's or plugin's `wpml-config.xml` supplies (`rule_sources`)
 * show with a quiet note, "From Garden Shop Extras's WPML settings". A
 * file rule saved unchanged is not written into the settings; changing it
 * makes it the person's own.
 */
final class SettingsContent {

	public const TAB = 'content';

	/**
	 * The choices of a custom field.
	 */
	private const FIELD_CHOICES = array( 'translate', 'copy', 'leave' );

	/**
	 * Handle the tab's form: "What gets translated" and "Custom fields"
	 * (the fields to translate and the fields to copy, from every row with
	 * a name) in one change. The nonce and the capability are checked
	 * before the form is read.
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

		$post_types = isset( $_POST['translatable_post_types'] ) && is_array( $_POST['translatable_post_types'] ) ? array_values( array_map( 'sanitize_key', wp_unslash( $_POST['translatable_post_types'] ) ) ) : array();
		// "Market pages" posts its marker only when it was shown, so a tab without the card leaves the setting alone.
		$market     = isset( $_POST['market_pages_shown'] ) && '1' === $_POST['market_pages_shown'];
		$market_set = array(
			'market_page_post_types' => isset( $_POST['market_page_post_types'] ) && is_array( $_POST['market_page_post_types'] ) ? array_values( array_map( 'sanitize_key', wp_unslash( $_POST['market_page_post_types'] ) ) ) : array(),
			'market_page_taxonomies' => isset( $_POST['market_page_taxonomies'] ) && is_array( $_POST['market_page_taxonomies'] ) ? array_values( array_map( 'sanitize_key', wp_unslash( $_POST['market_page_taxonomies'] ) ) ) : array(),
		);
		$taxonomies = isset( $_POST['translatable_taxonomies'] ) && is_array( $_POST['translatable_taxonomies'] ) ? array_values( array_map( 'sanitize_key', wp_unslash( $_POST['translatable_taxonomies'] ) ) ) : array();
		$posted     = isset( $_POST['meta'] ) && is_array( $_POST['meta'] ) ? map_deep( wp_unslash( $_POST['meta'] ), 'sanitize_text_field' ) : array();
		$keep       = isset( $_POST['keep'] ) && is_array( $_POST['keep'] ) ? map_deep( wp_unslash( $_POST['keep'] ), 'sanitize_key' ) : array();
		$kept       = array(
			'post'     => self::kept( is_array( $keep['post'] ?? null ) ? $keep['post'] : array(), $post_types ),
			'taxonomy' => self::kept( is_array( $keep['taxonomy'] ?? null ) ? $keep['taxonomy'] : array(), $taxonomies ),
		);
		$rows       = array();
		$translated = array();
		$copied     = array();
		$ignored    = array();
		$from_files = ( new FieldRules() )->from_files();
		$positions  = array(
			'translatable_meta_keys' => array(),
			'copied_meta_keys'       => array(),
			'ignored_meta_keys'      => array(),
		);

		foreach ( is_array( $posted ) ? $posted : array() as $row ) {
			$key    = is_array( $row ) && is_string( $row['key'] ?? null ) ? trim( $row['key'] ) : '';
			$choice = is_array( $row ) && in_array( $row['choice'] ?? null, self::FIELD_CHOICES, true ) ? (string) $row['choice'] : 'translate';

			if ( '' === $key ) {
				continue;
			}

			$index  = count( $rows );
			$rows[] = array(
				'key'    => $key,
				'choice' => $choice,
			);

			// A file's rule left as it was stays the file's.
			if ( isset( $from_files[ $key ] ) && self::rule_of( $choice ) === $from_files[ $key ]['rule'] ) {
				continue;
			}

			if ( 'translate' === $choice ) {
				$positions['translatable_meta_keys'][ count( $translated ) ] = $index;
				$translated[] = $key;
			} elseif ( 'copy' === $choice ) {
				$positions['copied_meta_keys'][ count( $copied ) ] = $index;
				$copied[] = $key;
			} else {
				$positions['ignored_meta_keys'][ count( $ignored ) ] = $index;
				$ignored[] = $key;
			}
		}//end foreach

		$submitted = array(
			'post_types'   => $post_types,
			'taxonomies'   => $taxonomies,
			'kept'         => $kept,
			'rows'         => $rows,
			'positions'    => $positions,
			'market_pages' => $market_set,
		);

		if ( ! SettingsForm::complete( self::TAB, $submitted, isset( $_POST['settings_complete'] ) ) ) {
			return null;
		}

		return SettingsForm::save(
			self::TAB,
			array(
				'translatable_post_types' => self::same( $post_types, self::default_post_types() ) ? null : $post_types,
				'translatable_taxonomies' => self::same( $taxonomies, self::default_taxonomies() ) ? null : $taxonomies,
				'untranslated_post_types' => $kept['post'],
				'untranslated_taxonomies' => $kept['taxonomy'],
				'translatable_meta_keys'  => $translated,
				'copied_meta_keys'        => $copied,
				'ignored_meta_keys'       => $ignored,
			) + ( $market ? $market_set : array() ),
			$submitted
		);
	}

	/**
	 * The kinds a form keeps in the main language: those whose choice is
	 * "Keep in …" and that are still translated.
	 *
	 * @param array $choices Choice by type name.
	 * @phpstan-param array<mixed> $choices
	 * @param array $checked Types checked as translated.
	 * @phpstan-param list<string> $checked
	 * @return list<string>
	 */
	private static function kept( array $choices, array $checked ): array {
		$kept = array();

		foreach ( $choices as $type => $choice ) {
			if ( 'keep' === $choice && in_array( (string) $type, $checked, true ) ) {
				$kept[] = (string) $type;
			}
		}

		return $kept;
	}

	/**
	 * Render the tab.
	 */
	public static function render(): void {
		$settings = ( new SettingsService() )->get( Actor::current() );

		SettingsForm::open( self::TAB );
		self::render_types( $settings );
		self::render_market_pages( $settings );
		self::render_fields( $settings );
		SettingsForm::close( self::TAB );
	}

	/**
	 * "Market pages" (`ux.md` 5.14), only while a language has market
	 * details: a checkbox per translated public kind of content and one per
	 * translated public taxonomy, named as WordPress names them, for the
	 * pages and the archives market languages show at their own address
	 * until they have their own version; then the languages that show market
	 * pages, or the sentence that none does yet with the link to the page of
	 * the first language that could. A hidden field tells the handler the
	 * card was shown, so unchecking every box saves none.
	 *
	 * @param array<string,mixed> $settings Settings as `GET /settings` returns them.
	 */
	private static function render_market_pages( array $settings ): void {
		$document = ( new EditionRegistry() )->document();

		if ( ! MarketPages::site_has_markets( $document ) ) {
			return;
		}

		$markets   = MarketPages::markets( $document );
		$candidate = null;

		foreach ( $document->all() as $edition ) {
			if ( null === $candidate && null !== $edition->market && ! $document->is_main( $edition->id ) ) {
				$candidate = $edition;
			}
		}

		$example    = $markets[0] ?? $candidate;
		$types      = self::market_pages_chosen( $settings, 'market_page_post_types' );
		$taxonomies = self::market_pages_chosen( $settings, 'market_page_taxonomies' );

		Ui::padded_card_start( __( 'Market pages', 'sitechorus' ), 'sitechorus-market-pages-title' );
		echo '<p class="sc-muted" id="sitechorus-market-page-post-types-help">' . esc_html( self::market_pages_help( $example ) ) . '</p>';
		echo '<input type="hidden" name="market_pages_shown" value="1" />';

		self::render_market_kinds( 'market_page_post_types', __( 'Kinds of pages', 'sitechorus' ), '', self::market_page_types( $types ), $types );
		self::render_market_kinds(
			'market_page_taxonomies',
			__( 'Archives of', 'sitechorus' ),
			null === $example
				? __( 'An archive is shown in a market only while something in it is shown there.', 'sitechorus' )
				/* translators: %s: Language name, such as "German (Austria)". */
				: sprintf( __( 'An archive is shown in %s only while something in it is shown there.', 'sitechorus' ), $example->name ),
			self::market_page_taxonomies( $taxonomies ),
			$taxonomies
		);

		if ( array() !== $markets ) {
			echo '<p class="sc-label">' . esc_html__( 'Languages that show market pages', 'sitechorus' ) . '</p><ul class="sc-settings-list">';

			foreach ( $markets as $market ) {
				/* translators: 1: Language name, such as "German (Austria)", 2: Its address, such as "example.com/at/". */
				echo '<li>' . esc_html( sprintf( __( '%1$s at %2$s', 'sitechorus' ), $market->name, Labels::readable_address( EditionUrls::current()->home( $market ) ) ) ) . '</li>';
			}

			echo '</ul>';
		} elseif ( null !== $candidate ) {
			/* translators: 1: The choice "Show the original as a market page", 2: Language name, such as "German (Austria)". */
			echo '<p>' . esc_html( sprintf( __( 'No language shows market pages yet. Choose "%1$s" on the page of %2$s.', 'sitechorus' ), Labels::content_policy( 'market_pages' ), $candidate->name ) ) . ' ';
			Ui::link(
				Screens::url(
					Screens::LANGUAGES,
					array(
						'view'    => 'edit',
						'edition' => $candidate->id,
					)
				),
				/* translators: %s: Language name, such as "German (Austria)". */
				sprintf( __( 'Open %s', 'sitechorus' ), $candidate->name ),
				'link'
			);
			echo '</p>';
		} else {
			echo '<p>' . esc_html__( 'No language shows market pages yet. Only a language other than the main one can, once it has market details.', 'sitechorus' ) . ' ';
			Ui::link( Screens::url( Screens::LANGUAGES ), __( 'Open Languages', 'sitechorus' ), 'link' );
			echo '</p>';
		}//end if

		Ui::card_end();
	}

	/**
	 * What a setting of "Market pages" holds: what the person just sent, else
	 * the stored choice.
	 *
	 * @param array<string,mixed> $settings Settings as `GET /settings` returns them.
	 * @param string              $field    Field of the settings.
	 * @return list<string>
	 */
	private static function market_pages_chosen( array $settings, string $field ): array {
		$submitted = SettingsForm::submitted( self::TAB );
		$sent      = is_array( $submitted['market_pages'] ?? null ) ? $submitted['market_pages'] : array();
		$chosen    = $sent[ $field ] ?? $settings[ $field ] ?? null;

		return is_array( $chosen ) ? array_values( array_map( 'strval', $chosen ) ) : array();
	}

	/**
	 * One group of checkboxes of "Market pages"; nothing when there is no
	 * kind to choose.
	 *
	 * @param string   $field  Field of the settings.
	 * @param string   $legend The group's name.
	 * @param string   $help   Help under the checkboxes, or empty when the card's help says it.
	 * @param string[] $kinds  Post types or taxonomies offered.
	 * @phpstan-param list<string> $kinds
	 * @param string[] $chosen Those checked.
	 * @phpstan-param list<string> $chosen
	 */
	private static function render_market_kinds( string $field, string $legend, string $help, array $kinds, array $chosen ): void {
		if ( array() === $kinds ) {
			return;
		}

		$id    = 'sitechorus-' . str_replace( '_', '-', $field );
		$kind  = 'market_page_taxonomies' === $field ? 'term' : 'post';
		$error = SettingsForm::error( self::TAB, $field );

		echo '<fieldset class="sc-settings-group" aria-describedby="' . esc_attr( $id . '-help' ) . '"><legend class="sc-label">' . esc_html( $legend ) . '</legend><div class="sc-checks">';

		foreach ( $kinds as $type ) {
			$type_id = $id . '-' . sanitize_html_class( $type );

			echo '<label for="' . esc_attr( $type_id ) . '"><input type="checkbox" id="' . esc_attr( $type_id ) . '" name="' . esc_attr( $field ) . '[]" value="' . esc_attr( $type ) . '"' . checked( in_array( $type, $chosen, true ), true, false );
			SettingsForm::described( $id, '', $error );
			echo ' /> <span>' . esc_html( Labels::content_type( $kind, $type ) ) . '</span></label>';
		}

		echo '</div>';
		Ui::field_messages( $id, $help, $error );
		echo '</fieldset>';
	}

	/**
	 * The taxonomies whose archives can be market pages: translated, public
	 * ones and those of WooCommerce's products, translated or not; and any
	 * chosen one, so a refusal shows what was sent.
	 *
	 * @param string[] $chosen Chosen taxonomies.
	 * @phpstan-param list<string> $chosen
	 * @return list<string>
	 */
	private static function market_page_taxonomies( array $chosen ): array {
		return array_values( array_unique( array_merge( MarketTerms::offered(), array_filter( $chosen, 'taxonomy_exists' ) ) ) );
	}

	/**
	 * The help of "Market pages", with a market language as the example
	 * and the languages whose address other pages keep, nearest first.
	 *
	 * @param Edition|null $example A language with market details, not the main one.
	 * @return string
	 */
	private static function market_pages_help( ?Edition $example ): string {
		if ( null === $example ) {
			return __( 'A market language shows these kinds of pages at its own address with its own details, until it has its own version. Other pages and posts stay at their original address.', 'sitechorus' );
		}

		$document  = ( new EditionRegistry() )->document();
		$stand_ins = array_map( static fn ( string $id ): string => $document->get( $id )->name, MarketPages::stand_ins( $example, $document, true ) );
		$stand_in  = array() === $stand_ins ? Labels::base_language_name( $example, $document ) : Labels::language_alternatives( $stand_ins );

		/* translators: 1: Language name, such as "German (Austria)", 2: Name of the language whose pages it shows, such as "German", or "German (Austria) or German". */
		return sprintf( __( 'A market language such as %1$s shows these kinds of pages at its own address with its own details, until it has its own version. Other pages and posts stay at their %2$s address.', 'sitechorus' ), $example->name, $stand_in );
	}

	/**
	 * The kinds of content that can be market pages: translated, public
	 * post types and WooCommerce's products, translated or not, never media
	 * files or the parts a site is built from; and any chosen one, so a
	 * refusal shows what was sent.
	 *
	 * @param array $chosen Chosen post types.
	 * @phpstan-param list<string> $chosen
	 * @return list<string>
	 */
	private static function market_page_types( array $chosen ): array {
		$types = array();

		foreach ( array_unique( array_merge( ( new TranslatableTypes() )->post_types(), TranslatableTypes::product_post_types() ) ) as $type ) {
			$object = get_post_type_object( $type );

			if ( null !== $object && $object->public && TranslatableTypes::counts_as_content( $type ) && ! in_array( $type, TranslatableTypes::EXCLUDED_POST_TYPES, true ) ) {
				$types[] = $type;
			}
		}

		foreach ( $chosen as $type ) {
			if ( ! in_array( $type, $types, true ) && post_type_exists( $type ) ) {
				$types[] = $type;
			}
		}

		return $types;
	}

	/**
	 * "What gets translated": a checkbox per public post type and
	 * taxonomy, with its count. WooCommerce's products and their taxonomies
	 * are the last ones of their group, right above the sentence on what a
	 * translation of them does not get. One that only market pages show is
	 * not checked: it is not translated.
	 *
	 * @param array<string,mixed> $settings Settings as `GET /settings` returns them.
	 */
	private static function render_types( array $settings ): void {
		$submitted = SettingsForm::submitted( self::TAB );
		$types     = new TranslatableTypes();
		$chosen    = array(
			'post'     => is_array( $submitted['post_types'] ?? null ) ? $submitted['post_types'] : $types->listed_post_types(),
			'taxonomy' => is_array( $submitted['taxonomies'] ?? null ) ? $submitted['taxonomies'] : $types->listed_taxonomies(),
		);
		$notes     = TranslatableTypes::notes();
		$notes     = array(
			'post'     => $notes['post_types'],
			'taxonomy' => $notes['taxonomies'],
		);
		$last      = static fn ( string $kind ): array => array_merge( array_diff( $chosen[ $kind ], array_keys( $notes[ $kind ] ) ), array_keys( $notes[ $kind ] ) );
		$post      = self::offered( self::default_post_types(), $last( 'post' ), 'post_type_exists', TranslatableTypes::EXCLUDED_POST_TYPES );
		$kept      = is_array( $submitted['kept'] ?? null ) ? $submitted['kept'] : array(
			'post'     => is_array( $settings['untranslated_post_types'] ?? null ) ? $settings['untranslated_post_types'] : array(),
			'taxonomy' => is_array( $settings['untranslated_taxonomies'] ?? null ) ? $settings['untranslated_taxonomies'] : array(),
		);
		$main      = ( new EditionRegistry() )->main()->name;
		$sources   = array(
			'post'     => array_map( static fn ( array $source ): string => is_string( $source['plugin'] ?? null ) ? $source['plugin'] : '', self::sources( $settings, 'post_types' ) ),
			'taxonomy' => array_map( static fn ( array $source ): string => is_string( $source['plugin'] ?? null ) ? $source['plugin'] : '', self::sources( $settings, 'taxonomies' ) ),
		);
		$groups    = array(
			'post'     => array(
				'legend' => __( 'Content', 'sitechorus' ),
				'name'   => 'translatable_post_types',
				'types'  => array_values( array_filter( $post, array( TranslatableTypes::class, 'counts_as_content' ) ) ),
			),
			'taxonomy' => array(
				'legend' => __( 'Categories and tags', 'sitechorus' ),
				'name'   => 'translatable_taxonomies',
				'types'  => self::offered( self::default_taxonomies(), $last( 'taxonomy' ), 'taxonomy_exists', TranslatableTypes::EXCLUDED_TAXONOMIES ),
			),
		);

		Ui::padded_card_start( __( 'What gets translated', 'sitechorus' ), 'sitechorus-settings-types-title' );
		echo '<p class="sc-muted">' . esc_html__( 'Unchecked kinds have one version shown in every language.', 'sitechorus' ) . '</p>';
		/* translators: %s: Name of the main language, such as "English". */
		echo '<p class="sc-muted" id="sitechorus-keep-help">' . esc_html( sprintf( __( 'Kinds kept in %s are not missing in other languages. You can still translate one of their items on purpose.', 'sitechorus' ), $main ) ) . '</p>';
		echo '<div class="sc-stack">';
		echo '<div class="sc-field-row">';

		foreach ( $groups as $kind => $group ) {
			$id    = 'sitechorus-' . str_replace( '_', '-', $group['name'] );
			$error = SettingsForm::error( self::TAB, $group['name'] );
			$note  = implode( ' ', array_unique( $notes[ $kind ] ) );

			echo '<fieldset class="sc-settings-group"><legend class="sc-label">' . esc_html( $group['legend'] ) . '</legend><div class="sc-checks">';

			foreach ( $group['types'] as $type ) {
				$type_id = $id . '-' . sanitize_html_class( $type );
				$label   = Labels::content_type( 'post' === $kind ? 'post' : 'term', $type );

				echo '<div class="sc-type-row"><label for="' . esc_attr( $type_id ) . '"><input type="checkbox" id="' . esc_attr( $type_id ) . '" name="' . esc_attr( $group['name'] ) . '[]" value="' . esc_attr( $type ) . '"' . checked( in_array( $type, $chosen[ $kind ], true ), true, false );
				SettingsForm::described( $id, isset( $notes[ $kind ][ $type ] ) ? $note : '', $error );
				/* translators: 1: Kind of content, such as "Pages", 2: How many there are. */
				echo ' /> <span>' . esc_html( sprintf( __( '%1$s · %2$s', 'sitechorus' ), $label, number_format_i18n( self::count( $kind, $type ) ) ) );

				if ( isset( $sources[ $kind ][ $type ] ) ) {
					echo ' <span class="sc-muted sc-rule-source">' . esc_html( self::source_note( $sources[ $kind ][ $type ] ) ) . '</span>';
				}

				echo '</span></label>';

				// The second choice: translate the kind, or keep it in the main language for every other language.
				$keep_id = 'sitechorus-keep-' . $kind . '-' . sanitize_html_class( $type );
				$keeping = in_array( $type, (array) ( $kept[ $kind ] ?? array() ), true );

				echo '<span class="sc-type-choice"><label class="screen-reader-text" for="' . esc_attr( $keep_id ) . '">' . esc_html(
					/* translators: %s: Kind of content, such as "Pages". */
					sprintf( __( 'What happens to %s in other languages', 'sitechorus' ), $label )
				) . '</label><select id="' . esc_attr( $keep_id ) . '" name="keep[' . esc_attr( $kind ) . '][' . esc_attr( $type ) . ']" aria-describedby="sitechorus-keep-help">';
				echo '<option value="translate"' . selected( $keeping, false, false ) . '>' . esc_html__( 'Translate', 'sitechorus' ) . '</option>';
				/* translators: %s: Name of the main language, such as "English". */
				echo '<option value="keep"' . selected( $keeping, true, false ) . '>' . esc_html( sprintf( __( 'Keep in %s', 'sitechorus' ), $main ) ) . '</option></select></span></div>';
			}//end foreach

			echo '</div>';
			Ui::field_messages( $id, $note, $error );
			echo '</fieldset>';
		}//end foreach

		echo '</div>';
		self::render_site_parts( array_values( array_diff( $post, $groups['post']['types'] ) ), $chosen['post'] );
		echo '</div>';
		Ui::card_end();
	}

	/**
	 * "Site parts": templates, template parts, synced patterns and
	 * navigation menus, under their own heading in the same form. Their
	 * checkboxes decide whether they are translatable at all; they are
	 * never counted as content.
	 *
	 * @param array        $types  Site-building post types offered.
	 * @phpstan-param list<string> $types
	 * @param array<mixed> $chosen Post types chosen now.
	 */
	private static function render_site_parts( array $types, array $chosen ): void {
		if ( array() === $types ) {
			return;
		}

		$id    = 'sitechorus-site-parts';
		$error = SettingsForm::error( self::TAB, 'translatable_post_types' );

		echo '<fieldset class="sc-settings-group" aria-describedby="' . esc_attr( $id . '-help' ) . '"><legend><h3 id="' . esc_attr( $id . '-title' ) . '">' . esc_html__( 'Site parts', 'sitechorus' ) . '</h3></legend>';
		echo '<p class="sc-muted" id="' . esc_attr( $id . '-help' ) . '">' . esc_html__( 'Templates, patterns and navigation menus. They are translated where they are used, not counted as content.', 'sitechorus' ) . '</p><div class="sc-checks">';

		foreach ( $types as $type ) {
			$type_id = $id . '-' . sanitize_html_class( $type );

			echo '<label for="' . esc_attr( $type_id ) . '"><input type="checkbox" id="' . esc_attr( $type_id ) . '" name="translatable_post_types[]" value="' . esc_attr( $type ) . '"' . checked( in_array( $type, $chosen, true ), true, false );
			SettingsForm::described( 'sitechorus-translatable-post-types', '', $error );
			/* translators: 1: Kind of site part, such as "Templates", 2: How many there are. */
			echo ' /> <span>' . esc_html( sprintf( __( '%1$s · %2$s', 'sitechorus' ), Labels::content_type( 'post', $type ), number_format_i18n( self::count( 'post', $type ) ) ) ) . '</span></label>';
		}

		echo '</div></fieldset>';
	}

	/**
	 * "Custom fields": each known field with its choice, then a row to add
	 * one (more with "Add a field" when JavaScript runs).
	 *
	 * @param array<string,mixed> $settings Settings as `GET /settings` returns them.
	 */
	private static function render_fields( array $settings ): void {
		$submitted  = SettingsForm::submitted( self::TAB );
		$translated = is_array( $settings['translatable_meta_keys'] ?? null ) ? array_map( 'strval', $settings['translatable_meta_keys'] ) : array();
		$copied     = is_array( $settings['copied_meta_keys'] ?? null ) ? array_map( 'strval', $settings['copied_meta_keys'] ) : array();
		$ignored    = is_array( $settings['ignored_meta_keys'] ?? null ) ? array_map( 'strval', $settings['ignored_meta_keys'] ) : array();
		$from_files = self::sources( $settings, 'meta_keys' );
		$known      = array_merge( $translated, $copied, $ignored, array_map( 'strval', array_keys( $from_files ) ) );
		$rows       = array();
		$errors     = array();

		if ( is_array( $submitted['rows'] ?? null ) ) {
			$rows = $submitted['rows'];

			foreach ( is_array( $submitted['positions'] ?? null ) ? $submitted['positions'] : array() as $list => $positions ) {
				foreach ( (array) $positions as $position => $row ) {
					$errors[ (int) $row ][] = SettingsForm::error( self::TAB, $list . '[' . $position . ']' );
				}
			}
		} else {
			foreach ( $translated as $key ) {
				$rows[] = array(
					'key'    => $key,
					'choice' => 'translate',
				);
			}

			foreach ( $copied as $key ) {
				$rows[] = array(
					'key'    => $key,
					'choice' => 'copy',
				);
			}

			foreach ( $ignored as $key ) {
				$rows[] = array(
					'key'    => $key,
					'choice' => 'leave',
				);
			}

			foreach ( $from_files as $key => $source ) {
				$rows[] = array(
					'key'    => (string) $key,
					'choice' => self::choice_of( is_string( $source['rule'] ?? null ) ? $source['rule'] : '' ),
				);
			}
		}//end if

		Ui::card_start( __( 'Custom fields', 'sitechorus' ), 'sitechorus-settings-fields-title' );
		echo '<p class="sc-card-intro sc-muted">' . esc_html__( 'Titles, texts, excerpts, addresses, image texts and the search fields of your SEO plugin are always translated.', 'sitechorus' ) . '</p>';
		Ui::table_start(
			array(
				array( 'label' => __( 'Field', 'sitechorus' ) ),
				array( 'label' => __( 'In translations', 'sitechorus' ) ),
			),
			__( 'Custom fields', 'sitechorus' ),
			false,
			array(
				'id'                       => 'sitechorus-fields-rows',
				'data-sitechorus-next-row' => (string) ( count( $rows ) + 1 ),
			)
		);

		foreach ( array_values( $rows ) as $index => $row ) {
			$row = is_array( $row ) ? $row : array();
			$key = is_string( $row['key'] ?? null ) ? $row['key'] : '';

			$plugin = is_string( $from_files[ $key ]['plugin'] ?? null ) ? $from_files[ $key ]['plugin'] : '';

			self::field_row( (string) $index, $key, is_string( $row['choice'] ?? null ) ? $row['choice'] : 'translate', in_array( $key, $known, true ), trim( implode( ' ', $errors[ $index ] ?? array() ) ), $plugin );
		}

		self::field_row( (string) count( $rows ), '', 'translate', false, '' );
		Ui::table_end();

		echo '<template id="sitechorus-fields-template">';
		self::field_row( 'ROWINDEX', '', 'translate', false, '' );
		echo '</template>';

		SettingsForm::add_row_button( __( 'Add a field', 'sitechorus' ), 'sitechorus-fields-template', 'sitechorus-fields-rows' );
		Ui::card_end();
	}

	/**
	 * One custom field row: its name (fixed for a known field, a text field
	 * for a new one) and its choice.
	 *
	 * @param string $index  Row index, or `ROWINDEX` in the template.
	 * @param string $key    Field name.
	 * @param string $choice `translate`, `copy` or `leave`.
	 * @param bool   $known  Whether the field is in the settings already.
	 * @param string $error  The refusal's sentence.
	 * @param string $plugin The theme or plugin whose WPML settings supply the rule, empty for none.
	 */
	private static function field_row( string $index, string $key, string $choice, bool $known, string $error, string $plugin = '' ): void {
		$id      = SettingsForm::id( 'meta', $index, 'key' );
		$choices = array(
			'translate' => __( 'Translate', 'sitechorus' ),
			'copy'      => __( 'Copy to translations', 'sitechorus' ),
			'leave'     => __( 'Leave alone', 'sitechorus' ),
		);

		echo '<tr data-sitechorus-settings-row>';
		Ui::cell_start( __( 'Field', 'sitechorus' ) );

		if ( $known ) {
			echo '<code id="' . esc_attr( $id ) . '">' . esc_html( $key ) . '</code><input type="hidden" name="' . esc_attr( 'meta[' . $index . '][key]' ) . '" value="' . esc_attr( $key ) . '" />';

			if ( '' !== $plugin ) {
				echo ' <span class="sc-muted sc-rule-source">' . esc_html( self::source_note( $plugin ) ) . '</span>';
			}

			Ui::field_messages( $id, '', $error );
		} else {
			SettingsForm::input(
				'meta[' . $index . '][key]',
				$id,
				__( 'New field name', 'sitechorus' ),
				$key,
				array(
					'hidden_label' => true,
					'error'        => $error,
					'attributes'   => array(
						'maxlength'   => '255',
						'placeholder' => __( 'Field name', 'sitechorus' ),
						'class'       => 'code',
					),
					'class'        => 'sc-field sc-cell-field',
				)
			);
		}//end if

		echo '</td>';
		Ui::cell_start( __( 'In translations', 'sitechorus' ) );
		/* translators: %s: Custom field name, or "New field" for an empty row. */
		echo '<fieldset class="sc-inline-choices"><legend class="screen-reader-text">' . esc_html( sprintf( __( 'What happens to %s', 'sitechorus' ), '' === $key ? __( 'the new field', 'sitechorus' ) : $key ) ) . '</legend>';

		foreach ( $choices as $value => $label ) {
			$choice_id = SettingsForm::id( 'meta', $index, $value );

			echo '<label for="' . esc_attr( $choice_id ) . '"><input type="radio" id="' . esc_attr( $choice_id ) . '" name="' . esc_attr( 'meta[' . $index . '][choice]' ) . '" value="' . esc_attr( $value ) . '"' . checked( $choice, $value, false ) . ' /> ' . esc_html( $label ) . '</label>';
		}

		echo '</fieldset></td></tr>';
	}

	/**
	 * The rules of one kind in `rule_sources`, by name.
	 *
	 * @param array<string,mixed> $settings Settings as `GET /settings` returns them.
	 * @param string              $kind     `meta_keys`, `post_types`, `taxonomies` or `options`.
	 * @return array<string,array<string,mixed>>
	 */
	private static function sources( array $settings, string $kind ): array {
		$sources = $settings['rule_sources'] ?? null;
		$sources = is_object( $sources ) ? get_object_vars( $sources ) : ( is_array( $sources ) ? $sources : array() );
		$found   = $sources[ $kind ] ?? null;
		$found   = is_object( $found ) ? get_object_vars( $found ) : ( is_array( $found ) ? $found : array() );

		return array_filter( $found, 'is_array' );
	}

	/**
	 * The note on a rule a theme's or plugin's file supplies.
	 *
	 * @param string $plugin Theme or plugin name.
	 * @return string
	 */
	private static function source_note( string $plugin ): string {
		/* translators: %s: Theme or plugin name, such as "Garden Shop Extras". */
		return sprintf( __( 'From %s\'s WPML settings', 'sitechorus' ), $plugin );
	}

	/**
	 * The rule of a choice.
	 *
	 * @param string $choice `translate`, `copy` or `leave`.
	 * @return string
	 */
	private static function rule_of( string $choice ): string {
		return 'leave' === $choice ? FieldRules::IGNORE : $choice;
	}

	/**
	 * The choice of a rule.
	 *
	 * @param string $rule `translate`, `copy` or `ignore`.
	 * @return string
	 */
	private static function choice_of( string $rule ): string {
		return in_array( $rule, array( FieldRules::TRANSLATE, FieldRules::COPY ), true ) ? $rule : 'leave';
	}

	/**
	 * The post types translated by default: public ones, without
	 * WooCommerce's products, and the site-building ones.
	 *
	 * @return list<string>
	 */
	private static function default_post_types(): array {
		return array_values( array_diff( TranslatableTypes::default_post_types(), TranslatableTypes::EXCLUDED_POST_TYPES ) );
	}

	/**
	 * The taxonomies translated by default: the public ones.
	 *
	 * @return list<string>
	 */
	private static function default_taxonomies(): array {
		return TranslatableTypes::default_taxonomies();
	}

	/**
	 * The kinds offered: the defaults, then the chosen ones that still
	 * exist and WooCommerce's, never an excluded one.
	 *
	 * @param array                  $defaults Kinds translated by default.
	 * @phpstan-param list<string> $defaults
	 * @param array<mixed>           $chosen   Kinds chosen now, then WooCommerce's.
	 * @param callable(string): bool $exists   Whether a kind exists.
	 * @param array                  $excluded Kinds never offered.
	 * @phpstan-param list<string> $excluded
	 * @return list<string>
	 */
	private static function offered( array $defaults, array $chosen, callable $exists, array $excluded ): array {
		$offered = $defaults;

		foreach ( $chosen as $type ) {
			if ( is_string( $type ) && ! in_array( $type, $offered, true ) && $exists( $type ) ) {
				$offered[] = $type;
			}
		}

		return array_values( array_diff( $offered, $excluded ) );
	}

	/**
	 * Whether two lists hold the same names.
	 *
	 * @param array $one List.
	 * @phpstan-param list<string> $one
	 * @param array $other List.
	 * @phpstan-param list<string> $other
	 * @return bool
	 */
	private static function same( array $one, array $other ): bool {
		$one   = array_values( array_unique( $one ) );
		$other = array_values( array_unique( $other ) );
		sort( $one );
		sort( $other );

		return $one === $other;
	}

	/**
	 * How many published items or terms of a kind the site has.
	 *
	 * @param string $kind `post` or `taxonomy`.
	 * @param string $type Post type or taxonomy.
	 * @return int
	 */
	private static function count( string $kind, string $type ): int {
		if ( 'post' === $kind ) {
			$counts = wp_count_posts( $type );

			return (int) ( $counts->publish ?? 0 );
		}

		$count = wp_count_terms(
			array(
				'taxonomy'   => $type,
				'hide_empty' => false,
			)
		);

		return $count instanceof WP_Error ? 0 : (int) $count;
	}
}
