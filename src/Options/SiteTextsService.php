<?php
/**
 * Reading and changing site texts per edition.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Options;

use SiteChorus\Editions\Edition;
use SiteChorus\Editions\EditionRegistry;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Policy;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Support\ServiceError;

/**
 * Site texts (the site title, the tagline and every other registered text)
 * in every edition, as the API and WP-CLI show and change them. The main
 * edition's texts are the real options, changed under Settings → General
 * or in the plugin that owns them.
 *
 * Texts are plain text. The site title and tagline are cleaned as WordPress
 * cleans them (`sanitize_option()`); other texts with `sanitize_text_field()`.
 *
 * @phpstan-type TextView array{key:string,label:string,main:string|null,editions:array<string,string|null>}
 */
final class SiteTextsService {

	public const ACTION = 'update_site_texts';

	/**
	 * Edition registry.
	 *
	 * @var EditionRegistry
	 */
	private EditionRegistry $registry;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Activity log.
	 *
	 * @var ActivityLog
	 */
	private ActivityLog $activity;

	/**
	 * Create the service.
	 *
	 * @param EditionRegistry|null $registry Edition registry.
	 * @param Policy|null          $policy   Permission policy.
	 * @param ActivityLog|null     $activity Activity log.
	 */
	public function __construct( ?EditionRegistry $registry = null, ?Policy $policy = null, ?ActivityLog $activity = null ) {
		$this->registry = $registry ?? new EditionRegistry();
		$this->policy   = $policy ?? new Policy();
		$this->activity = $activity ?? new ActivityLog();
	}

	/**
	 * Every site text in the main edition and the others the actor may see.
	 *
	 * @param Actor $actor Actor.
	 * @return array{main_edition:string,texts:list<array<string,mixed>>}
	 */
	public function get( Actor $actor ): array {
		$this->policy->require_read_settings( $actor );

		return array(
			'main_edition' => $this->registry->document()->main()->id,
			'texts'        => $this->view( $actor, SiteTexts::stored() ),
		);
	}

	/**
	 * Change an edition's site texts. A text sets it, null or an empty text
	 * removes it (the main one shows instead), and keys not named stay.
	 *
	 * @param Actor               $actor   Actor.
	 * @param string              $edition Edition ID.
	 * @param array<string,mixed> $body    Request body with `texts`.
	 * @param bool                $dry_run Only report.
	 * @return array<string,mixed> `{ action, dry_run, changed, texts }`, with `summary` for a dry run.
	 * @throws ServiceError When the edition does not exist or is the main one, a text is not valid, or the texts get too large.
	 */
	public function update( Actor $actor, string $edition, array $body, bool $dry_run = false ): array {
		$this->policy->require_change_site_texts( $actor );

		$target = $this->edition( $actor, $edition );

		if ( $this->registry->document()->is_main( $target->id ) ) {
			$refusal = ServiceError::refused(
				'sitechorus_main_edition_site_texts',
				/* translators: %s: Language name, such as "English". */
				sprintf( __( 'The %s site title and tagline are the site\'s own. Change them under Settings → General.', 'sitechorus' ), $target->name ),
				array(
					'edition'   => $target->id,
					'edit_url'  => admin_url( 'options-general.php' ),
					'next_step' => array( 'text' => __( 'Change the main language\'s site title and tagline under Settings → General.', 'sitechorus' ) ),
				)
			);
			throw $refusal;
		}

		$changes = $this->clean( $body );
		$before  = SiteTexts::stored();
		$after   = $before->only( $this->registry->document()->ids() )->with( $target->id, $changes );
		$keys    = $after->changed_keys( $before, $target->id );

		if ( strlen( $after->to_option() ) > SiteTexts::MAX_BYTES ) {
			$refusal = ServiceError::refused(
				'sitechorus_site_texts_too_large',
				/* translators: %d: Maximum size in kilobytes. */
				sprintf( __( 'The site texts of all languages together would be larger than %d KB. Shorten or remove some of them.', 'sitechorus' ), (int) ( SiteTexts::MAX_BYTES / 1024 ) ),
				array( 'max_bytes' => SiteTexts::MAX_BYTES )
			);
			throw $refusal;
		}

		if ( ! $dry_run && array() !== $keys ) {
			$this->store( $after );

			$this->activity->record(
				$actor,
				'site_texts_updated',
				/* translators: 1: Changed texts, such as "Site title and Tagline", 2: Language name. */
				sprintf( __( 'Changed the %1$s in %2$s.', 'sitechorus' ), wp_sprintf_l( '%l', $this->labels( $keys ) ), $target->name ),
				null,
				$target->id,
				'',
				array( 'keys' => $keys )
			);
		}

		$report = array(
			'action'  => self::ACTION,
			'dry_run' => $dry_run,
			'changed' => array() !== $keys,
			'texts'   => $this->view( $actor, $after ),
		);

		if ( $dry_run ) {
			$report['summary'] = array() === $keys
				? array( __( 'Nothing would change.', 'sitechorus' ) )
				: array(
					/* translators: 1: Changed texts, such as "Site title and Tagline", 2: Language name. */
					sprintf( __( 'Change the %1$s in %2$s.', 'sitechorus' ), wp_sprintf_l( '%l', $this->labels( $keys ) ), $target->name ),
				);
		}

		return $report;
	}

	/**
	 * The texts as the API lists them.
	 *
	 * @param Actor     $actor Actor.
	 * @param SiteTexts $texts Texts of the other editions.
	 * @return list<array<string,mixed>>
	 * @phpstan-return list<TextView>
	 */
	private function view( Actor $actor, SiteTexts $texts ): array {
		$document = $this->registry->document();
		$hidden   = $this->policy->can_see_hidden_editions( $actor );
		$view     = array();

		foreach ( TranslatableOptions::all() as $entry ) {
			$editions = array();

			foreach ( $document->all() as $edition ) {
				if ( $document->is_main( $edition->id ) || ( ! $edition->is_live() && ! $hidden ) ) {
					continue;
				}

				$editions[ $edition->id ] = $texts->text( $edition->id, $entry['key'] );
			}

			$view[] = array(
				'key'      => $entry['key'],
				'label'    => $entry['label'],
				'main'     => TranslatableOptions::text_at( SiteTextFilters::stored( $entry['option'] ), $entry['path'] ),
				'editions' => $editions,
			);
		}

		return $view;
	}

	/**
	 * Check and clean the texts of a request. Every problem is listed.
	 *
	 * @param array<string,mixed> $body Request body.
	 * @return array<string,string|null> Key => cleaned text; null removes.
	 * @throws ServiceError Listing every problem in `details.errors`.
	 */
	private function clean( array $body ): array {
		$texts   = $body['texts'] ?? null;
		$errors  = array();
		$changes = array();

		if ( ! is_array( $texts ) || ( array() !== $texts && array_is_list( $texts ) ) ) {
			$shape = __( 'Send the texts inside "texts", as an object of keys and texts, such as {"texts": {"blogname": "Birkengarten"}}. Nothing was saved.', 'sitechorus' );

			// A body without "texts" says so in its message, so the refusal reads without the details.
			$refusal = ServiceError::invalid(
				'sitechorus_invalid_setting',
				$shape,
				array(
					'errors'   => array(
						array(
							'code'    => 'sitechorus_invalid_setting',
							'field'   => 'texts',
							'message' => $shape,
						),
					),
					'expected' => array( 'texts' => array( 'blogname' => 'Birkengarten' ) ),
				)
			);
			throw $refusal;
		}

		foreach ( $texts as $key => $text ) {
			$key   = (string) $key;
			$entry = TranslatableOptions::find( $key );

			if ( null === $entry ) {
				$errors[] = array(
					'code'    => 'sitechorus_unknown_field',
					'field'   => 'texts.' . $key,
					/* translators: %s: Key the request sent. */
					'message' => sprintf( __( 'There is no site text called "%s". Read the site texts to see their keys.', 'sitechorus' ), $key ),
				);
				continue;
			}

			if ( null === $text ) {
				$changes[ $key ] = null;
				continue;
			}

			if ( ! is_string( $text ) ) {
				$errors[] = array(
					'code'    => 'sitechorus_invalid_setting',
					'field'   => 'texts.' . $key,
					/* translators: %s: Site text label, such as "Tagline". */
					'message' => sprintf( __( 'The %s must be a text. Send it without a value to use the main language\'s again.', 'sitechorus' ), $entry['label'] ),
				);
				continue;
			}

			if ( mb_strlen( $text ) > SiteTexts::MAX_LENGTH ) {
				$errors[] = array(
					'code'    => 'sitechorus_text_too_long',
					'field'   => 'texts.' . $key,
					/* translators: 1: Site text label, such as "Tagline", 2: Maximum number of characters. */
					'message' => sprintf( __( 'The %1$s is longer than %2$d characters.', 'sitechorus' ), $entry['label'], SiteTexts::MAX_LENGTH ),
				);
				continue;
			}

			$clean           = array() === $entry['path'] && in_array( $entry['option'], array( 'blogname', 'blogdescription' ), true )
				? (string) sanitize_option( $entry['option'], $text )
				: sanitize_text_field( $text );
			$changes[ $key ] = '' === trim( $clean ) ? null : $clean;
		}//end foreach

		if ( array() !== $errors ) {
			$refusal = ServiceError::invalid( 'sitechorus_invalid_setting', __( 'Some site texts are not valid, so nothing was saved.', 'sitechorus' ), array( 'errors' => $errors ) );
			throw $refusal;
		}

		return $changes;
	}

	/**
	 * Store the texts, or remove the option when none are left.
	 *
	 * @param SiteTexts $texts Texts.
	 */
	private function store( SiteTexts $texts ): void {
		if ( $texts->is_empty() ) {
			delete_option( SiteTexts::OPTION );
			return;
		}

		update_option( SiteTexts::OPTION, $texts->to_option(), true );
	}

	/**
	 * Labels of site texts, by key.
	 *
	 * @param string[] $keys Keys.
	 * @phpstan-param list<string> $keys
	 * @return list<string>
	 */
	private function labels( array $keys ): array {
		return array_map( static fn ( string $key ): string => TranslatableOptions::find( $key )['label'] ?? $key, $keys );
	}

	/**
	 * An edition the actor may see.
	 *
	 * @param Actor  $actor Actor.
	 * @param string $id    Edition ID.
	 * @return Edition
	 * @throws ServiceError When there is no such edition, or it is hidden from the actor.
	 */
	private function edition( Actor $actor, string $id ): Edition {
		$document = $this->registry->document();
		$edition  = $document->find( $id );

		if ( null === $edition || ( ! $edition->is_live() && ! $document->is_main( $id ) && ! $this->policy->can_see_hidden_editions( $actor ) ) ) {
			$refusal = ServiceError::not_found(
				'sitechorus_edition_not_found',
				/* translators: %s: Language ID the request named. */
				sprintf( __( 'There is no language with the ID "%s".', 'sitechorus' ), $id ),
				array( 'edition' => $id )
			);
			throw $refusal;
		}

		return $edition;
	}
}
