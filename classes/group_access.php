<?php

// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle. If not, see <https://www.gnu.org/licenses/>.

/**
 * Group visibility for AI Course Assistant evidence.
 *
 * @package   local_courseaiassistant
 * @copyright 2026 Nellie Deutsch
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_courseaiassistant;

/**
 * Applies Moodle's separate groups permissions to participant evidence.
 */
final class group_access {
    /**
     * Return permitted members by user ID, or null when group access is unrestricted.
     *
     * @param \stdClass $course Course record
     * @param \cm_info|null $cm Activity, when resolving activity evidence
     * @return array<int, int>|null
     */
    public static function allowed_members(\stdClass $course, ?\cm_info $cm = null): ?array {
        global $DB, $USER;

        $context = $cm ? \context_module::instance($cm->id) : \context_course::instance($course->id);
        $mode = $cm ? groups_get_activity_groupmode($cm) : groups_get_course_groupmode($course);
        if ($mode != SEPARATEGROUPS || has_capability('moodle/site:accessallgroups', $context)) {
            return null;
        }

        $groups = $cm ? groups_get_activity_allowed_groups($cm) : groups_get_all_groups($course->id, $USER->id);
        if (!$groups) {
            return [];
        }

        [$sql, $params] = $DB->get_in_or_equal(array_keys($groups));
        $members = $DB->get_fieldset_select('groups_members', 'DISTINCT userid', "groupid $sql", $params);
        return array_fill_keys(array_map('intval', $members), 1);
    }

    /**
     * Restrict records indexed by record ID that contain a userid field.
     *
     * @param array $records Evidence records
     * @param array|null $members Permitted members
     * @return array
     */
    public static function filter_records(array $records, ?array $members): array {
        if ($members === null) {
            return $records;
        }
        return array_filter($records, static fn(\stdClass $record): bool => isset($members[$record->userid]));
    }

    /**
     * Return a SQL condition for the visible forum discussion groups.
     *
     * @param \cm_info $cm Forum activity
     * @return array SQL fragment and its named parameters
     */
    public static function forum_group_sql(\cm_info $cm): array {
        global $DB;

        $context = \context_module::instance($cm->id);
        if (groups_get_activity_groupmode($cm) != SEPARATEGROUPS || has_capability('moodle/site:accessallgroups', $context)) {
            return ['', []];
        }

        $groups = array_keys(groups_get_activity_allowed_groups($cm));
        $groups[] = -1;
        $groups[] = 0;
        [$sql, $params] = $DB->get_in_or_equal($groups, SQL_PARAMS_NAMED, 'assistantgroup');
        return [" AND d.groupid $sql", $params];
    }

    /**
     * Read only forum posts visible to the current user.
     *
     * @param \cm_info $cm Forum activity
     * @param \stdClass $forum Forum record
     * @param \stdClass $discussion Discussion record
     * @return array
     */
    public static function forum_posts(\cm_info $cm, \stdClass $forum, \stdClass $discussion): array {
        global $CFG, $DB;

        if ($discussion->groupid > 0 && groups_get_activity_groupmode($cm) == SEPARATEGROUPS
                && !has_capability('moodle/site:accessallgroups', \context_module::instance($cm->id))
                && !array_key_exists($discussion->groupid, groups_get_activity_allowed_groups($cm))) {
            return [];
        }

        require_once($CFG->dirroot . '/mod/forum/lib.php');
        $posts = $DB->get_records('forum_posts', ['discussion' => $discussion->id], 'created ASC, id ASC');
        return array_filter(
            $posts,
            static fn(\stdClass $post): bool => forum_user_can_see_post($forum, $discussion, $post, null, $cm)
        );
    }
}
