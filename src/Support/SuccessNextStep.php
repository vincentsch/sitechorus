<?php
/**
 * The next step of a successful answer.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Support;

/**
 * What to do next after a write or a read that succeeded but left
 * something the caller should know about, such as a new translation that
 * visitors cannot see yet. It has the fields of an error's next step
 * without `docs`, since there is no error code to explain: `text` (a fact,
 * then what to do) always, and `cli` (the `sitechorus` tool), `wp_cli`
 * (WP-CLI) and `api` (`{ method, path }`) only where they apply and are
 * complete. In `cli`, a value the person still has to write may appear as
 * a placeholder in angle brackets, such as `<text>`, and `text` says what
 * goes there. The text is written by the service that makes the answer, in
 * the language of the answer's other sentences.
 *
 * @phpstan-type Step array{text:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string}}
 */
final class SuccessNextStep {

	/**
	 * A next step.
	 *
	 * @param string      $text   A fact, then what to do.
	 * @param string|null $cli    A complete `sitechorus` command (a value the person still writes may be a placeholder in angle brackets), or null.
	 * @param string|null $wp_cli The same WP-CLI command, or null.
	 * @param string|null $method HTTP method of the route to call next, or null.
	 * @param string|null $path   That route, relative to the API root.
	 * @return Step
	 */
	public static function of( string $text, ?string $cli = null, ?string $wp_cli = null, ?string $method = null, ?string $path = null ): array {
		$step = array( 'text' => $text );

		if ( null !== $cli && '' !== $cli ) {
			$step['cli'] = $cli;
		}

		if ( null !== $wp_cli && '' !== $wp_cli ) {
			$step['wp_cli'] = $wp_cli;
		}

		if ( null !== $method && null !== $path && '' !== $path ) {
			$step['api'] = array(
				'method' => $method,
				'path'   => $path,
			);
		}

		return $step;
	}
}
