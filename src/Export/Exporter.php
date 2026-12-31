<?php
/**
 * The export of everything SiteChorus knows about a site.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Export;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Content\ObjectRef;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Markets\Countries;
use SiteChorus\Media\MediaVersions;
use SiteChorus\Options\SiteTexts;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Strings\Catalogue;
use SiteChorus\Support\ServiceError;

/**
 * Builds the one document behind `GET /export`, "Download the export" on
 * Settings → Data and privacy and `wp sitechorus export`: the languages,
 * which posts and terms are translations of each other and where they came
 * from, the decisions people made, menu and image versions, the translated
 * texts of images, themes, plugins and the site, and the settings. The pages,
 * menus and images themselves are WordPress's and leave with its own export.
 *
 * Every section is written from an explicit list of fields, described by
 * `Api\ExportSchemas`, never by copying an option, a row or another answer
 * as a whole, so nothing enters the export by accident. Never in it:
 * secrets (keys, tokens, connections, also not as hashes), people (user
 * IDs, names, who changed what), what SiteChorus rebuilds by itself (the
 * index, counts, caches), and history or work in progress (change records,
 * runs, Activity, queues, imports).
 *
 * IDs are this site's; `guid`, `path` and `file` find the same object on
 * another site, so every post and term the export names carries them: group
 * members, what is left untranslated, left out of a market or kept only in
 * its own language, and equivalents with their targets.
 * Every list has a fixed order, so two exports of an unchanged site differ
 * only in `exported_at`. The export only reads: it changes nothing, records
 * no activity and sends no request.
 *
 * @phpstan-import-type ObjectRow from ExportReader
 */
final class Exporter {

	/**
	 * Name of the format. Later versions of the plugin may add fields within
	 * it; a field that changes its meaning needs a new one.
	 */
	public const FORMAT = 'sitechorus.export.v1';

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Settings.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * Theme, plugin and site texts.
	 *
	 * @var Catalogue
	 */
	private Catalogue $catalogue;

	/**
	 * Database reads.
	 *
	 * @var ExportReader
	 */
	private ExportReader $reader;

	/**
	 * Create the exporter.
	 *
	 * @param Policy|null          $policy    Permission policy.
	 * @param EditionRegistry|null $registry  Editions.
	 * @param SettingsStore|null   $settings  Settings.
	 * @param Catalogue|null       $catalogue Theme, plugin and site texts.
	 * @param ExportReader|null    $reader    Database reads.
	 */
	public function __construct( ?Policy $policy = null, ?EditionRegistry $registry = null, ?SettingsStore $settings = null, ?Catalogue $catalogue = null, ?ExportReader $reader = null ) {
		$this->policy    = $policy ?? new Policy();
		$this->registry  = $registry ?? new EditionRegistry();
		$this->settings  = $settings ?? new SettingsStore();
		$this->catalogue = $catalogue ?? new Catalogue();
		$this->reader    = $reader ?? new ExportReader();
	}

	/**
	 * The document.
	 *
	 * @param Actor $actor Actor.
	 * @return array<string,mixed>
	 * @throws ServiceError When the actor may not export, or the database does not answer in full.
	 */
	public function export( Actor $actor ): array {
		$this->policy->require_export_data( $actor );

		$document = $this->registry->document();
		$order    = new EditionOrder( $document );
		$objects  = $this->objects( $document, $order );

		return array(
			'format'            => self::FORMAT,
			'exported_at'       => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'site'              => home_url( '/' ),
			'plugin_version'    => SITECHORUS_VERSION,
			'editions'          => array_map( static fn ( Edition $edition ): array => self::edition( $edition, $document ), $document->all() ),
			'groups'            => $objects['groups'],
			'provenance'        => $objects['provenance'],
			'left_untranslated' => $objects['left_untranslated'],
			'not_in_market'     => $objects['not_in_market'],
			'market_only'       => $objects['market_only'],
			'equivalents'       => $objects['equivalents'],
			'menus'             => array_map(
				static fn ( array $menu ): array => array(
					'id'       => $menu['id'],
					'slug'     => $menu['slug'],
					'name'     => $menu['name'],
					'versions' => $order->map( $menu['versions'] ),
				),
				$this->reader->menus()
			),
			'media'             => $this->media( $order ),
			'strings'           => $this->strings( $order ),
			'site_texts'        => self::site_texts( $order ),
			'settings'          => ExportSettings::section( $this->settings->get(), $order ),
		);
	}

	/**
	 * A document as the file people save: JSON a person can read and compare.
	 *
	 * @param array<string,mixed> $document Document of `export()`.
	 * @return string
	 * @throws ServiceError When it cannot be written as JSON.
	 */
	public static function to_json( array $document ): string {
		$json = wp_json_encode( $document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		if ( false === $json ) {
			$failure = ServiceError::failed( 'sitechorus_export_failed', __( 'The export was not made, because a stored text could not be written as JSON. Nothing was changed.', 'sitechorus' ) );
			throw $failure;
		}

		return $json . "\n";
	}

	/**
	 * One edition with its stored settings. Left out are
	 * `auto_translate_new`, which names a translation source and the person
	 * who turned it on, and everything derived, such as counts.
	 *
	 * @param Edition          $edition  Edition.
	 * @param EditionsDocument $document Every edition.
	 * @return array<string,mixed>
	 */
	private static function edition( Edition $edition, EditionsDocument $document ): array {
		return array(
			'id'                 => $edition->id,
			'main'               => $document->is_main( $edition->id ),
			'language'           => $edition->language,
			'locale'             => $edition->locale,
			'fallback_locale'    => $edition->fallback_locale,
			'name'               => $edition->name,
			'native_name'        => $edition->native_name,
			'direction'          => $edition->direction,
			'address'            => $edition->address->to_array(),
			'fallback_edition'   => $edition->fallback_edition,
			'state'              => $edition->state,
			'flag'               => $edition->flag,
			'market'             => self::market( $edition->market ),
			'content_policy'     => $edition->content_policy,
			'update_rule'        => $edition->update_rule,
			'order'              => $edition->order,
			'previous_addresses' => array_map(
				static fn ( array $previous ): array => array_intersect_key( $previous, array_flip( array( 'mode', 'prefix', 'domain', 'until' ) ) ),
				$edition->previous_addresses
			),
		);
	}

	/**
	 * The market details of an edition with every field (`ExportMarket`),
	 * or null for a plain language and for stored details without a valid
	 * country, which no language can use. SiteChorus always stores all
	 * four fields; details written by hand may lack the currency or the
	 * units, which are written as null and `metric` then. The extra details
	 * are a map, so they are written as an object also when there are none.
	 *
	 * @param array<string,mixed>|null $market Market details as stored.
	 * @return array{country:string,currency:string|null,units:string,data:object}|null
	 */
	private static function market( ?array $market ): ?array {
		$country = $market['country'] ?? null;

		if ( ! is_string( $country ) || ! Countries::is_country( $country ) ) {
			return null;
		}

		$currency = $market['currency'] ?? null;
		$units    = $market['units'] ?? null;
		$data     = $market['data'] ?? null;

		return array(
			'country'  => $country,
			'currency' => is_string( $currency ) ? $currency : null,
			'units'    => is_string( $units ) ? $units : 'metric',
			'data'     => (object) ( is_array( $data ) ? $data : array() ),
		);
	}

	/**
	 * What is stored with posts and terms: the groups with their members,
	 * where the members came from, what is left untranslated on purpose,
	 * what is left out of a market language, the posts kept only in their
	 * own language (they have that role and no group), and equivalents,
	 * whose targets are read once all objects of their kind are. An origin
	 * nobody stored stays null. Posts come before terms, each in ID order.
	 *
	 * @param EditionsDocument $document Editions.
	 * @param EditionOrder     $order    Order of the editions.
	 * @return array{groups:list<array<string,mixed>>,provenance:list<array<string,mixed>>,left_untranslated:list<array<string,mixed>>,not_in_market:list<array<string,mixed>>,market_only:list<array<string,mixed>>,equivalents:list<array<string,mixed>>}
	 * @throws ServiceError When the database does not answer in full.
	 */
	private function objects( EditionsDocument $document, EditionOrder $order ): array {
		$main        = $document->main()->id;
		$groups      = array();
		$provenance  = array();
		$left        = array();
		$left_out    = array();
		$market_only = array();
		$equivalents = array();

		foreach ( ObjectRef::KINDS as $kind ) {
			$with_equivalents = array();

			foreach ( $this->reader->objects( $kind ) as $object ) {
				$ref = array(
					'kind' => $kind,
					'id'   => $object['id'],
				);

				if ( null !== $object['group'] ) {
					$groups[ $object['group'] ][] = $ref + self::membership( $object, $main );

					if ( null !== $object['source_id'] || null !== $object['origin'] ) {
						$provenance[] = $ref + array(
							'source_id' => $object['source_id'],
							'origin'    => null === $object['origin'] ? null : GroupMeta::origin_of( $object['origin'] ),
						);
					}
				} elseif ( GroupMeta::ROLE_MARKET_ONLY === $object['role'] ) {
					$market_only[] = $ref + self::membership( $object, $main );
				}

				if ( array() !== $object['left_untranslated'] ) {
					$left[] = $ref + self::found( $object ) + array( 'editions' => $order->ids( $object['left_untranslated'] ) );
				}

				if ( array() !== $object['not_in_market'] ) {
					$left_out[] = $ref + self::found( $object ) + array( 'editions' => $order->ids( $object['not_in_market'] ) );
				}

				if ( array() !== $object['equivalents'] ) {
					$with_equivalents[] = $object;
				}
			}//end foreach

			array_push( $equivalents, ...$this->equivalents( $kind, $with_equivalents, $order ) );
		}//end foreach

		ksort( $groups, SORT_STRING );
		$listed = array();

		foreach ( $groups as $id => $members ) {
			usort( $members, static fn ( array $one, array $other ): int => array( $order->compare( $one['edition'], $other['edition'] ), $one['id'] ) <=> array( 0, $other['id'] ) );

			$listed[] = array(
				'id'      => (string) $id,
				'members' => $members,
			);
		}

		return array(
			'groups'            => $listed,
			'provenance'        => $provenance,
			'left_untranslated' => $left,
			'not_in_market'     => $left_out,
			'market_only'       => $market_only,
			'equivalents'       => $equivalents,
		);
	}

	/**
	 * The entries of objects with equivalents, each target with what finds
	 * it on another site. A target that no longer exists is left out, and so
	 * is an object whose targets are all gone.
	 *
	 * @param string       $kind    `post` or `term`.
	 * @param array        $objects Objects with equivalents, as read.
	 * @phpstan-param list<ObjectRow> $objects
	 * @param EditionOrder $order   Order of the editions.
	 * @return list<array<string,mixed>>
	 * @throws ServiceError When the database does not answer in full.
	 */
	private function equivalents( string $kind, array $objects, EditionOrder $order ): array {
		$ids = array();

		foreach ( $objects as $object ) {
			array_push( $ids, ...array_values( $object['equivalents'] ) );
		}

		$targets = array() === $ids ? array() : $this->reader->objects_by_id( $kind, $ids );
		$entries = array();

		foreach ( $objects as $object ) {
			$found = array();

			foreach ( $object['equivalents'] as $edition => $id ) {
				if ( isset( $targets[ $id ] ) ) {
					$found[ $edition ] = $targets[ $id ];
				}
			}

			if ( array() !== $found ) {
				$entries[] = array(
					'kind' => $kind,
					'id'   => $object['id'],
				) + self::found( $object ) + array( 'equivalents' => $order->map( $found ) );
			}
		}

		return $entries;
	}

	/**
	 * What finds a post or term on another site.
	 *
	 * @param array $row Object, as read.
	 * @phpstan-param ObjectRow $row
	 * @return array{type:string,guid:string|null,path:string|null,status:string|null}
	 */
	private static function found( array $row ): array {
		return array(
			'type'   => $row['type'],
			'guid'   => $row['guid'],
			'path'   => $row['path'],
			'status' => $row['status'],
		);
	}

	/**
	 * What the entry of a group's member, or of a post kept only in its own
	 * language, says besides its kind and ID. One without a stored edition
	 * belongs to the main one, and a member without a role is a
	 * translation, as SiteChorus's own rules read them.
	 *
	 * @param array  $row  Object, as read.
	 * @param string $main ID of the main edition.
	 * @phpstan-param ObjectRow $row
	 * @return array{edition:string,role:string,type:string,guid:string|null,path:string|null,status:string|null}
	 */
	private static function membership( array $row, string $main ): array {
		return array(
			'edition' => $row['edition'] ?? $main,
			'role'    => $row['role'] ?? GroupMeta::ROLE_TRANSLATION,
		) + self::found( $row );
	}

	/**
	 * Every image with texts in another language or with a version, by ID.
	 *
	 * @param EditionOrder $order Order of the editions.
	 * @return list<array<string,mixed>>
	 * @throws ServiceError When the database does not answer in full.
	 */
	private function media( EditionOrder $order ): array {
		$texts    = $this->reader->image_texts();
		$stored   = MediaVersions::current();
		$versions = array();

		foreach ( array_keys( $stored->files() ) as $image ) {
			$versions[ $image ] = $stored->versions( $image );
		}

		$images      = array_keys( $texts + $versions );
		$attachments = $this->reader->attachments( array_merge( $images, ...array_map( 'array_values', array_values( $versions ) ) ) );
		$media       = array();

		sort( $images );

		foreach ( $images as $image ) {
			if ( ! isset( $attachments[ $image ] ) ) {
				continue;
			}

			$files = array();

			foreach ( $versions[ $image ] ?? array() as $edition => $version ) {
				if ( isset( $attachments[ $version ] ) ) {
					$files[ $edition ] = array(
						'id'   => $version,
						'guid' => $attachments[ $version ]['guid'],
						'file' => $attachments[ $version ]['file'],
					);
				}
			}

			$media[] = array(
				'id'       => $image,
				'guid'     => $attachments[ $image ]['guid'],
				'file'     => $attachments[ $image ]['file'],
				'texts'    => $order->map( $texts[ $image ] ?? array() ),
				'versions' => $order->map( $files ),
			);
		}//end foreach

		return $media;
	}

	/**
	 * Every theme, plugin or site text with a stored translation, by domain,
	 * context and original.
	 *
	 * @param EditionOrder $order Order of the editions.
	 * @return list<array<string,mixed>>
	 * @throws ServiceError When the database does not answer in full.
	 */
	private function strings( EditionOrder $order ): array {
		$texts = array();
		$after = 0;

		do {
			$page  = $this->catalogue->translated_page( ExportReader::BATCH, $after );
			$found = count( $page );
			ExportReader::require_answer();

			foreach ( $page as $id => $entry ) {
				$after        = $id;
				$text         = $entry['string'];
				$translations = array();

				foreach ( $entry['translations'] as $translation ) {
					$translations[ $translation->edition ] = array(
						'text'       => $translation->plural ? $translation->forms : $translation->text(),
						'origin'     => $translation->origin,
						'updated_at' => str_replace( ' ', 'T', $translation->updated_at ) . 'Z',
					);
				}

				// The three fields together are unique and sort as a person reads them.
				$texts[ $text->domain . "\0" . $text->context . "\0" . $text->original ] = array(
					'domain'       => $text->domain,
					'context'      => '' === $text->context ? null : $text->context,
					'original'     => $text->original,
					'plural'       => $text->plural,
					'source_kind'  => $text->source_kind,
					'source_slug'  => $text->source_slug,
					'translations' => $order->map( $translations ),
				);
			}//end foreach
		} while ( ExportReader::BATCH === $found );

		ksort( $texts, SORT_STRING );

		return array_values( $texts );
	}

	/**
	 * The stored site texts by edition and key, such as `blogname`.
	 *
	 * @param EditionOrder $order Order of the editions.
	 * @return object
	 */
	private static function site_texts( EditionOrder $order ): object {
		$texts = array();

		foreach ( SiteTexts::from_option( get_option( SiteTexts::OPTION, '' ) )->all() as $edition => $stored ) {
			ksort( $stored, SORT_STRING );
			$texts[ $edition ] = (object) $stored;
		}

		return $order->map( $texts );
	}
}
