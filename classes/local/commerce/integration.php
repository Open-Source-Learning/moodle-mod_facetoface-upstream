<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

namespace mod_facetoface\local\commerce;

use context;
use core_component;
use stdClass;

/**
 * Optional integration with the local_commerce plugin.
 *
 * local_commerce lets places in face-to-face sessions be sold. It is not a dependency of this plugin: every method
 * here checks that it is installed and does nothing when it is not. Code outside the commerce namespace must only
 * talk to local_commerce through this class, and must never refer to {@see benefithandler} directly, because that
 * class extends a local_commerce class and cannot be loaded without it.
 *
 * @package    mod_facetoface
 * @author     Andrew Hancox <andrewdchancox@googlemail.com>
 * @author     Open Source Learning <enquiries@opensourcelearning.co.uk>
 * @copyright  2022 onwards Open Source Learning Ltd
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class integration {
    /** @var string The component name used to register benefits with local_commerce. */
    const COMPONENT = 'mod_facetoface';

    /** @var int Benefit type: a place in one particular session. */
    const TYPE_SESSION = 10;

    /** @var int Benefit type: a place in a session of an activity, chosen at the point of purchase. */
    const TYPE_ACTIVITY = 20;

    /**
     * Whether local_commerce is installed, so that its classes and tables can be used.
     *
     * @return bool
     */
    public static function is_installed(): bool {
        if (core_component::get_component_directory('local_commerce') === null) {
            return false;
        }

        if (!class_exists('\local_commerce\local\benefit') || !class_exists('\local_commerce\local\benefithandlerbase')) {
            return false;
        }

        // The code may be present before the plugin has been installed or upgraded.
        return !empty(get_config('local_commerce', 'version'));
    }

    /**
     * Whether local_commerce is installed and switched on, so that places can be sold.
     *
     * @return bool
     */
    public static function is_enabled(): bool {
        return self::is_installed() && !empty(get_config('local_commerce', 'enablecommerce'));
    }

    /**
     * Register or deregister the activity-level benefit, to match the activity's e-commerce setting.
     *
     * @param int $facetofaceid The facetoface activity.
     */
    public static function sync_activity(int $facetofaceid): void {
        global $DB;

        if (!self::is_installed()) {
            return;
        }

        $enabled = $DB->get_field('facetoface', 'ecommerceenabled', ['id' => $facetofaceid]);

        if (!empty($enabled)) {
            \local_commerce\local\benefit::register(self::COMPONENT, $facetofaceid, self::TYPE_ACTIVITY);
        } else {
            \local_commerce\local\benefit::deregister(self::COMPONENT, $facetofaceid, self::TYPE_ACTIVITY);
        }
    }

    /**
     * Register or deregister the session-level benefit, to match the session's e-commerce setting.
     *
     * @param int $sessionid The session.
     */
    public static function sync_session(int $sessionid): void {
        global $DB;

        if (!self::is_installed()) {
            return;
        }

        $enabled = $DB->get_field('facetoface_sessions', 'ecommerceenabled', ['id' => $sessionid]);

        if (!empty($enabled)) {
            \local_commerce\local\benefit::register(self::COMPONENT, $sessionid, self::TYPE_SESSION);
        } else {
            \local_commerce\local\benefit::deregister(self::COMPONENT, $sessionid, self::TYPE_SESSION);
        }
    }

    /**
     * Deregister the benefits for a session that is being deleted.
     *
     * @param int $sessionid The session.
     */
    public static function session_deleted(int $sessionid): void {
        if (!self::is_installed()) {
            return;
        }

        \local_commerce\local\benefit::deregister(self::COMPONENT, $sessionid, self::TYPE_SESSION);
    }

    /**
     * Deregister the benefits for an activity that is being deleted, and for all of its sessions.
     *
     * @param int $facetofaceid The facetoface activity.
     * @param int[] $sessionids The activity's sessions.
     */
    public static function activity_deleted(int $facetofaceid, array $sessionids): void {
        if (!self::is_installed()) {
            return;
        }

        \local_commerce\local\benefit::deregister(self::COMPONENT, $facetofaceid, self::TYPE_ACTIVITY);
        foreach ($sessionids as $sessionid) {
            self::session_deleted((int) $sessionid);
        }
    }

    /**
     * Whether signing up for a session must go through a purchase.
     *
     * @param stdClass $session A record from the facetoface_sessions table.
     * @param stdClass $facetoface A record from the facetoface table.
     * @param context $context The context to check the ignorecommerce capability in.
     * @return bool
     */
    public static function signup_requires_purchase(stdClass $session, stdClass $facetoface, context $context): bool {
        if (empty($session->ecommerceenabled) && empty($facetoface->ecommerceenabled)) {
            return false;
        }

        if (!self::is_enabled()) {
            return false;
        }

        return !has_capability('mod/facetoface:ignorecommerce', $context);
    }

    /**
     * Find the price to charge for a place in a session.
     *
     * A product selling the session itself is preferred to one selling a place in any session of the activity.
     *
     * @param stdClass $session A record from the facetoface_sessions table.
     * @param stdClass $facetoface A record from the facetoface table.
     * @param int $userid The user who will buy the place.
     * @return \local_commerce\local\price|null Null if no product sells a place in the session.
     */
    public static function get_price(stdClass $session, stdClass $facetoface, int $userid) {
        if (!self::is_enabled()) {
            return null;
        }

        $candidates = [
            [$session->id, self::TYPE_SESSION],
            [$facetoface->id, self::TYPE_ACTIVITY],
        ];

        foreach ($candidates as [$instance, $type]) {
            $products = \local_commerce\local\product::get_products_to_offer_for_sale(
                self::COMPONENT,
                $instance,
                $type,
                false,
                $userid
            );

            foreach ($products as $product) {
                $prices = $product->get_prices($userid, true);
                if (!empty($prices)) {
                    return reset($prices);
                }
            }
        }

        return null;
    }

    /**
     * The checkout parameter that carries the session chosen for an activity-level benefit.
     *
     * @param int $facetofaceid The facetoface activity.
     * @return string
     */
    public static function session_param_name(int $facetofaceid): string {
        return 'sessionid_' . $facetofaceid;
    }
}
