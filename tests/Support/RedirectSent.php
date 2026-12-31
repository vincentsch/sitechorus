<?php
/**
 * Thrown where WordPress would send a redirect and stop.
 *
 * @package SiteChorus\Tests
 */

declare(strict_types=1);

namespace SiteChorus\Tests\Support;

use RuntimeException;

/**
 * Ends a simulated request at its first redirect.
 */
final class RedirectSent extends RuntimeException {
}
