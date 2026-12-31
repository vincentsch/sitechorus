<?php
/**
 * The next step of an error.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Api;

use SiteChorus\Content\InheritedStatus;
use SiteChorus\Security\ErrorForReader;
use SiteChorus\Sources\SourceFailure;
use SiteChorus\Sync\SourceMarkup;

/**
 * Fills an error's next-step template from the catalogue with the values of
 * the request: `text` and `docs` always, and `cli` (the `sitechorus` tool),
 * `wp_cli` (WP-CLI) and `api` where they apply.
 * A command or route whose placeholders cannot all be filled is left out
 * rather than guessed. Works without WordPress, so the OpenAPI examples are
 * built the same way.
 *
 * Failed run items get a step for people too (`for_item()`): a translated
 * sentence that fits the failure, and a `link` into wp-admin where a
 * person can act on it.
 *
 * @phpstan-import-type Step from ErrorCatalogue
 * @phpstan-type Link array{label:string,url:string}
 * @phpstan-type Filled array{text:string,cli?:string,wp_cli?:string,api?:array{method:string,path:string},docs:string,link?:Link}
 */
final class NextStep {

	/**
	 * Where each error code is explained.
	 */
	public const DOCS = 'https://www.sitechorus.com/docs/api/errors/#';

	/**
	 * Codes of failed run items whose step, when it has no link, only says
	 * to retry them. Next to a Retry button a screen leaves such a step out.
	 */
	public const RETRY_ONLY = array( 'sitechorus_source_failed', 'sitechorus_invalid_answer', 'sitechorus_parts_not_applied', 'sitechorus_run_interrupted' );

	/**
	 * The next step of an error code.
	 *
	 * @param string                    $code    Error code.
	 * @param array<string,scalar|null> $context Values for the placeholders, such as `id`, `kind`, `edition`, `key`, `source`, `site`.
	 * @param string|null               $text    A sentence the service gave for this case, used instead of the template's text.
	 * @return Filled
	 */
	public static function for_code( string $code, array $context, ?string $text = null ): array {
		$template = ErrorCatalogue::all()[ $code ]['next_step'] ?? array( 'text' => 'Check the message and details, then try again.' );
		$filled   = self::fill( $template['text'], $context );

		$step = array(
			'text' => null !== $text && '' !== $text ? $text : ( $filled ?? ( $template['fallback'] ?? $template['text'] ) ),
		);

		$cli = isset( $template['cli'] ) ? self::fill( $template['cli'], $context ) : null;
		if ( null !== $cli ) {
			$step['cli'] = $cli;
		}

		$wp_cli = isset( $template['wp_cli'] ) ? self::fill( $template['wp_cli'], $context ) : null;
		if ( null !== $wp_cli ) {
			$step['wp_cli'] = $wp_cli;
		}

		$path = isset( $template['api'] ) ? self::fill( $template['api']['path'], $context, true ) : null;
		if ( null !== $path && isset( $template['api'] ) ) {
			$step['api'] = array(
				'method' => $template['api']['method'],
				'path'   => $path,
			);
		}

		$step['docs'] = self::DOCS . $code;

		return $step;
	}

	/**
	 * The next step of a failed run item: the catalogue's step with a
	 * sentence for this failure, and a `link` where a person can act on it.
	 * A source that refused the request (`details.reason` `refused`) links
	 * to its settings, and so does a used-up DeepL plan (`quota_exceeded`),
	 * whose use the source's card shows; an answer that could not be used links to side by
	 * side when the translation exists. An update skipped because the
	 * translation is more public than its original says what to do for its
	 * `details.reason`, and a translation skipped because it was made from
	 * another one links to What changed. An error about a post the reader
	 * may not read (`details.hidden`) names nothing. A provider's own text
	 * never appears.
	 *
	 * @param string                    $code    Error code of the item.
	 * @param array<string,mixed>       $details The error's details.
	 * @param array<string,scalar|null> $context Values for the placeholders, and for the links `source_name` (the run's source), `settings_url` (Translation sources), `compare_url` (side by side, when the translation exists) and `changes_url` (What changed, likewise).
	 * @return Filled
	 */
	public static function for_item( string $code, array $details, array $context ): array {
		if ( true === ( $details['hidden'] ?? null ) ) {
			return array(
				'text' => ErrorForReader::next_step(),
				'docs' => self::DOCS . $code,
			);
		}

		$name     = is_string( $context['source_name'] ?? null ) && '' !== $context['source_name'] ? $context['source_name'] : null;
		$settings = is_string( $context['settings_url'] ?? null ) && '' !== $context['settings_url'] ? $context['settings_url'] : null;
		$compare  = is_string( $context['compare_url'] ?? null ) && '' !== $context['compare_url'] ? $context['compare_url'] : null;
		$changes  = is_string( $context['changes_url'] ?? null ) && '' !== $context['changes_url'] ? $context['changes_url'] : null;
		$text     = null;
		$link     = null;

		switch ( $code ) {
			case 'sitechorus_rate_limited':
				$text = __( 'Wait a few minutes before you retry; the provider limits how many requests it takes.', 'sitechorus' );
				break;

			case 'sitechorus_source_failed':
				if ( SourceFailure::REASON_QUOTA_EXCEEDED === ( $details['reason'] ?? null ) ) {
					// The plan's use shows on the source's card, where the plan can be checked.
					$text = __( 'Retry the failed items when your plan has characters again, or change your plan in your DeepL account.', 'sitechorus' );

					if ( null !== $settings ) {
						$link = array(
							'label' => __( 'Open Translation sources', 'sitechorus' ),
							'url'   => $settings,
						);
					}
					break;
				}

				if ( SourceFailure::REASON_REFUSED !== ( $details['reason'] ?? null ) ) {
					$text = __( 'Retry the failed items.', 'sitechorus' );
					break;
				}

				$text  = __( 'Check the source under Translation sources before you retry.', 'sitechorus' );
				$label = __( 'Open Translation sources', 'sitechorus' );

				if ( null !== $name ) {
					/* translators: %s: Source name, such as "WordPress AI". */
					$text = sprintf( __( 'Check the settings of %s before you retry.', 'sitechorus' ), $name );
					/* translators: %s: Source name, such as "WordPress AI". */
					$label = sprintf( __( 'Open %s settings', 'sitechorus' ), $name );
				}

				if ( null !== $settings ) {
					$link = array(
						'label' => $label,
						'url'   => $settings,
					);
				}
				break;

			case 'sitechorus_invalid_answer':
			case 'sitechorus_parts_not_applied':
				if ( null !== $compare ) {
					$text = __( 'Retry the failed items, or translate the missing parts by hand side by side.', 'sitechorus' );
					$link = array(
						'label' => __( 'Open side by side', 'sitechorus' ),
						'url'   => $compare,
					);
					break;
				}

				$text = 'sitechorus_invalid_answer' === $code
					? __( 'Retry the failed items; parts already applied are not sent again.', 'sitechorus' )
					: __( 'Retry the failed items; kept texts are applied without translating them again.', 'sitechorus' );
				break;

			case 'sitechorus_run_interrupted':
				$text = __( 'Retry the failed items as a new run.', 'sitechorus' );
				break;

			case 'sitechorus_insufficient_credits':
				$purchase = is_string( $details['purchase_url'] ?? null ) && '' !== $details['purchase_url'] ? $details['purchase_url'] : null;
				$service  = is_string( $details['unspar_url'] ?? null ) && '' !== $details['unspar_url'] ? $details['unspar_url'] : null;
				$text     = __( 'Buy credits, then retry the failed items.', 'sitechorus' );

				if ( null !== $purchase || null !== $service ) {
					$link = array(
						'label' => null !== $purchase ? __( 'Buy credits', 'sitechorus' ) : __( 'Open UnSpar', 'sitechorus' ),
						'url'   => (string) ( $purchase ?? $service ),
					);
				}
				break;

			case 'sitechorus_source_connection_ended':
				$text = __( 'Connect again under Translation sources, then retry the failed items.', 'sitechorus' );

				if ( null !== $settings ) {
					$link = array(
						'label' => __( 'Connect again', 'sitechorus' ),
						'url'   => $settings,
					);
				}
				break;

			case 'sitechorus_unsupported_language':
				$text = __( 'Choose another source for this language.', 'sitechorus' );
				break;

			case 'sitechorus_tracks_other_source':
				// The item's note says in which language the page it was made from is.
				if ( null !== $changes ) {
					$link = array(
						'label' => __( 'Review this translation', 'sitechorus' ),
						'url'   => $changes,
					);
				}
				break;

			case InheritedStatus::NOT_PUBLIC:
				// Items store no next step, so it comes from the reason.
				$text = InheritedStatus::next_step( is_string( $details['reason'] ?? null ) ? $details['reason'] : '' );
				break;

			case 'sitechorus_part_too_long':
			case 'sitechorus_placeholder_mismatch':
			case 'sitechorus_text_too_long':
			case 'sitechorus_unsafe_text':
				if ( SourceMarkup::TOO_LONG === $code && SourceMarkup::ANSWER_SIZE !== ( $details['reason'] ?? null ) ) {
					// A text longer than its part allows comes back as long from a retry: a person shortens it, as the catalogue says.
					break;
				}

				$text = 'sitechorus_part_too_long' === $code
					? __( 'Split the part in the editor, or translate it by hand.', 'sitechorus' )
					: __( 'Retry the failed items to ask for that part again, or translate it by hand.', 'sitechorus' );

				if ( null !== $compare ) {
					$link = array(
						'label' => __( 'Edit by hand', 'sitechorus' ),
						'url'   => $compare,
					);
				}
				break;
		}//end switch

		$step = self::for_code( $code, $context, $text );

		if ( null !== $link ) {
			$step['link'] = $link;
		}

		return $step;
	}

	/**
	 * Whether a failed item's step only says to retry it, so a screen that
	 * offers Retry next to it leaves the sentence out.
	 *
	 * @param string              $code Error code of the item.
	 * @param array<string,mixed> $step The item's next step.
	 * @return bool
	 */
	public static function only_retries( string $code, array $step ): bool {
		return ! isset( $step['link'] ) && in_array( $code, self::RETRY_ONLY, true );
	}

	/**
	 * Per-part entries (applied, skipped or rejected parts) with the next
	 * step of their code, filled with the request's values and the part's key.
	 *
	 * @param array<mixed>              $entries Entries with `key` and `code`.
	 * @param array<string,scalar|null> $context Values of the request.
	 * @return list<array<string,mixed>>
	 */
	public static function for_entries( array $entries, array $context ): array {
		$out = array();

		foreach ( $entries as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$key                = $entry['key'] ?? null;
			$entry['next_step'] = self::for_code( is_string( $entry['code'] ?? null ) ? $entry['code'] : '', array( 'key' => is_scalar( $key ) ? $key : null ) + $context );
			$out[]              = $entry;
		}

		return $out;
	}

	/**
	 * A template with its placeholders filled, or null when one has no value.
	 *
	 * @param string                    $template Template.
	 * @param array<string,scalar|null> $context  Values.
	 * @param bool                      $url      Whether the values go into a URL.
	 * @return string|null
	 */
	private static function fill( string $template, array $context, bool $url = false ): ?string {
		$missing = false;
		$filled  = preg_replace_callback(
			'/\{([a-z_]+)\}/',
			static function ( array $found ) use ( $context, $url, &$missing ): string {
				$value = $context[ $found[1] ] ?? null;

				if ( null === $value || '' === $value || false === $value ) {
					$missing = true;
					return '';
				}

				$value = (string) $value;

				if ( $url ) {
					// Keys such as `blocks/3/p` stay readable in a path.
					return str_replace( '%2F', '/', rawurlencode( $value ) );
				}

				return 1 === preg_match( '/^[A-Za-z0-9_.:\/@,=-]+$/', $value ) ? $value : "'" . str_replace( "'", "'\\''", $value ) . "'";
			},
			$template
		);

		return $missing || null === $filled ? null : $filled;
	}
}
