<?php
/**
 * Translation sources for people and tools.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Sources;

use SiteChorus\Admin\Labels;
use SiteChorus\Jobs\AutoUpdates;
use SiteChorus\Jobs\SpendingCaps;
use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;
use SiteChorus\Security\Policy;
use SiteChorus\Settings\Settings;
use SiteChorus\Settings\SettingsStore;
use SiteChorus\Storage\ActivityLog;
use SiteChorus\Sources\DeepL\Account;
use SiteChorus\Sources\UnSpar\Connection;
use SiteChorus\Sources\UnSpar\UnSparService;
use SiteChorus\Sources\UnSpar\UnSparSource;
use SiteChorus\Support\ServiceError;

/**
 * The service behind `GET /sources`, `PATCH /sources/{id}` and
 * `POST /sources/{id}/test`. Listing reports local facts and stored checks
 * only and never contacts a provider; a test is a real call that only runs
 * when a person asks for it, and stores its result.
 */
final class SourceService {

	/**
	 * Sources.
	 *
	 * @var Registry
	 */
	private Registry $registry;

	/**
	 * Spending caps.
	 *
	 * @var SpendingCaps
	 */
	private SpendingCaps $caps;

	/**
	 * Settings.
	 *
	 * @var SettingsStore
	 */
	private SettingsStore $settings;

	/**
	 * Permission policy.
	 *
	 * @var Policy
	 */
	private Policy $policy;

	/**
	 * Create the service.
	 *
	 * @param Registry|null      $registry Sources.
	 * @param SpendingCaps|null  $caps     Spending caps.
	 * @param SettingsStore|null $settings Settings.
	 * @param Policy|null        $policy   Permission policy.
	 */
	public function __construct( ?Registry $registry = null, ?SpendingCaps $caps = null, ?SettingsStore $settings = null, ?Policy $policy = null ) {
		$this->registry = $registry ?? new Registry();
		$this->settings = $settings ?? new SettingsStore();
		$this->caps     = $caps ?? new SpendingCaps( null, $this->settings );
		$this->policy   = $policy ?? new Policy();
	}

	/**
	 * Every source with its readiness, capabilities, and this month's usage
	 * and cap.
	 *
	 * @param Actor $actor Who reads.
	 * @return list<array<string,mixed>>
	 */
	public function list( Actor $actor ): array {
		$this->policy->require_read_settings( $actor );

		// DeepL's account and UnSpar's connection in one query when they are not cached yet.
		wp_prime_option_caches( array( Account::OPTION, Connection::OPTION ) );

		return array_values( array_map( array( $this, 'describe' ), $this->registry->all() ) );
	}

	/**
	 * One source.
	 *
	 * @param Actor  $actor Who reads.
	 * @param string $id    Source ID.
	 * @return array<string,mixed>
	 */
	public function get( Actor $actor, string $id ): array {
		$this->policy->require_read_settings( $actor );

		return $this->describe( $this->registry->get( $id ) );
	}

	/**
	 * The readiness of every source for the discovery document: local facts
	 * and stored checks only.
	 *
	 * @return list<array{id:string,ready:bool|null,reason:string|null}>
	 */
	public function features(): array {
		$features = array();

		foreach ( $this->registry->all() as $source ) {
			$readiness  = $source->is_ready();
			$features[] = array(
				'id'     => $source->id(),
				'ready'  => $readiness->ready,
				'reason' => '' === $readiness->reason ? null : $readiness->reason,
			);
		}

		return $features;
	}

	/**
	 * Change a source's settings: its monthly cap in the source's unit (null
	 * for none; only sources that spend money take a cap), its quality
	 * (UnSpar: `economy` or `standard`), automatic updates (sources that
	 * translate in runs; turning them on needs a user who may start runs,
	 * who becomes the person the automatic runs start for) and, for a
	 * source that takes a key (`KeyedSource`: UnSpar's team API key,
	 * DeepL's API key), the key, which is checked with the provider, sealed
	 * and never shown again; null removes a DeepL key (UnSpar refuses it).
	 * Every value is checked before anything is saved; a dry run contacts
	 * nobody.
	 *
	 * @param Actor               $actor   Who changes it.
	 * @param string              $id      Source ID.
	 * @param array<string,mixed> $changes `monthly_cap`, `quality`, `auto_update`, `api_key`.
	 * @param bool                $dry_run Only report.
	 * @return array<string,mixed>
	 * @throws ServiceError When a value is not valid.
	 */
	public function update( Actor $actor, string $id, array $changes, bool $dry_run ): array {
		$this->policy->require_manage_sources( $actor );

		$source   = $this->registry->get( $id );
		$before   = $this->settings->get();
		$settings = $before;
		$key      = null;
		$keyed    = false;

		foreach ( $changes as $field => $value ) {
			switch ( $field ) {
				case 'monthly_cap':
					$settings = $settings->with_monthly_cap( $source->id(), self::checked_cap( $source, $value ) );
					break;

				case 'quality':
					$settings = $settings->with_quality( $source->id(), self::checked_quality( $source, $value ) );
					break;

				case 'auto_update':
					$settings = $this->with_auto_update( $actor, $source, $settings, $value );
					break;

				case 'api_key':
					if ( ! $source instanceof KeyedSource || ( null !== $value && ! is_string( $value ) ) ) {
						$refusal = ServiceError::validation(
							array(
								array(
									'code'    => 'sitechorus_invalid_setting',
									'field'   => 'api_key',
									/* translators: %s: Source name. */
									'message' => $source instanceof KeyedSource ? sprintf( __( 'Send the key of %s as text.', 'sitechorus' ), $source->label() ) : sprintf( __( '%s does not take a key here.', 'sitechorus' ), $source->label() ),
								),
							)
						);
						throw $refusal;
					}

					$key   = $value;
					$keyed = true;
					break;

				default:
					$refusal = ServiceError::invalid(
						'sitechorus_unknown_field',
						/* translators: %s: Field name. */
						sprintf( __( 'Translation sources have no setting called "%s".', 'sitechorus' ), (string) $field ),
						array( 'field' => $field )
					);
					throw $refusal;
			}//end switch
		}//end foreach

		$cap_changed = $before->monthly_cap( $source->id() ) !== $settings->monthly_cap( $source->id() );
		// The quality in effect: a source's default counts as chosen, so saving the card unchanged logs nothing.
		$default         = $source instanceof UnSparSource ? UnSparSource::DEFAULT_QUALITY : null;
		$quality_changed = ( $before->quality( $source->id() ) ?? $default ) !== ( $settings->quality( $source->id() ) ?? $default );
		$auto_changed    = ( null === $before->auto_update( $source->id() ) ) !== ( null === $settings->auto_update( $source->id() ) );

		// The key is checked with the provider first: when it is refused, nothing of the change is saved.
		$key_changed = false;

		if ( $keyed && $source instanceof KeyedSource ) {
			// Removing a key changes something only when one is saved.
			$key_changed = null !== $key || true === ( $source->details()['key']['saved'] ?? false );
			$source->change_key( $actor, $key, $dry_run );
		}

		if ( ( $cap_changed || $quality_changed || $auto_changed ) && ! $dry_run ) {
			$this->settings->save( $settings );
		}

		if ( $auto_changed && ! $dry_run ) {
			$on = null !== $settings->auto_update( $source->id() );

			( new ActivityLog() )->record(
				$actor,
				'source_changed',
				$on
					/* translators: %s: Source name. */
					? sprintf( __( 'Turned on automatic updates with %s.', 'sitechorus' ), $source->label() )
					/* translators: %s: Source name. */
					: sprintf( __( 'Turned off automatic updates with %s.', 'sitechorus' ), $source->label() ),
				null,
				'',
				'',
				array(
					'source'      => $source->id(),
					'auto_update' => $on,
				)
			);

			// What a stop or a block said about this source no longer holds.
			( new AutoUpdates() )->source_switched( $source->id(), $on );
		}//end if

		if ( $cap_changed && ! $dry_run ) {
			( new ActivityLog() )->record(
				$actor,
				'source_changed',
				null === $settings->monthly_cap( $source->id() )
					/* translators: %s: Source name. */
					? sprintf( __( 'Removed the monthly cap of %s.', 'sitechorus' ), $source->label() )
					/* translators: 1: Source name, 2: Cap in the source's unit, such as "1,000 words". */
					: sprintf( __( 'Set the monthly cap of %1$s to %2$s.', 'sitechorus' ), $source->label(), Labels::amount( (int) $settings->monthly_cap( $source->id() ), $source->capabilities()->unit ) ),
				null,
				'',
				'',
				array(
					'source'      => $source->id(),
					'monthly_cap' => $settings->monthly_cap( $source->id() ),
				)
			);
		}

		if ( $quality_changed && ! $dry_run ) {
			( new ActivityLog() )->record(
				$actor,
				'source_changed',
				/* translators: 1: Source name, 2: Quality, such as "Standard". */
				sprintf( __( 'Set the quality of %1$s to %2$s.', 'sitechorus' ), $source->label(), self::quality_label( (string) $settings->quality( $source->id() ) ) ),
				null,
				'',
				'',
				array(
					'source'  => $source->id(),
					'quality' => $settings->quality( $source->id() ),
				)
			);
		}

		$described = $this->describe( $source );

		if ( $dry_run ) {
			$described['usage']['cap'] = $settings->monthly_cap( $source->id() );
			$described['auto_update']  = self::auto_update_view( $settings->auto_update( $source->id() ) );

			if ( $source instanceof UnSparSource ) {
				$described['quality'] = $settings->quality( $source->id() ) ?? UnSparSource::DEFAULT_QUALITY;
			}
		}

		// The settings that changed, by the names the request uses, in the order the summary names them.
		$fields = array_keys(
			array_filter(
				array(
					'api_key'     => $key_changed,
					'monthly_cap' => $cap_changed,
					'quality'     => $quality_changed,
					'auto_update' => $auto_changed,
				)
			)
		);

		return array(
			'action'  => 'update_source',
			'dry_run' => $dry_run,
			'changed' => array() !== $fields,
			'fields'  => $fields,
			'source'  => $described,
			'summary' => self::change_summary( $source, $settings, $fields, $key, $dry_run ),
		);
	}

	/**
	 * What a change of a source did, one sentence per changed setting in
	 * the order key, monthly cap, quality, automatic updates: in the past
	 * tense and Activity's words on the real call ("Set the monthly cap of
	 * DeepL to 100,000 characters."), in the "Would …" form of `PATCH
	 * /settings` on a dry run ("Would set the monthly cap of DeepL to
	 * 100,000 characters."). "Nothing changed." or "Nothing would change."
	 * when nothing did.
	 *
	 * @param Source      $source   Source.
	 * @param Settings    $settings Settings after the change.
	 * @param string[]    $fields   Changed settings, as `update()` names them.
	 * @phpstan-param list<string> $fields
	 * @param string|null $key      The key sent, or null for a removal.
	 * @param bool        $dry_run  Whether nothing changes yet.
	 * @return list<string>
	 */
	private static function change_summary( Source $source, Settings $settings, array $fields, ?string $key, bool $dry_run ): array {
		if ( array() === $fields ) {
			return array( $dry_run ? __( 'Nothing would change.', 'sitechorus' ) : __( 'Nothing changed.', 'sitechorus' ) );
		}

		$label   = $source->label();
		$summary = array();

		foreach ( $fields as $field ) {
			if ( 'api_key' === $field && $source instanceof KeyedSource ) {
				$summary[] = $source->key_change_sentence( $key, $dry_run );
			} elseif ( 'monthly_cap' === $field ) {
				$cap = $settings->monthly_cap( $source->id() );

				if ( null === $cap ) {
					$summary[] = $dry_run
						/* translators: %s: Source name. */
						? sprintf( __( 'Would remove the monthly cap of %s.', 'sitechorus' ), $label )
						/* translators: %s: Source name. */
						: sprintf( __( 'Removed the monthly cap of %s.', 'sitechorus' ), $label );
				} else {
					$amount    = Labels::amount( $cap, $source->capabilities()->unit );
					$summary[] = $dry_run
						/* translators: 1: Source name, 2: Cap in the source's unit, such as "1,000 words". */
						? sprintf( __( 'Would set the monthly cap of %1$s to %2$s.', 'sitechorus' ), $label, $amount )
						/* translators: 1: Source name, 2: Cap in the source's unit, such as "1,000 words". */
						: sprintf( __( 'Set the monthly cap of %1$s to %2$s.', 'sitechorus' ), $label, $amount );
				}
			} elseif ( 'quality' === $field ) {
				$quality   = self::quality_label( (string) $settings->quality( $source->id() ) );
				$summary[] = $dry_run
					/* translators: 1: Source name, 2: Quality, such as "Standard". */
					? sprintf( __( 'Would set the quality of %1$s to %2$s.', 'sitechorus' ), $label, $quality )
					/* translators: 1: Source name, 2: Quality, such as "Standard". */
					: sprintf( __( 'Set the quality of %1$s to %2$s.', 'sitechorus' ), $label, $quality );
			} elseif ( 'auto_update' === $field ) {
				$on        = null !== $settings->auto_update( $source->id() );
				$summary[] = match ( true ) {
					/* translators: %s: Source name. */
					$on && $dry_run => sprintf( __( 'Would turn on automatic updates with %s.', 'sitechorus' ), $label ),
					/* translators: %s: Source name. */
					$on => sprintf( __( 'Turned on automatic updates with %s.', 'sitechorus' ), $label ),
					/* translators: %s: Source name. */
					$dry_run => sprintf( __( 'Would turn off automatic updates with %s.', 'sitechorus' ), $label ),
					/* translators: %s: Source name. */
					default => sprintf( __( 'Turned off automatic updates with %s.', 'sitechorus' ), $label ),
				};
			}//end if
		}//end foreach

		return $summary;
	}

	/**
	 * Settings with automatic updates of a source turned on or off. Turning
	 * them on again keeps who turned them on first and since when.
	 *
	 * @param Actor    $actor    Who changes it.
	 * @param Source   $source   Source.
	 * @param Settings $settings Settings so far.
	 * @param mixed    $value    `true` or `false`.
	 * @return Settings
	 * @throws ServiceError When the source does not offer them, the value is not a boolean, or the person may not start runs.
	 */
	private function with_auto_update( Actor $actor, Source $source, Settings $settings, mixed $value ): Settings {
		if ( ! AutoUpdates::offered( $source ) ) {
			$refusal = ServiceError::validation(
				array(
					array(
						'code'    => 'sitechorus_invalid_setting',
						'field'   => 'auto_update',
						/* translators: %s: Source name. */
						'message' => sprintf( __( '%s does not translate in runs, so it has no automatic updates.', 'sitechorus' ), $source->label() ),
					),
				)
			);
			throw $refusal;
		}

		if ( ! is_bool( $value ) ) {
			$refusal = ServiceError::validation(
				array(
					array(
						'code'    => 'sitechorus_invalid_setting',
						'field'   => 'auto_update',
						'message' => __( 'Send auto_update as true or false.', 'sitechorus' ),
					),
				)
			);
			throw $refusal;
		}

		if ( ! $value ) {
			return $settings->with_auto_update( $source->id(), null );
		}

		if ( null !== $settings->auto_update( $source->id() ) ) {
			return $settings;
		}

		if ( $actor->user_id < 1 ) {
			$refusal = ServiceError::validation(
				array(
					array(
						'code'    => 'sitechorus_invalid_setting',
						'field'   => 'auto_update',
						'message' => __( 'Automatic updates run for the person who turns them on. Turn them on as a WordPress user (in WP-CLI with --user).', 'sitechorus' ),
					),
				)
			);
			throw $refusal;
		}

		if ( ! $actor->can( Capabilities::TRANSLATE ) ) {
			$refusal = ServiceError::forbidden( 'sitechorus_forbidden', __( 'You can turn on automatic updates only if you may start translation runs yourself.', 'sitechorus' ) );
			throw $refusal;
		}

		return $settings->with_auto_update(
			$source->id(),
			array(
				'on'    => true,
				'by'    => $actor->user_id,
				'since' => gmdate( 'Y-m-d\TH:i:s\Z' ),
			)
		);
	}

	/**
	 * Automatic updates as `GET /sources` shows them, always an object:
	 * who turned them on and since when, or `on: false` with no one and no
	 * time when they are off (and for sources that do not offer them).
	 *
	 * @param array{on:bool,by:int,since:string}|null $auto Stored setting.
	 * @return array{on:bool,by:array{id:int,name:string|null}|null,since:string|null}
	 */
	public static function auto_update_view( ?array $auto ): array {
		if ( null === $auto ) {
			return array(
				'on'    => false,
				'by'    => null,
				'since' => null,
			);
		}

		$user = get_userdata( $auto['by'] );

		return array(
			'on'    => true,
			'by'    => array(
				'id'   => $auto['by'],
				'name' => false === $user ? null : $user->display_name,
			),
			'since' => $auto['since'],
		);
	}

	/**
	 * Name of a quality.
	 *
	 * @param string $quality `economy` or `standard`.
	 * @return string
	 */
	public static function quality_label( string $quality ): string {
		return 'standard' === $quality ? __( 'Standard', 'sitechorus' ) : __( 'Economy', 'sitechorus' );
	}

	/**
	 * A monthly cap, checked.
	 *
	 * @param Source $source Source.
	 * @param mixed  $value  Cap as sent.
	 * @return int|null
	 * @throws ServiceError When it is not valid.
	 */
	private static function checked_cap( Source $source, mixed $value ): ?int {
		if ( null !== $value && ( ! is_int( $value ) || $value < 0 ) ) {
			$refusal = ServiceError::validation(
				array(
					array(
						'code'    => 'sitechorus_invalid_setting',
						'field'   => 'monthly_cap',
						'message' => __( 'The monthly cap is a whole number of zero or more. Send it without a value for no cap.', 'sitechorus' ),
					),
				)
			);
			throw $refusal;
		}

		if ( null !== $value && ! $source->capabilities()->paid ) {
			$refusal = ServiceError::validation(
				array(
					array(
						'code'    => 'sitechorus_invalid_setting',
						'field'   => 'monthly_cap',
						/* translators: %s: Source name. */
						'message' => sprintf( __( '%s spends no money, so it has no monthly cap.', 'sitechorus' ), $source->label() ),
					),
				)
			);
			throw $refusal;
		}

		return $value;
	}

	/**
	 * A quality, checked: only sources that offer qualities take one.
	 *
	 * @param Source $source Source.
	 * @param mixed  $value  Quality as sent.
	 * @return string
	 * @throws ServiceError When it is not valid.
	 */
	private static function checked_quality( Source $source, mixed $value ): string {
		if ( ! $source instanceof UnSparSource ) {
			$refusal = ServiceError::validation(
				array(
					array(
						'code'    => 'sitechorus_invalid_setting',
						'field'   => 'quality',
						/* translators: %s: Source name. */
						'message' => sprintf( __( '%s has no quality to choose.', 'sitechorus' ), $source->label() ),
					),
				)
			);
			throw $refusal;
		}

		if ( ! is_string( $value ) || ! in_array( $value, UnSparSource::QUALITIES, true ) ) {
			$refusal = ServiceError::validation(
				array(
					array(
						'code'    => 'sitechorus_invalid_setting',
						'field'   => 'quality',
						'message' => __( 'Choose economy or standard as the quality.', 'sitechorus' ),
					),
				)
			);
			throw $refusal;
		}

		return $value;
	}

	/**
	 * Test a source: the real readiness check (a source that takes a key
	 * checks the key its own way) and, for WordPress AI, a tiny prompt.
	 * This contacts the provider, so it only runs when a person asks; the
	 * result is stored for later reads.
	 *
	 * @param Actor  $actor   Who tests it.
	 * @param string $id      Source ID.
	 * @param bool   $dry_run Only report.
	 * @return array<string,mixed>
	 */
	public function test( Actor $actor, string $id, bool $dry_run ): array {
		$this->policy->require_manage_sources( $actor );

		$source = $this->registry->get( $id );

		if ( $dry_run ) {
			return array(
				'action'  => 'test_source',
				'dry_run' => true,
				'changed' => false,
				'ok'      => null,
				'message' => null,
				'source'  => $this->describe( $source ),
				'summary' => array(
					/* translators: %s: Source name. */
					sprintf( __( 'Check that %s is ready, contacting its provider if it has one, and store the result.', 'sitechorus' ), $source->label() ),
				),
			);
		}

		// A source that takes a key checks it in its own way (UnSpar reads its account, DeepL the plan's use and its languages); no answer is said as such.
		$found     = $source instanceof KeyedSource ? $source->check_key() : null;
		$readiness = $source instanceof KeyedSource ? $source->is_ready() : $source->is_ready( true );
		$ok        = true === $readiness->ready;
		$message   = $ok
			/* translators: %s: Source name. */
			? ( $found ?? sprintf( __( '%s is ready.', 'sitechorus' ), $source->label() ) )
			: $readiness->next_step;

		if ( $ok && $source instanceof WordPressAiSource ) {
			$answer  = $source->try_prompt();
			$ok      = null === $answer;
			$message = $answer ?? __( 'WordPress AI is ready: a short test prompt was answered.', 'sitechorus' );
		}

		return array(
			'action'  => 'test_source',
			'dry_run' => false,
			'changed' => true,
			'ok'      => $ok,
			'message' => $message,
			'source'  => $this->describe( $source ),
		);
	}

	/**
	 * Disconnect UnSpar (`DELETE /sources/unspar/connection`).
	 *
	 * @param Actor $actor   Who disconnects.
	 * @param bool  $dry_run Only report.
	 * @return array<string,mixed>
	 */
	public function disconnect_unspar( Actor $actor, bool $dry_run ): array {
		$this->policy->require_manage_sources( $actor );

		$source = $this->registry->get( UnSparSource::ID );
		$result = ( new UnSparService() )->disconnect( $actor, $dry_run );

		return array(
			'action'  => 'disconnect_source',
			'dry_run' => $dry_run,
			'changed' => $result['changed'],
			'note'    => $result['note'],
			'source'  => $this->describe( $source ),
			'summary' => self::disconnect_summary( $result['outcome'], (string) $result['site'], $result['note'], ! $dry_run ),
		);
	}

	/**
	 * What disconnecting UnSpar did, or for a dry run would do, by what
	 * really happens: UnSpar is asked to end only a live connection of this
	 * very site, so a copy of the site and a connection that already ended
	 * are only forgotten here. When UnSpar did not answer, `note` says what
	 * is left to do there.
	 *
	 * @param string      $outcome One of `UnSparService::DISCONNECT_*`.
	 * @param string      $site For a copy of the site, the address the connection belongs to.
	 * @param string|null $note What is left to do in UnSpar, when it did not answer.
	 * @param bool        $done Whether it was disconnected (the real call).
	 * @return list<string>
	 */
	private static function disconnect_summary( string $outcome, string $site, ?string $note, bool $done ): array {
		$first = match ( $outcome ) {
			UnSparService::DISCONNECT_OAUTH => $done
				? __( 'Ended the UnSpar connection in UnSpar and forgot it on this site. Translations already in the site stay.', 'sitechorus' )
				: __( 'End the UnSpar connection in UnSpar and forget it on this site. Translations already in the site stay.', 'sitechorus' ),
			UnSparService::DISCONNECT_KEY => $done
				? __( 'Removed this site from UnSpar\'s connected sites and forgot the key on this site. The key itself stays valid in UnSpar. Translations already in the site stay.', 'sitechorus' )
				: __( 'Remove this site from UnSpar\'s connected sites and forget the key on this site. The key itself stays valid in UnSpar. Translations already in the site stay.', 'sitechorus' ),
			UnSparService::DISCONNECT_OTHER_SITE => $done
				/* translators: %s: Address of the site the connection was made for, such as "example.com". */
				? sprintf( __( 'Forgot the UnSpar connection on this site only. It belongs to %s, so UnSpar was not asked to end it.', 'sitechorus' ), $site )
				/* translators: %s: Address of the site the connection was made for, such as "example.com". */
				: sprintf( __( 'Forget the UnSpar connection on this site only. It belongs to %s, so UnSpar is not asked to end it.', 'sitechorus' ), $site ),
			UnSparService::DISCONNECT_ENDED => $done
				? __( 'Forgot the UnSpar connection on this site. It had already ended in UnSpar.', 'sitechorus' )
				: __( 'Forget the UnSpar connection on this site. It has already ended in UnSpar.', 'sitechorus' ),
			UnSparService::DISCONNECT_UNREADABLE => $done
				? __( 'Forgot the UnSpar connection on this site. SiteChorus could no longer read it, so UnSpar was not asked to end it.', 'sitechorus' )
				: __( 'Forget the UnSpar connection on this site. SiteChorus can no longer read it, so UnSpar is not asked to end it.', 'sitechorus' ),
			UnSparService::DISCONNECT_NO_ANSWER => __( 'Forgot the UnSpar connection on this site. Translations already in the site stay.', 'sitechorus' ),
			default => $done
				? __( 'UnSpar was not connected, so nothing was disconnected.', 'sitechorus' )
				: __( 'UnSpar is not connected, so there is nothing to disconnect.', 'sitechorus' ),
		};//end match

		$lines = array( $first );

		if ( null !== $note ) {
			$lines[] = $note;
		}

		return $lines;
	}

	/**
	 * A source as data: no provider is contacted.
	 *
	 * @param Source $source Source.
	 * @return array<string,mixed>
	 */
	public function describe( Source $source ): array {
		$capabilities = $source->capabilities();

		$described = array(
			'id'    => $source->id(),
			'label' => $source->label(),
		) + $source->is_ready()->to_array() + array(
			'paid'         => $capabilities->paid,
			'unit'         => $capabilities->unit,
			'runnable'     => $capabilities->runnable,
			'capabilities' => $capabilities->to_array(),
			'usage'        => $capabilities->paid ? $this->caps->usage( $source->id() ) : null,
			'auto_update'  => self::auto_update_view( AutoUpdates::offered( $source ) ? $this->settings->get()->auto_update( $source->id() ) : null ),
		);

		return $source instanceof KeyedSource ? $described + $source->details() : $described;
	}
}
