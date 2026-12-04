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
 * Tests for selling places in one particular session through local_commerce.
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
final class benefithandler_sessionlevel_test extends \advanced_testcase {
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
     * Buying a place holds it, then books it, and the session fills up.
     */
    public function test_benefitcurrentlyavailable(): void {
        $user = $this->getDataGenerator()->create_user();
        $user2 = $this->getDataGenerator()->create_user();

        $facetoface = $this->create_facetoface();
        $session = $this->create_session($facetoface, ['ecommerceenabled' => 1]);

        $benefit = $this->get_benefit($session->id, integration::TYPE_SESSION);
        $this->assertNotEmpty($benefit);
        $product = $this->create_product([$benefit]);

        $this->assertFalse($this->get_status($session->id, $user->id));
        $this->assertEquals(2, $product->unitsavailable());

        $holdkey = $this->start_checkout($product, $user);
        $this->assertEquals(1, holds::count_places_held_for($session->id, $holdkey->get('id')));
        $this->assertFalse($product->additionaltransactioninformationrequired($holdkey->get('id')));

        $product->grantbenefitstouser(time() - 1, time() + 1000, $holdkey);
        $this->assertEquals(MDL_F2F_STATUS_BOOKED, $this->get_status($session->id, $user->id));
        $this->assertEquals(0, holds::count_held_places($session->id));
        $this->assertTrue($benefit->getbenefithandler()->benefitcurrentlypossessed($user->id));

        $this->assertTrue($product->allbenefitscurrentlyavailable(1));
        $this->assertFalse($product->allbenefitscurrentlyavailable(2));

        $holdkey2 = $this->start_checkout($product, $user2);
        $this->assertFalse($product->allbenefitscurrentlyavailable(1));
        $this->assertEquals(0, $product->unitsavailable());

        $product->grantbenefitstouser(time() - 1, time() + 1000, $holdkey2);
        $this->assertEquals(MDL_F2F_STATUS_BOOKED, $this->get_status($session->id, $user2->id));
        $this->assertFalse($product->allbenefitscurrentlyavailable(1));
    }

    /**
     * A full session cannot be held, and abandoning a checkout frees its places.
     */
    public function test_hold_fails_when_full_and_release(): void {
        $user = $this->getDataGenerator()->create_user();
        $user2 = $this->getDataGenerator()->create_user();

        $facetoface = $this->create_facetoface();
        $session = $this->create_session($facetoface, ['ecommerceenabled' => 1, 'capacity' => 1]);
        $product = $this->create_product([$this->get_benefit($session->id, integration::TYPE_SESSION)]);

        $holdkey = $this->start_checkout($product, $user);
        $this->assertEquals(\local_commerce\local\holdkey::STATUS_HELD, $holdkey->get('status'));

        $holdkey2 = $this->start_checkout($product, $user2);
        $this->assertEquals(\local_commerce\local\holdkey::STATUS_HOLD_FAILED, $holdkey2->get('status'));
        $this->assertEquals(1, holds::count_held_places($session->id));

        $holdkey->releasebenefits();
        $this->assertEquals(0, holds::count_held_places($session->id));
        $this->assertTrue($product->allbenefitscurrentlyavailable(1));
    }

    /**
     * A session that has started cannot be bought.
     */
    public function test_started_session_not_available(): void {
        $facetoface = $this->create_facetoface();
        $session = $this->create_session($facetoface, [
            'ecommerceenabled' => 1,
            'timestart' => time() - HOURSECS,
            'timefinish' => time() + HOURSECS,
        ]);
        $product = $this->create_product([$this->get_benefit($session->id, integration::TYPE_SESSION)]);

        $this->assertFalse($product->allbenefitscurrentlyavailable(1));
    }

    /**
     * Places can be bought as vouchers, and the held places are used when the vouchers are redeemed.
     */
    public function test_benefitcurrentlyavailable_voucher(): void {
        $this->require_plugin('local_vouchers');

        $user = $this->getDataGenerator()->create_user();
        $user2 = $this->getDataGenerator()->create_user();

        $facetoface = $this->create_facetoface();
        $this->getDataGenerator()->enrol_user($user2->id, $facetoface->course);
        $session = $this->create_session($facetoface, ['ecommerceenabled' => 1, 'capacity' => 3]);
        $product = $this->create_product([$this->get_benefit($session->id, integration::TYPE_SESSION)]);

        $this->assertFalse($this->get_status($session->id, $user->id));

        $holdkey = $this->start_checkout($product, $user);
        $this->assertFalse($product->additionaltransactioninformationrequired($holdkey->get('id')));
        $voucherbeneficiary = $product->grantbenefitstovoucher(time() - 1, time() + 1000, $holdkey);

        // The place stays held until the voucher is redeemed.
        $this->assertTrue($product->allbenefitscurrentlyavailable(2));
        $this->assertFalse($product->allbenefitscurrentlyavailable(3));

        $holdkey2 = $this->start_checkout($product, $user2);
        $this->assertTrue($product->allbenefitscurrentlyavailable(1));
        $this->assertFalse($product->allbenefitscurrentlyavailable(2));

        $product->grantbenefitstovoucher(time() - 1, time() + 1000, $holdkey2);
        $this->assertTrue($product->allbenefitscurrentlyavailable(1));
        $this->assertFalse($product->allbenefitscurrentlyavailable(2));

        $holdkey2->releasebenefits();
        $this->assertTrue($product->allbenefitscurrentlyavailable(2));
        $this->assertFalse($product->allbenefitscurrentlyavailable(3));
        $this->assertFalse($this->get_status($session->id, $user2->id));

        // Holds can be resized.
        $holdkey3 = $this->start_checkout($product, $user2, ['quantity' => 2]);
        $this->assertFalse($product->allbenefitscurrentlyavailable(1));
        $holdkey3->setparam('quantity', 1)->save();
        $holdkey3->holdbenefits();
        $this->assertTrue($product->allbenefitscurrentlyavailable(1));
        $this->assertFalse($product->allbenefitscurrentlyavailable(2));
        $holdkey3->setparam('quantity', 2)->save();
        $holdkey3->holdbenefits();
        $this->assertFalse($product->allbenefitscurrentlyavailable(1));
        $holdkey3->releasebenefits();

        $voucher = \local_vouchers\local\voucher::fetch(['id' => $voucherbeneficiary->get('beneficiaryinstanceid')]);
        $voucher->redeem($user2);

        $this->assertEquals(MDL_F2F_STATUS_BOOKED, $this->get_status($session->id, $user2->id));
        $this->assertEquals(0, holds::count_held_places($session->id));
    }

    /**
     * The benefit is deregistered when e-commerce is switched off, or the session or activity is deleted.
     */
    public function test_deleteactivityorsession(): void {
        global $DB;

        $facetoface = $this->create_facetoface();
        $session = $this->create_session($facetoface, ['ecommerceenabled' => 1]);
        $session2 = $this->create_session($facetoface, ['ecommerceenabled' => 1, 'timestart' => time() + WEEKSECS,
            'timefinish' => time() + WEEKSECS + HOURSECS]);
        $session3 = $this->create_session($facetoface, ['ecommerceenabled' => 0]);

        $this->assertEquals(1, $this->count_benefits($session->id, integration::TYPE_SESSION));
        $this->assertEquals(1, $this->count_benefits($session2->id, integration::TYPE_SESSION));
        $this->assertEquals(0, $this->count_benefits($session3->id, integration::TYPE_SESSION));
        $this->assertEquals(0, $this->count_benefits($facetoface->id, integration::TYPE_ACTIVITY));

        // Switch e-commerce on and off by editing the session.
        $record = $DB->get_record('facetoface_sessions', ['id' => $session3->id]);
        $record->ecommerceenabled = 1;
        facetoface_update_session($record, $session3->sessiondates);
        $this->assertEquals(1, $this->count_benefits($session3->id, integration::TYPE_SESSION));
        $record = $DB->get_record('facetoface_sessions', ['id' => $session3->id]);
        $record->ecommerceenabled = 0;
        facetoface_update_session($record, $session3->sessiondates);
        $this->assertEquals(0, $this->count_benefits($session3->id, integration::TYPE_SESSION));

        facetoface_delete_session(facetoface_get_session($session2->id));
        $this->assertEquals(1, $this->count_benefits($session->id, integration::TYPE_SESSION));
        $this->assertEquals(0, $this->count_benefits($session2->id, integration::TYPE_SESSION));

        course_delete_module($facetoface->cmid);
        $this->assertEquals(0, $this->count_benefits($session->id, integration::TYPE_SESSION));
    }

    /**
     * The benefits are deregistered when the course is deleted.
     */
    public function test_deletecourse(): void {
        $facetoface = $this->create_facetoface();
        $session = $this->create_session($facetoface, ['ecommerceenabled' => 1]);
        $session2 = $this->create_session($facetoface, ['ecommerceenabled' => 1]);

        $this->assertEquals(1, $this->count_benefits($session->id, integration::TYPE_SESSION));
        $this->assertEquals(1, $this->count_benefits($session2->id, integration::TYPE_SESSION));

        delete_course($facetoface->course, false);

        $this->assertEquals(0, $this->count_benefits($session->id, integration::TYPE_SESSION));
        $this->assertEquals(0, $this->count_benefits($session2->id, integration::TYPE_SESSION));
    }

    /**
     * Signing up must go through a purchase unless the user may ignore e-commerce, and the price is found.
     */
    public function test_signup_requires_purchase(): void {
        global $DB;

        $facetoface = $this->create_facetoface();
        $session = $this->create_session($facetoface, ['ecommerceenabled' => 1]);
        $othersession = $this->create_session($facetoface);
        $record = $DB->get_record('facetoface', ['id' => $facetoface->id]);
        $context = \context_module::instance($facetoface->cmid);
        $user = $this->getDataGenerator()->create_and_enrol(get_course($facetoface->course));
        $this->setUser($user);

        $this->assertTrue(integration::signup_requires_purchase($session, $record, $context));
        $this->assertFalse(integration::signup_requires_purchase($othersession, $record, $context));

        $this->assertNull(integration::get_price($session, $record, $user->id));
        $product = $this->create_product([$this->get_benefit($session->id, integration::TYPE_SESSION)]);
        $price = integration::get_price($session, $record, $user->id);
        $this->assertNotNull($price);
        $this->assertEquals($product->get('id'), $price->get('productid'));

        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('mod/facetoface:ignorecommerce', CAP_ALLOW, $roleid, $context->id);
        role_assign($roleid, $user->id, $context->id);
        $this->assertFalse(integration::signup_requires_purchase($session, $record, $context));

        \local_commerce\local\util::disable_commerce();
        $this->assertFalse(integration::is_enabled());
        $this->assertNull(integration::get_price($session, $record, $user->id));
    }

    /**
     * The benefit has a name and can be found by the start time of the session.
     */
    public function test_name_and_lookup(): void {
        $facetoface = $this->create_facetoface();
        $session = $this->create_session($facetoface, ['ecommerceenabled' => 1]);
        $benefit = $this->get_benefit($session->id, integration::TYPE_SESSION);

        $this->assertStringContainsString('facetoface', $benefit->getbenefithandler()->getbenefitname());
        $this->assertEquals(
            $benefit->get('id'),
            benefithandler::benefitlookup('session', $session->sessiondates[0]->timestart)->get('id')
        );
        $this->assertEquals([$facetoface->course], $benefit->getbenefithandler()->getrelatedcourseids());
    }
}
