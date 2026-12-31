<?php
/**
 * A catalogue text as parts for a translation source.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Strings;

use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Sources\TranslationBatch;
use SiteChorus\Sources\TranslationNotes;
use SiteChorus\Storage\Ulid;
use SiteChorus\Sync\Destination;
use SiteChorus\Sync\Placeholder;
use SiteChorus\Sync\Segment;
use SiteChorus\Sync\SegmentBatch;
use SiteChorus\Sync\SegmentHash;

/**
 * Turns a catalogue text into the parts a run sends: one part (`text`), or
 * one per plural form of the target language (`form/0`, `form/1`, …; the
 * first from the singular original, the others from the plural one). Its
 * placeholders become markers (`%s` → `<1/>`), which every source keeps
 * like other protected content, and come back as placeholders.
 */
final class StringParts {

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Settings, for the glossary and the translation notes.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * Installed language files, for the plural forms.
	 *
	 * @var LanguagePacks
	 */
	private LanguagePacks $packs;

	/**
	 * Create the parts builder.
	 *
	 * @param EditionRegistry|null $registry Editions.
	 * @param SettingsStore|null   $settings Settings.
	 * @param LanguagePacks|null   $packs    Installed language files.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?SettingsStore $settings = null, ?LanguagePacks $packs = null ) {
		$this->registry = $registry ?? new EditionRegistry();
		$this->settings = $settings ?? new SettingsStore();
		$this->packs    = $packs ?? new LanguagePacks();
	}

	/**
	 * How many forms a translation of a text has in an edition: one, or
	 * the language's number of plural forms.
	 *
	 * @param CatalogueString $entry  Text.
	 * @param string          $edition Edition ID.
	 * @return int
	 */
	public function forms_count( CatalogueString $entry, string $edition ): int {
		if ( ! $entry->has_plural() ) {
			return 1;
		}

		return LanguagePacks::count( $this->packs->plural_forms( $entry->domain, $this->locale( $edition ), $entry->source_kind, $entry->source_slug ) );
	}

	/**
	 * The parts of a text for an edition.
	 *
	 * @param CatalogueString $entry  Text.
	 * @param string          $edition Edition ID.
	 * @return list<Segment>
	 */
	public function segments( CatalogueString $entry, string $edition ): array {
		if ( ! $entry->has_plural() ) {
			return array( self::segment( 'text', $entry->original ) );
		}

		$count    = $this->forms_count( $entry, $edition );
		$segments = array();

		for ( $form = 0; $form < $count; $form++ ) {
			// A language with one form uses the plural original for it.
			$original   = 0 === $form && $count > 1 ? $entry->original : (string) $entry->plural;
			$segments[] = self::segment( 'form/' . $form, $original );
		}

		return $segments;
	}

	/**
	 * The batch of some parts of a text, with the context every source gets.
	 *
	 * @param CatalogueString $entry   Text.
	 * @param string          $edition  Edition ID.
	 * @param array           $segments Parts to send.
	 * @phpstan-param list<Segment> $segments
	 * @param string          $name     Name of its source for people, such as "Birkenhof theme".
	 * @return TranslationBatch
	 */
	public function batch( CatalogueString $entry, string $edition, array $segments, string $name = '' ): TranslationBatch {
		$main     = $this->registry->main();
		$target   = $this->registry->get( $edition );
		$settings = $this->settings->get();
		$items    = array();

		foreach ( $segments as $segment ) {
			$item                         = $segment->to_array();
			$item['context']['before']    = '' === $entry->context ? null : $entry->context;
			$item['context']['after']     = null;
			$item['existing_translation'] = null;
			$item['target_hash']          = null;
			$item['locked']               = false;
			$item['status']               = null;
			$items[]                      = $item;
		}

		// Themes and plugins are written in English; the site's own texts in its main language.
		$from_code = in_array( $entry->source_kind, array( CatalogueString::FROM_THEME, CatalogueString::FROM_PLUGIN ), true );

		$document = array(
			'format'          => SegmentBatch::FORMAT,
			'batch_id'        => Ulid::generate()->to_string(),
			'source_language' => $from_code ? 'en' : $main->language,
			'target_language' => $target->language,
			'source_edition'  => $main->id,
			'target_edition'  => $target->id,
			'content_format'  => 'html',
			'object'          => array(
				'kind'   => 'string',
				'id'     => $entry->id,
				'domain' => $entry->domain,
				'url'    => '',
				'title'  => '' === $name ? $entry->domain : $name,
				'type'   => 'interface text of a website',
			),
			'segments'        => $items,
			'glossary'        => SegmentBatch::glossary( $settings, $main->id, $target->id, $main->id ),
			'notes'           => TranslationNotes::of_note( $settings->translation_note( $target->id ), $target ),
		);

		return TranslationBatch::of( $document, $segments );
	}

	/**
	 * The translation from the received texts of every part, with the
	 * markers turned back into placeholders; null when a part is missing.
	 *
	 * @param CatalogueString      $entry  Text.
	 * @param string               $edition Edition ID.
	 * @param array<string,string> $texts   Received texts by part key.
	 * @return list<string>|null
	 */
	public function forms( CatalogueString $entry, string $edition, array $texts ): ?array {
		$forms = array();

		foreach ( $this->segments( $entry, $edition ) as $segment ) {
			if ( ! isset( $texts[ $segment->key ] ) ) {
				return null;
			}

			$markers = array();
			foreach ( $segment->placeholders as $number => $placeholder ) {
				$markers[ $number ] = $placeholder->markup;
			}

			$forms[] = PrintfPlaceholders::from_markers( $texts[ $segment->key ], $markers );
		}

		return $forms;
	}

	/**
	 * The state of a text for an estimate's binding: its originals and context.
	 *
	 * @param CatalogueString $entry Text.
	 * @return string
	 */
	public static function fingerprint( CatalogueString $entry ): string {
		return 'sha256:' . hash( 'sha256', $entry->context . "\0" . $entry->original . "\0" . (string) $entry->plural );
	}

	/**
	 * One part: the original with its placeholders as markers.
	 *
	 * @param string $key      Part key.
	 * @param string $original Original.
	 * @return Segment
	 */
	private static function segment( string $key, string $original ): Segment {
		$marked       = PrintfPlaceholders::to_markers( $original );
		$placeholders = array();

		foreach ( $marked['markers'] as $number => $placeholder ) {
			$placeholders[ $number ] = new Placeholder( $number, false, 0, 0, -1, -1, $placeholder );
		}

		return new Segment(
			$key,
			Segment::KIND_FIELD,
			'string',
			$marked['text'],
			SegmentHash::of( $marked['text'], $marked['markers'] ),
			0,
			strlen( $original ),
			Destination::Plain,
			$placeholders
		);
	}

	/**
	 * The locale of an edition's pages.
	 *
	 * @param string $edition Edition ID.
	 * @return string
	 */
	private function locale( string $edition ): string {
		$found = $this->registry->find( $edition );

		return null === $found || '' === $found->locale ? get_locale() : $found->locale;
	}
}
