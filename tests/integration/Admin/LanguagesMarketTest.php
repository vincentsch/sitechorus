<?php
/**
 * The "Region and market" card on a language's page.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Admin;

use DOMDocument;
use DOMElement;
use DOMXPath;
use SiteChorus\Admin\LanguagesScreen;
use SiteChorus\Admin\Screens;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Markets\MarketPages;
use SiteChorus\Tests\Support\MarketsTestCase;

final class LanguagesMarketTest extends MarketsTestCase {

	public function set_up(): void {
		parent::set_up();

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		LanguagesScreen::handle();
	}

	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();

		parent::tear_down();
	}

	/**
	 * Send the form of a language's page.
	 *
	 * @param array<string,mixed> $fields Fields.
	 * @return string|null Redirect.
	 */
	private function submit( array $fields ): ?string {
		// WordPress slashes what a form sends.
		$_POST    = wp_slash( $fields ) + array( 'sitechorus_languages_nonce' => wp_create_nonce( 'sitechorus_languages' ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The test builds the request.

		try {
			return LanguagesScreen::handle();
		} finally {
			$_POST    = array();
			$_REQUEST = array();
			MarketPages::forget();
		}
	}

	/**
	 * A language's page.
	 *
	 * @param string $edition Language ID.
	 * @return string
	 */
	private function page( string $edition ): string {
		$_GET = array(
			'page'    => Screens::LANGUAGES,
			'view'    => 'edit',
			'edition' => $edition,
		);
		ob_start();

		try {
			LanguagesScreen::render();
		} finally {
			$html = (string) ob_get_clean();
		}

		return $html;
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
	 * What a browser sends when the page's form is submitted as shown: text
	 * fields, checked boxes and radios, selected options and hidden fields,
	 * without the nonce, the template rows and the buttons.
	 *
	 * @param string $html The page.
	 * @return array<string,mixed>
	 */
	private function form( string $html ): array {
		$dom = new DOMDocument();
		libxml_use_internal_errors( true );
		$dom->loadHTML( '<?xml encoding="utf-8"?>' . $html );
		libxml_clear_errors();

		$xpath = new DOMXPath( $dom );
		$form  = $xpath->query( '//form[@id="sitechorus-edit-form"]' )->item( 0 );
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
	 * A language's market details as stored.
	 *
	 * @param string $edition Language ID.
	 * @return array<string,mixed>|null
	 */
	private function market( string $edition ): ?array {
		return ( new EditionRegistry() )->get( $edition )->market;
	}

	/**
	 * The disclosure of the card, with whether it is open.
	 *
	 * @param string $html The page.
	 * @return string
	 */
	private function disclosure( string $html ): string {
		$this->assertSame( 1, preg_match( '/<details class="sc-more" id="sitechorus-language-region"[^>]*>/', $html, $match ) );

		return $match[0];
	}

	public function test_every_language_has_the_card_and_a_plain_one_keeps_it_closed(): void {
		$this->add_edition( 'it', 'Italian', true, array( 'locale' => 'it_IT' ) );

		$html = $this->page( 'it' );

		$this->assertStringContainsString( '<section class="sc-card sc-card--pad sc-stack" aria-labelledby="sitechorus-region-title">', $html );
		$this->assertStringContainsString( '<summary id="sitechorus-region-title">Add a region or market</summary>', $html, 'The disclosure names the card.' );
		$this->assertStringNotContainsString( 'Region and market', $html, 'No title says the same above it.' );
		$this->assertStringNotContainsString( ' open', $this->disclosure( $html ), 'Without a region, market details or another fallback the disclosure stays closed.' );
		$this->assertStringNotContainsString( 'data-sitechorus-remember="language-region"', $html, 'It opens by itself, not as the person left it.' );
		$this->assertStringNotContainsString( 'name="region"', $html, 'Italian has no regions in the languages table.' );
		$this->assertStringContainsString( '<select id="sitechorus-market-country" name="market_country" aria-describedby="sitechorus-market-country-help"><option value="" selected=\'selected\'>None</option>', $html );
		$this->assertStringContainsString( 'Choosing a country adds market details.', $html );
		$this->assertStringContainsString( '<option value="usual" selected=\'selected\'>The country&#039;s usual currency</option>', $html );
		$this->assertStringContainsString( '<option value="EUR">EUR · Euro</option>', $html );
		$this->assertMatchesRegularExpression( '/<select id="sitechorus-fallback-edition" name="fallback_edition"[^>]*><option value="en" selected=\'selected\'>English \(main language\)<\/option><option value="de">German<\/option><option value="de-at">German \(Austria\)<\/option><\/select>/', $html );
		$this->assertStringContainsString( 'Market pages, missing market details and, under &quot;Show the original&quot;, lists come from this language first, then from the main language.', $html );
		$this->assertStringNotContainsString( 'Remove market details', $html );
		$this->assertStringNotContainsString( 'Show the original as a market page', $html, 'Without market details the policy is not offered.' );
		$this->assertStringContainsString( 'id="sitechorus-market-data-template"', $html );
		$this->assertStringContainsString( 'data-sitechorus-add-row="sitechorus-market-data-template" data-sitechorus-rows-target="sitechorus-market-data-rows" hidden>Add a detail</button>', $html );
		$this->assertSame( 1, substr_count( $html, 'name="market_data[0][key]"' ), 'Without JavaScript the table ends with one empty row.' );
		$this->assertStringContainsString( 'PUT /wp-json/sitechorus/v1/editions/it/market', $html );
	}

	public function test_saving_the_page_as_shown_changes_no_market_details(): void {
		$this->add_edition(
			'de-ch',
			'German (Switzerland)',
			true,
			array(
				'language' => 'de-CH',
				'locale'   => 'de_CH',
			)
		);

		$html = $this->page( 'de-ch' );

		$this->assertStringContainsString( ' open', $this->disclosure( $html ), 'A language with a region opens the card.' );
		$this->assertStringContainsString( '<option value="" selected=\'selected\'>None</option><option value="CH">Switzerland (the language&#039;s region)</option>', $html, 'The region is offered right after None, not chosen.' );

		$fields         = $this->form( $html );
		$fields['name'] = 'Swiss German';

		$this->assertStringContainsString( 'notice=saved', (string) $this->submit( $fields ) );
		$this->assertSame( 'Swiss German', ( new EditionRegistry() )->get( 'de-ch' )->name );
		$this->assertNull( $this->market( 'de-ch' ), 'A save of something else never adds market details.' );

		$before = ( new EditionRegistry() )->get( 'de-at' );
		$this->assertStringContainsString( 'notice=saved', (string) $this->submit( $this->form( $this->page( 'de-at' ) ) ) );
		$this->assertSame( $before->market, $this->market( 'de-at' ), 'The stored details save unchanged.' );
		$this->assertSame( 'market_pages', ( new EditionRegistry() )->get( 'de-at' )->content_policy );
	}

	public function test_the_group_shows_stored_details_and_the_market_policy(): void {
		$html = $this->page( 'de-at' );
		$text = $this->text( $html );

		$this->assertStringContainsString( ' open', $this->disclosure( $html ) );
		$this->assertStringContainsString( '<option value="AT" selected=\'selected\'>Austria (the language&#039;s region)</option>', $html );
		$this->assertStringContainsString( '<option value="EUR" selected=\'selected\'>EUR · Euro</option>', $html );
		$this->assertStringContainsString( '<option value="metric" selected=\'selected\'>Metric</option>', $html );
		$this->assertStringContainsString( 'name="market_data[0][key]" value="partner_tag"', $html );
		$this->assertStringContainsString( 'name="market_data[0][value]" value="at-21"', $html );
		$this->assertStringContainsString( 'name="market_data[0][remove]" value="1"', $html );
		$this->assertStringContainsString( 'name="market_data[1][key]" value=""', $html );
		$this->assertStringContainsString( 'data-sitechorus-next-row="2"', $html );
		$this->assertStringContainsString( '<option value="de" selected=\'selected\'>German</option>', $html );
		$this->assertStringContainsString( '<button type="submit" class="button" name="market_remove" value="1">Remove market details</button>', $html );
		$this->assertStringNotContainsString( 'This differs from the language', $html );
		$this->assertStringContainsString( 'Show the original as a market page German (Austria) shows the chosen kinds of German pages at its own address, with its own details, where it has no version of its own. Other pages and posts stay at their German address. Choose them in Settings → Content', $text );
		$this->assertStringContainsString( 'tab=content#sitechorus-market-pages-title', $html );
		$this->assertStringContainsString( 'Lists and archives fill up with German originals.', $text, '"Show the original" names the language that stands in.' );
		$this->assertStringContainsString( 'wp sitechorus editions update de-at --market=&lt;json&gt;', $html );
	}

	public function test_choosing_a_country_adds_market_details_with_its_usual_currency(): void {
		$fields = array_merge(
			$this->form( $this->page( 'de' ) ),
			array(
				'market_country'  => 'CH',
				'market_currency' => 'usual',
				'market_units'    => 'imperial',
				'market_data'     => array(
					array(
						'key'   => 'hotline',
						'value' => '+41 44 000 00 00',
					),
					array(
						'key'   => '',
						'value' => '',
					),
				),
			)
		);

		$this->assertStringContainsString( 'notice=saved', (string) $this->submit( $fields ) );
		$this->assertSame(
			array(
				'country'  => 'CH',
				'currency' => 'CHF',
				'units'    => 'imperial',
				'data'     => array( 'hotline' => '+41 44 000 00 00' ),
			),
			$this->market( 'de' )
		);

		// No currency is a choice too.
		$fields                    = $this->form( $this->page( 'de' ) );
		$fields['market_currency'] = '';
		$this->submit( $fields );
		$this->assertNull( $this->market( 'de' )['currency'] );
	}

	public function test_a_country_other_than_the_region_is_allowed_and_said(): void {
		$fields                   = $this->form( $this->page( 'de-at' ) );
		$fields['market_country'] = 'DE';

		$this->assertStringContainsString( 'notice=saved', (string) $this->submit( $fields ) );
		$this->assertSame( 'DE', $this->market( 'de-at' )['country'] );
		$this->assertSame( 'EUR', $this->market( 'de-at' )['currency'], 'The chosen currency stays.' );

		$html = $this->page( 'de-at' );
		$this->assertStringContainsString( '<option value="DE" selected=\'selected\'>Germany</option>', $html );
		$this->assertStringContainsString( '<p class="sc-help" id="sitechorus-market-country-help">This differs from the language&#039;s region, Austria.</p>', $html );
	}

	public function test_without_a_country_the_other_market_fields_are_ignored_and_falls_back_to_saves(): void {
		$this->add_hidden_french();

		$fields                     = $this->form( $this->page( 'de' ) );
		$fields['market_country']   = '';
		$fields['market_currency']  = 'EUR';
		$fields['market_units']     = 'imperial';
		$fields['market_data']      = array(
			array(
				'key'   => 'hotline',
				'value' => '123',
			),
		);
		$fields['fallback_edition'] = 'fr';

		$this->assertStringContainsString( 'notice=saved', (string) $this->submit( $fields ) );
		$this->assertNull( $this->market( 'de' ) );
		$this->assertSame( 'fr', ( new EditionRegistry() )->get( 'de' )->fallback_edition, 'A language can fall back to another without market details.' );

		$html = $this->page( 'de' );
		$this->assertStringContainsString( ' open', $this->disclosure( $html ), 'Another fallback than the main language opens the card.' );
		$this->assertStringContainsString( '<option value="fr" selected=\'selected\'>French (hidden)</option>', $html );

		$fields                     = $this->form( $html );
		$fields['fallback_edition'] = 'en';
		$this->submit( $fields );
		$this->assertNull( ( new EditionRegistry() )->get( 'de' )->fallback_edition, 'The main language stands for no fallback.' );
	}

	public function test_removing_market_details_is_refused_while_the_language_shows_market_pages(): void {
		$sentence = 'German (Austria) shows market pages, which need market details. Choose another option under "When a page is not translated" first.';
		$fields   = $this->form( $this->page( 'de-at' ) );

		$this->assertNull( $this->submit( $fields + array( 'market_remove' => '1' ) ) );
		$this->assertNotNull( $this->market( 'de-at' ) );

		$html = $this->page( 'de-at' );
		$this->assertStringContainsString( '<section class="sc-card sc-card--pad sc-stack" aria-labelledby="sitechorus-region-title"><p class="sc-error" id="sitechorus-market-error">' . esc_html( $sentence ) . '</p>', $html, 'The refusal is red at the top of the card.' );
		$this->assertStringContainsString( ' open', $this->disclosure( $html ) );

		// Choosing None for the country is the same removal.
		LanguagesScreen::handle();
		$fields['market_country'] = '';
		$this->assertNull( $this->submit( $fields ) );
		$html = $this->page( 'de-at' );
		$this->assertStringContainsString( esc_html( $sentence ), $html );
		$this->assertStringContainsString( '<option value="" selected=\'selected\'>None</option>', $html, 'What the person sent stays.' );

		// With another policy in the same save, the details go.
		LanguagesScreen::handle();
		$fields                   = $this->form( $this->page( 'de-at' ) );
		$fields['content_policy'] = 'fallback';
		$redirect                 = $this->submit( $fields + array( 'market_remove' => '1' ) );

		$this->assertStringContainsString( 'notice=market_removed', (string) $redirect );
		$this->assertNull( $this->market( 'de-at' ) );
		$this->assertSame( 'fallback', ( new EditionRegistry() )->get( 'de-at' )->content_policy );

		$_GET = array(
			'page'    => Screens::LANGUAGES,
			'notice'  => 'market_removed',
			'edition' => 'de-at',
		);
		ob_start();
		LanguagesScreen::render();
		$this->assertStringContainsString( 'Removed the market details of German (Austria).', (string) ob_get_clean() );
	}

	public function test_market_pages_need_market_details_and_say_so_on_the_policy(): void {
		$fields                   = $this->form( $this->page( 'de' ) );
		$fields['content_policy'] = 'market_pages';

		$this->assertNull( $this->submit( $fields ) );
		$this->assertStringContainsString( '<p class="sc-error" id="sitechorus-content-policy-error">German has no market details, so it cannot show market pages. Add its market details first.</p>', $this->page( 'de' ) );
	}

	public function test_a_market_language_whose_chain_has_no_language_of_its_own_shows_no_market_pages(): void {
		$this->change_edition( 'de-at', array( 'fallback_edition' => null ) );

		$text = $this->text( $this->page( 'de-at' ) );

		$this->assertStringContainsString( 'German (Austria) shows no market pages yet: none of the languages it falls back to is in German. Choose one under "Falls back to".', $text );
		$this->assertStringNotContainsString( 'Choose them in Settings → Content', $text );
		$this->assertStringContainsString( 'Lists and archives fill up with English originals.', $text );
	}

	public function test_a_detail_set_through_the_api_keeps_its_type_while_its_row_is_unchanged(): void {
		$this->change_edition(
			'de-at',
			array(
				'market' => array(
					'country'  => 'AT',
					'currency' => 'EUR',
					'units'    => 'metric',
					'data'     => array(
						'partner_tag' => 'at-21',
						'shop_id'     => 12,
						'vat_shown'   => true,
						'rate'        => 1.5,
						'link'        => 'https://shop.example/?q=a%20b',
					),
				),
			)
		);

		$html = $this->page( 'de-at' );
		$this->assertStringContainsString( 'name="market_data[1][value]" value="12"', $html );
		$this->assertStringContainsString( 'name="market_data[2][value]" value="true"', $html );
		$this->assertStringContainsString( 'name="market_data[3][value]" value="1.5"', $html );

		$fields = $this->form( $html );
		$this->assertSame( 'shop_id', $fields['market_data'][1]['key'] );
		$fields['market_data'][0]['value'] = 'at-22';
		$this->submit( $fields );

		$this->assertSame(
			array(
				'partner_tag' => 'at-22',
				'shop_id'     => 12,
				'vat_shown'   => true,
				'rate'        => 1.5,
				'link'        => 'https://shop.example/?q=a%20b',
			),
			$this->market( 'de-at' )['data'],
			'Unchanged rows keep their values and types; the typed one is text.'
		);

		$fields                             = $this->form( $this->page( 'de-at' ) );
		$fields['market_data'][1]['value']  = '13';
		$fields['market_data'][2]['remove'] = '1';
		$this->submit( $fields );

		$data = $this->market( 'de-at' )['data'];
		$this->assertSame( '13', $data['shop_id'], 'A changed value is saved as text.' );
		$this->assertArrayNotHasKey( 'vat_shown', $data, '"Remove" drops the row.' );
	}

	public function test_a_detail_is_saved_as_it_was_typed(): void {
		$link  = 'https://partner.example/click?tag=at-21&to=https%3A%2F%2Fshop.example%2Fm%C3%BChlen%2F%3Fq%3Da%2520b';
		$terms = 'Versand < 50 € kostet "extra" \\ 5 %';

		$fields                = $this->form( $this->page( 'de-at' ) );
		$fields['market_data'] = array(
			array(
				'key'   => 'partner_link',
				'value' => ' ' . $link . ' ',
			),
			array(
				'key'   => 'shipping',
				'value' => $terms,
			),
		);
		$this->submit( $fields );

		$stored = array(
			'partner_link' => $link,
			'shipping'     => $terms,
		);
		$this->assertSame( $stored, $this->market( 'de-at' )['data'], 'Percent-encoded characters, "<", quotes and backslashes stay.' );

		// The page shows them as stored, so saving it again changes nothing.
		$fields = $this->form( $this->page( 'de-at' ) );
		$this->assertSame( $link, $fields['market_data'][0]['value'] );
		$this->assertSame( $terms, $fields['market_data'][1]['value'] );
		$this->submit( $fields );
		$this->assertSame( $stored, $this->market( 'de-at' )['data'] );
	}

	public function test_detail_names_are_checked_at_the_table(): void {
		$fields                = $this->form( $this->page( 'de-at' ) );
		$fields['market_data'] = array(
			array(
				'key'   => 'partner_tag',
				'value' => 'at-21',
			),
			array(
				'key'   => 'partner_tag',
				'value' => 'at-99',
			),
		);

		$this->assertNull( $this->submit( $fields ) );
		$html = $this->page( 'de-at' );
		$this->assertStringContainsString( '<p class="sc-error" id="sitechorus-market-data-error">Two details are named partner_tag. Give each its own name.</p>', $html );
		$this->assertStringContainsString( 'name="market_data[1][value]" value="at-99"', $html, 'The rows the person sent stay.' );
		$this->assertMatchesRegularExpression( '/name="market_data\[0\]\[key\]" value="partner_tag" aria-describedby="sitechorus-market-data-error sitechorus-market-data-help"[^>]*aria-invalid="true"/', $html );
		$this->assertSame( array( 'partner_tag' => 'at-21' ), $this->market( 'de-at' )['data'] );

		LanguagesScreen::handle();
		$fields['market_data'] = array(
			array(
				'key'   => 'Partner Tag',
				'value' => 'at-21',
			),
		);
		$this->assertNull( $this->submit( $fields ) );
		$this->assertStringContainsString( 'Name each detail with lowercase letters, digits and underscores, such as partner_tag.', $this->page( 'de-at' ) );
	}

	public function test_the_main_language_shows_the_group_without_falls_back_to(): void {
		$html = $this->page( 'en' );

		$this->assertStringContainsString( 'name="market_country"', $html );
		$this->assertStringNotContainsString( 'name="fallback_edition"', $html );
		$this->assertStringNotContainsString( 'When a page is not translated', $html );

		$fields                   = $this->form( $html );
		$fields['market_country'] = 'GB';
		$this->assertStringContainsString( 'notice=saved', (string) $this->submit( $fields ) );
		$this->assertSame( 'GBP', $this->market( 'en' )['currency'] );
		$this->assertStringContainsString( 'Remove market details', $this->page( 'en' ) );
		$this->assertNull( ( new EditionRegistry() )->get( 'en' )->fallback_edition );
	}

	public function test_a_stored_country_or_currency_the_tables_do_not_know_stays_chosen(): void {
		$this->change_edition(
			'de-at',
			array(
				'market' => array(
					'country'  => 'XK',
					'currency' => 'XAU',
					'units'    => 'metric',
					'data'     => array(),
				),
			)
		);

		$html = $this->page( 'de-at' );
		$this->assertMatchesRegularExpression( '/<option value="XK" selected=\'selected\'>[^<]+<\/option>/', $html );
		$this->assertStringContainsString( '<option value="XAU" selected=\'selected\'>XAU</option>', $html );

		$this->submit( $this->form( $html ) );
		$this->assertSame( 'XK', $this->market( 'de-at' )['country'] );
		$this->assertSame( 'XAU', $this->market( 'de-at' )['currency'] );
	}
}
