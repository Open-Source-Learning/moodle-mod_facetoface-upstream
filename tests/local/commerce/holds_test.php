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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/facetoface/lib.php');

/**
 * Tests for places held during a checkout, which work whether or not local_commerce is installed.
 *
 * @package    mod_facetoface
 * @author     Andrew Hancox <andrewdchancox@googlemail.com>
 * @author     Open Source Learning <enquiries@opensourcelearning.co.uk>
 * @copyright  2022 onwards Open Source Learning Ltd
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_facetoface\local\commerce\holds
 * @covers     ::facetoface_session_has_capacity
 */
final class holds_test extends \advanced_testcase {
    /**
     * This method runs before every test.
     */
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Create a session in a new activity.
     *
     * @param int $capacity The session's capacity.
     * @return \stdClass The session, with its dates.
     */
    private function create_session(int $capacity): \stdClass {
        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_facetoface');
        $facetoface = $generator->create_instance(['course' => $course->id]);

        return $generator->create_session([
            'facetoface' => $facetoface->id,
            'capacity' => $capacity,
            'timestart' => time() + DAYSECS,
            'timefinish' => time() + DAYSECS + HOURSECS,
        ]);
    }

    /**
     * Held places are counted, resized and used up.
     */
    public function test_hold_resize_and_use(): void {
        $session = $this->create_session(3);

        $this->assertEquals(0, holds::count_held_places($session->id));
        $this->assertEquals(3, holds::count_free_places($session));

        holds::set_places_held($session->id, 101, 2);
        holds::set_places_held($session->id, 102, 1);
        $this->assertEquals(3, holds::count_held_places($session->id));
        $this->assertEquals(1, holds::count_held_places($session->id, 101));
        $this->assertEquals(0, holds::count_free_places($session));
        $this->assertEquals(2, holds::count_free_places($session, 101));
        $this->assertEquals(2, holds::count_places_held_for($session->id, 101));

        // Resize a hold.
        holds::set_places_held($session->id, 101, 1);
        $this->assertEquals(1, holds::count_places_held_for($session->id, 101));
        $this->assertEquals(1, holds::count_free_places($session));

        // Use up the held places.
        $this->assertTrue(holds::use_held_place($session->id, 101));
        $this->assertFalse(holds::use_held_place($session->id, 101));
        $this->assertEquals(0, holds::count_places_held_for($session->id, 101));

        // Releasing with a quantity of zero removes the hold.
        holds::set_places_held($session->id, 102, 0);
        $this->assertEquals(0, holds::count_held_places($session->id));
        $this->assertEquals(3, holds::count_free_places($session));
    }

    /**
     * Held places can be released for some sessions only.
     */
    public function test_release_sessions_for_hold_key(): void {
        $session1 = $this->create_session(3);
        $session2 = $this->create_session(3);

        holds::set_places_held($session1->id, 101, 1);
        holds::set_places_held($session2->id, 101, 1);
        holds::set_places_held($session2->id, 102, 1);

        holds::release_sessions_for_hold_key([$session2->id], 101);
        $this->assertEquals(1, holds::count_places_held_for($session1->id, 101));
        $this->assertEquals(0, holds::count_places_held_for($session2->id, 101));
        $this->assertEquals(1, holds::count_places_held_for($session2->id, 102));

        holds::release_sessions([$session1->id, $session2->id]);
        $this->assertEquals(0, holds::count_held_places($session1->id));
        $this->assertEquals(0, holds::count_held_places($session2->id));
    }

    /**
     * Held places count against the capacity when people sign up.
     */
    public function test_held_places_count_against_capacity(): void {
        global $DB;

        $session = $this->create_session(2);
        $facetoface = $DB->get_record('facetoface', ['id' => $session->facetoface]);
        $course = $DB->get_record('course', ['id' => $facetoface->course]);
        $user = $this->getDataGenerator()->create_and_enrol($course);

        $this->assertTrue(facetoface_session_has_capacity($session));

        holds::set_places_held($session->id, 101, 1);
        $this->assertTrue(facetoface_session_has_capacity($session));

        facetoface_user_signup($session, $facetoface, $course, '', MDL_F2F_BOTH, MDL_F2F_STATUS_BOOKED, $user->id, false);
        $this->assertFalse(facetoface_session_has_capacity($session));

        holds::set_places_held($session->id, 101, 0);
        $this->assertTrue(facetoface_session_has_capacity($session));
    }

    /**
     * Deleting a session or an activity releases the places held in it.
     */
    public function test_delete_releases_holds(): void {
        global $DB;

        $session1 = $this->create_session(3);
        $session2 = $this->create_session(3);
        holds::set_places_held($session1->id, 101, 1);
        holds::set_places_held($session2->id, 102, 1);

        facetoface_delete_session($session1);
        $this->assertEquals(0, $DB->count_records(holds::TABLE, ['sessionid' => $session1->id]));
        $this->assertEquals(1, $DB->count_records(holds::TABLE, ['sessionid' => $session2->id]));

        facetoface_delete_instance($session2->facetoface);
        $this->assertEquals(0, $DB->count_records(holds::TABLE));
    }

    /**
     * Without local_commerce the e-commerce settings have no effect.
     */
    public function test_without_local_commerce(): void {
        global $DB;

        if (integration::is_installed()) {
            $this->markTestSkipped('This test checks behaviour when local_commerce is not installed.');
        }

        $course = $this->getDataGenerator()->create_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_facetoface');
        $facetoface = $generator->create_instance(['course' => $course->id, 'ecommerceenabled' => 1]);
        $session = $generator->create_session([
            'facetoface' => $facetoface->id,
            'ecommerceenabled' => 1,
            'timestart' => time() + DAYSECS,
            'timefinish' => time() + DAYSECS + HOURSECS,
        ]);
        $facetoface = $DB->get_record('facetoface', ['id' => $facetoface->id]);
        $context = \context_module::instance(get_coursemodule_from_instance('facetoface', $facetoface->id)->id);

        $this->assertFalse(integration::is_enabled());
        $this->assertFalse(integration::signup_requires_purchase($session, $facetoface, $context));
        $this->assertNull(integration::get_price($session, $facetoface, 0));

        facetoface_delete_session($session);
        $this->assertTrue(facetoface_delete_instance($facetoface->id));
    }
}
