<?php
/**
 * What WordPress would remove from a page when it saves it for someone who
 * may not publish any HTML.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Jobs;

use SiteChorus\Content\TranslationGroups;
use SiteChorus\Security\Actor;
use SiteChorus\Security\HtmlFiltering;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Sync;
use SiteChorus\Tests\Support\JobsTestCase;
use WP_HTML_Tag_Processor;

/**
 * Such a save is refused with what would be missing, whatever else it was
 * for, and what WordPress only writes in another way never refuses one.
 */
final class RemovedHtmlTest extends JobsTestCase {

	private const EMBED = "<!-- wp:html -->\n<iframe src=\"https://maps.example/embed?a=1\"></iframe>\n<!-- /wp:html -->\n\n";

	/**
	 * Texts and what would be missing from them.
	 *
	 * @return array<string,array{0:string,1:list<string>}>
	 */
	public static function texts(): array {
		$block = static fn ( string $name, string $html, string $settings = '' ): string => "<!-- wp:$name " . ( '' === $settings ? '' : "$settings " ) . "-->\n$html\n<!-- /wp:$name -->";

		return array(
			// Blocks as the editor writes them.
			'cover'                        => array( $block( 'cover', '<div class="wp-block-cover is-light" style="min-height:50vh"><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><img class="wp-block-cover__image-background wp-image-5" alt="" src="/a.jpg" style="object-position:30% 70%" data-object-fit="cover" data-object-position="30% 70%"/></div>', '{"url":"/a.jpg","id":5,"minHeight":50,"minHeightUnit":"vh"}' ), array() ),
			'image'                        => array( $block( 'image', '<figure class="wp-block-image has-custom-border"><a href="/a.jpg" target="_blank" rel="noreferrer noopener"><img src="/a.jpg" alt="A" class="wp-image-3" style="border-radius:12px;aspect-ratio:16/9;object-fit:cover" title="t" loading="lazy" decoding="async" fetchpriority="high" width="600" height="400"/></a><figcaption class="wp-element-caption">C</figcaption></figure>', '{"id":3,"style":{"border":{"radius":"12px"}}}' ), array() ),
			'video'                        => array( $block( 'video', '<figure class="wp-block-video"><video controls poster="/a.jpg" preload="none" src="/a.mp4" playsinline><track src="/a.vtt" kind="subtitles" srclang="en" label="English"/></video></figure>', '{"id":9}' ), array() ),
			'file'                         => array( $block( 'file', '<div class="wp-block-file"><object class="wp-block-file__embed" data="https://example.org/wp-content/uploads/a.pdf" type="application/pdf" style="width:100%;height:600px" aria-label="Embed of a."></object><a href="/a.pdf" class="wp-block-file__button wp-element-button" download aria-describedby="m">Download</a></div>', '{"id":12}' ), array() ),
			'table'                        => array( $block( 'table', '<figure class="wp-block-table"><table class="has-fixed-layout"><thead><tr><th class="has-text-align-left" data-align="left" scope="col">A</th><th colspan="2">B</th></tr></thead><tbody><tr><td rowspan="2">1</td><td>2</td><td>3</td></tr></tbody></table></figure>' ), array() ),
			'link with a name'             => array( '<!-- wp:navigation-link {"label":"More \u003cem\u003ethings\u003c/em\u003e","url":"#"} /-->', array() ),
			'other ways to write it'       => array( "<P STYLE=\"color: red;\">AT&T <BR> 5 &lt; 6 &nbsp;<b>x</b></P>\n<!--more-->\n<ul>\n<li>One\n<li>Two\n</ul>", array() ),
			'code'                         => array( $block( 'code', "<pre class=\"wp-block-code\"><code>a &lt; b; vector&lt;int&gt; v;\n&lt;script&gt;x&lt;/script&gt;</code></pre>" ), array() ),
			'nothing in them'              => array( '<p style="">One</p><img src="/a.jpg" alt="" srcset="" sizes=" "><!----><!-- --><p>Two</p>', array() ),
			'signs in text and addresses'  => array( '<p title="A &amp; B &gt; C">AT&T > "x" &amp; &hearts; &#8211; \'y\'</p><a href=" HTTPS://garden.example/?a=1&b=2&amp;c=3#x ">z</a>', array() ),
			'address in a setting'         => array( '<!-- wp:garden/map {"url":"https://garden.example/?v=1&t=10s","note":"A > B"} /-->', array() ),
			'other spaces'                 => array( "<p style=\"color : red ;\n margin:0 auto\">One\x0B two</p>", array() ),

			// What WordPress takes out.
			'embed'                        => array( self::EMBED, array( 'iframe' ) ),
			'form'                         => array( '<form action="/search"><label for="q">Search</label> <input type="search" id="q" name="q"></form>', array( 'form', 'input' ) ),
			'sizes of an image'            => array( '<img src="/a.jpg" alt="" srcset="/a.jpg 1x, /b.jpg 2x" sizes="100vw">', array( 'img srcset', 'img sizes' ) ),
			'image in its address'         => array( '<img src="data:image/png;base64,AAAA" alt="">', array( 'img src' ) ),
			'code in a link'               => array( '<a href="javascript:open()" onclick="open()">x</a>', array( 'a href', 'a onclick' ) ),
			'one property of a style'      => array( '<p style="color:red;user-select:none">x</p>', array( 'p style' ) ),
			'whole style'                  => array( '<mark style="background-color:rgba(0, 0, 0, 0)" class="x">x</mark>', array( 'mark style' ) ),
			'one of two styles'            => array( '<p style="color:red">x</p><p style="color:rgb(1,2,3)">y</p>', array( 'p style' ) ),
			'note'                         => array( "<p>One</p>\n<!-- for editors with a <b>tag</b> -->\n<p>Two</p>", array( '!-- … --' ) ),
			'address in Markdown'          => array( 'See <https://garden.example/a?b=1> and <mail@garden.example>.', array( 'https://…', 'mail@garden.example' ) ),
			'comparison in Markdown'       => array( 'Loose text with a < b and 3 > 2.', array( '…' ) ),
			'comparison in a page'         => array( '<p>Keep it < 5 °C at night and > 30 °C never.</p>', array( '…' ) ),
			'arrows'                       => array( '<p>a <- b and c -> d, x <= y >= z, <> is none.</p>', array( '…' ) ),
			'signs in code'                => array( '<pre><code>if (a <> b) {}</code></pre>', array( '…' ) ),
			'signs in a setting'           => array( '<!-- wp:garden/map {"note":"a \u003c\u003e b"} /-->', array( '…' ) ),
			'sign without its end'         => array( '<p>&copy 2026</p>', array( '…' ) ),
			'colon in an address'          => array( '<p><a href="#fn:1">1</a> <a href="/wiki/Category:Beans">Beans</a></p>', array( 'a href' ) ),
			'colon in an image\'s address' => array( '<img src="/img/a:b.jpg" alt="">', array( 'img src' ) ),
			'sign in a title'              => array( '<p title="a > b">x</p>', array( 'p title' ) ),
			'code of a server'             => array( '<p>One</p><?php echo "x"; ?>', array( '…' ) ),
			'embed in a block\'s setting'  => array( '<!-- wp:garden/map {"html":"\u003ciframe src=\u0022/map\u0022\u003e\u003c/iframe\u003e","deep":{"more":["\u003cimg src=\u0022/a.jpg\u0022 onload=\u0022x()\u0022\u003e"]}} /-->', array( 'iframe', 'img onload' ) ),
		);
	}

	/** @dataProvider texts */
	public function test_what_would_be_removed( string $text, array $expected ): void {
		$this->assertSame( $expected, HtmlFiltering::removed_from( Actor::user( $this->restricted_admin() ), $text ) );
		$this->assertSame( array(), HtmlFiltering::removed_from( Actor::user( $this->unrestricted_admin() ), $text ) );
	}

	public function test_two_ways_to_write_the_same_are_alike(): void {
		$link = '<a class="x" href="/?a=1&b=2" style="color: red; margin: 0;">';

		$this->assertTrue( HtmlFiltering::are_alike( $link, '<a href="/?a=1&amp;b=2" class="x" style="color:red;margin:0">' ) );
		$this->assertTrue( HtmlFiltering::are_alike( '<br/>', '<br />' ) );
		$this->assertFalse( HtmlFiltering::are_alike( $link, '<a class="x" href="/?a=1&amp;b=3" style="color:red;margin:0">' ) );
		$this->assertFalse( HtmlFiltering::are_alike( $link, '<a class="x" href="/?a=1&amp;b=2" style="color:red">' ) );
		$this->assertFalse( HtmlFiltering::are_alike( '<img src="/a.jpg" srcset="/a.jpg 2x">', '<img src="/a.jpg">' ) );
	}

	/**
	 * What WordPress makes of a text that it saves for someone who may not
	 * publish any HTML.
	 *
	 * @param string $text     Text.
	 * @param bool   $markdown Whether it is Markdown.
	 * @return string
	 */
	private function saved( string $text, bool $markdown = true ): string {
		return wp_unslash( HtmlFiltering::write( Actor::user( $this->restricted_admin() ), static fn (): string => (string) apply_filters( $markdown ? 'content_filtered_save_pre' : 'content_save_pre', wp_slash( $text ) ), $markdown ? 'content_filtered_save_pre' : '' ) );
	}

	public function test_the_signs_of_markdown_stay_as_they_are(): void {
		$text = "> Water & mulch.\n>\n> > \"Early\".\n\n- One\n  > `a && b`\n\n5 > 3 &gt; 2 &amp; &";

		$this->assertSame( $text, $this->saved( $text ) );
		$this->assertStringStartsWith( '&gt; Water &amp; mulch.', $this->saved( $text, false ), 'As WordPress writes it.' );

		$links = "[Shop](/?a=1&b=2) ![Bed](/bed?w=100&h=50)<br/>\n> > [Map][m] AT&T &copy 2026\n\n[m]: /map?a=1&region=2&#top";
		$this->assertSame( str_replace( '<br/>', '<br />', $links ), $this->saved( $links ), 'Also when a tag is written in another way.' );

		// An "&" that could begin a character reference stays as WordPress writes it.
		$this->assertSame( '[x](javascript&amp;colon;alert(1)) & &amp;colon; && &&amp;colon; &', $this->saved( '[x](javascript&colon;alert(1)) & &colon; && &&colon; &' ) );

		// What it takes something from is filtered like any other text, and what stands around it stays as it was.
		$this->assertSame( "> One\n\nx", $this->saved( "> One\n\n<iframe src=\"/map\">x</iframe>" ) );
		$this->assertStringNotContainsString( 'onclick', $this->saved( '> <b onclick="x()">One</b>' ) );
		$this->assertSame( '&gt; One', $this->saved( '> One', false ), 'Only for that write.' );

		$actor = Actor::user( $this->restricted_admin() );
		$this->assertSame( array(), HtmlFiltering::removed_from( $actor, $text . "\n\n&copy 2026, AT&T, https://garden.example/?a=1&section=2", markdown: true ) );
		$this->assertSame( array(), HtmlFiltering::removed_from( $actor, $links, markdown: true ) );
		$this->assertSame( array( '…' ), HtmlFiltering::removed_from( $actor, 'Done &check;', markdown: true ), 'WordPress does not know it, so visitors would read "&check;".' );
		$this->assertSame( array( '/body' ), HtmlFiltering::removed_from( $actor, 'Add this before `</body>`.', markdown: true ), 'It stands in code.' );
		$this->assertSame( array( 'iframe' ), HtmlFiltering::removed_from( $actor, '<iframe src="/map"></iframe> <b>One</b>', markdown: true ) );
	}

	public function test_a_line_that_wordpress_changes_leaves_the_signs_of_the_others(): void {
		$around = "Read [this](/?a=1&b=2) and see ![image](/a.png?w=2&h=3)\n\n> Bread\n>> \"Wheat\" & 'rye'";

		foreach ( array(
			'<!-- ------ --> > [a](/?c=1&d=2)'           => '<!-- - --> > [a](/?c=1&d=2)',
			"<!--\n| A | B & C |\n|---|---|\n--> & more" => "<!--\n| A | B &amp; C |\n|-|-|\n--> & more",
			"a\x0Bb & c"                                 => 'ab & c',
			"<iframe\nsrc=\"https://bakery.example/\"></iframe> & \"more\"" => ' &amp; "more"',
			"<b\nonclick=\"x()\">a > b</b>"              => '<b>a > b</b>',
		) as $line => $left ) {
			$this->assertSame( $around . "\n\n" . $left . "\n\n" . $around, $this->saved( $around . "\n\n" . $line . "\n\n" . $around ) );
		}

		$this->assertSame( "> a\n\n<a href=\"alert(1)\">x</a> &amp;colon;\n<!-- - -->\n> b", $this->saved( "> a\n\n<a\nhref=\"javascript:alert(1)\">x</a> &colon;\n<!-- ------ -->\n> b" ), 'What the filters did against addresses that run code stays.' );
		$this->assertStringContainsString( '<!--&gt; <b>Hidden</b>', $this->saved( "> a\n\n<!--> <b>Hidden</b> -->" ), 'What stands in a comment stays in it.' );
	}

	/** Markdown with a `<` that begins no tag. */
	public static function lone_signs(): array {
		$quote = "> Beans like it warm.\n>\n> > \"Never\" water them at 'noon' & see [the shop](/?a=1&b=2).\n\n";

		return array(
			'before a number' => array( $quote . 'Keep it < 5 °C.' ),
			'heart'           => array( $quote . "We <3 \"beans\".\n\nReally." ),
			'arrow'           => array( $quote . 'a <- b and x <= y' ),
			'at the end'      => array( $quote . 'a <' ),
			'in code'         => array( $quote . '`a < b && c << 2`' ),
			'before a tag'    => array( $quote . 'a <<b>b</b>' ),
		);
	}

	/** @dataProvider lone_signs */
	public function test_a_sign_that_begins_no_tag_changes_nothing_around_it( string $text ): void {
		$this->assertSame( $text, $this->saved( $text ) );
		$this->assertSame( array(), HtmlFiltering::removed_from( Actor::user( $this->restricted_admin() ), $text, markdown: true ) );
	}

	public function test_a_sign_that_could_begin_a_tag_is_refused(): void {
		foreach ( array( "> One\n\n`a <b> c` and a <b", "> One\n\n`<!-- note` and > two", '`cat <<EOF`', "Keep it < 5 °C.\n\n> Really." ) as $text ) {
			$this->assertNotSame( $text, $this->saved( $text ) );
			$this->assertNotSame( array(), HtmlFiltering::removed_from( Actor::user( $this->restricted_admin() ), $text, markdown: true ), $text );
		}
	}

	/** Links to addresses that run code. */
	public static function addresses(): array {
		return array(
			array( '<a href="javascript&colon;alert(1)">x</a>' ),
			array( '<a href="java&Tab;script&colon;alert(1)">x</a>' ),
			array( '<a href="&NewLine;javascript&colon;alert(1)">x</a>' ),
			array( '<a href="javascript&#58;alert(1)">x</a>' ),
			array( '<a href="javascript&#x3a;alert(1)">x</a>' ),
			array( '<a href="javascript&#58alert(1)">x</a>' ),
			array( '<a href="javascript&#x3A(alert)(1)">x</a>' ),
			array( '<a href=javascript&colon;alert(1)>x</a>' ),
		);
	}

	/** @dataProvider addresses */
	public function test_an_address_that_runs_code_is_filtered_in_markdown_too( string $text ): void {
		$this->assertStringStartsWith( 'javascript:', $this->address_of( $text ), 'As it was written.' );

		// WordPress 6.9 writes the "&" of some as "&amp;", newer versions take "javascript:" out.
		$saved = $this->saved( "> $text & more<br/>" );
		$this->assertStringStartsNotWith( 'javascript:', $this->address_of( $saved ) );
		$this->assertSame( '> ' . $this->saved( $text, false ) . ' & more<br />', $saved, 'As in any other text.' );
		$this->assertSame( array( 'a href' ), HtmlFiltering::removed_from( Actor::user( $this->restricted_admin() ), $text, markdown: true ), 'And an update with it is refused.' );
	}

	/** Where the link in a text leads in a browser, which drops line breaks and tabs. */
	private function address_of( string $text ): string {
		$tags = new WP_HTML_Tag_Processor( $text );
		$this->assertTrue( $tags->next_tag( 'A' ) );

		return (string) preg_replace( '~[\x00-\x20]+~', '', (string) $tags->get_attribute( 'href' ) );
	}

	public function test_what_a_plugin_removes_for_everyone_refuses_nobody(): void {
		$plugin = static fn ( string $text ): string => str_replace( '<hr>', '', $text );
		add_filter( 'content_save_pre', $plugin );

		$this->assertSame( array( 'iframe' ), HtmlFiltering::removed_from( Actor::user( $this->restricted_admin() ), '<hr><iframe src="/map"></iframe>' ) );
	}

	public function test_a_sentence_names_the_first_of_many(): void {
		$this->assertSame( 'HTML', HtmlFiltering::named( array() ) );
		$this->assertSame( '<iframe> and <img srcset>', HtmlFiltering::named( array( 'iframe', 'img srcset' ) ) );
		$this->assertSame( '<iframe> and text after a "<"', HtmlFiltering::named( array( 'iframe', '…' ) ) );
		$this->assertSame( '<a>, <b>, <c>, <d>, <e>, <f>, and …', HtmlFiltering::named( array( 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h' ) ) );
	}

	/**
	 * Change something in a translation as someone else and expect a
	 * refusal, also from its preview, that leaves the page as it was.
	 *
	 * @param int                      $user    Who does it.
	 * @param int                      $post    Original.
	 * @param int                      $target  Its translation.
	 * @param list<array<string,mixed>> $parts   Parts.
	 * @param array<string,mixed>      $options Options.
	 * @param string                   $removed What would be missing.
	 */
	private function assertRefused( int $user, int $post, int $target, array $parts, array $options, string $removed ): void {
		clean_post_cache( $target );
		$before = get_post( $target, ARRAY_A );

		foreach ( array( true, false ) as $dry_run ) {
			try {
				( new Sync() )->apply_parts( Actor::user( $user ), $post, 'de', $parts, array( 'dry_run' => $dry_run ) + $options );
				$this->fail( 'Refused.' );
			} catch ( ServiceError $error ) {
				$this->assertSame( 'sitechorus_html_removed', $error->error_code, $error->getMessage() );
				$this->assertSame( "WordPress would remove $removed from the German page, because you may not publish that HTML, so nothing was changed. Someone who may publish any HTML can make this update.", $error->getMessage() );
			}
		}

		clean_post_cache( $target );
		$this->assertSame( $before, get_post( $target, ARRAY_A ) );
	}

	public function test_only_a_status_is_refused_for_a_page_with_an_embed(): void {
		$post = $this->format_post( 'blocks-post.html' );
		$this->edit( $post, array( '<!-- wp:table -->' => self::EMBED . '<!-- wp:table -->' ) );
		$target = (int) $this->translate_over_api( $post )['translation']['id'];

		$this->assertRefused( $this->restricted_admin(), $post, $target, array(), array( 'status' => 'draft' ), '<iframe>' );
	}

	public function test_the_title_and_the_excerpt_count_too(): void {
		$post   = $this->format_post( 'blocks-post.html' );
		$target = (int) $this->translate_over_api( $post )['translation']['id'];
		$this->edit( $post, array( 'Water the soil, not the plant.' => 'Water the soil, never the plant.' ) );
		$fetched = $this->translated( $this->fetch_all( $post, 'de', array( 'only' => 'changed' ) )['segments'] );

		wp_set_current_user( $this->unrestricted_admin() );
		wp_update_post(
			array(
				'ID'           => $target,
				'post_title'   => 'Tomaten <br>gießen',
				'post_excerpt' => 'Kurz <video src="/a.mp4" onplay="x()"></video>',
			)
		);

		$this->assertRefused( $this->restricted_admin(), $post, $target, $fetched, array(), '<br> and <video onplay>' );
	}

	public function test_a_translation_that_was_linked_by_hand(): void {
		$post   = $this->format_post( 'blocks-post.html' );
		$target = $this->format_post( 'blocks-post.html', 'Tomaten gießen' );
		$this->edit( $target, array( '<!-- wp:table -->' => self::EMBED . '<!-- wp:table -->' ) );
		( new TranslationGroups() )->link(
			Actor::system(),
			'post',
			array(
				array( 'id' => $post ),
				array(
					'id'      => $target,
					'edition' => 'de',
				),
			)
		);

		$parts = array_slice( $this->translated( $this->fetch_all( $post )['segments'] ), 1, 1 );
		$this->assertRefused( $this->restricted_admin(), $post, $target, $parts, array(), '<iframe>' );

		// Someone who may publish it changes that part, and the embed stays.
		$done = ( new Sync() )->apply_parts( Actor::user( $this->unrestricted_admin() ), $post, 'de', $parts );
		$this->assertCount( 1, $done['applied'] );
		$this->assertStringContainsString( self::EMBED, (string) get_post_field( 'post_content', $target ) );
	}
}
