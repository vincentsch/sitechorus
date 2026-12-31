<?php
/**
 * Outcome of a schema upgrade attempt.
 *
 * @package SiteChorus
 */

declare(strict_types=1);

namespace SiteChorus\Storage;

/**
 * What happened when the schema manager was asked to upgrade.
 */
enum UpgradeStatus: string {

	/**
	 * The stored schema was already current.
	 */
	case Current = 'current';

	/**
	 * Pending migrations were applied.
	 */
	case Upgraded = 'upgraded';

	/**
	 * Another request holds the migration lock.
	 */
	case Locked = 'locked';

	/**
	 * A migration failed during this attempt.
	 */
	case Failed = 'failed';

	/**
	 * An earlier attempt failed and automatic retries are paused.
	 */
	case Paused = 'paused';
}
