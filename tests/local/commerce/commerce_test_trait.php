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

use local_commerce\local\benefit;
use local_commerce\local\holdkey;
use local_commerce\local\price;
use local_commerce\local\product;

/**
 * Helpers for tests of the optional local_commerce integration.
 *
 * Every test using this trait is skipped when local_commerce is not installed.
 *
 * @package    mod_facetoface
 * @author     Andrew Hancox <andrewdchancox@googlemail.com>
 * @author     Open Source Learning <enquiries@opensourcelearning.co.uk>
 * @copyright  2022 onwards Open Source Learning Ltd
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
trait commerce_test_trait {
    /** @var int Counter used to give each hold key a unique instance id. */
    private $holdkeycount = 0;

    /**
     * Skip the test unless local_commerce, and the local_vouchers plugin it relies on, are installed.
     */
    protected function require_local_commerce(): void {
        if (!integration::is_installed()) {
            $this->markTestSkipped('local_commerce is not installed.');
        }

        if (\core_component::get_component_directory('local_vouchers') === null) {
            $this->markTestSkipped('local_vouchers is not installed.');
        }

        \local_commerce\local\util::enable_commerce();
        set_config('defaultpaymentprovider', 'nullprovider', 'local_commerce');
    }

    /**
     * Skip the test unless another plugin is installed.
     *
     * @param string $component The plugin.
     */
    protected function require_plugin(string $component): void {
        if (\core_component::get_component_directory($component) === null) {
            $this->markTestSkipped($component . ' is not installed.');
        }
    }

    /**
     * Create a facetoface activity in a new course.
     *
     * @param array $record Settings for the activity.
     * @return \stdClass The activity, with cmid and course.
     */
    protected function create_facetoface(array $record = []): \stdClass {
        $course = $this->getDataGenerator()->create_course(['enablecompletion' => true]);
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_facetoface');

        return $generator->create_instance(array_merge(['name' => 'facetoface', 'course' => $course->id], $record));
    }

    /**
     * Create a session starting tomorrow.
     *
     * @param \stdClass $facetoface The activity.
     * @param array $record Settings for the session.
     * @return \stdClass The session, with its dates.
     */
    protected function create_session(\stdClass $facetoface, array $record = []): \stdClass {
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_facetoface');
        $timestart = time() + DAYSECS;

        return $generator->create_session(array_merge([
            'facetoface' => $facetoface->id,
            'capacity' => 2,
            'timestart' => $timestart,
            'timefinish' => $timestart + HOURSECS,
        ], $record));
    }

    /**
     * Get the benefit registered for a session or activity.
     *
     * @param int $instance The session or facetoface id.
     * @param int $type {@see integration::TYPE_SESSION} or {@see integration::TYPE_ACTIVITY}.
     * @return benefit|false
     */
    protected function get_benefit(int $instance, int $type) {
        return benefit::get_record(['pluginname' => 'mod_facetoface', 'instance' => $instance, 'instancetype' => $type]);
    }

    /**
     * Count the benefits registered for a session or activity.
     *
     * @param int $instance The session or facetoface id.
     * @param int $type {@see integration::TYPE_SESSION} or {@see integration::TYPE_ACTIVITY}.
     * @return int
     */
    protected function count_benefits(int $instance, int $type): int {
        return benefit::count_records(['pluginname' => 'mod_facetoface', 'instance' => $instance, 'instancetype' => $type]);
    }

    /**
     * Create a product, with a price, that sells the given benefits.
     *
     * @param benefit[] $benefits The benefits.
     * @return product
     */
    protected function create_product(array $benefits): product {
        $product = new product();
        $product->set('name', 'test product');
        $product->create();
        $product->set_benefits(array_map(fn (benefit $benefit): int => $benefit->get('id'), $benefits));

        $price = new price();
        $price->set('productid', $product->get('id'));
        $price->create();

        return $product;
    }

    /**
     * Start a checkout and hold its benefits.
     *
     * @param product $product The product being bought.
     * @param \stdClass $user The buyer.
     * @param array $params Checkout parameters.
     * @return holdkey
     */
    protected function start_checkout(product $product, \stdClass $user, array $params = []): holdkey {
        $this->holdkeycount++;

        $holdkey = holdkey::generateholdkey(
            'unittest',
            (string) $this->holdkeycount,
            $product->get('id'),
            $user->id,
            time() + WEEKSECS,
            json_encode(array_merge(['quantity' => 1], $params))
        );
        $holdkey->holdbenefits();

        return $holdkey;
    }

    /**
     * Get a user's current sign-up status in a session.
     *
     * @param int $sessionid The session.
     * @param int $userid The user.
     * @return int|false The MDL_F2F_STATUS_* code, or false if they have not signed up.
     */
    protected function get_status(int $sessionid, int $userid) {
        $attendee = facetoface_get_attendee($sessionid, $userid);
        return $attendee ? (int) $attendee->statuscode : false;
    }
}
