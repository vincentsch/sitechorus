<?php
/**
 * Settings → Content's "Market pages" card.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use DOMDocument;
use DOMElement;
use DOMXPath;
use SiteChorus\Admin\SettingsForm;
use SiteChorus\Admin\SettingsScreen;
use SiteChorus\Content\TranslatableTypes;
use SiteChorus\Editions\EditionService;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Security\Actor;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Tests\Support\MarketsTestCase;
use SiteChorus\Tests\Support\WooCommerceProducts;

final class SettingsMarketPagesCardTest extends MarketsTestCase {

	use WooCommerceProducts;

	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		SettingsForm::reset();
	}

	public function tear_down(): void {
		self::unregister_woocommerce_products();
		SettingsForm::reset();
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();

		parent::tear_down();
	}

	/**
	 * Settings → Content.
	 *
	 * @return string
	 */
	private function render(): string {
		$_GET = array(
			'page' => SettingsScreen::PAGE,
			'tab'  => 'content',
		);
		ob_start();

		try {
			SettingsScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
	}

	/**
	 * Send the tab's form.
	 *
	 * @param array<string,mixed> $fields Fields.
	 * @return string|null Redirect.
	 */
	private function submit( array $fields ): ?string {
		$_GET     = array(
			'page' => SettingsScreen::PAGE,
			'tab'  => 'content',
		);
		$_POST    = $fields + array(
			SettingsForm::nonce_field( 'content' ) => wp_create_nonce( SettingsForm::nonce_action( 'content' ) ),
			'settings_complete'                    => '1',
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		try {
			return SettingsScreen::handle();
		} finally {
			$_POST    = array();
			$_REQUEST = array();
			MarketPages::forget();
		}
	}

	/**
	 * What a browser sends when the tab is submitted as shown.
	 *
	 * @param string $html The tab.
	 * @return array<string,mixed>
	 */
	private function form( string $html ): array {
		$dom = new DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();

		$xpath = new DOMXPath( $dom );
		$form  = $xpath->query( '//form[contains(@class, "sc-settings-form")]' )->item( 0 );
		$pairs = array();

		$this->assertInstanceOf( DOMElement::class, $form );

		foreach ( $xpath->query( './/input|.//select', $form ) as $field ) {
			$name = $field->getAttribute( 'name' );

			if ( '' === $name || str_contains( $name, 'ROWINDEX' ) || str_ends_with( $name, '_nonce' ) || '_wp_http_referer' === $name ) {
				continue;
			}

			if ( 'select' === $field->nodeName ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM's own property.
				$value = '';

				foreach ( $field->getElementsByTagName( 'option' ) as $index => $option ) {
					if ( 0 === $index || $option->hasAttribute( 'selected' ) ) {
						$value = $option->getAttribute( 'value' );
					}
				}

				$pairs[] = rawurlencode( $name ) . '=' . rawurlencode( $value );
				continue;
			}

			if ( in_array( $field->getAttribute( 'type' ), array( 'checkbox', 'radio' ), true ) && ! $field->hasAttribute( 'checked' ) ) {
				continue;
			}

			$pairs[] = rawurlencode( $name ) . '=' . rawurlencode( $field->getAttribute( 'value' ) );
		}//end foreach

		parse_str( implode( '&', $pairs ), $fields );

		return $fields;
	}

	/**
	 * Readable text of HTML.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private function text( string $html ): string {
		return (string) preg_replace( '/\s+/', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '><', '> <', $html ) ), ENT_QUOTES ) );
	}

	/**
	 * The stored settings.
	 *
	 * @return Settings
	 */
	private function stored(): Settings {
		return ( new SettingsStore() )->get();
	}

	public function test_the_card_lists_the_kinds_and_the_languages_that_show_market_pages(): void {
		$html = $this->render();
		$text = $this->text( $html );

		$this->assertStringContainsString( '<h2 id="sitechorus-market-pages-title">Market pages</h2>', $html );
		$this->assertStringContainsString( 'A market language such as German (Austria) shows these kinds of pages at its own address with its own details, until it has its own version. Other pages and posts stay at their German address.', $text );
		$this->assertMatchesRegularExpression( '/name="market_page_post_types\[\]" value="page" checked=\'checked\'[^>]*\/> <span>Pages<\/span>/', $html );
		$this->assertMatchesRegularExpression( '/name="market_page_post_types\[\]" value="post"(?! checked)[^>]*\/> <span>Posts<\/span>/', $html );
		$this->assertStringNotContainsString( 'name="market_page_post_types[]" value="attachment"', $html, 'Media files never are market pages.' );
		$this->assertStringNotContainsString( 'name="market_page_post_types[]" value="wp_template"', $html, 'Neither are the parts a site is built from.' );
		$this->assertStringContainsString( 'Languages that show market pages German (Austria) at example.org/at/', $text );
		$this->assertStringContainsString( '<input type="hidden" name="market_pages_shown" value="1" />', $html );
	}

	public function test_the_card_saves_with_the_tab_also_with_every_box_unchecked(): void {
		$fields                           = $this->form( $this->render() );
		$fields['market_page_post_types'] = array( 'page', 'post' );

		$this->assertStringContainsString( 'notice=saved', (string) $this->submit( $fields ) );
		$this->assertSame( array( 'page', 'post' ), $this->stored()->market_page_post_types );

		$fields = $this->form( $this->render() );
		unset( $fields['market_page_post_types'] );

		$this->assertStringContainsString( 'notice=saved', (string) $this->submit( $fields ) );
		$this->assertSame( array(), $this->stored()->market_page_post_types );
	}

	public function test_the_card_offers_the_archives_of_translated_public_taxonomies_and_saves_them(): void {
		$this->add_page_taxonomies();
		$this->choose_taxonomies( array( 'topic' ) );

		$html = $this->render();
		$text = $this->text( $html );

		$this->assertMatchesRegularExpression( '/<legend class="sc-label">Archives of<\/legend>/', $html );
		$this->assertMatchesRegularExpression( '/name="market_page_taxonomies\[\]" value="topic" checked=\'checked\'[^>]*\/> <span>Topics<\/span>/', $html );
		$this->assertMatchesRegularExpression( '/name="market_page_taxonomies\[\]" value="category"(?! checked)[^>]*\/> <span>Categories<\/span>/', $html );
		$this->assertStringNotContainsString( 'name="market_page_taxonomies[]" value="nav_menu"', $html, 'It has no archives.' );
		$this->assertStringContainsString( 'An archive is shown in German (Austria) only while something in it is shown there.', $text );

		$fields                           = $this->form( $html );
		$fields['market_page_taxonomies'] = array( 'category', 'topic' );
		$this->assertStringContainsString( 'notice=saved', (string) $this->submit( $fields ) );
		$this->assertSame( array( 'category', 'topic' ), $this->stored()->market_page_taxonomies );
		$this->assertSame( array( 'page' ), $this->stored()->market_page_post_types );

		$fields = $this->form( $this->render() );
		unset( $fields['market_page_taxonomies'] );
		$this->assertStringContainsString( 'notice=saved', (string) $this->submit( $fields ) );
		$this->assertSame( array(), $this->stored()->market_page_taxonomies );
	}

	public function test_a_taxonomy_that_stops_being_translated_is_refused_at_its_own_boxes(): void {
		$fields                            = $this->form( $this->render() );
		$fields['market_page_taxonomies']  = array( 'category' );
		$fields['translatable_taxonomies'] = array_values( array_diff( (array) $fields['translatable_taxonomies'], array( 'category' ) ) );

		$this->assertNull( $this->submit( $fields ) );

		$html = $this->render();
		$this->assertStringContainsString( '<p class="sc-error" id="sitechorus-market-page-taxonomies-error">', $html );
		$this->assertStringNotContainsString( 'id="sitechorus-market-page-post-types-error"', $html );
		$this->assertMatchesRegularExpression( '/name="market_page_taxonomies\[\]" value="category" checked=\'checked\' aria-invalid="true" aria-describedby="sitechorus-market-page-taxonomies-error/', $html, 'What the person sent stays, marked.' );
		$this->assertSame( array(), $this->stored()->market_page_taxonomies, 'Nothing was saved.' );
	}

	public function test_without_market_details_there_is_no_card_and_the_tab_leaves_the_setting_alone(): void {
		$this->choose_taxonomies( array( 'category' ) );
		( new EditionService() )->update(
			Actor::system(),
			'de-at',
			array(
				'content_policy' => 'fallback',
				'market'         => null,
			)
		);
		MarketPages::forget();

		$html = $this->render();

		$this->assertStringNotContainsString( 'Market pages', $html );
		$this->assertStringNotContainsString( 'market_pages_shown', $html );
		$this->assertStringContainsString( 'notice=saved', (string) $this->submit( $this->form( $html ) ) );
		$this->assertSame( array( 'page' ), $this->stored()->market_page_post_types, 'Kept for when a language gets market details again.' );
		$this->assertSame( array( 'category' ), $this->stored()->market_page_taxonomies );
	}

	public function test_while_no_language_shows_market_pages_the_card_says_where_to_turn_them_on(): void {
		$this->change_edition( 'de-at', array( 'content_policy' => 'fallback' ) );

		$html = $this->render();
		$text = $this->text( $html );

		$this->assertStringContainsString( 'No language shows market pages yet. Choose "Show the original as a market page" on the page of German (Austria). Open German (Austria)', $text );
		$this->assertStringContainsString( 'page=sitechorus-languages&#038;view=edit&#038;edition=de-at', $html );
		$this->assertStringNotContainsString( 'Languages that show market pages', $text );
	}

	public function test_a_kind_that_stops_being_translated_is_refused_at_the_card(): void {
		$fields                            = $this->form( $this->render() );
		$fields['market_page_post_types']  = array( 'page', 'post' );
		$fields['translatable_post_types'] = array_values( array_diff( (array) $fields['translatable_post_types'], array( 'post' ) ) );

		$this->assertNull( $this->submit( $fields ) );

		$html = $this->render();
		$this->assertStringContainsString( '<p class="sc-error" id="sitechorus-market-page-post-types-error">Only translated, public kinds of content can be market pages, so these cannot: post.', $html );
		$this->assertMatchesRegularExpression( '/name="market_page_post_types\[\]" value="post" checked=\'checked\' aria-invalid="true" aria-describedby="sitechorus-market-page-post-types-error"/', $html, 'What the person sent stays, marked.' );
		$this->assertSame( array( 'page' ), $this->stored()->market_page_post_types, 'Nothing was saved.' );
	}
	public function test_woocommerces_products_can_be_market_pages_without_being_translated(): void {
		self::register_woocommerce_products();

		$html = $this->render();
		$this->assertMatchesRegularExpression( '/name="market_page_post_types\[\]" value="product"(?! checked)[^>]*\/> <span>Products<\/span>/', $html );
		$this->assertMatchesRegularExpression( '/name="market_page_taxonomies\[\]" value="product_cat"(?! checked)[^>]*\/> <span>Product categories<\/span>/', $html );

		$fields                           = $this->form( $html );
		$fields['market_page_post_types'] = array( 'page', 'product' );
		$fields['market_page_taxonomies'] = array( 'product_cat' );
		$this->assertStringContainsString( 'notice=saved', (string) $this->submit( $fields ) );

		$this->assertSame( array( 'page', 'product' ), $this->stored()->market_page_post_types );
		$this->assertSame( array( 'product_cat' ), $this->stored()->market_page_taxonomies );
		$this->assertNull( $this->stored()->translatable_post_types, 'Products are not translated.' );
		$this->assertNull( $this->stored()->translatable_taxonomies );
		$this->assertSame( array( 'product' ), ( new TranslatableTypes() )->only_for_markets( 'post' ) );

		$html = $this->render();
		$this->assertMatchesRegularExpression( '/name="market_page_post_types\[\]" value="product" checked=\'checked\'/', $html );
		$this->assertMatchesRegularExpression( '/name="translatable_post_types\[\]" value="product"(?! checked)/', $html, 'Still not checked as translated.' );
	}
}
