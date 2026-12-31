<?php
/**
 * What WordPress takes from a new translation it saves for someone who may
 * not publish any HTML: never silently, and never for good.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Sync;

use SiteChorus\Content\PostCopier;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Support\ServiceError;
use SiteChorus\Sync\Conflicts;
use SiteChorus\Sync\ContentFormat;
use SiteChorus\Sync\Fingerprint;
use SiteChorus\Sync\LostHtml;
use SiteChorus\Sync\PostSegmenter;
use SiteChorus\Sync\Sync;
use SiteChorus\Sync\SyncState;
use SiteChorus\Sync\TranslationActions;
use SiteChorus\Tests\Support\JobsTestCase;
use SiteChorus\Tests\Support\RandomPages;

/**
 * The translation stays a draft and says what is missing, the first update
 * by someone who may publish any HTML puts it back, and what a person
 * removed themselves stays removed.
 */
final class LostHtmlTest extends JobsTestCase {

	private const FRAME = '<iframe src="https://maps.example/embed?a=1&amp;b=2" width="600"></iframe>';

	/** An administrator who may publish any HTML; on a network, a super admin. */
	private int $boss = 0;

	/** An author, who may not. */
	private int $author = 0;

	public function set_up(): void {
		parent::set_up();

		$this->boss   = $this->unrestricted_admin();
		$this->author = self::factory()->user->create( array( 'role' => 'author' ) );
		get_userdata( $this->author )->add_cap( Capabilities::TRANSLATE );
	}

	private static function paragraph( string $text ): string {
		return "<!-- wp:paragraph -->\n<p>$text</p>\n<!-- /wp:paragraph -->";
	}

	private static function html( string $html ): string {
		return "<!-- wp:html -->\n$html\n<!-- /wp:html -->";
	}

	private static function join( string ...$blocks ): string {
		return implode( "\n\n", $blocks );
	}

	/**
	 * A published original.
	 *
	 * @param string              $content Content.
	 * @param array<string,mixed> $more    More fields.
	 * @return int
	 */
	private function original( string $content, array $more = array() ): int {
		wp_set_current_user( $this->boss );

		return self::factory()->post->create(
			wp_slash(
				$more + array(
					'post_title'   => 'Garden',
					'post_status'  => 'publish',
					'post_author'  => $this->author,
					'post_excerpt' => '',
					'post_content' => $content,
				)
			)
		);
	}

	/**
	 * German texts for an original's parts.
	 *
	 * @param int               $post Original.
	 * @param list<string>|null $only Keys, null for all.
	 * @return list<array<string,mixed>>
	 */
	private function parts( int $post, ?array $only = null ): array {
		$parts = array();

		foreach ( ( new PostSegmenter() )->segment( get_post( $post ), false )->segments() as $part ) {
			if ( null === $only || in_array( $part->key, $only, true ) ) {
				$parts[] = array(
					'key'  => $part->key,
					'hash' => $part->hash,
					'text' => 'DE ' . $part->text,
				);
			}
		}

		return $parts;
	}

	/**
	 * A new translation, to be published.
	 *
	 * @param int $user Who makes it.
	 * @param int $post Original.
	 * @return array<string,mixed>
	 */
	private function translate( int $user, int $post ): array {
		return ( new Sync() )->apply_parts( Actor::user( $user ), $post, 'de', $this->parts( $post ), array( 'status' => 'publish' ) );
	}

	/**
	 * Update a translation, as a run does.
	 *
	 * @param int $user   Who does it.
	 * @param int $post   Original.
	 * @param int $target Translation.
	 */
	private function update( int $user, int $post, int $target ): void {
		$plan = ( new Sync() )->plan_update( Actor::user( $user ), $target );
		( new Sync() )->apply( Actor::user( $user ), $plan, array_column( $this->parts( $post, $plan->translate ), 'text', 'key' ) );
	}

	private function status_of( int $target ): SyncState {
		clean_post_cache( $target );

		return ( new Sync() )->state( Actor::system(), $target );
	}

	/**
	 * A text without what differs once WordPress saved it for someone: the
	 * end of a tag, and in classic content its empty lines.
	 *
	 * @param int    $post  Post.
	 * @param string $field Field.
	 * @return string
	 */
	private static function text_of( int $post, string $field = 'post_content' ): string {
		clean_post_cache( $post );

		return self::text_of_content( (string) get_post_field( $field, $post ) );
	}

	private static function text_of_content( string $content ): string {
		$text = (string) preg_replace( '~\s*/?>~', '>', $content );

		return str_contains( $text, '<!-- wp:' ) ? $text : (string) preg_replace( '~\s*\n\s*~', "\n", $text );
	}

	/** Content and what WordPress takes from it. */
	public static function pages(): array {
		$group = static fn ( string ...$blocks ): string => "<!-- wp:group -->\n<div class=\"wp-block-group\">" . self::join( ...$blocks ) . "</div>\n<!-- /wp:group -->";
		$one   = self::paragraph( 'One.' );
		$two   = self::paragraph( 'Two.' );
		$form  = '<form action="/s"><p>Search <input name="q"> here</p><p>Beans and peas.</p><button>Go</button></form>';

		return array(
			'an embed'                   => array( self::join( $one, self::html( self::FRAME ), $two ), array( 'iframe' ) ),
			'an embed first'             => array( self::join( self::html( self::FRAME ), $one, $two ), array( 'iframe' ) ),
			'an embed last'              => array( self::join( $one, $two, self::html( self::FRAME ) ), array( 'iframe' ) ),
			'two embeds'                 => array( self::join( $one, self::html( self::FRAME ), self::html( str_replace( 'a=1', 'a=2', self::FRAME ) ), $two ), array( 'iframe' ) ),
			'only an embed'              => array( self::html( self::FRAME ), array( 'iframe' ) ),
			'an embed in a group'        => array( self::join( $one, $group( self::html( self::FRAME ), self::paragraph( 'In here.' ) ), $two ), array( 'iframe' ) ),
			'a group with only an embed' => array( self::join( $one, $group( self::html( self::FRAME ) ), $two ), array( 'iframe' ) ),
			'a script'                   => array( self::join( $one, self::html( '<script>var a = "x"; run( a );</script>' ), $two ), array( 'script' ) ),
			'a script among texts'       => array( self::join( $one, self::html( '<div class="x"><h2>Beans</h2><script>var a = "x"; run( a );</script><p>Peas</p></div>' ), $two ), array( 'script' ) ),
			'a style'                    => array( self::join( $one, self::html( "<style>\n.a > .b { color: red }\n</style>" ), $two ), array( 'style' ) ),
			'a form around texts'        => array( self::join( $one, self::html( $form ), $two ), array( 'form', 'input' ) ),
			'a drawing'                  => array( self::join( $one, self::html( '<svg viewBox="0 0 1 1"><path d="M0 0"/></svg>' ), $two ), array( 'svg', 'path' ) ),
			'a note with a tag'          => array( self::join( $one, self::html( '<!-- a <b>note</b> -->' ), $two ), array( '!-- … --' ) ),
			'the style of a block'       => array( self::join( "<!-- wp:paragraph -->\n<p style=\"color:rgb(1,2,3)\">One.</p>\n<!-- /wp:paragraph -->", $two ), array( 'p style' ) ),
			'the sizes of an image'      => array( self::join( $one, self::html( '<img src="/a.jpg" alt="" srcset="/a.jpg 1x, /b.jpg 2x">' ), $two ), array( 'img srcset' ) ),
			'an embed among other signs' => array( self::join( self::paragraph( 'One <a href="/?a=1&b=2">link</a><br/>more.' ), self::html( self::FRAME ), $two ), array( 'iframe' ) ),
			'classic'                    => array( "<p>One.</p>\n" . self::FRAME . "\n<p>Two.</p>", array( 'iframe' ) ),
			'classic, in a paragraph'    => array( "<p>One.</p>\n<p>" . self::FRAME . "</p>\n<p>Two.</p>", array( 'iframe' ) ),
			'classic without paragraphs' => array( "One.\n\n" . self::FRAME . "\n\nTwo.", array( 'iframe' ) ),
			'classic, a script'          => array( "One.\n\n<script>run( 1 );</script>\n\nTwo.\n\nThree.", array( 'script' ) ),
			'classic, a click'           => array( "<div onclick=\"x()\"><p>One.</p></div>\n<p>Two.</p>", array( 'div onclick' ) ),
		);
	}

	/** @dataProvider pages */
	public function test_a_new_translation_stays_a_draft_until_someone_puts_it_back( string $content, array $lost ): void {
		$post   = $this->original( $content );
		$whole  = $this->translate( $this->boss, $this->original( $content ) );
		$made   = $this->translate( $this->author, $post );
		$target = (int) $made['post_id'];

		// Someone who may publish it gets it all at once.
		$this->assertNull( $whole['html_removed'] );
		$this->assertSame( array(), $whole['rejected'] );
		$this->assertSame( 'publish', get_post_status( $whole['post_id'] ) );
		$this->assertFalse( $whole['state']->needs_update );

		// The author gets a draft that says what is missing.
		$this->assertSame( 'draft', get_post_status( $target ) );
		$this->assertSame( 'sitechorus_html_removed', $made['html_removed']['code'] ?? null );
		$this->assertSame( $lost, $made['html_removed']['tags'] );
		$this->assertStringEndsWith( 'An update by someone who may publish any HTML puts it back.', $made['html_removed']['message'] );
		$this->assertTrue( $made['state']->needs_update );
		$this->assertTrue( $this->status_of( $target )->needs_update );

		// Their own update is refused, and changes nothing.
		$before = get_post( $target, ARRAY_A );

		try {
			$this->update( $this->author, $post, $target );
			$this->fail( 'Refused.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_html_removed', $error->error_code, $error->getMessage() );
		}

		clean_post_cache( $target );
		$this->assertSame( $before, get_post( $target, ARRAY_A ) );

		// The first update by someone who may publish it puts it back, where it belongs.
		$this->update( $this->boss, $post, $target );
		$this->assertSame( self::text_of( (int) $whole['post_id'] ), self::text_of( $target ) );
		$this->assertFalse( $this->status_of( $target )->needs_update );
	}

	/** Content WordPress only writes in another way, if at all. */
	public static function normal_content(): array {
		$b = static fn ( string $name, string $html, string $settings = '' ): string => "<!-- wp:$name " . ( '' === $settings ? '' : "$settings " ) . "-->\n$html\n<!-- /wp:$name -->";

		$texts = array(
			'link signs'    => $b( 'paragraph', '<p class="has-text-align-center">AT&T, "x" &amp; \'y\' > 5 <a href="https://shop.example/?a=1&b=2&amp;c=3" target="_blank" rel="noreferrer noopener">link</a><br>more &nbsp; <strong>bold</strong><br/>end</p>', '{"align":"center"}' ),
			'image in text' => $b( 'paragraph', '<p>See <img class="wp-image-4" style="width: 20px;" src="/a.jpg?w=1&h=2" alt="Bean"> here and <kbd>K</kbd> <sup data-fn="ab12" class="fn"><a href="#ab12" id="ab12-link">1</a></sup>.</p>' ),
			'buttons'       => $b( 'buttons', '<div class="wp-block-buttons">' . $b( 'button', '<div class="wp-block-button is-style-outline"><a class="wp-block-button__link has-white-color has-text-color wp-element-button" href="/buy?x=1&y=2" style="border-radius:8px;padding-top:1rem;font-size:18px">Buy</a></div>', '{"className":"is-style-outline"}' ) . '</div>' ),
			'cover'         => $b( 'cover', '<div class="wp-block-cover is-light" style="min-height:50vh"><span aria-hidden="true" class="wp-block-cover__background has-background-dim"></span><img class="wp-block-cover__image-background wp-image-5" alt="" src="/a.jpg" style="object-position:30% 70%" data-object-fit="cover" data-object-position="30% 70%"/><div class="wp-block-cover__inner-container">' . $b( 'paragraph', '<p>Inside</p>' ) . '</div></div>', '{"url":"/a.jpg","id":5,"minHeight":50,"minHeightUnit":"vh"}' ),
			'media text'    => $b( 'media-text', '<div class="wp-block-media-text is-stacked-on-mobile" style="grid-template-columns:30% auto"><figure class="wp-block-media-text__media"><img src="/a.jpg" alt="Bean" class="wp-image-3 size-full"/></figure><div class="wp-block-media-text__content">' . $b( 'paragraph', '<p>Beside</p>' ) . '</div></div>', '{"mediaId":3,"mediaType":"image","mediaWidth":30}' ),
			'gallery'       => $b( 'gallery', '<figure class="wp-block-gallery has-nested-images columns-default is-cropped">' . $b( 'image', '<figure class="wp-block-image size-large"><img src="/a.jpg" alt="A" class="wp-image-3"/><figcaption class="wp-element-caption">Cap <em>one</em></figcaption></figure>', '{"id":3}' ) . '</figure>', '{"linkTo":"none"}' ),
			'columns'       => $b( 'columns', '<div class="wp-block-columns are-vertically-aligned-center">' . $b( 'column', '<div class="wp-block-column is-vertically-aligned-center" style="flex-basis:33.33%">' . $b( 'heading', '<h3 class="wp-block-heading" id="a-b">Head</h3>', '{"level":3}' ) . '</div>', '{"width":"33.33%"}' ) . '</div>' ),
			'group'         => $b( 'group', '<div class="wp-block-group has-background" style="background-color:#ffeedd;margin-top:var(--wp--preset--spacing--50);padding-right:var(--wp--preset--spacing--40)">' . $b( 'paragraph', '<p style="font-size:clamp(1rem, 2vw, 2rem);line-height:1.5">Text</p>' ) . '</div>', '{"style":{"color":{"background":"#ffeedd"}},"layout":{"type":"constrained"}}' ),
			'gradient'      => $b( 'group', '<div class="wp-block-group has-background" style="background:linear-gradient(135deg,rgb(6,147,227) 0%,rgb(155,81,224) 100%)">' . $b( 'paragraph', '<p>Text</p>' ) . '</div>', '{"style":{"color":{"gradient":"linear-gradient(135deg,rgb(6,147,227) 0%,rgb(155,81,224) 100%)"}}}' ),
			'shadow'        => $b( 'image', '<figure class="wp-block-image has-custom-border"><img src="/a.jpg" alt="A" style="border-width:2px;box-shadow:var(--wp--preset--shadow--natural);aspect-ratio:16/9;object-fit:cover"/></figure>' ),
			'embed'         => $b( 'embed', "<figure class=\"wp-block-embed is-type-video is-provider-youtube wp-block-embed-youtube wp-embed-aspect-16-9 wp-has-aspect-ratio\"><div class=\"wp-block-embed__wrapper\">\nhttps://www.youtube.com/watch?v=abc&t=10s\n</div><figcaption class=\"wp-element-caption\">Video</figcaption></figure>", '{"url":"https://www.youtube.com/watch?v=abc\\u0026t=10s","type":"video","providerNameSlug":"youtube","responsive":true}' ),
			'details'       => $b( 'details', '<details class="wp-block-details" open><summary>More</summary>' . $b( 'paragraph', '<p>Hidden</p>' ) . '</details>' ),
			'table'         => $b( 'table', '<figure class="wp-block-table"><table class="has-fixed-layout"><thead><tr><th class="has-text-align-left" data-align="left">A</th><th>B</th></tr></thead><tbody><tr><td>1 < 2</td><td>x</td></tr></tbody></table><figcaption class="wp-element-caption">T</figcaption></figure>' ),
			'file'          => $b( 'file', '<div class="wp-block-file"><a id="wp-block-file--media-1" href="/a.pdf">a</a><a href="/a.pdf" class="wp-block-file__button wp-element-button" download aria-describedby="wp-block-file--media-1">Download</a></div>', '{"id":12}' ),
			'audio video'   => $b( 'video', '<figure class="wp-block-video"><video controls poster="/a.jpg" src="/a.mp4"></video><figcaption class="wp-element-caption">V</figcaption></figure>' ) . $b( 'audio', '<figure class="wp-block-audio"><audio controls src="/a.mp3" loop></audio><figcaption class="wp-element-caption">A</figcaption></figure>' ),
			'pullquote'     => $b( 'pullquote', '<figure class="wp-block-pullquote has-border-color" style="border-color:#abcdef"><blockquote><p>Quote</p><cite>Me</cite></blockquote></figure>' ),
			'dynamic'       => '<!-- wp:latest-posts {"displayPostContent":true,"excerptLength":20} /--><!-- wp:search {"label":"Search","buttonText":"Go"} /--><!-- wp:query {"queryId":1} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title {"isLink":true} /--><!-- /wp:post-template --></div><!-- /wp:query --><!-- wp:block {"ref":5} /-->' . $b( 'paragraph', '<p>Text</p>' ),
			'spacer'        => $b( 'spacer', '<div style="height:100px" aria-hidden="true" class="wp-block-spacer"></div>' ) . $b( 'paragraph', '<p>Text</p>' ),
			'verse code'    => $b( 'code', "<pre class=\"wp-block-code\"><code>if (a &lt; b &amp;&amp; c) {}\n&lt;script&gt;</code></pre>" ) . $b( 'paragraph', '<p>Text with <code>&lt;iframe&gt;</code></p>' ) . $b( 'preformatted', '<pre class="wp-block-preformatted">a  b</pre>' ),
			'social'        => $b( 'social-links', '<ul class="wp-block-social-links"><!-- wp:social-link {"url":"https://x.example/?a=1","service":"x"} /--></ul>' ) . $b( 'paragraph', '<p>Text</p>' ),
			'shortcode'     => $b( 'shortcode', '[contact-form-7 id="12" title="Form \'x\'"]' ) . $b( 'paragraph', '<p>Text [button link="/a?b=1&c=2" color=red]Go[/button]</p>' ),
			'classic'       => "<h2>Garden</h2>\nIt is <strong>\"warm\"</strong> & <em>wet</em>.\r\n\r\n<img class=\"alignnone size-medium wp-image-7\" src=\"/a.jpg\" alt=\"Bean\" width=\"300\" height=\"200\" /> after\n\n[caption id=\"attachment_5\" align=\"alignleft\" width=\"300\"]<a href=\"/a.jpg\"><img src=\"/a.jpg\" alt=\"\" width=\"300\"></a> A <em>caption</em>[/caption]\n<!--more-->\n<ul>\n \t<li>One</li>\n \t<li><a href=\"mailto:a@b.example\">Mail</a> <a href=\"tel:+4912\">Call</a></li>\n</ul>\n<blockquote>Quote</blockquote>\n<p style=\"text-align: center;\"><span style=\"text-decoration: underline; color: #ff0000;\">Red</span></p>\n<table style=\"width: 100%; border-collapse: collapse;\" border=\"1\"><tbody><tr><td style=\"width: 50%;\">A</td></tr></tbody></table>\n<!--nextpage-->\nEnd &copy; 2026",
			'classic odd'   => "<P ALIGN=center>Upper <BR>case <FONT COLOR=red>x</FONT></P>\n<p>Not closed\n<div id=a class='b c' data-x=1>Single</div>\n<hr>",
			'product'       => "The <b>bean</b> plant.\n\n<ul class=\"features\"><li>100 g</li><li>Size: 5 x 5 cm</li></ul>\n<h3>Care</h3>\n<p>Water &gt; 2 l. See <a class=\"button\" href=\"/shop/?add-to-cart=5&amp;quantity=2\" rel=\"nofollow\">cart</a>.</p>\n[product_table ids=\"1,2\"]\n<table class=\"woo\"><tr><th>Weight</th><td>1&nbsp;kg</td></tr></table>",
		);

		return array_map( static fn ( string $text ): array => array( $text ), $texts );
	}

	/** @dataProvider normal_content */
	public function test_a_normal_translation_is_published( string $content ): void {
		$post = $this->original(
			$content,
			array(
				'post_title'   => 'Beans & <em>Peas</em>',
				'post_excerpt' => 'Short & <em>sweet</em>, "x" <br/>y',
			)
		);
		$made = $this->translate( $this->author, $post );

		$this->assertSame( array(), LostHtml::of( Actor::user( $this->author ), get_post( $post ) ) );
		$this->assertNull( $made['html_removed'] );
		$this->assertSame( array(), $made['rejected'] );
		$this->assertSame( 'publish', get_post_status( $made['post_id'] ) );
		$this->assertFalse( $made['state']->needs_update );
	}

	/** What a person does to the draft, and what the update makes of it. */
	public static function edits(): array {
		$p     = static fn ( string $text ): string => self::paragraph( $text ) . "\n\n";
		$image = "<!-- wp:image {\"id\":3} -->\n<figure class=\"wp-block-image\"><img src=\"/a.jpg\" alt=\"\"/></figure>\n<!-- /wp:image -->\n\n";
		$ruler = "<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n<!-- /wp:separator -->\n\n";
		$own   = self::html( '<iframe src="https://own.example"></iframe>' ) . "\n\n";
		$frame = self::html( self::FRAME ) . "\n\n";
		$rest  = "<!-- wp:html -->\n\n<!-- /wp:html -->\n\n";
		$end   = self::paragraph( 'DE Four.' );

		return array(
			'changed a text'                 => array( array( 'DE Two.' => 'My two.' ), $p( 'DE One.' ) . $frame . $p( 'My two.' ) . $image . $p( 'DE Three.' ) . $ruler . $end ),
			'removed a text'                 => array( array( $p( 'DE Two.' ) => '' ), $p( 'DE One.' ) . $frame . $image . $p( 'DE Three.' ) . $ruler . $end ),
			'removed the image'              => array( array( $image => '' ), $p( 'DE One.' ) . $frame . $p( 'DE Two.' ) . $p( 'DE Three.' ) . $ruler . $end ),
			'removed the ruler'              => array( array( $ruler => '' ), $p( 'DE One.' ) . $frame . $p( 'DE Two.' ) . $image . $p( 'DE Three.' ) . $end ),
			'removed the empty block'        => array( array( $rest => '' ), $p( 'DE One.' ) . $frame . $p( 'DE Two.' ) . $image . $p( 'DE Three.' ) . $ruler . $end ),
			'removed that and the image'     => array(
				array(
					$rest  => '',
					$image => '',
				),
				$p( 'DE One.' ) . $frame . $p( 'DE Two.' ) . $p( 'DE Three.' ) . $ruler . $end,
			),
			'put their own embed in instead' => array( array( $rest => $own ), $p( 'DE One.' ) . $own . $p( 'DE Two.' ) . $image . $p( 'DE Three.' ) . $ruler . $end ),
			'added a text'                   => array( array( $p( 'DE Two.' ) => $p( 'DE Two.' ) . $p( 'My own.' ) ), $p( 'DE One.' ) . $frame . $p( 'DE Two.' ) . $p( 'My own.' ) . $image . $p( 'DE Three.' ) . $ruler . $end ),
			'used another image'             => array( array( '/a.jpg' => '/de.jpg' ), $p( 'DE One.' ) . $frame . $p( 'DE Two.' ) . str_replace( '/a.jpg', '/de.jpg', $image ) . $p( 'DE Three.' ) . $ruler . $end ),
		);
	}

	/** @dataProvider edits */
	public function test_what_a_person_did_to_the_draft_stays( array $edit, string $expected ): void {
		$image  = "<!-- wp:image {\"id\":3} -->\n<figure class=\"wp-block-image\"><img src=\"/a.jpg\" alt=\"\"/></figure>\n<!-- /wp:image -->";
		$ruler  = "<!-- wp:separator -->\n<hr class=\"wp-block-separator has-alpha-channel-opacity\"/>\n<!-- /wp:separator -->";
		$post   = $this->original( self::join( self::paragraph( 'One.' ), self::html( self::FRAME ), self::paragraph( 'Two.' ), $image, self::paragraph( 'Three.' ), $ruler, self::paragraph( 'Four.' ) ) );
		$target = (int) $this->translate( $this->author, $post )['post_id'];

		// The draft as the editor writes it.
		$draft = str_replace( ' />', '/>', (string) get_post_field( 'post_content', $target ) );
		$this->write( $target, $draft );
		$this->edit( $target, $edit );

		$this->update( $this->boss, $post, $target );
		$this->assertSame( self::text_of_content( $expected ), self::text_of( $target ) );
	}

	public function test_what_came_back_and_a_person_then_removed_stays_removed(): void {
		$post   = $this->original( self::join( self::paragraph( 'One.' ), self::html( self::FRAME ), self::paragraph( 'Two.' ) ) );
		$target = (int) $this->translate( $this->author, $post )['post_id'];
		$this->update( $this->boss, $post, $target );
		$this->edit( $target, array( self::html( self::FRAME ) . "\n\n" => '' ) );
		$this->assertFalse( $this->status_of( $target )->needs_update );

		$this->edit( $post, array( 'Two.' => 'Two changed.' ) );
		$this->update( $this->boss, $post, $target );
		$this->assertSame( self::join( self::paragraph( 'DE One.' ), self::paragraph( 'DE Two changed.' ) ), (string) get_post_field( 'post_content', $target ) );

		// So does one that someone who may publish it removed from a whole translation.
		$other  = $this->original( self::join( self::paragraph( 'One.' ), self::html( self::FRAME ), self::paragraph( 'Two.' ) ) );
		$german = (int) $this->translate( $this->boss, $other )['post_id'];
		$this->edit( $german, array( self::html( self::FRAME ) . "\n\n" => '' ) );
		$this->edit( $other, array( 'Two.' => 'Two changed.' ) );
		$this->update( $this->boss, $other, $german );
		$this->assertStringNotContainsString( 'iframe', (string) get_post_field( 'post_content', $german ) );
	}

	public function test_a_title_and_an_excerpt_come_back_whole(): void {
		$more   = array(
			'post_title'   => 'Beans <br>and peas',
			'post_excerpt' => "<p>Short one.</p>\n<iframe src=\"/map\"></iframe>\n<p>And two.</p>",
		);
		$post   = $this->original( 'One.', $more );
		$made   = $this->translate( $this->author, $post );
		$target = (int) $made['post_id'];

		$this->assertSame( 'draft', get_post_status( $target ) );
		$this->assertSame( array( 'title' ), array_column( $made['rejected'], 'key' ) );
		$this->assertSame( array( 'br' ), $made['rejected'][0]['details']['tags'] );
		$this->assertSame( array( 'iframe' ), $made['html_removed']['tags'], 'The texts around it are in the draft.' );
		$this->assertSame( "<p>DE Short one.</p>\n<p>DE And two.</p>", self::text_of( $target, 'post_excerpt' ) );

		$this->update( $this->boss, $post, $target );
		$whole = (int) $this->translate( $this->boss, $this->original( 'One.', $more ) )['post_id'];

		foreach ( array( 'post_title', 'post_excerpt', 'post_content' ) as $field ) {
			$this->assertSame( self::text_of( $whole, $field ), self::text_of( $target, $field ), $field );
		}

		$this->assertFalse( $this->status_of( $target )->needs_update );
	}

	/** Excerpts and titles with HTML that WordPress takes around the texts, or without any text. */
	public static function fields(): array {
		return array(
			'an embed in the excerpt'     => array( 'post_excerpt', "<p>Short one.</p>\n<iframe src=\"/map\"></iframe>\n<p>And two.</p>", 'iframe' ),
			'an excerpt of only an embed' => array( 'post_excerpt', '<iframe src="/map"></iframe>', 'iframe' ),
			'a title of only an image'    => array( 'post_title', '<img src="/logo.png" alt="">', 'img' ),
		);
	}

	/** @dataProvider fields */
	public function test_what_went_from_around_the_texts_of_a_field_comes_back( string $field, string $value, string $tag ): void {
		$whole = self::text_of( (int) $this->translate( $this->boss, $this->original( 'One.', array( $field => $value ) ) )['post_id'], $field );

		foreach ( array( 'translated', 'copied' ) as $way ) {
			$post   = $this->original( 'One.', array( $field => $value ) );
			$target = 'copied' === $way ? $this->copy_by_hand( $this->author, $post ) : (int) $this->translate( $this->author, $post )['post_id'];
			$state  = $this->status_of( $target );

			$this->assertSame( 'draft', get_post_status( $target ), $way );
			$this->assertTrue( $state->needs_update, $way );
			$this->assertSame(
				array(
					array(
						'change' => 'added',
						'what'   => 'other',
						'about'  => $tag,
					),
				),
				$state->change_set()['markup'],
				$way
			);
			$this->assertSame( 'draft', $this->publish( $this->boss, $post )['is'], $way );

			// Their own update is refused; that of someone who may publish it needs no text.
			$this->assert_refused( fn () => $this->update( $this->author, $post, $target ) );
			$this->assertSame( array(), ( new Sync() )->plan_update( Actor::user( $this->boss ), $target )->translate, $way );
			$this->update( $this->boss, $post, $target );

			$this->assertSame( 'copied' === $way ? $value : $whole, self::text_of( $target, $field ), $way );
			$this->assertFalse( $this->status_of( $target )->needs_update, $way );
			$this->assertSame( 'publish', $this->publish( $this->boss, $post )['is'], $way );

			// And it is not put back again once a person takes it out.
			$this->rewrite( $target, $field, 'My own.' );
			$this->edit( $post, array( 'One.' => 'One changed.' ) );
			$this->update( $this->boss, $post, $target );
			$this->assertSame( 'My own.', self::text_of( $target, $field ), $way );
		}
	}

	/** @dataProvider fields */
	public function test_a_field_that_a_person_wrote_since_is_theirs( string $field, string $value ): void {
		$post   = $this->original( 'One.', array( $field => $value ) );
		$target = (int) $this->translate( $this->author, $post )['post_id'];

		$this->rewrite( $target, $field, 'My own.' );
		$this->assertSame( array(), $this->status_of( $target )->change_set()['markup'] );

		$this->edit( $post, array( 'One.' => 'One changed.' ) );
		$this->update( $this->boss, $post, $target );
		$this->assertSame( 'My own.', self::text_of( $target, $field ) );
		$this->assertSame( 'publish', $this->publish( $this->author, $post )['is'] );
	}

	public function test_texts_that_go_into_a_stripped_excerpt_stay_when_the_embed_comes_back(): void {
		$post   = $this->original( 'One.', array( 'post_excerpt' => "<p>Short one.</p>\n<iframe src=\"/map\"></iframe>\n<p>And two.</p>" ) );
		$target = $this->copy_by_hand( $this->author, $post );
		$parts  = array_map( static fn ( array $part ): array => array( 'text' => 'My ' . $part['text'] ) + $part, $this->parts( $post, array( 'excerpt/1' ) ) );
		$made   = ( new Sync() )->apply_parts( Actor::user( $this->author ), $post, 'de', $parts, array( 'edited_by_hand' => true ) );

		$this->assertSame( array( 'excerpt/1' ), $made['applied'] );
		$this->assertTrue( $this->status_of( $target )->needs_update );

		$this->update( $this->boss, $post, $target );
		$this->assertSame( "<p>Short one.</p>\n<iframe src=\"/map\"></iframe>\n<p>My DE And two.</p>", self::text_of( $target, 'post_excerpt' ) );
		$this->assertFalse( $this->status_of( $target )->needs_update );
	}

	public function test_a_text_without_its_checkbox_keeps_the_page_a_draft(): void {
		$content = self::join( self::paragraph( 'One.' ), self::paragraph( 'Two <input type="checkbox"> here.' ) );
		$whole   = self::text_of_content( self::join( self::paragraph( 'DE One.' ), self::paragraph( 'DE Two <input type="checkbox"> here.' ) ) );

		foreach ( array( 'translated', 'copied' ) as $way ) {
			$post   = $this->original( $content );
			$target = 'copied' === $way ? $this->copy_by_hand( $this->author, $post ) : (int) $this->translate( $this->author, $post )['post_id'];
			$print  = Fingerprint::source( $this->segmented( $post ) );

			$this->assertSame( 'draft', get_post_status( $target ), $way );
			$this->assertStringContainsString( 'here.', self::text_of( $target ), 'Its text is there.' );

			// Only a status publishes it for nobody, whether or not the original is known to be the same, and a dry run says so too.
			foreach ( array( $this->author, $this->boss ) as $user ) {
				foreach ( array( array(), array( 'source_fingerprint' => $print ) ) as $more ) {
					foreach ( array( true, false ) as $dry_run ) {
						$answer = $this->publish( $user, $post, array(), $more + array( 'dry_run' => $dry_run ) );
						$this->assertSame( 'draft', $answer['is'], $way );
						$this->assertSame( array( 'input' ), $answer['html_removed']['tags'] ?? null, $way );
					}
				}
			}

			// Nor do other texts.
			$answer = $this->publish( $this->boss, $post, $this->parts( $post, array( 'blocks/0/p' ) ) );
			$this->assertSame( array( 'draft', array( 'blocks/0/p' ), array( 'input' ) ), array( $answer['is'], $answer['applied'], $answer['html_removed']['tags'] ?? null ), $way );

			// The part itself does, once someone who may publish it sends it.
			$key = $this->parts( $post )[2]['key'];
			$this->assertNull( $this->publish( $this->boss, $post, $this->parts( $post, array( $key ) ), array( 'dry_run' => true ) )['html_removed'], $way );
			$answer = $this->publish( $this->boss, $post, $this->parts( $post, array( $key ) ) );
			$this->assertSame( array( 'publish', null ), array( $answer['is'], $answer['html_removed'] ), $way );
			$this->assertSame( SyncState::STATUS_UP_TO_DATE, $answer['state']->status, $way );
			$this->assertSame( $whole, self::text_of( $target ), $way );
		}
	}

	public function test_a_person_can_settle_that_a_part_stays_without_its_checkbox(): void {
		$content = self::join( self::paragraph( 'One.' ), self::paragraph( 'Two <input type="checkbox"> here.' ) );
		$actor   = Actor::user( $this->boss );

		// Their own text for it waits for a decision, also after an update of everything else.
		$post   = $this->original( $content );
		$target = (int) $this->translate( $this->author, $post )['post_id'];
		$this->write( $target, self::join( self::paragraph( 'DE One.' ), self::paragraph( 'Mine without it.' ) ) );
		$this->edit( $post, array( 'One.' => 'One changed.' ) );
		$this->update( $this->boss, $post, $target );
		$this->assertStringContainsString( 'One changed.', self::text_of( $target ) );
		$this->assertSame( 'draft', $this->publish( $this->boss, $post )['is'] );

		( new TranslationActions() )->resolve_conflict( $actor, $post, 'de', $this->status_of( $target )->conflicts()[0]->decision_key(), Conflicts::KEEP, null, false );
		$this->assertSame( 'publish', $this->publish( $this->boss, $post )['is'] );
		$this->assertStringContainsString( 'Mine without it.', self::text_of( $target ) );

		// So does marking the whole draft as up to date.
		$post   = $this->original( self::join( $content, self::html( self::FRAME ) ) );
		$target = (int) $this->translate( $this->author, $post )['post_id'];
		$this->assertSame( 'draft', $this->publish( $this->boss, $post )['is'] );
		( new Sync() )->mark_up_to_date( $actor, $target );
		$this->assertSame( 'publish', $this->publish( $this->author, $post )['is'] );
	}

	public function test_parts_that_all_lose_html_make_no_translation(): void {
		$post  = $this->original( self::join( self::paragraph( 'One.' ), self::paragraph( 'Two <input type="checkbox"> here.' ) ), array( 'post_excerpt' => '<p>Short <input name="q"> one.</p>' ) );
		$other = $this->original( self::paragraph( 'Two <mark>marked</mark> here.' ) );
		$strip = static fn ( string $content ): string => (string) preg_replace( '~</?mark>~', '', $content );

		$this->assert_makes_nothing( $this->author, $post, $this->parts( $post, array( 'excerpt', $this->parts( $post )[3]['key'] ) ) );

		// Also when something else on the site takes it, whoever it is for.
		add_filter( 'content_save_pre', $strip, 20 );
		$this->assert_makes_nothing( $this->boss, $other, $this->parts( $other, array( $this->parts( $other )[1]['key'] ) ) );
		remove_filter( 'content_save_pre', $strip, 20 );
	}

	/**
	 * Parts sent for a new translation are refused, also in a dry run, and leave nothing.
	 *
	 * @param int                       $user  Who sends them.
	 * @param int                       $post  Original.
	 * @param list<array<string,mixed>> $parts Parts.
	 */
	private function assert_makes_nothing( int $user, int $post, array $parts ): void {
		global $wpdb;

		$posts = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" );

		foreach ( array( true, false ) as $dry_run ) {
			try {
				( new TranslationActions() )->apply_segments( Actor::user( $user ), $post, 'de', array( 'segments' => $parts ), $dry_run );
				$this->fail( 'Refused.' );
			} catch ( ServiceError $error ) {
				$this->assertSame( 'sitechorus_segments_rejected', $error->error_code, $error->getMessage() );
				$this->assertStringEndsWith( 'so nothing was changed.', $error->getMessage() );
				$this->assertSame( array_column( $parts, 'key' ), array_column( $error->details['rejected'], 'key' ) );
				$this->assertSame( array( 'sitechorus_html_removed' ), array_values( array_unique( array_column( $error->details['rejected'], 'code' ) ) ) );
			}
		}

		$this->assertNull( ( new Sync() )->member_for( $post, 'de' ) );
		$this->assertSame( $posts, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ) );
	}

	/**
	 * A refusal because WordPress would remove HTML.
	 *
	 * @param callable():void $call What is refused.
	 */
	private function assert_refused( callable $call ): void {
		try {
			$call();
			$this->fail( 'Refused.' );
		} catch ( ServiceError $error ) {
			$this->assertSame( 'sitechorus_html_removed', $error->error_code, $error->getMessage() );
		}
	}

	/**
	 * A copy to translate by hand, asked to be published.
	 *
	 * @param int $user Who copies.
	 * @param int $post Original.
	 * @return int
	 */
	private function copy_by_hand( int $user, int $post ): int {
		return (int) ( new PostCopier() )->copy( Actor::user( $user ), $post, 'de', 'publish' )['post_id'];
	}

	/**
	 * Ask for the German translation to be published.
	 *
	 * @param int                       $user  Who asks.
	 * @param int                       $post  Original.
	 * @param list<array<string,mixed>> $parts Parts sent with it.
	 * @param array<string,mixed>       $more  More options.
	 * @return array<string,mixed> The answer, and the status it has now as `is`.
	 */
	private function publish( int $user, int $post, array $parts = array(), array $more = array() ): array {
		$answer = ( new Sync() )->apply_parts( Actor::user( $user ), $post, 'de', $parts, $more + array( 'status' => 'publish' ) );
		clean_post_cache( (int) $answer['post_id'] );

		return $answer + array( 'is' => get_post_status( (int) $answer['post_id'] ) );
	}

	/**
	 * Write a title or an excerpt as a person does in the editor.
	 *
	 * @param int    $post  Post.
	 * @param string $field Field.
	 * @param string $value Value.
	 */
	private function rewrite( int $post, string $field, string $value ): void {
		wp_update_post(
			array(
				'ID'   => $post,
				$field => $value,
			)
		);
	}

	public function test_parts_sent_later_go_into_the_draft_and_the_embed_waits(): void {
		$post  = $this->original( self::join( self::paragraph( 'One.' ), self::html( self::FRAME ), self::paragraph( 'Two <input type="checkbox"> here.' ), self::paragraph( 'Three.' ) ) );
		$all   = $this->parts( $post );
		$print = Fingerprint::source( $this->segmented( $post ) );
		$sync  = new Sync();
		$send  = static fn ( int $user, array $parts, bool $dry_run = false ): array => $sync->apply_parts(
			Actor::user( $user ),
			$post,
			'de',
			$parts,
			array(
				'status'             => 'publish',
				'source_fingerprint' => $print,
				'dry_run'            => $dry_run,
			)
		);

		// As a page with more parts than one request takes.
		$target = (int) $send( $this->author, array_slice( $all, 0, 2 ) )['post_id'];
		$this->assertSame( 'draft', get_post_status( $target ) );

		foreach ( array( true, false ) as $dry_run ) {
			$later = $send( $this->author, array_slice( $all, 2 ), $dry_run );

			$this->assertCount( 1, $later['applied'] );
			$this->assertSame( array( 'sitechorus_html_removed' ), array_column( $later['rejected'], 'code' ) );
			$this->assertSame( array( 'input' ), $later['rejected'][0]['details']['tags'] );
			$this->assertSame( array( 'iframe' ), $later['html_removed']['tags'] ?? null );
			$this->assertSame( Sync::STRUCTURE_PENDING, $later['structure'] );
			$this->assertSame( 'draft', get_post_status( $target ) );
		}

		$this->assertStringContainsString( 'DE Three.', (string) get_post_field( 'post_content', $target ) );
		$this->assertTrue( $this->status_of( $target )->needs_update );

		// Only a status does not publish it either.
		$status = $sync->apply_parts( Actor::user( $this->author ), $post, 'de', array(), array( 'status' => 'publish' ) );
		$this->assertSame( array( 'iframe', 'input' ), $status['html_removed']['tags'] ?? null );
		$this->assertSame( 'draft', get_post_status( $target ) );

		// Someone who may publish it sends them again.
		$done = $send( $this->boss, $all );
		$this->assertSame( array(), $done['rejected'] );
		$this->assertNull( $done['html_removed'] );
		$this->assertSame( Sync::STRUCTURE_APPLIED, $done['structure'] );
		$this->assertSame( 'publish', get_post_status( $target ) );
		$this->assertSame( self::text_of_content( self::join( self::paragraph( 'DE One.' ), self::html( self::FRAME ), self::paragraph( 'DE Two <input type="checkbox"> here.' ), self::paragraph( 'DE Three.' ) ) ), self::text_of( $target ) );
		$this->assertFalse( $this->status_of( $target )->needs_update );
	}

	public function test_who_wordpress_filters(): void {
		$content = self::join( self::paragraph( 'One.' ), self::html( self::FRAME ) );
		$admin   = self::factory()->user->create( array( 'role' => 'administrator' ) );

		// On a network an administrator of the site is filtered as an author is.
		$made = $this->translate( $admin, $this->original( $content ) );
		$this->assertSame( is_multisite() ? 'draft' : 'publish', get_post_status( $made['post_id'] ) );
		$this->assertSame( is_multisite(), null !== $made['html_removed'] );
		$this->assertSame( is_multisite(), $made['state']->needs_update );

		if ( is_multisite() ) {
			grant_super_admin( $admin );
			$made = $this->translate( $admin, $this->original( $content ) );
			$this->assertSame( 'publish', get_post_status( $made['post_id'] ) );
			$this->assertNull( $made['html_removed'] );
		}

		// SiteChorus itself and WP-CLI without `--user` are not.
		$post = $this->original( $content );
		$made = ( new Sync() )->apply_parts( Actor::command_line(), $post, 'de', $this->parts( $post ), array( 'status' => 'publish' ) );
		$this->assertSame( 'publish', get_post_status( $made['post_id'] ) );
		$this->assertStringContainsString( self::FRAME, (string) get_post_field( 'post_content', $made['post_id'] ) );
	}

	public function test_pages_of_all_kinds(): void {
		$embeds = array( '<iframe src="/map?a=1"></iframe>', '<form action="/s"><input name="q"></form>', '<script>run( "a" );</script>', '<div class="x"><svg><path d="M0"/></svg></div>', '<form action="/s"><p>Search for beans <b>here</b></p></form>' );

		foreach ( array( ContentFormat::Blocks, ContentFormat::Html ) as $format ) {
			for ( $seed = 1; $seed <= 8; $seed++ ) {
				mt_srand( $seed );
				$content = RandomPages::content( RandomPages::nodes( 'any', mt_rand( 2, 6 ) ), $format );

				for ( $left = mt_rand( 1, 3 ); $left > 0; $left-- ) {
					$units   = $this->segmented( $this->original( $content ) )->content()->units();
					$embed   = $embeds[ mt_rand( 0, count( $embeds ) - 1 ) ];
					$place   = array() === $units ? 0 : $units[ mt_rand( 0, count( $units ) - 1 ) ]->end;
					$content = substr( $content, 0, $place ) . "\n\n" . ( ContentFormat::Blocks === $format ? self::html( $embed ) : $embed ) . "\n\n" . ltrim( substr( $content, $place ), "\n" );
				}

				$post   = $this->original( $content );
				$whole  = (int) $this->translate( $this->boss, $this->original( $content ) )['post_id'];
				$made   = $this->translate( $this->author, $post );
				$target = (int) $made['post_id'];

				$this->assertSame( 'draft', get_post_status( $target ), "$format->value $seed: $content" );
				$this->assertTrue( $made['state']->needs_update, "$format->value $seed: $content" );

				$this->update( $this->boss, $post, $target );
				$this->assertSame( self::text_of( $whole ), self::text_of( $target ), "$format->value $seed: $content" );
				$this->assertFalse( $this->status_of( $target )->needs_update, "$format->value $seed: $content" );
			}
		}
	}
}
