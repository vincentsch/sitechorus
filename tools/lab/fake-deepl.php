<?php
/**
 * Plugin Name: SiteChorus lab: a fake DeepL
 * Description: Lab sites only. Points SiteChorus at a fake DeepL inside the lab (`SITECHORUS_DEEPL_URL` = this site's `/fake-deepl`) and answers its calls in the WordPress process with the tests' `FakeDeepL` (state in the lab option `sitechorus_lab_fake_deepl`), so a DeepL key can be added, tested and used for runs without a DeepL account. Installed by `tools/lab.sh --fake-deepl`, with SiteChorus linked from the repository.
 *
 * Test keys (paste one into Settings → Translation sources → DeepL):
 *
 * - `a1b2c3d4-e5f6-4a7b-8c9d-0e1f2a3b3f9a:fx`, a DeepL API Free key whose
 *   plan used 20,000 of 500,000 characters ("480,000 characters left");
 * - `b2c3d4e5-f6a7-4b8c-9d0e-1f2a3b4c7c2e`, a paid key whose plan has no
 *   character limit.
 *
 * Any other key is refused, as DeepL refuses an unknown key (403).
 *
 * The option `sitechorus_lab_fake_deepl_mode` switches the fake for a
 * review round:
 *
 * - `small`: the Free key's plan has 12,000 characters left, so an estimate
 *   over that shows the amber warning;
 * - `used-up`: the Free key's plan has no characters left, so runs fail
 *   with "Your DeepL plan has no characters left.";
 * - `rate-limited`: every translation is answered with 429 while the mode
 *   is set, so items wait, retry and fail with "DeepL asked to slow down";
 * - `unavailable`: every translation is answered with 503 while the mode is
 *   set, so a run pauses after an item's third attempt;
 * - `broken`: every translation is answered with 500 while the mode is set,
 *   so a run pauses after its first attempt.
 *
 * `small` and `used-up` change the plan once and the option is removed;
 * the others stay until the option is deleted. For example
 * `wp option update sitechorus_lab_fake_deepl_mode small`. Deleting the
 * option `sitechorus_lab_fake_deepl` starts the fake afresh.
 *
 * @package SiteChorus\Tools
 */

$sitechorus_fake_deepl_file = WP_PLUGIN_DIR . '/sitechorus/tests/Support/FakeDeepL.php';

if ( is_readable( $sitechorus_fake_deepl_file ) ) {
	require_once $sitechorus_fake_deepl_file;

	if ( ! defined( 'SITECHORUS_DEEPL_URL' ) ) {
		define( 'SITECHORUS_DEEPL_URL', untrailingslashit( home_url( '/fake-deepl' ) ) );
	}

	// Whatever address SiteChorus ends up with, a lab never calls DeepL itself.
	add_filter(
		'pre_http_request',
		static function ( $answer, $args, $url ) {
			return false === $answer && in_array( strtolower( (string) wp_parse_url( (string) $url, PHP_URL_HOST ) ), array( 'api.deepl.com', 'api-free.deepl.com' ), true )
				? new WP_Error( 'sitechorus_lab_offline', 'This lab does not call DeepL. Its fake answers only at the address SiteChorus uses for it.' )
				: $answer;
		},
		PHP_INT_MAX,
		3
	);

	/**
	 * The lab's fake DeepL of this request.
	 *
	 * @return \SiteChorus\Tests\Support\FakeDeepL
	 */
	function sitechorus_lab_fake_deepl(): \SiteChorus\Tests\Support\FakeDeepL {
		static $fake = null;

		if ( null === $fake ) {
			$fake = new \SiteChorus\Tests\Support\FakeDeepL( (string) SITECHORUS_DEEPL_URL, true );
			$key  = \SiteChorus\Tests\Support\FakeDeepL::FREE_KEY;

			switch ( get_option( 'sitechorus_lab_fake_deepl_mode', '' ) ) {
				case 'small':
					$fake->set_usage( $key, 488000, 500000 );
					delete_option( 'sitechorus_lab_fake_deepl_mode' );
					break;

				case 'used-up':
					$fake->set_usage( $key, 500000, 500000 );
					delete_option( 'sitechorus_lab_fake_deepl_mode' );
					break;

				case 'rate-limited':
					$fake->fail( '#^/v2/translate$#', 429, PHP_INT_MAX );
					break;

				case 'unavailable':
					$fake->go_down( 503 );
					break;

				case 'broken':
					$fake->go_down( 500 );
					break;
			}//end switch

			$fake->install();
		}//end if

		return $fake;
	}

	sitechorus_lab_fake_deepl();
}//end if
