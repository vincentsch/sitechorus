<?php
/**
 * Base class for tests of the DeepL source.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use SiteChorus\Sources\DeepL\Account;

/**
 * The posts and German edition of `JobsTestCase` with the fake DeepL
 * answering on DeepL's two hosts. No key is saved until a test saves one
 * with `save_key()`.
 */
abstract class DeepLTestCase extends JobsTestCase {

	protected FakeDeepL $deepl;

	public function set_up(): void {
		parent::set_up();

		delete_option( Account::OPTION );

		$this->deepl = new FakeDeepL();
		$this->deepl->install();
		HttpRecorder::reset();
	}

	public function tear_down(): void {
		$this->deepl->uninstall();
		delete_option( Account::OPTION );

		parent::tear_down();
	}

	/**
	 * Save a key over the API, then forget the calls its check made. The
	 * key counts as saved more than a minute ago, so the next estimate asks
	 * DeepL for the plan's use rather than reusing the answer of the check.
	 *
	 * @param string $key Key.
	 * @return array<string,mixed> DeepL as the answer shows it.
	 */
	protected function save_key( string $key = FakeDeepL::FREE_KEY ): array {
		$response = $this->api( 'PATCH', '/sources/deepl', array(), array( 'api_key' => $key ) );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		$this->deepl->requests = array();
		HttpRecorder::reset();
		$this->let_a_minute_pass();

		return $this->data( $response )['source'];
	}

	/**
	 * Let a minute pass for the plan's use (`FakeDeepL::let_a_minute_pass()`).
	 */
	protected function let_a_minute_pass(): void {
		FakeDeepL::let_a_minute_pass();
	}

	/**
	 * The body of a run with DeepL.
	 *
	 * @param list<int>           $ids      Posts.
	 * @param list<string>        $editions Editions.
	 * @param array<string,mixed> $more     More fields.
	 * @return array<string,mixed>
	 */
	protected static function deepl_body( array $ids, array $editions = array( 'de' ), array $more = array() ): array {
		return array(
			'selection' => array( 'ids' => $ids ),
			'editions'  => $editions,
			'source'    => 'deepl',
		) + $more;
	}

	/**
	 * Start a run with DeepL with a confirmed estimate.
	 *
	 * @param list<int>           $ids      Posts.
	 * @param list<string>        $editions Editions.
	 * @param array<string,mixed> $more     More fields.
	 * @return string Run ID.
	 */
	protected function start_deepl( array $ids, array $editions = array( 'de' ), array $more = array() ): string {
		return (string) $this->start_confirmed( self::deepl_body( $ids, $editions, $more ) )['job']['id'];
	}

	/**
	 * The translation requests the fake received.
	 *
	 * @return list<array<string,mixed>>
	 */
	protected function translations(): array {
		return $this->deepl->requests_to( '#^/v2/translate$#' );
	}

	/**
	 * Everything DeepL was asked, as `METHOD /path`.
	 *
	 * @return list<string>
	 */
	protected function calls(): array {
		return array_map( static fn ( array $request ): string => $request['method'] . ' ' . $request['path'], $this->deepl->requests );
	}
}
