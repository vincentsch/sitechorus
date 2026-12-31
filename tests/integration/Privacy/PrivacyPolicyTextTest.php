<?php
/**
 * SiteChorus's suggestion in WordPress's privacy policy guide: added on
 * `admin_init`, in WordPress's format, about the people who work on the
 * site, visitors and the translation services, with the time this site
 * keeps activity and the same privacy links as the readme.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Integration\Privacy;

use DOMDocument;
use DOMXPath;
use SiteChorus\Privacy\PrivacyPolicyText;
use SiteChorus\Settings\SettingsStore;
use WP_Privacy_Policy_Content;
use WP_UnitTestCase;

final class PrivacyPolicyTextTest extends WP_UnitTestCase {

	/**
	 * SiteChorus's suggestion as the policy guide shows it, after a wp-admin page load.
	 *
	 * @return string
	 */
	private function suggestion(): string {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';

		// Headers cannot be sent from a test process; update checks are WordPress's own.
		remove_action( 'admin_init', 'wp_admin_headers' );
		remove_action( 'admin_init', 'send_frame_options_header' );
		remove_action( 'admin_init', '_maybe_update_core' );
		remove_action( 'admin_init', '_maybe_update_plugins' );
		remove_action( 'admin_init', '_maybe_update_themes' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		set_current_screen( 'dashboard' );
		do_action( 'admin_init' );

		$found = array_values( array_filter( WP_Privacy_Policy_Content::get_suggested_policy_text(), static fn ( array $section ): bool => 'SiteChorus' === $section['plugin_name'] ) );
		$this->assertCount( 1, $found, 'WordPress shows one SiteChorus suggestion.' );

		return (string) $found[0]['policy_text'];
	}

	public function test_the_suggestion_is_in_the_policy_guide_in_wordpress_format(): void {
		$text = $this->suggestion();

		$this->assertSame( PrivacyPolicyText::text(), $text );
		$this->assertStringStartsWith( '<div class="wp-suggested-text">', $text );

		$document = new DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8"?><body>' . $text . '</body>', LIBXML_NOERROR );
		$xpath = new DOMXPath( $document );

		$this->assertSame( array( 'People who work on this site', 'Visitors', 'Translation services' ), array_map( static fn ( $node ): string => $node->textContent, iterator_to_array( $xpath->query( '//h2' ) ) ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM's own property.
		$this->assertSame( 3, $xpath->query( '//strong[@class="privacy-policy-tutorial"][normalize-space()="Suggested text:"]' )->length, 'Each section marks where the text to copy starts.' );

		// What copying keeps: WordPress leaves out everything marked as guidance.
		foreach ( iterator_to_array( $xpath->query( '//*[contains(concat(" ", @class, " "), " privacy-policy-tutorial ")]' ) ) as $guidance ) {
			$guidance->parentNode->removeChild( $guidance ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM's own property.
		}

		$copied = (string) $document->textContent; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM's own property.
		$this->assertStringNotContainsString( 'Suggested text', $copied );
		$this->assertStringNotContainsString( 'Keep activity for', $copied, 'Where the time comes from is guidance, not policy.' );
		$this->assertStringContainsString( 'Activity is deleted after 1 year. The records of who erased someone\'s personal data and who changed someone\'s rights are kept until that person\'s own data is erased.', $copied );
	}

	public function test_the_suggestion_says_what_is_kept_how_long_and_what_leaves_the_site(): void {
		$text = html_entity_decode( wp_strip_all_tags( $this->suggestion() ), ENT_QUOTES );

		// People who work on the site.
		$this->assertStringContainsString( 'A record of what they did and when (the activity)', $text );
		$this->assertStringContainsString( 'the IP address and browser or tool of that use', $text );
		$this->assertStringContainsString( 'the IP address and browser or tool it registered from', $text );
		$this->assertStringContainsString( 'These registration details are erased when the personal data of anyone who still has a login with the tool is erased, and go with the tool\'s last login.', $text );
		$this->assertStringNotContainsString( 'anyone who used the tool', $text, 'The eraser finds a tool only through a login the person still has.' );
		$this->assertStringContainsString( 'The records of who erased someone\'s personal data and who changed someone\'s rights are kept until that person\'s own data is erased.', $text );
		$this->assertStringContainsString( 'for about a day', $text );
		$this->assertStringContainsString( 'Who started each translation run', $text );
		$this->assertStringContainsString( 'Who made each translation and who last changed it, by user account, in the records SiteChorus keeps to see what changed. When a person\'s data is erased, these records stay as a record of the site\'s content.', $text );
		$this->assertStringContainsString( 'What they chose last on SiteChorus\'s screens', $text );
		$this->assertStringContainsString( 'These records stay on this site.', $text );

		// Visitors.
		$this->assertStringContainsString( 'SiteChorus sets no cookies.', $text );
		$this->assertStringContainsString( 'This never leaves the browser.', $text );

		// Translation services, each only if the site uses it, and never anything about visitors.
		$this->assertStringContainsString( 'It contacts one only if this site sets it up', $text );
		$this->assertStringContainsString( 'It never sends anything about visitors.', $text );
		$this->assertStringContainsString( 'If this site translates with WordPress AI, the texts go to the AI provider set up in WordPress\'s AI settings', $text );
		$this->assertStringContainsString( 'If this site translates with DeepL, the texts go to DeepL.', $text );
		$this->assertStringContainsString( 'If this site translates with UnSpar, an optional paid translation service, the texts go to UnSpar.', $text );
	}

	public function test_the_suggestion_states_the_time_this_site_keeps_activity(): void {
		$store = new SettingsStore();
		$text  = static fn (): string => html_entity_decode( wp_strip_all_tags( PrivacyPolicyText::text() ), ENT_QUOTES );

		$this->assertStringContainsString( 'How long it keeps activity follows "Keep activity for" under SiteChorus → Settings → Data and privacy. If that changes, WordPress marks this text as updated.', $text() );
		$this->assertStringNotContainsString( 'unless someone changed it', $text() );

		$store->save( $store->get()->with_keep_activity( '2_years' ) );
		$this->assertStringContainsString( 'Activity is deleted after 2 years. The records of who erased someone\'s personal data and who changed someone\'s rights are kept until that person\'s own data is erased.', $text() );
		$this->assertStringNotContainsString( '1 year', $text() );

		$store->save( $store->get()->with_keep_activity( '90_days' ) );
		$this->assertStringContainsString( 'Activity is deleted after 90 days.', $text() );

		$store->save( $store->get()->with_keep_activity( 'forever' ) );
		$this->assertStringContainsString( 'with a connected tool. Activity is kept with no time limit.', $text() );
		$this->assertStringNotContainsString( 'Activity is deleted', $text() );
		$this->assertStringNotContainsString( 'are kept until that person\'s own data is erased', $text(), 'With no time limit there are no records kept beyond it.' );
	}

	public function test_the_privacy_links_are_those_of_the_readme(): void {
		$readme = (string) file_get_contents( dirname( __DIR__, 3 ) . '/readme.txt' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads the plugin's own readme.
		$text   = $this->suggestion();

		$this->assertSame( 1, preg_match( '/DeepL\'s privacy policy: (\S+?)\.?(\s|$)/', $readme, $deepl ) );
		$this->assertSame( 1, preg_match( '/UnSpar\'s privacy policy: (\S+?)\.?(\s|$)/', $readme, $unspar ) );
		$this->assertSame( array( PrivacyPolicyText::DEEPL_PRIVACY, PrivacyPolicyText::UNSPAR_PRIVACY ), array( $deepl[1], $unspar[1] ) );

		foreach ( array( PrivacyPolicyText::DEEPL_PRIVACY, PrivacyPolicyText::UNSPAR_PRIVACY ) as $link ) {
			$this->assertStringContainsString( '<a href="' . $link . '">' . $link . '</a>', $text );
		}
	}
}
