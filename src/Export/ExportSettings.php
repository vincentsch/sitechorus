<?php
/**
 * The settings in the export.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Export;

use SiteChorus\Settings\Settings;

/**
 * The `settings` section of the export: the stored settings, field by
 * field, so a setting added later enters the export only with a line here
 * and in `Api\ExportSchemas`. It is built from the stored settings and never
 * from the answer of `GET /settings`, which adds derived fields and the
 * address of the IndexNow key.
 *
 * Left out is `sources` as a whole: monthly caps, quality and automatic
 * updates belong to this site's accounts and name the WordPress user who
 * turned them on.
 */
final class ExportSettings {

	/**
	 * The section.
	 *
	 * @param Settings     $settings Stored settings.
	 * @param EditionOrder $order    Order of the editions.
	 * @return array<string,mixed>
	 */
	public static function section( Settings $settings, EditionOrder $order ): array {
		return array(
			'translatable_post_types'            => $settings->translatable_post_types,
			'translatable_taxonomies'            => $settings->translatable_taxonomies,
			'untranslated_post_types'            => $settings->untranslated_post_types,
			'untranslated_taxonomies'            => $settings->untranslated_taxonomies,
			'translatable_meta_keys'             => $settings->translatable_meta_keys,
			'copied_meta_keys'                   => $settings->copied_meta_keys,
			'ignored_meta_keys'                  => $settings->ignored_meta_keys,
			'glossary'                           => array_map(
				static fn ( array $entry ): array => array(
					'term'         => $entry['term'],
					'translations' => $order->map( $entry['translations'] ),
					'note'         => $entry['note'],
				),
				$settings->glossary
			),
			'translation_notes'                  => $order->map(
				array_map(
					static fn ( array $note ): object => self::only( $note, array( 'form_of_address', 'instructions', 'readers', 'measurements', 'local_facts' ) ),
					$settings->translation_notes
				)
			),
			'bases'                              => $order->map( array_map( array( self::class, 'bases' ), $settings->bases ) ),
			'bases_previous'                     => $order->map( array_map( array( self::class, 'bases' ), $settings->bases_previous ) ),
			'x_default'                          => $settings->x_default,
			'suggestion'                         => array(
				'enabled'           => $settings->suggestion['enabled'],
				'position'          => $settings->suggestion['position'],
				'home_when_missing' => $settings->suggestion['home_when_missing'],
				'texts'             => $order->map(
					array_map(
						static fn ( array $texts ): object => self::only( $texts, array( 'message', 'home_message', 'go', 'close' ) ),
						$settings->suggestion['texts']
					)
				),
			),
			'setup'                              => array(
				'translate_by_hand' => $settings->setup['translate_by_hand'],
				'switcher_placed'   => $settings->setup['switcher_placed'],
			),
			'roles'                              => null === $settings->roles ? null : (object) array_map(
				static fn ( array $rights ): array => array(
					'translate' => $rights['translate'],
					'manage'    => $rights['manage'],
				),
				$settings->roles
			),
			'run_paid_jobs_without_confirmation' => $settings->run_paid_jobs_without_confirmation,
			'keep_activity'                      => $settings->keep_activity,
			'keep_old_change_records'            => $settings->keep_old_change_records,
			'delete_data_on_uninstall'           => $settings->delete_data_on_uninstall,
			'indexnow'                           => $settings->indexnow,
			'market_page_post_types'             => $settings->market_page_post_types,
			'market_page_taxonomies'             => $settings->market_page_taxonomies,
		);
	}

	/**
	 * One edition's words in addresses, now or before: one value or the
	 * earlier ones per part, and per taxonomy and post type.
	 *
	 * @param array<string,mixed> $entry Stored entry.
	 * @return object
	 */
	private static function bases( array $entry ): object {
		foreach ( array( 'taxonomies', 'post_types' ) as $group ) {
			if ( isset( $entry[ $group ] ) ) {
				$entry[ $group ] = (object) $entry[ $group ];
			}
		}

		return self::only( $entry, array( 'taxonomies', 'post_types', 'author', 'search', 'page', 'front' ) );
	}

	/**
	 * The named fields that are stored, in the given order, as a JSON
	 * object also when none is.
	 *
	 * @param array<string,mixed> $stored Stored fields.
	 * @param string[]            $fields Field names.
	 * @phpstan-param list<string> $fields
	 * @return object
	 */
	private static function only( array $stored, array $fields ): object {
		$kept = array();

		foreach ( $fields as $field ) {
			if ( isset( $stored[ $field ] ) ) {
				$kept[ $field ] = $stored[ $field ];
			}
		}

		return (object) $kept;
	}
}
