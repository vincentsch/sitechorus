<?php
/**
 * The site as UnSpar knows it.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources\UnSpar;

use SiteChorus\Admin\SettingsScreen;
use SiteChorus\Editions\EditionRegistry;

/**
 * The body of `POST /connected-sites`: the site's address and name, the
 * plugin version, the languages (`editions[]` with `id`, `language`,
 * `name`, `main`) and, when it shares scheme, host and port with the site
 * address (as the contract requires), `admin_url`, the address of the
 * Translation sources tab. Its fingerprint is stored with the connection,
 * so the next contact with UnSpar registers the site again after a
 * language was added, renamed or removed; nothing is sent at the moment
 * the language changes.
 */
final class SiteRecord {

	/**
	 * Editions.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $editions;

	/**
	 * Create the record.
	 *
	 * @param EditionRegistry|null $editions Editions.
	 */
	public function __construct( ?EditionRegistry $editions = null ) {
		$this->editions = $editions ?? new EditionRegistry();
	}

	/**
	 * The registration body.
	 *
	 * @return array{url:string,name:string,plugin_version:string,editions:list<array{id:string,language:string,name:string,main:bool}>,admin_url?:string}
	 */
	public function payload(): array {
		$url  = untrailingslashit( home_url() );
		$name = trim( wp_strip_all_tags( (string) get_bloginfo( 'name' ) ) );
		$main = $this->editions->main()->id;
		$list = array();

		foreach ( $this->editions->all() as $edition ) {
			$list[] = array(
				'id'       => $edition->id,
				'language' => $edition->language,
				'name'     => mb_substr( $edition->name, 0, 120 ),
				'main'     => $edition->id === $main,
			);
		}

		$payload = array(
			'url'            => $url,
			'name'           => mb_substr( '' === $name ? (string) wp_parse_url( $url, PHP_URL_HOST ) : $name, 0, 255 ),
			'plugin_version' => defined( 'SITECHORUS_VERSION' ) ? (string) SITECHORUS_VERSION : '0',
			'editions'       => array_slice( $list, 0, 50 ),
		);

		$admin = self::admin_url();

		if ( Address::origin( $admin ) === Address::origin( $url ) ) {
			$payload['admin_url'] = $admin;
		}

		return $payload;
	}

	/**
	 * The address of the Translation sources tab.
	 *
	 * @return string
	 */
	public static function admin_url(): string {
		return SettingsScreen::url( array( 'tab' => 'sources' ) );
	}

	/**
	 * Fingerprint of a registration body.
	 *
	 * @param array<string,mixed> $payload Body.
	 * @return string
	 */
	public static function fingerprint( array $payload ): string {
		return hash( 'sha256', (string) wp_json_encode( $payload ) );
	}
}
