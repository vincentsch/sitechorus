<?php
/**
 * The abilities for theme and plugin texts.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Abilities;

use SiteChorus\Tests\Support\ApiTestCase;
use SiteChorus\Tests\Support\StringsFixtures;

final class StringAbilitiesTest extends ApiTestCase {

	use StringsFixtures;

	public function set_up(): void {
		parent::set_up();

		$this->add_edition( 'de', 'German', true, array( 'locale' => 'de_DE' ) );
		$this->use_birkenhof();
		$this->login_with_application_password( $this->admin() );
	}

	public function tear_down(): void {
		$this->clean_up_strings();

		parent::tear_down();
	}

	public function test_texts_are_listed_as_their_route_lists_them_and_translated_with_a_dry_run_first(): void {
		$this->scan_now();

		$query  = array(
			'edition' => 'de',
			'search'  => 'Read more',
		);
		$listed = wp_get_ability( 'sitechorus/list-strings' )->execute( $query );
		$this->assertNotWpError( $listed );

		$route = $this->data( $this->api( 'GET', '/strings', $query ) );
		$this->assertSame( $route, json_decode( (string) wp_json_encode( $listed ), true ) );

		$read_more = current( array_filter( $route['items'], static fn ( array $item ): bool => 'Read more' === $item['text'] && '' === (string) $item['context'] ) );
		$this->assertIsArray( $read_more );

		$input = array(
			'id'      => $read_more['id'],
			'edition' => 'de',
			'text'    => 'Weiterlesen',
		);

		$dry = wp_get_ability( 'sitechorus/set-string' )->execute( $input + array( 'dry_run' => true ) );
		$this->assertNotWpError( $dry );
		$this->assertSame( array( 'Translate "Read more" into German.' ), $dry->summary );

		$saved = wp_get_ability( 'sitechorus/set-string' )->execute( $input );
		$this->assertNotWpError( $saved );
		$this->assertSame( 'Weiterlesen', $saved->string->translation->text );
	}
}
