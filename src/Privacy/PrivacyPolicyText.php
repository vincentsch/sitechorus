<?php
/**
 * SiteChorus's suggestion for the site's privacy policy.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Privacy;

use SiteChorus\Settings\SettingsStore;

/**
 * The text SiteChorus suggests in WordPress's privacy policy guide
 * (Settings → Privacy → Policy guide), in WordPress's format: the text the
 * owner may copy, with short guidance marked `privacy-policy-tutorial`
 * that copying leaves out. Its sentences hold whether or not a
 * translation service is set up ("If this site translates with DeepL,
 * …"). Only the time activity is kept follows the site's "Keep activity
 * for", so the policy states the site's own time and WordPress marks the
 * suggestion as updated when that setting changes
 * (`WP_Privacy_Policy_Content::text_change_check()`). The links are the
 * privacy policies `readme.txt` names under "External services".
 */
final class PrivacyPolicyText {

	/**
	 * DeepL's privacy policy.
	 */
	public const DEEPL_PRIVACY = 'https://www.deepl.com/privacy';

	/**
	 * UnSpar's privacy policy.
	 */
	public const UNSPAR_PRIVACY = 'https://app.unspar.com/privacy';

	/**
	 * Add the suggestion to the policy guide. Runs on `admin_init`, as
	 * WordPress asks.
	 */
	public static function add(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content( 'SiteChorus', self::text() );
		}
	}

	/**
	 * The suggestion as HTML.
	 *
	 * @return string
	 */
	public static function text(): string {
		$suggested = '<strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'sitechorus' ) . ' </strong>';

		$parts = array(
			'<div class="wp-suggested-text">',
			'<p class="privacy-policy-tutorial">' . esc_html__( 'SiteChorus keeps the records below on this site, about the people who translate and manage it. How long it keeps activity follows "Keep activity for" under SiteChorus → Settings → Data and privacy. If that changes, WordPress marks this text as updated.', 'sitechorus' ) . '</p>',
			'<h2>' . esc_html__( 'People who work on this site', 'sitechorus' ) . '</h2>',
			'<p>' . $suggested . esc_html__( 'This site uses SiteChorus for its languages. When people who work on the site use it, SiteChorus keeps:', 'sitechorus' ) . '</p>',
			'<ul>',
			'<li>' . esc_html__( 'A record of what they did and when (the activity), with their user account and how they did it: in the dashboard, with WP-CLI or with a connected tool.', 'sitechorus' ) . ' ' . esc_html( self::activity_kept() ) . '</li>',
			'<li>' . esc_html__( 'The tools they connect and their personal access tokens: the name of each, the device it runs on, when it was last used, and the IP address and browser or tool of that use. For a tool that registered itself with the site, also the IP address and browser or tool it registered from. These registration details are erased when the personal data of anyone who still has a login with the tool is erased, and go with the tool\'s last login. A tool\'s login is kept until it ends, after 90 days at the latest; a personal access token until it expires or is deleted; a tool\'s registration until someone removes it.', 'sitechorus' ) . '</li>',
			'<li>' . esc_html__( 'Logins of tools a person approved or declined, with the IP address and browser or tool that asked, for about a day.', 'sitechorus' ) . '</li>',
			'<li>' . esc_html__( 'Who started each translation run, and who turned on automatic updates or the automatic translation of new pages and posts.', 'sitechorus' ) . '</li>',
			'<li>' . esc_html__( 'Who made each translation and who last changed it, by user account, in the records SiteChorus keeps to see what changed. When a person\'s data is erased, these records stay as a record of the site\'s content.', 'sitechorus' ) . '</li>',
			'<li>' . esc_html__( 'What they chose last on SiteChorus\'s screens, such as the source of their last translation run.', 'sitechorus' ) . '</li>',
			'</ul>',
			'<p>' . esc_html__( 'These records stay on this site.', 'sitechorus' ) . '</p>',
			'<h2>' . esc_html__( 'Visitors', 'sitechorus' ) . '</h2>',
			'<p>' . $suggested . esc_html__( 'SiteChorus sets no cookies. When this site suggests a page in a visitor\'s language and the visitor closes the suggestion, their browser remembers that for 90 days in its own storage, so the suggestion stays away. This never leaves the browser.', 'sitechorus' ) . '</p>',
			'<h2>' . esc_html__( 'Translation services', 'sitechorus' ) . '</h2>',
			'<p>' . $suggested . esc_html__( 'SiteChorus can translate with outside services. It contacts one only if this site sets it up. It sends the texts of the pages, images and theme and plugin texts being translated, with the site\'s glossary and translation notes, and only when someone starts a translation run or when an automatic rule a person turned on runs: automatic updates of translations, or the automatic translation of new pages and posts. UnSpar gets the texts already when someone asks for its estimate. It never sends anything about visitors.', 'sitechorus' ) . '</p>',
			'<ul>',
			'<li>' . esc_html__( 'If this site translates with WordPress AI, the texts go to the AI provider set up in WordPress\'s AI settings, under that provider\'s privacy policy.', 'sitechorus' ) . '</li>',
			/* translators: %s: Link to DeepL's privacy policy. */
			'<li>' . sprintf( esc_html__( 'If this site translates with DeepL, the texts go to DeepL. DeepL\'s privacy policy: %s', 'sitechorus' ), self::link( self::DEEPL_PRIVACY ) ) . '</li>',
			/* translators: %s: Link to UnSpar's privacy policy. */
			'<li>' . sprintf( esc_html__( 'If this site translates with UnSpar, an optional paid translation service, the texts go to UnSpar. Connecting UnSpar also sends the site\'s address and name, its languages and the language of the person who connects it. UnSpar\'s privacy policy: %s', 'sitechorus' ), self::link( self::UNSPAR_PRIVACY ) ) . '</li>',
			'</ul>',
			'</div>',
		);

		return implode( "\n", $parts );
	}

	/**
	 * How long activity is kept, as "Keep activity for" says: the time and
	 * the records kept beyond it, or no time limit.
	 *
	 * @return string
	 */
	private static function activity_kept(): string {
		$kept = __( 'The records of who erased someone\'s personal data and who changed someone\'s rights are kept until that person\'s own data is erased.', 'sitechorus' );

		return match ( ( new SettingsStore() )->get()->keep_activity ) {
			'90_days' => __( 'Activity is deleted after 90 days.', 'sitechorus' ) . ' ' . $kept,
			'2_years' => __( 'Activity is deleted after 2 years.', 'sitechorus' ) . ' ' . $kept,
			'forever' => __( 'Activity is kept with no time limit.', 'sitechorus' ),
			default   => __( 'Activity is deleted after 1 year.', 'sitechorus' ) . ' ' . $kept,
		};
	}

	/**
	 * A link that shows its own address.
	 *
	 * @param string $url Address.
	 * @return string
	 */
	private static function link( string $url ): string {
		return '<a href="' . esc_url( $url ) . '">' . esc_html( $url ) . '</a>';
	}
}
