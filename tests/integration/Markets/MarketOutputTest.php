<?php
/**
 * One market detail in content: the shortcode `[sitechorus_market]` and the
 * block binding source `sitechorus/market`.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Markets;

use SiteChorus\Content\ObjectRef;
use SiteChorus\Markets\MarketOutput;
use SiteChorus\Tests\Support\MarketsTestCase;
use WP_Block;

/**
 * German at /de/ with Germany's details (a partner tag, a hotline, a shop
 * address and a flag), German (Austria) at /at/ with its own partner tag
 * and no hotline, so it takes German's.
 */
final class MarketOutputTest extends MarketsTestCase {

	public function set_up(): void {
		parent::set_up();

		$this->use_permalinks( '/%postname%/' );
		$this->change_edition(
			'de',
			array(
				'market' => array(
					'country'  => 'DE',
					'currency' => 'EUR',
					'data'     => array(
						'partner_tag'  => 'mahlgrad-de-21',
						'hotline'      => '+49 30 1234',
						'shop_url'     => 'https://shop.example/de/?tag=a&b=c',
						'note'         => 'Tee & <b>Kaffee</b>',
						'members_only' => true,
						'shops'        => 12,
					),
				),
			)
		);
		$this->change_edition(
			'de-at',
			array(
				'market' => array(
					'country'  => 'AT',
					'currency' => 'EUR',
					'data'     => array( 'partner_tag' => 'mahlgrad-at-21' ),
				),
			)
		);
	}

	public function test_the_shortcode_prints_each_market_language_value_in_a_rendered_page(): void {
		$page = $this->post_in(
			'de',
			array(
				'post_type'    => 'page',
				'post_name'    => 'ratgeber',
				'post_title'   => 'Ratgeber',
				'post_content' => 'Tag: [sitechorus_market key="partner_tag"] Hotline: [sitechorus_market key="hotline" default="keine"] Land: [sitechorus_market key="country"]',
			)
		);

		$this->visit( 'http://example.org/de/ratgeber/' );
		$this->assertSame( '<p>Tag: mahlgrad-de-21 Hotline: +49 30 1234 Land: DE</p>', self::without_paragraph_class( trim( $this->content( $page ) ) ) );

		$this->visit( 'http://example.org/at/ratgeber/' );
		$this->assertSame( 'de-at', sitechorus_edition(), 'The German page is a market page in German (Austria).' );
		$this->assertSame( '<p>Tag: mahlgrad-at-21 Hotline: +49 30 1234 Land: AT</p>', self::without_paragraph_class( trim( $this->content( $page ) ) ), 'German (Austria) has no hotline, so German\'s is printed.' );
	}

	public function test_the_shortcode_prints_its_default_for_what_is_no_text(): void {
		$this->visit( 'http://example.org/at/' );

		$this->assertSame( 'keine', do_shortcode( '[sitechorus_market key="fax" default="keine"]' ), 'A missing detail.' );
		$this->assertSame( '', do_shortcode( '[sitechorus_market key="fax"]' ), 'The default is empty.' );
		$this->assertSame( 'nein', do_shortcode( '[sitechorus_market key="members_only" default="nein"]' ), 'A flag is for code, not for readers.' );
		$this->assertSame( 'x', do_shortcode( '[sitechorus_market key="Partner Tag" default="x"]' ), 'An invalid key.' );
		$this->assertSame( 'x', do_shortcode( '[sitechorus_market default="x"]' ), 'No key.' );
		$this->assertSame( '12', do_shortcode( '[sitechorus_market key="shops"]' ), 'Numbers print as stored.' );
		$this->assertSame( 'Tee &amp; &lt;b&gt;Kaffee&lt;/b&gt;', do_shortcode( '[sitechorus_market key="note"]' ), 'A detail is text, never markup.' );
		$this->assertSame( '&lt;i&gt;x&lt;/i&gt;', do_shortcode( '[sitechorus_market key="fax" default="<i>x</i>"]' ), 'The default is text too.' );

		$this->visit( 'http://example.org/' );
		$this->assertSame( 'keine', do_shortcode( '[sitechorus_market key="partner_tag" default="keine"]' ), 'English has no market details.' );
	}

	public function test_a_bound_block_shows_the_value_of_the_language_being_served(): void {
		$paragraph = $this->bound( 'core/paragraph', 'content', 'partner_tag', '<p>Kein Partner</p>' );
		$hotline   = $this->bound( 'core/paragraph', 'content', 'hotline', '<p>Keine Hotline</p>' );

		$this->visit( 'http://example.org/de/' );
		$this->assertSame( '<p>mahlgrad-de-21</p>', $this->rendered( $paragraph ) );

		$this->visit( 'http://example.org/at/' );
		$this->assertSame( '<p>mahlgrad-at-21</p>', $this->rendered( $paragraph ) );
		$this->assertSame( '<p>+49 30 1234</p>', $this->rendered( $hotline ), 'Through the chain.' );

		$this->visit( 'http://example.org/' );
		$this->assertSame( '<p>Kein Partner</p>', $this->rendered( $paragraph ), 'Without a detail the block keeps its own text.' );
	}

	public function test_a_bound_block_keeps_its_own_text_for_a_missing_detail_or_a_flag(): void {
		$this->visit( 'http://example.org/at/' );

		$this->assertSame( '<p>Ohne Fax</p>', $this->rendered( $this->bound( 'core/paragraph', 'content', 'fax', '<p>Ohne Fax</p>' ) ) );
		$this->assertSame( '<p>Offen</p>', $this->rendered( $this->bound( 'core/paragraph', 'content', 'members_only', '<p>Offen</p>' ) ) );
		$this->assertSame( '<p>Ohne</p>', $this->rendered( $this->bound( 'core/paragraph', 'content', '<script>', '<p>Ohne</p>' ) ) );
	}

	public function test_rich_text_is_escaped_once_and_attributes_are_left_to_wordpress(): void {
		$this->visit( 'http://example.org/at/' );

		$this->assertSame( '<h2 class="wp-block-heading">Tee &amp; &lt;b&gt;Kaffee&lt;/b&gt;</h2>', trim( do_blocks( $this->bound( 'core/heading', 'content', 'note', '<h2 class="wp-block-heading">Titel</h2>' ) ) ) );

		$image = do_blocks( '<!-- wp:image {"metadata":{"bindings":{"alt":{"source":"sitechorus/market","args":{"key":"note"}},"title":{"source":"sitechorus/market","args":{"key":"hotline"}},"url":{"source":"sitechorus/market","args":{"key":"partner_tag"}}}}} --><figure class="wp-block-image"><img src="https://example.org/muehle.jpg" alt="Mühle" title="Bild"/></figure><!-- /wp:image -->' );

		$this->assertStringContainsString( 'alt="Tee &amp; &lt;b&gt;Kaffee&lt;/b&gt;"', $image, 'WordPress escapes the alternative text once.' );
		$this->assertStringContainsString( 'title="+49 30 1234"', $image );
		$this->assertStringContainsString( 'src="https://example.org/muehle.jpg"', $image, 'A partner tag is no address, so the image keeps its own.' );
	}

	public function test_a_link_takes_only_an_address(): void {
		$this->visit( 'http://example.org/at/' );

		$button = do_blocks( '<!-- wp:button {"metadata":{"bindings":{"url":{"source":"sitechorus/market","args":{"key":"shop_url"}},"text":{"source":"sitechorus/market","args":{"key":"hotline"}}}}} --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.org/shop/">Zum Shop</a></div><!-- /wp:button -->' );

		$this->assertSame( 1, preg_match( '/href="([^"]*)"/', $button, $href ) );
		$this->assertSame( 'https://shop.example/de/?tag=a&b=c', html_entity_decode( $href[1], ENT_QUOTES | ENT_HTML5 ), 'WordPress escapes the address once.' );
		$this->assertStringContainsString( '>+49 30 1234</a>', $button );

		$kept = do_blocks( '<!-- wp:button {"metadata":{"bindings":{"url":{"source":"sitechorus/market","args":{"key":"partner_tag"}}}}} --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="https://example.org/shop/">Zum Shop</a></div><!-- /wp:button -->' );

		$this->assertStringContainsString( 'href="https://example.org/shop/"', $kept, 'A detail that is no address leaves the link as it is.' );
	}

	public function test_each_kind_of_attribute_is_answered_as_wordpress_writes_it(): void {
		$this->visit( 'http://example.org/at/' );
		$answer = static fn ( string $block, string $attribute, string $key ): ?string => MarketOutput::bound_value( array( 'key' => $key ), self::block( $block ), $attribute );

		foreach ( array( array( 'core/paragraph', 'content' ), array( 'core/heading', 'content' ), array( 'core/list-item', 'content' ), array( 'core/button', 'text' ), array( 'core/image', 'caption' ) ) as list( $block, $attribute ) ) {
			$this->assertSame( 'Tee &amp; &lt;b&gt;Kaffee&lt;/b&gt;', $answer( $block, $attribute, 'note' ), $block . ' ' . $attribute . ' is rich text.' );
		}

		$this->assertSame( 'Tee & <b>Kaffee</b>', $answer( 'core/image', 'alt', 'note' ), 'WordPress escapes it as it sets the attribute.' );
		$this->assertSame( 'Tee & <b>Kaffee</b>', $answer( 'core/image', 'title', 'note' ) );

		foreach ( array( 'core/button', 'core/image', 'core/navigation-link', 'core/navigation-submenu' ) as $block ) {
			$this->assertSame( 'https://shop.example/de/?tag=a&b=c', $answer( $block, 'url', 'shop_url' ), $block . ' takes the address unescaped.' );
			$this->assertNull( $answer( $block, 'url', 'partner_tag' ), $block . ' takes no text as an address.' );
		}

		$this->assertNull( $answer( 'core/image', 'id', 'shops' ) );
		$this->assertNull( $answer( 'core/button', 'linkTarget', 'partner_tag' ) );
		$this->assertNull( $answer( 'core/button', 'rel', 'partner_tag' ) );
		$this->assertNull( $answer( 'core/post-date', 'datetime', 'partner_tag' ) );
		$this->assertNull( $answer( 'core/paragraph', 'content', 'members_only' ), 'A flag.' );
		$this->assertNull( $answer( 'core/paragraph', 'content', 'fax' ), 'A missing detail.' );
		$this->assertNull( MarketOutput::bound_value( array(), self::block( 'core/paragraph' ), 'content' ), 'No key.' );
		$this->assertSame( '12', $answer( 'core/paragraph', 'content', 'shops' ), 'A number as stored.' );

		$this->change_edition(
			'de',
			array(
				'market' => array(
					'country' => 'DE',
					'data'    => array( 'link' => 'javascript:alert(1)' ),
				),
			)
		);
		$this->assertNull( $answer( 'core/button', 'url', 'link' ), 'Only addresses WordPress allows.' );
	}

	public function test_a_list_item_is_bound_where_wordpress_supports_it(): void {
		$this->visit( 'http://example.org/at/' );

		if ( ! in_array( 'content', get_block_bindings_supported_attributes( 'core/list-item' ), true ) ) {
			$this->assertSame( 'Tee &amp; &lt;b&gt;Kaffee&lt;/b&gt;', MarketOutput::bound_value( array( 'key' => 'note' ), self::block( 'core/list-item' ), 'content' ), 'Ready for the WordPress versions that bind list items.' );
			return;
		}

		$this->assertSame( '<li>mahlgrad-at-21</li>', trim( do_blocks( $this->bound( 'core/list-item', 'content', 'partner_tag', '<li>Kein Partner</li>' ) ) ) );
	}

	public function test_the_editor_shows_the_values_of_the_post_language(): void {
		$german   = $this->post_in( 'de', array( 'post_title' => 'Ratgeber' ) );
		$austrian = $this->post_in( 'de-at', array( 'post_title' => 'Ratgeber Österreich' ) );

		$this->assertSame(
			array(
				'edition' => 'de',
				'values'  => array(
					'country'     => 'DE',
					'currency'    => 'EUR',
					'units'       => 'metric',
					'partner_tag' => 'mahlgrad-de-21',
					'hotline'     => '+49 30 1234',
					'shop_url'    => 'https://shop.example/de/?tag=a&b=c',
					'note'        => 'Tee & <b>Kaffee</b>',
					'shops'       => '12',
				),
				'links'   => array( 'shop_url' => 'https://shop.example/de/?tag=a&b=c' ),
			),
			MarketOutput::editor_config( get_post( $german ) ),
			'The flag is left out.'
		);

		$austria = MarketOutput::editor_config( get_post( $austrian ) );

		$this->assertSame( 'de-at', $austria['edition'] );
		$this->assertSame( 'mahlgrad-at-21', $austria['values']['partner_tag'] );
		$this->assertSame( '+49 30 1234', $austria['values']['hotline'], 'Along its chain.' );
		$this->assertSame( 'AT', $austria['values']['country'] );

		$this->assertSame(
			array(
				'edition' => 'en',
				'values'  => array(),
				'links'   => array(),
			),
			MarketOutput::editor_config( null ),
			'Without a post, the main language, which has no market details here.'
		);
	}

	public function test_the_editor_takes_the_pages_verdict_on_every_link(): void {
		$this->change_edition(
			'de-at',
			array(
				'market' => array(
					'country'  => 'AT',
					'currency' => 'EUR',
					'data'     => array(
						'partner_tag' => 'mahlgrad-at-21',
						'text_us'     => 'sms:+43123456',
						'files'       => 'ftp://files.example/at/',
						'sale_url'    => 'https://shop.example/at/[sale]',
						'spaced_url'  => ' https://shop.example/at/ ',
					),
				),
			)
		);
		$links = MarketOutput::editor_config( get_post( $this->post_in( 'de-at', array( 'post_title' => 'Ratgeber Österreich' ) ) ) )['links'];
		$this->visit( 'http://example.org/at/' );
		$own = 'https://example.org/shop/';

		foreach ( array( 'text_us', 'files', 'sale_url', 'spaced_url', 'shop_url', 'hotline', 'partner_tag' ) as $key ) {
			$button = do_blocks( '<!-- wp:button {"metadata":{"bindings":{"url":{"source":"sitechorus/market","args":{"key":"' . $key . '"}}}}} --><div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="' . $own . '">Zum Shop</a></div><!-- /wp:button -->' );
			$this->assertSame( 1, preg_match( '/href="([^"]*)"/', $button, $href ), $key );
			$printed = html_entity_decode( $href[1], ENT_QUOTES | ENT_HTML5 );

			// The editor shows the block's own link exactly where the page keeps it.
			$this->assertSame( $printed, $links[ $key ] ?? $own, $key );
		}

		$this->assertSame( 'sms:+43123456', $links['text_us'] ?? null, 'An SMS address is a link on the page, so in the editor too.' );
		$this->assertSame( 'ftp://files.example/at/', $links['files'] ?? null );
		$this->assertArrayNotHasKey( 'sale_url', $links, 'WordPress changes an address with [, so the page keeps the block\'s own link.' );
		$this->assertSame( 'https://shop.example/at/', $links['spaced_url'] ?? null, 'Spaces around an address go, as on the page.' );
		$this->assertArrayNotHasKey( 'hotline', $links );
	}

	public function test_the_editor_script_loads_only_on_sites_with_market_details(): void {
		set_current_screen( 'post' );
		MarketOutput::enqueue_editor();
		$this->assertTrue( wp_script_is( MarketOutput::SCRIPT, 'enqueued' ) );
		$this->assertStringContainsString( 'window.sitechorusMarketBinding', (string) wp_scripts()->get_data( MarketOutput::SCRIPT, 'before' )[1] );
		wp_dequeue_script( MarketOutput::SCRIPT );
		wp_deregister_script( MarketOutput::SCRIPT );

		$this->change_edition( 'de', array( 'market' => null ) );
		$this->change_edition( 'de-at', array( 'content_policy' => 'hide' ) );
		$this->change_edition( 'de-at', array( 'market' => null ) );
		MarketOutput::enqueue_editor();
		$this->assertFalse( wp_script_is( MarketOutput::SCRIPT, 'enqueued' ), 'A site without markets gets nothing new.' );
	}

	public function test_the_shortcode_and_the_binding_make_no_query(): void {
		global $wpdb;

		$paragraph = $this->bound( 'core/paragraph', 'content', 'hotline', '<p>Keine</p>' );
		$this->visit( 'http://example.org/at/' );
		do_blocks( $paragraph );
		$before = $wpdb->num_queries;

		do_shortcode( '[sitechorus_market key="hotline"] [sitechorus_market key="fax" default="-"]' );
		do_blocks( $paragraph );

		$this->assertSame( $before, $wpdb->num_queries );
	}

	public function test_the_source_is_registered_once_with_its_label(): void {
		$source = get_block_bindings_source( MarketOutput::SOURCE );

		$this->assertNotNull( $source );
		$this->assertSame( 'Market details', $source->label );

		MarketOutput::register();
		$this->assertSame( $source, get_block_bindings_source( MarketOutput::SOURCE ) );
		$this->assertTrue( shortcode_exists( MarketOutput::SHORTCODE ) );
	}

	/**
	 * A block bound to a market detail, as block markup.
	 *
	 * @param string $name      Block.
	 * @param string $attribute Bound attribute.
	 * @param string $key       Detail.
	 * @param string $html      The block's own markup.
	 * @return string
	 */
	private function bound( string $name, string $attribute, string $key, string $html ): string {
		$attributes = array(
			'metadata' => array(
				'bindings' => array(
					$attribute => array(
						'source' => MarketOutput::SOURCE,
						'args'   => array( 'key' => $key ),
					),
				),
			),
		);

		return get_comment_delimited_block_content( $name, $attributes, $html );
	}

	/**
	 * A block of a type, for the source's callback.
	 *
	 * @param string $name Block.
	 * @return WP_Block
	 */
	private static function block( string $name ): WP_Block {
		return new WP_Block(
			array(
				'blockName'    => $name,
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
	}

	/**
	 * A block as WordPress renders it, without the class WordPress 7.1 adds
	 * to paragraphs, so the same markup is compared on both versions.
	 *
	 * @param string $block Block markup.
	 * @return string
	 */
	private function rendered( string $block ): string {
		return self::without_paragraph_class( trim( do_blocks( $block ) ) );
	}

	/**
	 * Markup without the paragraph class of WordPress 7.1.
	 *
	 * @param string $html Markup.
	 * @return string
	 */
	private static function without_paragraph_class( string $html ): string {
		return str_replace( '<p class="wp-block-paragraph">', '<p>', $html );
	}

	/**
	 * A post's content as the page prints it.
	 *
	 * @param int $post Post ID.
	 * @return string
	 */
	private function content( int $post ): string {
		$GLOBALS['post'] = get_post( $post ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The loop's post, as on the page.
		setup_postdata( $GLOBALS['post'] );

		return (string) apply_filters( 'the_content', get_post_field( 'post_content', $post ) );
	}
}
