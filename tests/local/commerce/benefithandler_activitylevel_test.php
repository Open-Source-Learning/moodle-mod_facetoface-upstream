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
require_once(__DIR__ . '/commerce_test_trait.php');

/**
 * Tests for selling a place in any session of an activity through local_commerce.
 *
 * Skipped when local_commerce is not installed.
 *
 * @package    mod_facetoface
 * @author     Andrew Hancox <andrewdchancox@googlemail.com>
 * @author     Open Source Learning <enquiries@opensourcelearning.co.uk>
 * @copyright  2022 onwards Open Source Learning Ltd
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers     \mod_facetoface\local\commerce\benefithandler
 * @covers     \mod_facetoface\local\commerce\integration
 */
final class benefithandler_activitylevel_test extends \advanced_testcase {
    use commerce_test_trait;

    /**
     * This method runs before every test.
     */
    public function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->require_local_commerce();
    }

    /**
     * A place cannot be held without choosing a session.
     */
    public function test_benefitcurrentlyavailable_nosessionid(): void {
        $user = $this->getDataGenerator()->create_user();

        $facetoface = $this->create_facetoface(['ecommerceenabled' => 1]);
        $this->create_session($facetoface);
        $product = $this->create_product([$this->get_benefit($facetoface->id, integration::TYPE_ACTIVITY)]);

        $this->expectException(\moodle_exception::class);
        $this->start_checkout($product, $user);
    }

    /**
     * Buying a place in the chosen session holds it, then books it, and the session fills up.
     */
    public function test_benefitcurrentlyavailable(): void {
        $user = $this->getDataGenerator()->create_user();
        $user2 = $this->getDataGenerator()->create_user();

        $facetoface = $this->create_facetoface(['ecommerceenabled' => 1]);
        $session = $this->create_session($facetoface);
        $param = integration::session_param_name($facetoface->id);

        $benefit = $this->get_benefit($facetoface->id, integration::TYPE_ACTIVITY);
        $this->assertNotEmpty($benefit);
        $product = $this->create_product([$benefit]);
        $this->assertNull($product->unitsavailable());

        $this->assertFalse($this->get_status($session->id, $user->id));

        $holdkey = $this->start_checkout($product, $user, [$param => $session->id]);
        $this->assertEquals(1, holds::count_places_held_for($session->id, $holdkey->get('id')));
        $product->grantbenefitstouser(time() - 1, time() + 1000, $holdkey);

        $this->assertEquals(MDL_F2F_STATUS_BOOKED, $this->get_status($session->id, $user->id));
        $this->assertTrue($product->allbenefitscurrentlyavailable(1));
        $this->assertFalse($product->allbenefitscurrentlyavailable(2));

        $holdkey2 = $this->start_checkout($product, $user2, [$param => $session->id]);
        $this->assertFalse($product->additionaltransactioninformationrequired($holdkey2->get('id')));
        $this->assertFalse($product->allbenefitscurrentlyavailable(1));

        $product->grantbenefitstouser(time() - 1, time() + 1000, $holdkey2);
        $this->assertEquals(MDL_F2F_STATUS_BOOKED, $this->get_status($session->id, $user2->id));
        $this->assertFalse($product->allbenefitscurrentlyavailable(1));
    }

    /**
     * Changing the chosen session moves the hold, and sessions of other activities cannot be chosen.
     */
    public function test_change_and_validate_session(): void {
        $user = $this->getDataGenerator()->create_user();

        $facetoface = $this->create_facetoface(['ecommerceenabled' => 1]);
        $session1 = $this->create_session($facetoface);
        $session2 = $this->create_session($facetoface);
        $otherfacetoface = $this->create_facetoface();
        $othersession = $this->create_session($otherfacetoface);
        $param = integration::session_param_name($facetoface->id);
        $product = $this->create_product([$this->get_benefit($facetoface->id, integration::TYPE_ACTIVITY)]);

        $holdkey = $this->start_checkout($product, $user, [$param => $session1->id]);
        $this->assertEquals(1, holds::count_places_held_for($session1->id, $holdkey->get('id')));

        $holdkey->setparam($param, $session2->id)->save();
        $holdkey->holdbenefits();
        $this->assertEquals(0, holds::count_places_held_for($session1->id, $holdkey->get('id')));
        $this->assertEquals(1, holds::count_places_held_for($session2->id, $holdkey->get('id')));

        $holdkey->releasebenefits();
        $this->assertEquals(0, holds::count_held_places($session2->id));

        $this->expectException(\moodle_exception::class);
        $this->start_checkout($product, $user, [$param => $othersession->id]);
    }

    /**
     * Team purchases may leave the choice of session to whoever redeems the voucher.
     */
    public function test_benefitcurrentlyavailable_voucher(): void {
        $this->require_plugin('local_vouchers');

        $user = $this->getDataGenerator()->create_user();
        $user2 = $this->getDataGenerator()->create_user();

        $facetoface = $this->create_facetoface(['ecommerceenabled' => 1]);
        $this->getDataGenerator()->enrol_user($user2->id, $facetoface->course);
        $session = $this->create_session($facetoface, ['capacity' => 3]);
        $param = integration::session_param_name($facetoface->id);
        $product = $this->create_product([$this->get_benefit($facetoface->id, integration::TYPE_ACTIVITY)]);

        $this->assertFalse($this->get_status($session->id, $user->id));

        $holdkey = $this->start_checkout($product, $user, [$param => benefithandler::SESSION_CHOSEN_LATER]);
        $this->assertEquals(0, holds::count_held_places($session->id));
        $voucherbeneficiary = $product->grantbenefitstovoucher(time() - 1, time() + 1000, $holdkey);

        $this->assertTrue($product->allbenefitscurrentlyavailable(2));

        // Redeem the voucher, choosing the session.
        $this->assertFalse($this->get_status($session->id, $user2->id));
        $this->assertTrue($product->additionaltransactioninformationrequired($holdkey->get('id')));

        $voucher = \local_vouchers\local\voucher::fetch(['id' => $voucherbeneficiary->get('beneficiaryinstanceid')]);
        $voucher->redeem($user2, [$param => $session->id]);

        $this->assertEquals(MDL_F2F_STATUS_BOOKED, $this->get_status($session->id, $user2->id));
        $this->assertFalse($product->allbenefitscurrentlyavailable(3));
    }

    /**
     * The payment form offers the sessions that still have room, and passes the choice to the checkout.
     */
    public function test_payment_form_hook(): void {
        global $CFG;
        require_once($CFG->libdir . '/formslib.php');

        $facetoface = $this->create_facetoface(['ecommerceenabled' => 1]);
        $session1 = $this->create_session($facetoface);
        $fullsession = $this->create_session($facetoface, ['capacity' => 1]);
        holds::set_places_held($fullsession->id, 999, 1);
        $param = integration::session_param_name($facetoface->id);
        $handler = $this->get_benefit($facetoface->id, integration::TYPE_ACTIVITY)->getbenefithandler();

        $form = new \MoodleQuickForm('test', 'post', '');
        $handler->paymentformhook($form, false);

        $values = [];
        foreach ($form->_elements as $element) {
            if ($element->getType() === 'radio' && $element->getName() === $param) {
                $values[] = (int) $element->getAttribute('value');
            }
        }
        $this->assertEquals([$session1->id], $values);
        $this->assertEquals($session1->id, $form->_defaultValues[$param]);

        $teamform = new \MoodleQuickForm('team', 'post', '');
        $handler->paymentformhook($teamform, true);
        $this->assertEquals(benefithandler::SESSION_CHOSEN_LATER, $teamform->_defaultValues[$param]);

        $this->assertEquals([$param => $session1->id], $handler->extract_form_hook_fields((object) [$param => $session1->id]));
    }

    /**
     * The benefit is deregistered when e-commerce is switched off or the activity is deleted.
     */
    public function test_deleteactivity(): void {
        global $DB;

        $facetoface = $this->create_facetoface(['ecommerceenabled' => 1]);
        $this->assertEquals(1, $this->count_benefits($facetoface->id, integration::TYPE_ACTIVITY));
        $this->assertEquals(
            $this->get_benefit($facetoface->id, integration::TYPE_ACTIVITY)->get('id'),
            benefithandler::benefitlookup('activity', 'facetoface')->get('id')
        );

        $record = $DB->get_record('facetoface', ['id' => $facetoface->id]);
        $record->ecommerceenabled = 0;
        facetoface_update_instance($record, false);
        $this->assertEquals(0, $this->count_benefits($facetoface->id, integration::TYPE_ACTIVITY));

        $record->ecommerceenabled = 1;
        facetoface_update_instance($record, false);
        $this->assertEquals(1, $this->count_benefits($facetoface->id, integration::TYPE_ACTIVITY));

        course_delete_module($facetoface->cmid);
        $this->assertEquals(0, $this->count_benefits($facetoface->id, integration::TYPE_ACTIVITY));
    }
}
