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
 * Tests separate groups access in assistant evidence readers.
 *
 * @package   local_courseaiassistant
 * @copyright 2026 Nellie Deutsch
 * @license   https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_courseaiassistant;

use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Verifies the evidence available to a teacher assigned to one group.
 */
#[CoversClass(group_access::class)]
#[CoversClass(assignment_submission_content_resolver::class)]
#[CoversClass(participant_activity_state_resolver::class)]
#[CoversClass(quiz_question_evidence_resolver::class)]
#[CoversClass(course_content_reader::class)]
#[CoversClass(forum_evidence::class)]
final class group_access_test extends \advanced_testcase {
    /**
     * Create a restricted teacher and two students in different groups.
     *
     * @return array Course, teacher, students A and B, and groups A and B
     */
    private function create_grouped_course(): array {
        global $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course(['groupmode' => SEPARATEGROUPS]);
        $teacher = $generator->create_user();
        $studenta = $generator->create_user(['firstname' => 'Amira', 'lastname' => 'River']);
        $studentb = $generator->create_user(['firstname' => 'Beatrice', 'lastname' => 'Forest']);
        $generator->enrol_user($teacher->id, $course->id, 'teacher');
        $generator->enrol_user($studenta->id, $course->id, 'student');
        $generator->enrol_user($studentb->id, $course->id, 'student');

        $groupa = $generator->create_group(['courseid' => $course->id]);
        $groupb = $generator->create_group(['courseid' => $course->id]);
        $generator->create_group_member(['groupid' => $groupa->id, 'userid' => $teacher->id]);
        $generator->create_group_member(['groupid' => $groupa->id, 'userid' => $studenta->id]);
        $generator->create_group_member(['groupid' => $groupb->id, 'userid' => $studentb->id]);

        $roleid = $DB->get_field('role', 'id', ['shortname' => 'teacher'], MUST_EXIST);
        $context = \context_course::instance($course->id);
        assign_capability('moodle/site:accessallgroups', CAP_PROHIBIT, $roleid, $context->id, true);

        return [$course, $teacher, $studenta, $studentb, $groupa, $groupb];
    }

    public function test_assignment_and_participant_evidence_respect_separate_groups(): void {
        [$course, $teacher, $studenta, $studentb] = $this->create_grouped_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_assign');
        $assignment = $generator->create_instance([
            'course' => $course->id,
            'groupmode' => SEPARATEGROUPS,
            'assignsubmission_onlinetext_enabled' => 1,
        ]);
        $generator->create_submission([
            'cmid' => $assignment->cmid,
            'userid' => $studenta->id,
            'onlinetext' => 'Permitted assignment evidence',
        ]);
        $generator->create_submission([
            'cmid' => $assignment->cmid,
            'userid' => $studentb->id,
            'onlinetext' => 'Restricted assignment evidence',
        ]);

        $this->setUser($teacher);
        $context = \context_module::instance($assignment->cmid);
        self::assertTrue(has_capability('mod/assign:grade', $context));
        self::assertFalse(has_capability('moodle/site:accessallgroups', $context));

        $submissions = (new assignment_submission_content_resolver($course))->resolve('Summarize assignment submissions');
        self::assertSame([(int)$studenta->id], array_column($submissions['assignments'][0]['submissions'], 'userid'));
        $evidence = json_encode($submissions, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Permitted assignment evidence', $evidence);
        self::assertStringNotContainsString('Restricted assignment evidence', $evidence);

        $participants = (new participant_activity_state_resolver($course))->resolve('Which students submitted?');
        $evidence = json_encode($participants, JSON_THROW_ON_ERROR);
        self::assertContains((int)$studenta->id, array_column($participants['users'], 'userid'));
        self::assertNotContains((int)$studentb->id, array_column($participants['users'], 'userid'));
        self::assertNotEmpty($participants['activities']);
        self::assertStringNotContainsString('Beatrice Forest', $evidence);

        $this->setAdminUser();
        $unrestricted = (new assignment_submission_content_resolver($course))->resolve('Summarize assignment submissions');
        self::assertEqualsCanonicalizing(
            [(int)$studenta->id, (int)$studentb->id],
            array_column($unrestricted['assignments'][0]['submissions'], 'userid')
        );
    }

    public function test_quiz_attempt_evidence_respects_separate_groups(): void {
        [$course, $teacher, $studenta, $studentb] = $this->create_grouped_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_quiz');
        $quiz = $generator->create_instance(['course' => $course->id, 'groupmode' => SEPARATEGROUPS]);
        $generator->create_quiz_structure($quiz, [['Group evidence question', 1, 'truefalse']]);
        \mod_quiz\quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
        foreach ([$studenta, $studentb] as $student) {
            $this->setUser($student);
            $generator->create_attempt($quiz->id, $student->id);
        }

        $this->setUser($teacher);
        $result = (new quiz_question_evidence_resolver($course))->resolve('Show quiz attempts');
        self::assertSame([(int)$studenta->id], array_column($result['quizzes'][0]['attempts'], 'userid'));
    }

    public function test_forum_evidence_and_direct_discussion_respect_separate_groups(): void {
        [$course, $teacher, $studenta, $studentb, $groupa, $groupb] = $this->create_grouped_course();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_forum');
        $forum = $generator->create_instance(['course' => $course->id, 'groupmode' => SEPARATEGROUPS]);
        $discussiona = $generator->create_discussion([
            'course' => $course->id,
            'forum' => $forum->id,
            'userid' => $studenta->id,
            'groupid' => $groupa->id,
            'name' => 'Permitted forum evidence',
        ]);
        $discussionb = $generator->create_discussion([
            'course' => $course->id,
            'forum' => $forum->id,
            'userid' => $studentb->id,
            'groupid' => $groupb->id,
            'name' => 'Restricted forum evidence',
        ]);

        $this->setUser($teacher);
        $cm = get_fast_modinfo($course)->get_cm($forum->cmid);
        $reader = new course_content_reader($course);
        self::assertSame([(int)$discussiona->id], array_column($reader->read_forum($cm, $forum), 'id'));
        self::assertNotNull($reader->read_discussion($cm, $forum, $discussiona->id));
        self::assertNull($reader->read_discussion($cm, $forum, $discussionb->id));

        $gradingevidence = (new forum_evidence($course))->build_for_cm($cm);
        $evidence = json_encode($gradingevidence, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Permitted forum evidence', $evidence);
        self::assertStringNotContainsString('Restricted forum evidence', $evidence);
    }
}
