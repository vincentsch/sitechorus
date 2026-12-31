<?php
/**
 * Polylang's translated texts in the string catalogue.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Import\Polylang;

use SiteChorus\Security\Actor;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Strings\CatalogueString;
use SiteChorus\Strings\FoundText;
use SiteChorus\Strings\StringsService;
use SiteChorus\Support\ServiceError;

/**
 * Texts Polylang translated (other than the site title and tagline) go
 * into the string catalogue with the text domain `polylang`, source
 * `import`/`polylang`, an empty context and origin `import`, through
 * `StringsService`, which checks placeholders and cleans them like a
 * person's edit. A person's translation is never overwritten. The
 * compiled files are written once all texts are stored.
 */
final class ImportedStrings {

	public const DOMAIN = 'polylang';

	public const SOURCE_SLUG = 'polylang';

	/**
	 * Catalogue.
	 *
	 * @var Catalogue
	 */
	private Catalogue $catalogue;

	/**
	 * Create the helper.
	 *
	 * @param Catalogue|null $catalogue Catalogue.
	 */
	public function __construct( ?Catalogue $catalogue = null ) {
		$this->catalogue = $catalogue ?? new Catalogue();
	}

	/**
	 * How many texts still need storing, and how many a person translated
	 * differently (they stay). Reads only.
	 *
	 * @param list<array{edition:string,original:string,text:string}> $strings Texts.
	 * @return array{pending:int,kept:int}
	 */
	public function states( array $strings ): array {
		$found   = $this->catalogue->find_by_hash( array_map( static fn ( array $text ): string => self::found( $text['original'] )->hash(), $strings ) );
		$pending = 0;
		$kept    = 0;

		foreach ( $strings as $text ) {
			$entry   = $found[ self::found( $text['original'] )->hash() ] ?? null;
			$current = null === $entry ? null : $this->catalogue->translation( $entry, $text['edition'] );

			if ( null === $current ) {
				++$pending;
			} elseif ( array( $text['text'] ) !== $current->forms ) {
				$current->by_person() ? ++$kept : ++$pending;
			}
		}

		return array(
			'pending' => $pending,
			'kept'    => $kept,
		);
	}

	/**
	 * Store the texts and write the compiled files.
	 *
	 * @param Actor                                                   $actor   Who imports.
	 * @param list<array{edition:string,original:string,text:string}> $strings Texts.
	 * @param StringsService|null                                     $service Strings service.
	 * @return array{imported:int,unchanged:int,kept:int,skipped:list<array{edition:string,reason:string}>}
	 */
	public function apply( Actor $actor, array $strings, ?StringsService $service = null ): array {
		$service = $service ?? new StringsService( $this->catalogue );
		$result  = array(
			'imported'  => 0,
			'unchanged' => 0,
			'kept'      => 0,
			'skipped'   => array(),
		);

		if ( array() === $strings ) {
			return $result;
		}

		$texts = FoundText::unique( array_map( static fn ( array $text ): FoundText => self::found( $text['original'] ), $strings ) );
		$ids   = $this->catalogue->record( $texts, CatalogueString::FROM_IMPORT, self::SOURCE_SLUG, gmdate( 'Y-m-d H:i:s' ) );
		$found = $this->catalogue->find_many( array_values( $ids ) );

		foreach ( $strings as $text ) {
			$entry = $found[ $ids[ self::found( $text['original'] )->hash() ] ?? 0 ] ?? null;

			if ( null === $entry ) {
				$result['skipped'][] = array(
					'edition' => $text['edition'],
					'reason'  => 'not_stored',
				);
				continue;
			}

			try {
				$outcome = $service->apply_import( $actor, $entry, $text['edition'], $text['text'] );

				if ( 'imported' === $outcome ) {
					++$result['imported'];
				} elseif ( 'kept' === $outcome ) {
					++$result['kept'];
				} else {
					++$result['unchanged'];
				}
			} catch ( ServiceError $error ) {
				$result['skipped'][] = array(
					'edition' => $text['edition'],
					'reason'  => $error->error_code,
				);
			}
		}//end foreach

		$service->compile_for( array_values( $ids ), array_values( array_unique( array_column( $strings, 'edition' ) ) ) );

		return $result;
	}

	/**
	 * Texts that do not read back as imported (a person's translation kept
	 * reads back as kept, not as a problem).
	 *
	 * @param list<array{edition:string,original:string,text:string}> $strings Texts.
	 * @return list<array{edition:string,original:string}>
	 */
	public function missing( array $strings ): array {
		$found   = $this->catalogue->find_by_hash( array_map( static fn ( array $text ): string => self::found( $text['original'] )->hash(), $strings ) );
		$missing = array();

		foreach ( $strings as $text ) {
			$entry   = $found[ self::found( $text['original'] )->hash() ] ?? null;
			$current = null === $entry ? null : $this->catalogue->translation( $entry, $text['edition'] );

			if ( null === $current ) {
				$missing[] = array(
					'edition'  => $text['edition'],
					'original' => $text['original'],
				);
			}
		}

		return $missing;
	}

	/**
	 * A text as the catalogue keys it.
	 *
	 * @param string $original Original.
	 * @return FoundText
	 */
	private static function found( string $original ): FoundText {
		return new FoundText( self::DOMAIN, $original );
	}
}
