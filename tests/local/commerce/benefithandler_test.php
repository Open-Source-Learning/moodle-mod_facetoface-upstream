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

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/facetoface/lib.php');
require_once(__DIR__ . '/commerce_test_trait.php');

/**
 * Tests for how places in sessions combine with other local_commerce benefits.
 *
 * Skipped when local_commerce or enrol_commerce is not installed.
 *
 * @package    mod_facetoface
 * @author     Andrew Hancox <andrewdchancox@googlemail.com>
 * @author     Open Source Learning <enquiries@opensourcelearning.co.uk>
 * @copyright  2022 onwards Open Source Learning Ltd
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_facetoface\local\commerce\benefithandler
 */
final class benefithandler_test extends \advanced_testcase {
    use commerce_test_trait;

    /**
     * This method runs before every test.
     */
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->require_local_commerce();
        $this->require_plugin('enrol_commerce');

        $enabled = enrol_get_plugins(true);
        $enabled['commerce'] = true;
        set_config('enrol_plugins_enabled', implode(',', array_keys($enabled)));
    }

    /**
     * A product selling a place must also enrol buyers on the course, or warn that they must already be enrolled.
     */
    public function test_prerequisitewarnings(): void {
        global $DB;

        $facetoface = $this->create_facetoface(['ecommerceenabled' => 1]);
        $this->create_session($facetoface);
        $course = get_course($facetoface->course);

        $product = $this->create_product([$this->get_benefit($facetoface->id, integration::TYPE_ACTIVITY)]);

        $warnings = $product->get_prerequisitewarnings();
        $this->assertCount(1, $warnings);
        $this->assertEquals('Enrolment on course: ' . $course->fullname, $warnings[0]);

        $studentroleid = $DB->get_field('role', 'id', ['shortname' => 'student']);
        $commerceenrol = enrol_get_plugin('commerce');
        $commerceenrol->set_config('defaultrole', $studentroleid);
        $commerceenrol->add_instance($course, ['customint1' => 6]);
        $enrolbenefit = benefit::get_record(['pluginname' => 'enrol_commerce']);
        $this->assertNotEmpty($enrolbenefit);

        $product->set_benefits([
            $this->get_benefit($facetoface->id, integration::TYPE_ACTIVITY)->get('id'),
            $enrolbenefit->get('id'),
        ]);

        $this->assertCount(0, $product->get_prerequisitewarnings());
    }
}
