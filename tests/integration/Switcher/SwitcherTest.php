<?php
/**
 * The standalone switcher: targets, items, layouts and options.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Switcher;

use SiteChorus\Content\GroupMeta;
use SiteChorus\Switcher\Assets;
use SiteChorus\Switcher\Options;
use SiteChorus\Switcher\Switcher;
use SiteChorus\Switcher\Target;
use SiteChorus\Switcher\Targets;
use SiteChorus\Switcher\VisitorTexts;
use SiteChorus\Tests\Integration\Seo\SearchEngineTestCase;

final class SwitcherTest extends SearchEngineTestCase {

	public function set_up(): void {
		parent::set_up();

		wp_dequeue_style( Assets::STYLE );
		wp_dequeue_script( Assets::DROPDOWN );
		wp_dequeue_script( Assets::SUGGESTION );
	}

	public function tear_down(): void {
		wp_dequeue_style( Assets::STYLE );
		wp_dequeue_script( Assets::DROPDOWN );
		delete_option( VisitorTexts::OPTION );
		VisitorTexts::forget();

		parent::tear_down();
	}

	public function test_list_links_the_versions_and_marks_the_current_language(): void {
		$this->visit( home_url( '/de/tomaten-1/' ) );

		$html = Switcher::render( new Options() );

		$this->assertStringStartsWith( '<nav class="sitechorus-switcher sitechorus-switcher--list" aria-label="Language"><ul class="sitechorus-switcher__list">', $html );
		$this->assertStringContainsString( '<li class="sitechorus-switcher__item lang-item lang-item-de current-lang sitechorus-switcher__item--current"><span class="sitechorus-switcher__link" lang="de" aria-current="true">German</span></li>', $html );
		$this->assertStringContainsString( '<li class="sitechorus-switcher__item lang-item lang-item-en"><a class="sitechorus-switcher__link" href="' . get_permalink( $this->ids['post_en_1'] ) . '" hreflang="en" lang="en">English</a></li>', $html );
		$this->assertStringNotContainsString( 'lang-item-fr', $html, 'Visitors never see the hidden language.' );
		$this->assertSame( 1, substr_count( $html, 'aria-current' ) );
	}

	public function test_translators_see_the_hidden_language_marked(): void {
		$html = $this->as_role(
			'editor',
			function (): string {
				$this->visit( home_url( '/tomatoes-1/' ) );

				return Switcher::render( new Options() );
			}
		);

		$this->assertMatchesRegularExpression( '#<li class="[^"]*lang-item-fr[^"]*sitechorus-switcher__item--hidden"><a class="sitechorus-switcher__link" href="[^"]*/fr/tomates/" hreflang="fr" lang="fr">French <span class="sitechorus-switcher__hidden" lang="en">\(hidden\)</span></a></li>#', $html );
	}

	public function test_missing_versions_follow_the_missing_option_and_drafts_are_never_targets(): void {
		$english = $this->post_in(
			'en',
			array(
				'post_title' => 'Beans',
				'post_name'  => 'beans',
			)
		);
		$draft   = $this->post_in(
			'de',
			array(
				'post_title'  => 'Bohnen',
				'post_name'   => 'bohnen',
				'post_status' => 'draft',
			)
		);
		$this->link( 'post', $english, $draft );
		$this->visit( get_permalink( $english ) );

		$home = Switcher::render( new Options() );
		$this->assertStringContainsString( '<li class="sitechorus-switcher__item lang-item lang-item-de sitechorus-switcher__item--home"><a class="sitechorus-switcher__link" href="' . home_url( '/de/' ) . '" hreflang="de" lang="de">German<span class="screen-reader-text" lang="en"> (home page)</span></a></li>', $home, 'Without a German translation the note is English and marked so.' );
		$this->assertStringNotContainsString( 'bohnen', $home );

		$disabled = Switcher::render( new Options( missing: 'disabled' ) );
		$this->assertStringContainsString( '<li class="sitechorus-switcher__item lang-item lang-item-de sitechorus-switcher__item--disabled"><span class="sitechorus-switcher__link" lang="de" aria-disabled="true">German<span class="screen-reader-text" lang="en"> (not available in German)</span></span></li>', $disabled );

		$hidden = Switcher::render( new Options( missing: 'hide' ) );
		$this->assertSame( '', $hidden, 'A switcher left with the current language alone renders nothing.' );
	}

	public function test_notes_in_an_english_language_carry_no_extra_language(): void {
		$this->add_edition(
			'en-gb',
			'British English',
			true,
			array(
				'language'    => 'en-GB',
				'locale'      => 'en_GB',
				'native_name' => 'English (UK)',
			)
		);
		$this->visit( home_url( '/de/tomaten-1/' ) );

		$this->assertStringContainsString( 'hreflang="en-GB" lang="en-GB">English (UK)<span class="screen-reader-text"> (home page)</span></a>', Switcher::render( new Options() ) );
	}

	public function test_equivalents_are_targets_when_there_is_no_version(): void {
		update_post_meta( $this->ids['pickles'], GroupMeta::EQUIVALENTS, array( 'de' => $this->ids['post_de_2'] ) );
		$this->visit( get_permalink( $this->ids['pickles'] ) );

		$targets = Targets::current( new Options() );
		$german  = $targets[1];

		$this->assertSame( Target::EQUIVALENT, $german->kind );
		$this->assertSame( get_permalink( $this->ids['post_de_2'] ), $german->url );
	}

	public function test_dropdown_uses_details_and_loads_its_script(): void {
		$this->visit( home_url( '/de/tomaten-1/' ) );

		$html = Switcher::render( new Options( layout: 'dropdown' ) );

		$this->assertStringStartsWith( '<details class="sitechorus-switcher sitechorus-switcher--dropdown"><summary class="sitechorus-switcher__toggle" aria-label="Language: German. Change language" lang="de">German</summary><ul class="sitechorus-switcher__list">', $html );
		$this->assertStringEndsWith( '</ul></details>', $html );
		$this->assertStringContainsString( 'current-lang', $html );
		$this->assertTrue( wp_style_is( Assets::STYLE ) );
		$this->assertTrue( wp_script_is( Assets::DROPDOWN ) );
	}

	public function test_links_layout_lists_other_languages_only_and_needs_no_script(): void {
		$this->visit( home_url( '/de/tomaten-1/' ) );

		$html = Switcher::render( new Options( layout: 'links' ) );

		$this->assertStringStartsWith( '<nav class="sitechorus-switcher sitechorus-switcher--links"', $html );
		$this->assertStringNotContainsString( 'current-lang', $html );
		$this->assertStringContainsString( 'lang-item-en', $html );
		$this->assertTrue( wp_style_is( Assets::STYLE ) );
		$this->assertFalse( wp_script_is( Assets::DROPDOWN ) );
	}

	public function test_hiding_the_current_language(): void {
		$this->visit( home_url( '/de/tomaten-1/' ) );

		$this->assertStringNotContainsString( 'current-lang', Switcher::render( new Options( current: 'hide' ) ) );
	}

	public function test_names_and_flags(): void {
		$this->visit( home_url( '/de/tomaten-1/' ) );

		$codes = Switcher::render( new Options( names: 'code' ) );
		$this->assertStringContainsString( 'lang="en">EN</a>', $codes );
		$this->assertStringContainsString( 'aria-current="true">DE</span>', $codes );

		$translated = Switcher::render( new Options( names: 'translated' ) );
		$this->assertStringContainsString( 'hreflang="en" lang="de">English</a>', $translated, 'Names in the page\'s language carry the page\'s language.' );

		$flags = Switcher::render( new Options( flags: 'on' ) );
		$this->assertMatchesRegularExpression( '#hreflang="en" lang="en"><img class="sitechorus-switcher__flag" src="[^"]+/assets/flags/gb\.svg" alt="" width="16" height="12" decoding="async">English</a>#', $flags );

		add_filter( 'sitechorus_flag_url', static fn ( string $url, $edition ): string => 'https://cdn.example.test/' . $edition->id . '.png', 10, 2 );
		$this->assertStringContainsString( 'src="https://cdn.example.test/en.png"', Switcher::render( new Options( flags: 'on' ) ) );
	}

	public function test_right_to_left_items_carry_their_direction(): void {
		$this->add_edition(
			'ar',
			'Arabic',
			true,
			array(
				'locale'      => 'ar',
				'direction'   => 'rtl',
				'native_name' => 'العربية',
			)
		);
		$arabic = home_url( '/ar/' );
		$this->visit( home_url( '/de/tomaten-1/' ) );

		$html = Switcher::render( new Options() );

		$this->assertStringContainsString( '<a class="sitechorus-switcher__link" href="' . $arabic . '" hreflang="ar" lang="ar" dir="rtl">العربية<span class="screen-reader-text" lang="en"> (home page)</span></a>', $html );
		$this->assertStringNotContainsString( 'lang="de" dir=', $html );
		$this->assertMatchesRegularExpression( '#hreflang="ar" lang="ar" dir="rtl"><img class="sitechorus-switcher__flag" src="[^"]+/assets/flags/arab\.svg"#', Switcher::render( new Options( flags: 'on' ) ), 'The languages table\'s default flag, also with a longer code.' );
	}

	public function test_block_shortcode_and_template_function_render_the_same_switcher(): void {
		$this->visit( home_url( '/de/tomaten-1/' ) );

		$function  = sitechorus_switcher( array( 'layout' => 'links' ) );
		$shortcode = do_shortcode( '[sitechorus_switcher layout="links"]' );
		$block     = do_blocks( '<!-- wp:sitechorus/switcher {"layout":"links"} /-->' );

		$this->assertNotSame( '', $function );
		$this->assertSame( $function, $shortcode );
		$this->assertSame( str_replace( 'class="sitechorus-switcher sitechorus-switcher--links"', 'class="sitechorus-switcher sitechorus-switcher--links wp-block-sitechorus-switcher"', $function ), trim( $block ) );
	}

	public function test_a_site_with_one_language_renders_nothing_and_loads_nothing(): void {
		$this->visit( home_url( '/tomatoes-1/' ) );
		( new \SiteChorus\Editions\EditionService() )->hide( \SiteChorus\Security\Actor::system(), 'de' );
		\SiteChorus\Routing\CurrentRequest::forget();
		$this->visit( home_url( '/tomatoes-1/' ) );

		$this->assertSame( '', Switcher::render( new Options() ) );
		$this->assertFalse( wp_style_is( Assets::STYLE ) );
	}

	public function test_unknown_option_values_read_as_the_defaults(): void {
		$options = Options::from_array(
			array(
				'layout'  => 'Dropdown',
				'names'   => 'everything',
				'flags'   => true,
				'current' => 'hide',
				'missing' => 7,
			)
		);

		$this->assertSame(
			array(
				'layout'  => 'dropdown',
				'names'   => 'native',
				'flags'   => 'on',
				'current' => 'hide',
				'missing' => 'home',
			),
			$options->to_array()
		);
	}
}
