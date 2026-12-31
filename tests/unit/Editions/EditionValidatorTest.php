<?php
/**
 * Edition validation.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Unit\Editions;

use PHPUnit\Framework\TestCase;
use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionAddress;
use SiteChorus\Editions\EditionsDocument;
use SiteChorus\Editions\EditionValidator;
use SiteChorus\Support\ErrorKind;
use SiteChorus\Support\ServiceError;

final class EditionValidatorTest extends TestCase {

	private function edition( string $id, array $changes = array() ): Edition {
		return EditionValidator::edition_from_input(
			array_merge(
				array(
					'id'       => $id,
					'language' => $id,
					'locale'   => $id . '_' . strtoupper( $id ),
					'name'     => ucfirst( $id ),
				),
				$changes
			)
		);
	}

	private function main( array $changes = array() ): Edition {
		return $this->edition(
			'en',
			array_merge(
				array(
					'address' => array( 'mode' => 'root' ),
					'state'   => 'live',
					'locale'  => 'en_US',
				),
				$changes
			)
		);
	}

	private function assert_error( string $code, callable $callback ): ServiceError {
		try {
			$callback();
		} catch ( ServiceError $error ) {
			$codes = array_column( $error->details['errors'] ?? array( array( 'code' => $error->error_code ) ), 'code' );
			$this->assertContains( $code, $codes, 'Got ' . implode( ', ', $codes ) );
			$this->assertNotSame( '', $error->getMessage() );
			return $error;
		}

		$this->fail( "Expected {$code}." );
	}

	public function test_a_plain_language_needs_no_market_fields_and_gets_safe_defaults(): void {
		$edition = EditionValidator::edition_from_input(
			array(
				'id'       => 'de',
				'language' => 'de',
				'locale'   => 'de_DE',
				'name'     => 'German',
			)
		);

		$this->assertNull( $edition->market );
		$this->assertSame( Edition::STATE_HIDDEN, $edition->state );
		$this->assertSame( 'hide', $edition->content_policy );
		$this->assertSame( 'publish', $edition->update_rule );
		$this->assertSame( 'German', $edition->native_name );
		$this->assertSame( 'ltr', $edition->direction );
		$this->assertEquals( EditionAddress::prefix( 'de' ), $edition->address );
		$this->assertNull( $edition->fallback_edition );
		$this->assertNull( $edition->fallback_locale );
	}

	public function test_right_to_left_languages_default_to_rtl(): void {
		$this->assertSame( 'rtl', $this->edition( 'ar', array( 'locale' => 'ar' ) )->direction );
	}

	public function test_language_tags_are_checked_and_normalised(): void {
		foreach ( array( 'de', 'de-AT', 'pt-BR', 'zh-Hant-TW', 'es-419', 'sr-Latn', 'de-CH-1996', 'gsw', 'en-US-x-twain' ) as $tag ) {
			$this->assertTrue( EditionValidator::is_language_tag( $tag ), $tag );
		}

		foreach ( array( '', 'german', 'de_AT', 'de-', '-de', 'd', 'de-AT-', 'de AT', '123' ) as $tag ) {
			$this->assertFalse( EditionValidator::is_language_tag( $tag ), $tag );
		}

		$this->assertSame(
			'de-AT',
			$this->edition(
				'de-at',
				array(
					'language' => 'DE-at',
					'locale'   => 'de_AT',
				)
			)->language
		);
		$this->assertSame( 'zh-Hant-TW', EditionValidator::canonical_language_tag( 'ZH-hant-tw' ) );

		$this->assert_error( 'sitechorus_invalid_language', fn () => $this->edition( 'de', array( 'language' => 'de_DE' ) ) );
	}

	public function test_ids_locales_and_names_are_checked(): void {
		$this->assert_error( 'sitechorus_invalid_edition_id', fn () => $this->edition( 'DE' ) );
		$this->assert_error( 'sitechorus_invalid_edition_id', fn () => $this->edition( 'all' ) );
		$this->assert_error( 'sitechorus_invalid_edition_id', fn () => $this->edition( 'de--at' ) );
		$this->assert_error( 'sitechorus_invalid_edition_id', fn () => $this->edition( str_repeat( 'a', 21 ) ) );
		$this->assert_error( 'sitechorus_invalid_locale', fn () => $this->edition( 'de', array( 'locale' => 'de-DE' ) ) );
		$this->assert_error( 'sitechorus_invalid_name', fn () => $this->edition( 'de', array( 'name' => '<b>German</b>' ) ) );
		$this->assert_error( 'sitechorus_invalid_name', fn () => $this->edition( 'de', array( 'name' => '   ' ) ) );
		$this->assert_error( 'sitechorus_unknown_field', fn () => $this->edition( 'de', array( 'colour' => 'red' ) ) );

		$this->assertSame( 'de_DE_formal', $this->edition( 'de', array( 'locale' => 'de_DE_formal' ) )->locale );
	}

	public function test_an_id_needs_at_least_one_letter(): void {
		foreach ( array( 'de', 'de-at', 'es-419', 'x1', '419-es' ) as $id ) {
			$this->assertTrue( EditionValidator::is_valid_id( $id ), $id );
		}

		foreach ( array( '123', '0', '1-2', '419-419' ) as $id ) {
			$this->assertFalse( EditionValidator::is_valid_id( $id ), $id );
		}

		$error = $this->assert_error(
			'sitechorus_invalid_edition_id',
			fn () => $this->edition(
				'123',
				array(
					'language' => 'de',
					'locale'   => 'de_DE',
				)
			)
		);

		$this->assertSame(
			array(
				array(
					'code'    => 'sitechorus_invalid_edition_id',
					'field'   => 'id',
					'message' => 'The language ID must be lowercase letters and numbers with at least one letter, optionally joined by hyphens, at most 20 characters, for example "de" or "de-at". "all", "none" and "default" are reserved.',
				),
			),
			$error->details['errors']
		);
		$this->assertSame(
			'es-419',
			$this->edition(
				'es-419',
				array(
					'language' => 'es-419',
					'locale'   => 'es_MX',
				)
			)->id
		);
	}

	public function test_every_problem_is_listed_with_its_field(): void {
		$error = $this->assert_error(
			'sitechorus_invalid_language',
			fn () => EditionValidator::edition_from_input(
				array(
					'id'        => 'de',
					'language'  => 'x',
					'locale'    => 'nope',
					'name'      => 'German',
					'direction' => 'up',
				)
			)
		);

		$this->assertSame( ErrorKind::Invalid, $error->kind );
		$this->assertSame( array( 'language', 'locale', 'direction' ), array_column( $error->details['errors'], 'field' ) );
	}

	public function test_an_omitted_address_uses_the_id_as_prefix_and_checks_it(): void {
		$this->assertEquals( EditionAddress::prefix( 'de' ), $this->edition( 'de' )->address );

		$this->assert_error( 'sitechorus_invalid_prefix', fn () => $this->edition( 'feed' ) );
		$this->assert_error(
			'sitechorus_invalid_prefix',
			fn () => $this->edition(
				'wp-admin',
				array(
					'language' => 'de',
					'locale'   => 'de_DE',
				)
			)
		);

		// An update without an address keeps the stored one.
		$edition = $this->edition(
			'de',
			array(
				'address' => array(
					'mode'   => 'domain',
					'domain' => 'example.de',
				),
			)
		);
		$this->assertEquals( EditionAddress::domain( 'example.de' ), EditionValidator::edition_from_input( array( 'name' => 'Deutsch' ), $edition )->address );
	}

	public function test_addresses_are_checked(): void {
		$this->assert_error(
			'sitechorus_invalid_prefix',
			fn () => $this->edition(
				'de',
				array(
					'address' => array(
						'mode'   => 'prefix',
						'prefix' => 'wp-admin',
					),
				)
			)
		);
		$this->assert_error(
			'sitechorus_invalid_prefix',
			fn () => $this->edition(
				'de',
				array(
					'address' => array(
						'mode'   => 'prefix',
						'prefix' => 'feed',
					),
				)
			)
		);
		$this->assert_error(
			'sitechorus_invalid_domain',
			fn () => $this->edition(
				'de',
				array(
					'address' => array(
						'mode'   => 'domain',
						'domain' => 'https://example.de/',
					),
				)
			)
		);
		$this->assert_error( 'sitechorus_invalid_address', fn () => $this->edition( 'de', array( 'address' => array( 'mode' => 'subdomain' ) ) ) );

		$this->assertEquals(
			EditionAddress::prefix( 'deutsch' ),
			$this->edition(
				'de',
				array(
					'address' => array(
						'mode'   => 'prefix',
						'prefix' => '/Deutsch/',
					),
				)
			)->address
		);
		$this->assertEquals(
			EditionAddress::domain( 'example.de' ),
			$this->edition(
				'de',
				array(
					'address' => array(
						'mode'   => 'domain',
						'domain' => 'Example.DE',
					),
				)
			)->address
		);
	}

	public function test_the_main_edition_must_be_live(): void {
		EditionValidator::check_document( new EditionsDocument( 'en', array( $this->main() ) ) );

		$this->assert_error(
			'sitechorus_main_edition_must_be_live',
			fn () => EditionValidator::check_document( new EditionsDocument( 'en', array( $this->main( array( 'state' => 'hidden' ) ) ) ) )
		);

		$this->assert_error(
			'sitechorus_main_edition_missing',
			fn () => EditionValidator::check_document( new EditionsDocument( 'fr', array( $this->main() ) ) )
		);
	}

	public function test_only_the_main_edition_may_use_the_root_address(): void {
		$this->assert_error(
			'sitechorus_root_address_not_main',
			fn () => EditionValidator::check_document(
				new EditionsDocument( 'en', array( $this->main(), $this->edition( 'de', array( 'address' => array( 'mode' => 'root' ) ) ) ) )
			)
		);

		// The main edition may use a prefix or a domain instead; then no edition is at the root.
		EditionValidator::check_document(
			new EditionsDocument(
				'en',
				array(
					$this->main(
						array(
							'address' => array(
								'mode'   => 'prefix',
								'prefix' => 'en',
							),
						)
					),
					$this->edition(
						'de',
						array(
							'address' => array(
								'mode'   => 'domain',
								'domain' => 'example.de',
							),
						)
					),
				)
			)
		);
		$this->addToAssertionCount( 1 );
	}

	public function test_prefixes_domains_and_language_tags_are_unique(): void {
		$this->assert_error(
			'sitechorus_duplicate_prefix',
			fn () => EditionValidator::check_document(
				new EditionsDocument(
					'en',
					array(
						$this->main(),
						$this->edition( 'de' ),
						$this->edition(
							'at',
							array(
								'language' => 'de-AT',
								'locale'   => 'de_AT',
								'address'  => array(
									'mode'   => 'prefix',
									'prefix' => 'de',
								),
							)
						),
					)
				)
			)
		);

		$this->assert_error(
			'sitechorus_duplicate_domain',
			fn () => EditionValidator::check_document(
				new EditionsDocument(
					'en',
					array(
						$this->main(),
						$this->edition(
							'de',
							array(
								'address' => array(
									'mode'   => 'domain',
									'domain' => 'example.de',
								),
							)
						),
						$this->edition(
							'fr',
							array(
								'address' => array(
									'mode'   => 'domain',
									'domain' => 'example.de',
								),
							)
						),
					)
				)
			)
		);

		$this->assert_error(
			'sitechorus_duplicate_language',
			fn () => EditionValidator::check_document(
				new EditionsDocument(
					'en',
					array(
						$this->main(),
						$this->edition( 'de' ),
						$this->edition(
							'de2',
							array(
								'language' => 'de',
								'locale'   => 'de_DE',
							)
						),
					)
				)
			)
		);
	}

	public function test_fallback_editions_must_exist_and_never_form_a_cycle(): void {
		$this->assert_error( 'sitechorus_fallback_cycle', fn () => $this->edition( 'de', array( 'fallback_edition' => 'de' ) ) );

		$this->assert_error(
			'sitechorus_fallback_edition_not_found',
			fn () => EditionValidator::check_document( new EditionsDocument( 'en', array( $this->main(), $this->edition( 'de', array( 'fallback_edition' => 'fr' ) ) ) ) )
		);

		$this->assert_error(
			'sitechorus_fallback_cycle',
			fn () => EditionValidator::check_document(
				new EditionsDocument(
					'en',
					array(
						$this->main(),
						$this->edition( 'de', array( 'fallback_edition' => 'fr' ) ),
						$this->edition( 'fr', array( 'fallback_edition' => 'it' ) ),
						$this->edition( 'it', array( 'fallback_edition' => 'de' ) ),
					)
				)
			)
		);

		// A chain that ends is fine.
		EditionValidator::check_document(
			new EditionsDocument(
				'en',
				array(
					$this->main(),
					$this->edition( 'de', array( 'fallback_edition' => 'en' ) ),
					$this->edition(
						'at',
						array(
							'language'         => 'de-AT',
							'locale'           => 'de_AT',
							'fallback_edition' => 'de',
						)
					),
				)
			)
		);
		$this->addToAssertionCount( 1 );
	}

	public function test_updates_keep_the_id_and_unchanged_fields(): void {
		$edition = $this->edition(
			'de',
			array(
				'native_name' => 'Deutsch',
				'flag'        => 'DE',
			)
		);

		$updated = EditionValidator::edition_from_input( array( 'name' => 'German (Germany)' ), $edition );

		$this->assertSame( 'de', $updated->id );
		$this->assertSame( 'German (Germany)', $updated->name );
		$this->assertSame( 'Deutsch', $updated->native_name );
		$this->assertSame( 'de', $updated->flag );

		$this->assert_error( 'sitechorus_edition_id_immutable', fn () => EditionValidator::edition_from_input( array( 'id' => 'deu' ), $edition ) );

		$cleared = EditionValidator::edition_from_input( array( 'flag' => '' ), $edition );
		$this->assertNull( $cleared->flag );
	}

	public function test_stored_fields_without_behaviour_are_validated(): void {
		$edition = $this->edition(
			'at',
			array(
				'language'        => 'de-AT',
				'locale'          => 'de_AT',
				'fallback_locale' => 'de_DE',
				'content_policy'  => 'fallback',
				'update_rule'     => 'flag_only',
				'market'          => array(
					'country'  => 'at',
					'currency' => 'eur',
					'data'     => array( 'vat_rate' => 20 ),
				),
			)
		);

		$this->assertSame( 'de_DE', $edition->fallback_locale );
		$this->assertSame( 'fallback', $edition->content_policy );
		$this->assertSame( 'flag_only', $edition->update_rule );
		$this->assertSame(
			array(
				'country'  => 'AT',
				'currency' => 'EUR',
				'units'    => 'metric',
				'data'     => array( 'vat_rate' => 20 ),
			),
			$edition->market
		);

		$this->assert_error( 'sitechorus_invalid_content_policy', fn () => $this->edition( 'de', array( 'content_policy' => 'show' ) ) );
		$this->assert_error( 'sitechorus_invalid_update_rule', fn () => $this->edition( 'de', array( 'update_rule' => 'never' ) ) );
		$this->assert_error( 'sitechorus_invalid_market', fn () => $this->edition( 'de', array( 'market' => array( 'country' => 'Austria' ) ) ) );
		$this->assert_error(
			'sitechorus_invalid_market',
			fn () => $this->edition(
				'de',
				array(
					'market' => array(
						'country' => 'AT',
						'tax'     => 1,
					),
				)
			)
		);
		$this->assert_error( 'sitechorus_invalid_order', fn () => $this->edition( 'de', array( 'order' => -1 ) ) );
	}

	public function test_market_texts_count_characters_up_to_one_thousand(): void {
		$market = fn ( string $text ): array => array(
			'market' => array(
				'country' => 'AT',
				'data'    => array( 'note' => $text ),
			),
		);

		$this->assertSame( str_repeat( 'ä', 1000 ), $this->edition( 'de', $market( str_repeat( 'ä', 1000 ) ) )->market['data']['note'] ?? null );
		$this->assert_error( 'sitechorus_invalid_market', fn () => $this->edition( 'de', $market( str_repeat( 'a', 1001 ) ) ) );
	}

	public function test_editions_round_trip_through_plain_data(): void {
		$edition = $this->edition(
			'de',
			array(
				'native_name'      => 'Deutsch',
				'fallback_edition' => 'en',
				'order'            => 3,
			)
		);

		$this->assertEquals( $edition, Edition::from_array( $edition->to_array() ) );
		$this->assertSame(
			array( 'id', 'language', 'locale', 'fallback_locale', 'name', 'native_name', 'direction', 'address', 'fallback_edition', 'state', 'flag', 'market', 'content_policy', 'update_rule', 'order', 'previous_addresses' ),
			array_keys( $edition->to_array() )
		);
	}
}
