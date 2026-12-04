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

/**
 * Places held in a session while a checkout is in progress.
 *
 * When someone starts to buy a place in a session, the place is held against the checkout's hold key so that
 * nobody else can take it before payment completes. Held places count against the session's capacity. The hold
 * is turned into a booking when the purchase completes, or released when the checkout is abandoned or expires.
 *
 * This class does not depend on local_commerce, so the capacity checks that use it work whether or not
 * local_commerce is installed. Without local_commerce nothing is ever held.
 *
 * @package    mod_facetoface
 * @author     Andrew Hancox <andrewdchancox@googlemail.com>
 * @author     Open Source Learning <enquiries@opensourcelearning.co.uk>
 * @copyright  2022 onwards Open Source Learning Ltd
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class holds {
    /** @var string The table holding the places. */
    const TABLE = 'facetoface_holds';

    /**
     * Count the places held in a session.
     *
     * @param int $sessionid The session.
     * @param int $excludeholdkey A hold key whose places should not be counted, or 0 to count all of them.
     * @return int
     */
    public static function count_held_places(int $sessionid, int $excludeholdkey = 0): int {
        global $DB;

        $sql = "SELECT COALESCE(SUM(quantity), 0)
                  FROM {" . self::TABLE . "}
                 WHERE sessionid = :sessionid
                   AND holdkey <> :holdkey";

        return (int) $DB->get_field_sql($sql, ['sessionid' => $sessionid, 'holdkey' => $excludeholdkey]);
    }

    /**
     * Count the places in a session that are neither booked nor held.
     *
     * @param \stdClass $session A record from the facetoface_sessions table.
     * @param int $excludeholdkey A hold key whose places should be treated as free, or 0.
     * @return int
     */
    public static function count_free_places(\stdClass $session, int $excludeholdkey = 0): int {
        global $CFG;
        require_once($CFG->dirroot . '/mod/facetoface/lib.php');

        $taken = facetoface_get_num_attendees($session->id) + self::count_held_places($session->id, $excludeholdkey);

        return max(0, $session->capacity - $taken);
    }

    /**
     * Count the places held in a session for a hold key.
     *
     * @param int $sessionid The session.
     * @param int $holdkey The hold key.
     * @return int
     */
    public static function count_places_held_for(int $sessionid, int $holdkey): int {
        global $DB;

        return (int) $DB->get_field(self::TABLE, 'quantity', ['sessionid' => $sessionid, 'holdkey' => $holdkey]);
    }

    /**
     * Set how many places are held in a session for a hold key.
     *
     * This does not check the session's capacity: the caller must have done that.
     *
     * @param int $sessionid The session.
     * @param int $holdkey The hold key.
     * @param int $quantity The number of places to hold. Zero releases them all.
     */
    public static function set_places_held(int $sessionid, int $holdkey, int $quantity): void {
        global $DB;

        $record = $DB->get_record(self::TABLE, ['sessionid' => $sessionid, 'holdkey' => $holdkey]);

        if ($quantity <= 0) {
            if ($record) {
                $DB->delete_records(self::TABLE, ['id' => $record->id]);
            }
            return;
        }

        $now = time();
        if ($record) {
            $record->quantity = $quantity;
            $record->timemodified = $now;
            $DB->update_record(self::TABLE, $record);
        } else {
            $DB->insert_record(self::TABLE, (object) [
                'sessionid' => $sessionid,
                'holdkey' => $holdkey,
                'quantity' => $quantity,
                'timecreated' => $now,
                'timemodified' => $now,
            ]);
        }
    }

    /**
     * Use up one place held for a hold key, as it is about to be turned into a booking.
     *
     * @param int $sessionid The session.
     * @param int $holdkey The hold key.
     * @return bool False if no place was held for the hold key.
     */
    public static function use_held_place(int $sessionid, int $holdkey): bool {
        $held = self::count_places_held_for($sessionid, $holdkey);

        if ($held < 1) {
            return false;
        }

        self::set_places_held($sessionid, $holdkey, $held - 1);
        return true;
    }

    /**
     * Release the places held for a hold key in the given sessions.
     *
     * @param int[] $sessionids The sessions.
     * @param int $holdkey The hold key.
     */
    public static function release_sessions_for_hold_key(array $sessionids, int $holdkey): void {
        global $DB;

        if (empty($sessionids)) {
            return;
        }

        [$insql, $params] = $DB->get_in_or_equal($sessionids, SQL_PARAMS_NAMED);
        $params['holdkey'] = $holdkey;
        $DB->delete_records_select(self::TABLE, "holdkey = :holdkey AND sessionid $insql", $params);
    }

    /**
     * Release every place held in the given sessions, for example because they are being deleted.
     *
     * @param int[] $sessionids The sessions.
     */
    public static function release_sessions(array $sessionids): void {
        global $DB;

        if (empty($sessionids)) {
            return;
        }

        [$insql, $params] = $DB->get_in_or_equal($sessionids);
        $DB->delete_records_select(self::TABLE, "sessionid $insql", $params);
    }
}
