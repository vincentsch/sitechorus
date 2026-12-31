<?php
/**
 * Texts visitors read in another edition's language.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Switcher;

use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Routing\EditionUrls;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;

/**
 * The texts the switcher and the suggestion bar show in an edition's own
 * language rather than the page's: the screen-reader notes of the switcher
 * ("(home page)", "(not available in English)") and the suggestion bar's
 * texts. Each comes from the `suggestion.texts` setting when a person
 * changed it, else from the plugin's translation for the edition's locale.
 * Without an installed translation the texts are English, name the
 * language in English ("This page is also available in German."), and
 * `notes_lang`, `lang` and `dir` say so, so they are never marked as
 * another language. A sentence is never half in one language and half in
 * another.
 *
 * Switching the locale per edition is too slow for every page, so the texts
 * are computed once and kept in one small option (`sitechorus_visitor_texts`)
 * with a fingerprint of what they depend on (plugin version, the editions'
 * locales and names, the setting). A change of any of these, or a language
 * pack update, computes them again on the next page that needs them.
 */
final class VisitorTexts {

	public const OPTION = 'sitechorus_visitor_texts';

	/**
	 * The texts a person may change through `suggestion.texts`.
	 */
	public const EDITABLE = array( 'message', 'home_message', 'go', 'close' );

	/**
	 * Texts for this request, once read.
	 *
	 * @var array<string,array<string,string>>|null
	 */
	private static ?array $texts = null;

	/**
	 * Fingerprint the texts were read for.
	 *
	 * @var string|null
	 */
	private static ?string $fingerprint = null;

	/**
	 * Register hooks.
	 */
	public static function register_hooks(): void {
		add_action( 'upgrader_process_complete', array( self::class, 'forget_stored' ), 10, 0 );
	}

	/**
	 * Every text of an edition.
	 *
	 * @param Edition $edition Edition.
	 * @return array{home:string,missing:string,notes_lang:string,label:string,message:string,home_message:string,go:string,close:string,lang:string,dir:string}
	 */
	public static function of( Edition $edition ): array {
		$texts = self::all()[ $edition->id ] ?? self::compute( $edition, array() );

		return array(
			'home'         => (string) ( $texts['home'] ?? '' ),
			'missing'      => (string) ( $texts['missing'] ?? '' ),
			'notes_lang'   => (string) ( $texts['notes_lang'] ?? $edition->language ),
			'label'        => (string) ( $texts['label'] ?? '' ),
			'message'      => (string) ( $texts['message'] ?? '' ),
			'home_message' => (string) ( $texts['home_message'] ?? '' ),
			'go'           => (string) ( $texts['go'] ?? '' ),
			'close'        => (string) ( $texts['close'] ?? '' ),
			'lang'         => (string) ( $texts['lang'] ?? $edition->language ),
			'dir'          => (string) ( $texts['dir'] ?? $edition->direction ),
		);
	}

	/**
	 * The default texts of an edition (without the setting's changes), in its locale.
	 *
	 * @param Edition $edition Edition.
	 * @return array<string,string>
	 */
	public static function defaults( Edition $edition ): array {
		return self::compute( $edition, array() );
	}

	/**
	 * Forget the stored texts, for example after a language pack update.
	 */
	public static function forget_stored(): void {
		delete_option( self::OPTION );
		self::forget();
	}

	/**
	 * Forget what this request read, as a new request would.
	 */
	public static function forget(): void {
		self::$texts       = null;
		self::$fingerprint = null;
	}

	/**
	 * The texts of every edition, by edition ID: stored ones when their
	 * fingerprint matches, else computed and stored.
	 *
	 * @return array<string,array<string,string>>
	 */
	private static function all(): array {
		$document    = EditionUrls::current()->document();
		$settings    = ( new SettingsStore() )->get();
		$fingerprint = self::fingerprint( $document, $settings );

		if ( null !== self::$texts && self::$fingerprint === $fingerprint ) {
			return self::$texts;
		}

		$stored = get_option( self::OPTION );

		if ( is_array( $stored ) && ( $stored['fingerprint'] ?? null ) === $fingerprint && is_array( $stored['texts'] ?? null ) ) {
			self::$texts       = $stored['texts'];
			self::$fingerprint = $fingerprint;

			return self::$texts;
		}

		$texts = array();

		foreach ( $document->all() as $edition ) {
			$texts[ $edition->id ] = self::compute( $edition, $settings->suggestion_texts( $edition->id ) );
		}

		update_option(
			self::OPTION,
			array(
				'fingerprint' => $fingerprint,
				'texts'       => $texts,
			),
			true
		);

		self::$texts       = $texts;
		self::$fingerprint = $fingerprint;

		return $texts;
	}

	/**
	 * What the texts depend on.
	 *
	 * @param EditionsDocument $document Editions.
	 * @param Settings         $settings Settings.
	 * @return string
	 */
	private static function fingerprint( EditionsDocument $document, Settings $settings ): string {
		$editions = array();

		foreach ( $document->all() as $edition ) {
			$editions[] = array( $edition->id, $edition->locale, $edition->native_name );
		}

		return md5( (string) wp_json_encode( array( SITECHORUS_VERSION, $editions, $settings->suggestion['texts'] ) ) );
	}

	/**
	 * The texts of an edition in its locale, with a person's changes.
	 *
	 * @param Edition              $edition Edition.
	 * @param array<string,string> $changed Texts a person changed.
	 * @return array<string,string>
	 */
	private static function compute( Edition $edition, array $changed ): array {
		$switched = determine_locale() !== $edition->locale && switch_to_locale( $edition->locale );
		/* translators: %s: Language name in that language, such as "English" or "Deutsch". */
		$message = __( 'This page is also available in %s.', 'sitechorus' );

		// Without an installed translation the texts are English, so they
		// name the language in English too ("This page is also available
		// in German.", never "… available in Deutsch.").
		$english    = 'en' === strtolower( (string) strtok( $edition->language, '-' ) );
		$translated = $english || 'This page is also available in %s.' !== $message;
		$row        = Languages::find( $edition->language );
		$name       = $translated ? $edition->native_name : ( null === $row ? $edition->name : $row['name'] );

		$texts = array(
			// Read by screen readers after a language's name when the page has no version there.
			'home'         => __( '(home page)', 'sitechorus' ),
			/* translators: %s: Language name in that language, such as "English" or "Deutsch". */
			'missing'      => sprintf( __( '(not available in %s)', 'sitechorus' ), $name ),
			'label'        => __( 'Language suggestion', 'sitechorus' ),
			'message'      => sprintf( $message, $name ),
			/* translators: %s: Language name in that language, such as "English" or "Deutsch". */
			'home_message' => sprintf( __( 'This site is also available in %s.', 'sitechorus' ), $name ),
			/* translators: %s: Language name in that language, such as "English" or "Deutsch". */
			'go'           => sprintf( __( 'Switch to %s', 'sitechorus' ), $name ),
			'close'        => __( 'No thanks', 'sitechorus' ),
		);

		if ( $switched ) {
			restore_previous_locale();
		}

		// English texts are marked so, rather than as the edition's language.
		$texts['notes_lang'] = $translated ? $edition->language : 'en';

		foreach ( self::EDITABLE as $key ) {
			if ( isset( $changed[ $key ] ) && '' !== $changed[ $key ] ) {
				$texts[ $key ] = $changed[ $key ];
			}
		}

		$own           = $translated || isset( $changed['message'] );
		$texts['lang'] = $own ? $edition->language : 'en';
		$texts['dir']  = $own ? $edition->direction : 'ltr';

		return $texts;
	}
}
