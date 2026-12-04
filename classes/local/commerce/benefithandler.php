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

use context_course;
use local_commerce\local\benefit;
use local_commerce\local\benefithandlerbase;
use local_commerce\local\holdkey;
use moodle_url;
use MoodleQuickForm;
use stdClass;

/**
 * Benefit handler that sells places in face-to-face sessions through local_commerce.
 *
 * local_commerce finds this class by its name, {component}\local\commerce\benefithandler, when a benefit
 * registered by this plugin is used. It extends a local_commerce class, so it can only be loaded when
 * local_commerce is installed: the rest of this plugin must use {@see integration} instead.
 *
 * There are two kinds of benefit:
 * - a place in one session ({@see integration::TYPE_SESSION}), whose instance is the session id;
 * - a place in any session of an activity ({@see integration::TYPE_ACTIVITY}), whose instance is the facetoface id.
 *   The buyer picks the session on the payment form, and the choice travels in the checkout parameters as
 *   {@see integration::session_param_name()}. A team purchase may leave the choice (-1) to whoever redeems the voucher.
 *
 * @package    mod_facetoface
 * @author     Andrew Hancox <andrewdchancox@googlemail.com>
 * @author     Open Source Learning <enquiries@opensourcelearning.co.uk>
 * @copyright  2022 onwards Open Source Learning Ltd
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class benefithandler extends benefithandlerbase {
    /** @var int Benefit type: a place in one particular session. */
    const TYPE_SESSION = integration::TYPE_SESSION;

    /** @var int Benefit type: a place in a session of an activity, chosen at the point of purchase. */
    const TYPE_ACTIVITY = integration::TYPE_ACTIVITY;

    /** @var int The session id meaning that the person redeeming the place will choose the session. */
    const SESSION_CHOSEN_LATER = -1;

    /**
     * Constructor.
     *
     * @param benefit $benefit The benefit this handler is for.
     */
    public function __construct(benefit $benefit) {
        global $CFG;
        require_once($CFG->dirroot . '/mod/facetoface/lib.php');

        parent::__construct($benefit);
    }

    /**
     * Find a benefit from a human-friendly description, for the local_commerce test data generators.
     *
     * @param string $type 'session' or 'activity'.
     * @param string $instance For a session, the start time of its first date; for an activity, its name.
     * @return benefit|false
     */
    public static function benefitlookup($type, $instance) {
        global $DB;

        if ($type === 'session') {
            $instanceid = $DB->get_field_sql(
                'SELECT MIN(sessionid) FROM {facetoface_sessions_dates} WHERE timestart = ?',
                [$instance]
            );
            $instancetype = self::TYPE_SESSION;
        } else if ($type === 'activity') {
            $instanceid = $DB->get_field('facetoface', 'id', ['name' => $instance], IGNORE_MULTIPLE);
            $instancetype = self::TYPE_ACTIVITY;
        } else {
            throw new \coding_exception('Unknown face-to-face benefit type: ' . $type);
        }

        return benefit::get_record([
            'pluginname' => integration::COMPONENT,
            'instance' => (int) $instanceid,
            'instancetype' => $instancetype,
        ]);
    }

    /**
     * Get the session chosen in a set of checkout parameters, for an activity-level benefit.
     *
     * @param array $params The checkout parameters.
     * @return int|null The session id, {@see self::SESSION_CHOSEN_LATER}, or null if no choice was made.
     */
    protected function get_chosen_sessionid(array $params): ?int {
        if ($this->instancetype != self::TYPE_ACTIVITY) {
            return null;
        }

        $name = integration::session_param_name($this->instance);
        if (!isset($params[$name]) || $params[$name] === '' || $params[$name] === false) {
            return null;
        }

        return (int) $params[$name];
    }

    /**
     * Load a session, making sure it belongs to this benefit.
     *
     * @param int $sessionid The session.
     * @return stdClass|false A record from facetoface_sessions, with its dates, or false if it does not belong.
     */
    protected function load_session(int $sessionid) {
        $session = facetoface_get_session($sessionid);

        if (empty($session)) {
            return false;
        }

        if ($this->instancetype == self::TYPE_SESSION && $session->id != $this->instance) {
            return false;
        }

        if ($this->instancetype == self::TYPE_ACTIVITY && $session->facetoface != $this->instance) {
            return false;
        }

        return $session;
    }

    /**
     * Get the session that a purchase is for.
     *
     * @param int|null $holdkeyid The hold key of the purchase.
     * @param array $params Checkout parameters, which take precedence over those stored with the hold key.
     * @param bool $skipexception Return false rather than throwing an exception if no session has been chosen.
     * @return stdClass|false A record from facetoface_sessions, with its dates.
     */
    public function getsession(?int $holdkeyid, array $params = [], bool $skipexception = false) {
        if ($this->instancetype == self::TYPE_SESSION) {
            return $this->load_session($this->instance);
        }

        $sessionid = $this->get_chosen_sessionid($params);

        if ($sessionid === null && !empty($holdkeyid)) {
            $holdkey = holdkey::get_record(['id' => $holdkeyid]);
            if (empty($holdkey)) {
                if ($skipexception) {
                    return false;
                }
                throw new \moodle_exception('error:incorrectcoursemodulesession', 'facetoface');
            }
            $sessionid = $this->get_chosen_sessionid((array) $holdkey->getparams());
        }

        if (empty($sessionid) || $sessionid == self::SESSION_CHOSEN_LATER) {
            if ($skipexception) {
                return false;
            }
            throw new \moodle_exception('error:incorrectcoursemodulesession', 'facetoface');
        }

        $session = $this->load_session($sessionid);
        if (empty($session) && !$skipexception) {
            throw new \moodle_exception('error:incorrectcoursemodulesession', 'facetoface');
        }

        return $session;
    }

    /**
     * Get the facetoface activity this benefit belongs to.
     *
     * @return stdClass A record from the facetoface table.
     */
    protected function get_facetoface(): stdClass {
        global $DB;

        if ($this->instancetype == self::TYPE_ACTIVITY) {
            $facetofaceid = $this->instance;
        } else {
            $facetofaceid = $DB->get_field('facetoface_sessions', 'facetoface', ['id' => $this->instance], MUST_EXIST);
        }

        return $DB->get_record('facetoface', ['id' => $facetofaceid], '*', MUST_EXIST);
    }

    /**
     * Describe a session's dates for display.
     *
     * @param stdClass $session A record from facetoface_sessions, with its dates.
     * @return string
     */
    protected static function describe_session_dates(stdClass $session): string {
        if (empty($session->datetimeknown) || empty($session->sessiondates)) {
            return get_string('wait-listed', 'facetoface');
        }

        $dates = [];
        foreach ($session->sessiondates as $date) {
            $dates[] = \mod_facetoface\session::get_readable_session_datetime($date);
        }

        return implode(', ', $dates);
    }

    /**
     * Get a session's location, if it has the standard location custom field.
     *
     * @param stdClass $session A record from facetoface_sessions.
     * @return string
     */
    protected static function get_session_location(stdClass $session): string {
        $customdata = facetoface_get_customfielddata($session->id);

        if (empty($customdata['location']->data)) {
            return '';
        }

        return format_string($customdata['location']->data);
    }

    /**
     * Get the name of the benefit.
     *
     * @param bool $userfacing Whether the name is for buyers rather than for administrators.
     * @return string
     */
    public function getbenefitname(bool $userfacing = false): string {
        $facetoface = $this->get_facetoface();
        [$course, $cm] = get_course_and_cm_from_instance($facetoface, 'facetoface');

        $a = (object) [
            'coursename' => format_string($course->fullname),
            'modname' => format_string($cm->name),
        ];

        if ($this->instancetype == self::TYPE_ACTIVITY) {
            return get_string($userfacing ? 'benefitname_activity_userfacing' : 'benefitname_activity', 'facetoface', $a);
        }

        $session = $this->getsession(null);
        if (empty($session)) {
            throw new \moodle_exception('error:incorrectcoursemodulesession', 'facetoface');
        }
        $a->sessiondates = self::describe_session_dates($session);
        $a->location = self::get_session_location($session);

        return get_string(empty($a->location) ? 'benefitname_session' : 'benefitname_session_location', 'facetoface', $a);
    }

    /**
     * Get a lock on a session, so that its places are not given out twice.
     *
     * @param int $sessionid The session.
     * @return \core\lock\lock|false
     */
    protected static function lock_session(int $sessionid) {
        $lockfactory = \core\lock\lock_config::get_lock_factory('mod_facetoface_commerce');
        return $lockfactory->get_lock('session_' . $sessionid, 10);
    }

    /**
     * Book the user into the session they bought a place in.
     *
     * If places were held for the purchase, one of them is used. Otherwise, for example when a voucher is redeemed
     * after the hold has been released, the session must still have room.
     *
     * @param int $userid The user to book.
     * @param int $start When the benefit starts.
     * @param int $end When the benefit ends.
     * @param int $purchaseruserid The user who made the purchase.
     * @param int $holdkey The hold key of the purchase, or 0.
     * @param array $params Checkout or voucher redemption parameters.
     * @param int|null $voucherredemptionid The voucher redemption, if any.
     * @return bool
     */
    public function grantbenefit(
        int $userid,
        int $start,
        int $end,
        int $purchaseruserid,
        int $holdkey,
        array $params = [],
        $voucherredemptionid = null
    ): bool {
        global $DB;

        $session = $this->getsession($holdkey, $params, true);
        if (empty($session)) {
            return false;
        }

        $facetoface = $DB->get_record('facetoface', ['id' => $session->facetoface], '*', MUST_EXIST);
        $course = $DB->get_record('course', ['id' => $facetoface->course], '*', MUST_EXIST);

        $lock = self::lock_session($session->id);
        if (!$lock) {
            return false;
        }

        try {
            $usedheldplace = !empty($holdkey) && holds::use_held_place($session->id, $holdkey);
            if (!$usedheldplace && holds::count_free_places($session) < 1) {
                return false;
            }

            if (!facetoface_enrol_user(context_course::instance($course->id), $course->id, $userid)) {
                return false;
            }

            // The place has been paid for, so it does not need a manager's approval.
            $facetoface->approvalreqd = 0;

            return (bool) facetoface_user_signup(
                $session,
                $facetoface,
                $course,
                '',
                MDL_F2F_BOTH,
                MDL_F2F_STATUS_BOOKED,
                $userid
            );
        } finally {
            $lock->release();
        }
    }

    /**
     * Extend the benefit. A booking has no duration, so there is nothing to do.
     *
     * @param int $userid The user whose benefit is being extended.
     * @param int $start When the benefit starts.
     * @param int $end When the benefit ends.
     * @param int $purchaseruserid The user who made the purchase.
     * @param int $holdkey The hold key of the purchase.
     * @param int|null $voucherredemptionid The voucher redemption, if any.
     */
    public function extendbenefit(
        int $userid,
        int $start,
        int $end,
        int $purchaseruserid,
        int $holdkey,
        $voucherredemptionid = null
    ) {
        // Nothing to do.
    }

    /**
     * Whether the user already has a place, so does not need to buy one.
     *
     * @param int $userid The user.
     * @param int|null $holdkeyid The hold key of the purchase, if any.
     * @param array $params Checkout parameters.
     * @return bool
     */
    public function benefitcurrentlypossessed(int $userid, ?int $holdkeyid = null, array $params = []): bool {
        $session = $this->getsession($holdkeyid, $params, true);

        if (!empty($session)) {
            $attendee = facetoface_get_attendee($session->id, $userid);
            if (!empty($attendee) && $attendee->statuscode >= MDL_F2F_STATUS_REQUESTED) {
                return true;
            }
        }

        // If people may only sign up for one session, a booking in any session counts.
        $facetoface = $this->get_facetoface();
        if (
            $facetoface->signuptype == MOD_FACETOFACE_SIGNUP_SINGLE
            && facetoface_get_user_submissions($facetoface->id, $userid)
        ) {
            return true;
        }

        return false;
    }

    /**
     * How many places are left to sell.
     *
     * @return int|null Null if the session is chosen at the point of purchase, so the number is not known.
     */
    public function unitsavailable(): ?int {
        if ($this->instancetype != self::TYPE_SESSION) {
            return null;
        }

        $session = $this->getsession(null, [], true);
        if (empty($session)) {
            return 0;
        }

        return holds::count_free_places($session);
    }

    /**
     * Whether a session can take another booking: it has not started and is visible.
     *
     * @param stdClass $session A record from facetoface_sessions, with its dates.
     * @return bool
     */
    protected static function session_is_bookable(stdClass $session): bool {
        if (empty($session->visible)) {
            return false;
        }

        return !($session->datetimeknown && facetoface_has_session_started($session, time()));
    }

    /**
     * Whether there are enough places left to sell.
     *
     * @param int $quantity The number of places wanted.
     * @param array $params Checkout parameters.
     * @return bool
     */
    public function benefitcurrentlyavailable(int $quantity = 1, array $params = []): bool {
        $session = $this->getsession(null, $params, true);

        if (!empty($session)) {
            return self::session_is_bookable($session) && holds::count_free_places($session) >= $quantity;
        }

        if ($this->instancetype == self::TYPE_ACTIVITY) {
            foreach (facetoface_get_sessions($this->instance) as $session) {
                if (self::session_is_bookable($session) && holds::count_free_places($session) >= $quantity) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Release the places held for a checkout that has been abandoned or has expired.
     *
     * @param int $holdkeyid The hold key.
     * @return bool
     */
    public function releaseheldresources(int $holdkeyid): bool {
        global $DB;

        if ($this->instancetype == self::TYPE_SESSION) {
            holds::set_places_held($this->instance, $holdkeyid, 0);
        } else {
            holds::release_sessions_for_hold_key(
                $DB->get_fieldset_select('facetoface_sessions', 'id', 'facetoface = ?', [$this->instance]),
                $holdkeyid
            );
        }

        return true;
    }

    /**
     * Hold places in the chosen session while the checkout is completed.
     *
     * Holding again with a different quantity resizes the hold. Nothing is held when the session will be chosen
     * when a voucher is redeemed.
     *
     * @param int $userid The user making the purchase.
     * @param array $params Checkout parameters.
     * @param int $holdkey The hold key of the checkout.
     * @return bool False if there are not enough places.
     */
    public function holdresources(int $userid, array $params, int $holdkey): bool {
        global $DB;

        if ($this->get_chosen_sessionid($params) === self::SESSION_CHOSEN_LATER) {
            return true;
        }

        // Throws an exception if no session has been chosen for an activity-level benefit.
        $session = $this->getsession($holdkey, $params);

        if (empty($session) || !self::session_is_bookable($session)) {
            return false;
        }

        $quantity = max(1, (int) ($params['quantity'] ?? 1));

        $lock = self::lock_session($session->id);
        if (!$lock) {
            return false;
        }

        try {
            // If the buyer has changed their mind about which session they want, let go of the old one.
            if ($this->instancetype == self::TYPE_ACTIVITY) {
                $othersessionids = $DB->get_fieldset_select(
                    'facetoface_sessions',
                    'id',
                    'facetoface = ? AND id <> ?',
                    [$this->instance, $session->id]
                );
                holds::release_sessions_for_hold_key($othersessionids, $holdkey);
            }

            if (holds::count_free_places($session, $holdkey) < $quantity) {
                return false;
            }

            holds::set_places_held($session->id, $holdkey, $quantity);
            return true;
        } finally {
            $lock->release();
        }
    }

    /**
     * Get the message shown when places could not be held.
     *
     * @return string
     */
    public function getfailedtoholdmessage() {
        return get_string('commercenocapacity', 'facetoface');
    }

    /**
     * Get the course the activity is in, which buyers must be enrolled in.
     *
     * @return array
     */
    public function getrelatedcourseids(): array {
        try {
            return [(int) $this->get_facetoface()->course];
        } catch (\dml_missing_record_exception $exception) {
            throw new \moodle_exception('Unable to find benefit instance: ' . $this->instance);
        }
    }

    /**
     * Get where to send the buyer after the purchase: the activity's list of sessions.
     *
     * @param int $holdkeyid The hold key of the purchase.
     * @param int|null $voucherredemptionid The voucher redemption, if any.
     * @return array The redirect's priority and URL.
     */
    public function getredirecturl(int $holdkeyid, $voucherredemptionid = null): array {
        return [20, new moodle_url('/mod/facetoface/view.php', ['f' => $this->get_facetoface()->id])];
    }

    /**
     * Get the session chosen on the payment form.
     *
     * @param object $data The submitted payment form.
     * @return array Checkout parameters.
     */
    public function extract_form_hook_fields(object $data): array {
        if ($this->instancetype != self::TYPE_ACTIVITY) {
            return [];
        }

        $name = integration::session_param_name($this->instance);
        return [$name => $data->{$name} ?? false];
    }

    /**
     * Add the choice of session to the payment form, for an activity-level benefit.
     *
     * @param MoodleQuickForm $form The payment form.
     * @param bool $forteam Whether places are being bought for a team, who may choose their own sessions.
     */
    public function paymentformhook(MoodleQuickForm $form, bool $forteam) {
        if ($this->instancetype != self::TYPE_ACTIVITY) {
            return;
        }

        $name = integration::session_param_name($this->instance);
        $header = 'benefitheader_' . $this->instance;

        $form->addElement('header', $header, $this->getbenefitname(true));
        $form->setExpanded($header);

        if ($forteam) {
            $form->addElement('radio', $name, '', get_string('allowusertochoose', 'local_commerce'), self::SESSION_CHOSEN_LATER);
        }

        $default = $forteam ? self::SESSION_CHOSEN_LATER : null;
        foreach (facetoface_get_sessions($this->instance) as $session) {
            if (!self::session_is_bookable($session) || holds::count_free_places($session) < 1) {
                continue;
            }

            $label = self::describe_session_dates($session);
            $location = self::get_session_location($session);
            if (!empty($location)) {
                $label .= \html_writer::empty_tag('br') . $location;
            }

            $form->addElement('radio', $name, '', $label, $session->id);
            if ($default === null) {
                $default = $session->id;
            }
        }

        $chosen = optional_param($name, null, PARAM_INT);
        if ($chosen !== null) {
            $default = $chosen;
        }

        if ($default !== null) {
            $form->setDefault($name, $default);
        }
        $form->setType($name, PARAM_INT);
    }

    /**
     * Get CSS selectors for the elements this handler adds to the payment form.
     *
     * @return array
     */
    public function paymentformelementcssselectors(): array {
        if ($this->instancetype != self::TYPE_ACTIVITY) {
            return [];
        }

        return ['fieldset[id^="id_benefitheader_' . $this->instance . '"]'];
    }

    /**
     * Whether a session still has to be chosen before the place can be booked.
     *
     * @param int|null $holdkeyid The hold key of the purchase.
     * @return bool
     */
    public function additionaltransactioninformationrequired(?int $holdkeyid): bool {
        return empty($this->getsession($holdkeyid, [], true));
    }
}
