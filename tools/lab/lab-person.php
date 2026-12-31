<?php
/**
 * The person the lab seeds and scenarios act as: the lab's administrator
 * (`admin`, named Lena Hartmann by `tools/lab.sh`), so the activity log,
 * the intros of side by side and What changed, and the runs name a person
 * as they do on a real site. Where no administrator may manage SiteChorus
 * (the bench's test site), SiteChorus itself acts.
 *
 * Only work SiteChorus really does on its own (background runs, the
 * language index) is recorded as SiteChorus.
 *
 * @package SiteChorus\Tools
 */

use SiteChorus\Security\Actor;
use SiteChorus\Security\Capabilities;

if ( ! function_exists( 'sitechorus_lab_person' ) ) {
	/**
	 * The lab's administrator as an actor.
	 *
	 * @return Actor
	 */
	function sitechorus_lab_person(): Actor {
		$user = get_user_by( 'login', 'admin' );

		if ( ! $user instanceof WP_User || ! user_can( $user, Capabilities::MANAGE ) || ! user_can( $user, Capabilities::TRANSLATE ) ) {
			return Actor::system();
		}

		return Actor::user( $user->ID );
	}
}
