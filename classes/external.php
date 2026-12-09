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

/**
 * This is the external API for the supporter plugin.
 *
 * @package    tool_supporter
 * @copyright  2019 Benedikt Schneider, Klara Saary
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace tool_supporter;

defined('MOODLE_INTERNAL') || die;

global $CFG;

require_once("$CFG->dirroot/course/lib.php");
require_once("$CFG->dirroot/user/lib.php");
require_once("$CFG->libdir/adminlib.php");
require_once($CFG->dirroot . '/course/externallib.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once("$CFG->dirroot/enrol/locallib.php");

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_value;
use core_external\external_single_structure;
use core_external\external_multiple_structure;
use invalid_parameter_exception;

/**
 * Class external defines several functions to prepare data for further use
 * @package tool_supporter
 * @copyright  2019 Benedikt Schneider, Klara Saary
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class external extends external_api {
    /**
     * Returns description of input parameters
     * @return external_function_parameters
     */
    public static function create_new_course_parameters() {
        return new external_function_parameters(
            [
                'shortname' => new external_value(PARAM_TEXT, 'The short name of the course to be created'),
                'fullname' => new external_value(PARAM_TEXT, 'The full name of the course to be created'),
                'visible' => new external_value(PARAM_BOOL, 'Toggles visibility of course'),
                'categoryid' => new external_value(PARAM_INT, 'ID of category the course should be created in'),
                'activateselfenrol' => new external_value(PARAM_BOOL, 'Toggles if self_enrolment should be activated'),
                'selfenrolpassword' => new external_value(PARAM_TEXT, 'Password of self enrolment'),
                'startdate' => new external_value(PARAM_TEXT, 'Course start date'),
                'enddate' => new external_value(PARAM_TEXT, 'Course end date'),
            ]
        );
    }

    /**
     * Wrap the core function to create a new course, e.g. activating self enrolment
     *
     * @param string $shortname
     * @param string $fullname
     * @param bool $visible
     * @param int $categoryid
     * @param bool $activateselfenrol
     * @param string $selfenrolpassword
     * @param int $startdate
     * @param int $enddate
     * @return array
     * @throws \coding_exception
     * @throws \dml_exception
     * @throws \moodle_exception
     * @throws \required_capability_exception
     * @throws \restricted_context_exception
     * @throws invalid_parameter_exception
     */
    public static function create_new_course(
        $shortname,
        $fullname,
        $visible,
        $categoryid,
        $activateselfenrol,
        $selfenrolpassword,
        $startdate,
        $enddate,
    ) {
        global $DB;

        $categorycontext = \context_coursecat::instance($categoryid);
        self::validate_context($categorycontext);
        \require_capability('moodle/course:create', $categorycontext);

        $array = [
            'shortname' => $shortname,
            'fullname' => $fullname,
            'visible' => $visible,
            'categoryid' => $categoryid,
            'activateselfenrol' => $activateselfenrol,
            'selfenrolpassword' => $selfenrolpassword,
            'startdate' => $startdate,
            'enddate' => $enddate,
        ];

        // Parameters validation.
        $params = self::validate_parameters(self::create_new_course_parameters(), $array);

        $data = new \stdClass();
        $data->shortname = $params['shortname'];
        $data->fullname = $params['fullname'];
        $data->category = $params['categoryid'];
        $data->visible = $params['visible'];

        if (trim($params['shortname']) == '') {
            throw new invalid_parameter_exception('Invalid short name');
        }
        if (trim($params['fullname']) == '') {
            throw new invalid_parameter_exception('Invalid full name');
        }
        if ($DB->record_exists('course', ['shortname' => $data->shortname])) {
            throw new invalid_parameter_exception('shortnametaken already taken');
        }

        // Convert string to date.
        $data->startdate = strtotime($params['startdate']);
        $data->enddate = strtotime($params['enddate']);

        $data->numsections = get_config('moodlecourse', 'numsections');
        $data->maxbytes = get_config('moodlecourse', 'maxbytes');
        $createdcourse = create_course($data);

        if ($activateselfenrol) {
            $selfenrolment = $DB->get_record("enrol", ['courseid' => $createdcourse->id, 'enrol' => 'self'], '*');

            if (empty($selfenrolment)) {
                // If self enrolment is NOT activated for new courses, add one.
                $plugin = enrol_get_plugin('self');
                $plugin->add_instance($createdcourse, ["password" => $selfenrolpassword,
                    "roleid" => get_config('enrol_self', 'roleid')]);
            } else {
                // If self enrolment is activated for new courses, activate and update it.
                $plugin = enrol_get_plugin('self');
                $plugin->update_instance($selfenrolment, (object) [
                    'status' => ENROL_INSTANCE_ENABLED,
                    'password' => $selfenrolpassword,
                ]);
            }
        }

        $returndata = [
            'id' => $createdcourse->id,
            'category' => $createdcourse->category,
            'fullname' => $createdcourse->fullname,
            'shortname' => $createdcourse->shortname,
            'startdate' => $createdcourse->startdate,
            'visible' => $createdcourse->visible,
            'timecreated' => $createdcourse->timecreated,
            'timemodified' => $createdcourse->timemodified,
        ];

        return $returndata;
    }

    /**
     * Specifies the return value
     * @return external_single_structure the created course
     */
    public static function create_new_course_returns() {
        return new external_single_structure(
            [
                'id' => new external_value(PARAM_INT, 'The id of the newly created course'),
                'category' => new external_value(PARAM_INT, 'The category of the newly created course'),
                'fullname' => new external_value(PARAM_TEXT, 'The fullname of the newly created course'),
                'shortname' => new external_value(PARAM_TEXT, 'The shortname of the newly created course'),
                'startdate' => new external_value(PARAM_INT, 'The startdate of the newly created course'),
                'visible' => new external_value(PARAM_BOOL, 'The visible of the newly created course'),
                'timecreated' => new external_value(PARAM_INT, 'The id of the newly created course'),
                'timemodified' => new external_value(PARAM_INT, 'The id of the newly created course'),
            ]
        );
    }

    // ------------------------------------------------------------------------------------------------------------------------

    /**
     * Returns description of input parameters
     * @return external_function_parameters
     */
    public static function enrol_user_into_course_parameters() {
        return new external_function_parameters(
            [
                'userid' => new external_value(PARAM_INT, 'The id of the user to be enrolled'),
                'courseid' => new external_value(PARAM_INT, 'The id of the course to be enrolled into'),
                'roleid' => new external_value(PARAM_INT, 'The id of the role the user should be enrolled with'),
            ]
        );
    }

    /**
     * Wrap the core function enrol_user_into_course.
     * Enrols a user into a course
     *
     * @param int $userid Id of the user to enrol
     * @param int $courseid Id of course to enrol into
     * @param int $roleid Id of the role with which the user should be enrolled
     *
     * @return array Course info user was enrolled to
     * @throws \moodle_exception
     * @throws \required_capability_exception
     * @throws \restricted_context_exception
     * @throws invalid_parameter_exception
     */
    public static function enrol_user_into_course($userid, $courseid, $roleid) {
        global $CFG;
        require_once("$CFG->dirroot/enrol/manual/externallib.php");

        $context = \context_course::instance($courseid);
        self::validate_context($context);

        $params = [
            'userid' => $userid,
            'courseid' => $courseid,
            'roleid' => $roleid,
        ];

        // Parameters validation.
        self::validate_parameters(self::enrol_user_into_course_parameters(), $params);

        $enrolment = ['courseid' => $courseid, 'userid' => $userid, 'roleid' => $roleid];
        $enrolments[] = $enrolment;
        // Check that the user has the permissions.
        \require_capability('moodle/course:view', $context);
        \require_capability('enrol/manual:enrol', $context);
        \enrol_manual_external::enrol_users($enrolments);

        $course = self::get_course_info($courseid);

        return $course;
    }

    /**
     * Specifies the return values
     *
     * @return external_single_structure returns a course
     */
    public static function enrol_user_into_course_returns() {
        return self::get_course_info_returns();
    }

    // ------------------------------------------------------------------------------------------------------------------------

    /**
     * Returns description of input parameters
     * @return external_function_parameters
     */
    public static function get_user_information_parameters() {
        return new external_function_parameters(
            [
                'userid' => new external_value(PARAM_INT, 'The id of the user'),
            ]
        );
    }

    /**
     * Wrap the core function get_user_information.
     *
     * Gets and transforms the information of the given user
     * @param int $userid The id of the user
     * @return array
     * @throws \coding_exception
     * @throws \dml_exception
     * @throws \required_capability_exception
     * @throws \restricted_context_exception
     * @throws invalid_parameter_exception
     */
    public static function get_user_information($userid) {
        global $DB, $CFG, $USER;

        $context = \context_system::instance();
        self::validate_context($context);
        if (isguestuser()) {
            throw new \require_login_exception('Guest access is not allowed');
        }
        \require_capability('moodle/user:viewalldetails', $context);
        \require_capability('moodle/site:viewuseridentity', $context);

        // Parameters validation.
        self::validate_parameters(self::get_user_information_parameters(), ['userid' => $userid]);

        $userinformation = user_get_users_by_id(['userid' => $userid]);

        $userinformationarray = [];
        $neverstring = get_string('never', 'moodle');
        foreach ($userinformation as $info) {
            // Example: Monday, 15-Aug-05 15:52:01 UTC.
            if ($info->timecreated == 0) {
                $info->timecreated = $neverstring;
            } else {
                $info->timecreated =
                    userdate($info->timecreated, get_string('strftimesecondsdatetimeshort', 'tool_supporter'));
            }
            if ($info->timemodified == 0) {
                $info->timemodified = $neverstring;
            } else {
                $info->timemodified =
                    userdate($info->timemodified, get_string('strftimesecondsdatetimeshort', 'tool_supporter'));
            }
            if ($info->currentlogin == 0) {
                $info->currentlogin = $neverstring;
            } else {
                $info->currentlogin =
                    userdate($info->currentlogin, get_string('strftimesecondsdatetimeshort', 'tool_supporter'));
            }
            // Cast as an array.
            $userinformationarray[] = (array)$info;
        }
        $data['userinformation'] = $userinformationarray[0]; // We only retrieved one user.

        $usercourses = enrol_get_users_courses($userid, false, $fields = '*');

        $categories = $DB->get_records(
            "course_categories",
            null,
            'sortorder ASC',
            'id, name, parent, depth, path'
        );
        // Used for unenrolling users.
        $userenrolmentrecords = $DB->get_records_sql(
            'SELECT ue.id, ue.enrolid, e.courseid FROM {user_enrolments} ue
       JOIN {enrol} e ON e.id = ue.enrolid WHERE ue.userid = ?',
            [$userid]
        );

        $userenrolments = [];
        foreach ($userenrolmentrecords as $record) {
            $userenrolments[$record->courseid][] = $record;
        }

        $data['uniquelevelones'] = [];
        $data['uniqueleveltwoes'] = [];
        $data['uniquelevelthrees'] = [];
        $data['uniquelevelfours'] = [];
        $data['uniquelevelfives'] = [];
        $coursesarray = [];
        foreach ($usercourses as $course) {
            if ($course->category != 0) {
                $category = $categories[$course->category];
                $patharray = explode("/", $category->path);
                if (isset($patharray[1])) {
                    // Support multilang course categories.
                    $patharray[1] = \core_external\util::format_string($categories[$patharray[1]]->name, $context);
                    $course->level_one = $patharray[1];
                    array_push($data['uniquelevelones'], $patharray[1]);
                } else {
                    $course->level_one = "";
                }

                if (isset($patharray[2])) {
                    // Support multilang course categories.
                    $patharray[2] = \core_external\util::format_string($categories[$patharray[2]]->name, $context);
                    $course->level_two = $patharray[2];
                    array_push($data['uniqueleveltwoes'], $patharray[2]);
                } else {
                    $course->level_two = "";
                }

                if (isset($patharray[3])) {
                    // Support multilang course categories.
                    $patharray[3] = \core_external\util::format_string($categories[$patharray[3]]->name, $context);
                    $course->level_three = $patharray[3];
                    array_push($data['uniquelevelthrees'], $patharray[3]);
                } else {
                    $course->level_three = "";
                }

                if (isset($patharray[4])) {
                    // Support multilang course categories.
                    $patharray[4] = \core_external\util::format_string($categories[$patharray[4]]->name, $context);
                    $course->level_four = $patharray[4];
                    array_push($data['uniquelevelfours'], $patharray[4]);
                } else {
                    $course->level_four = "";
                }

                if (isset($patharray[5])) {
                    // Support multilang course categories.
                    $patharray[5] = \core_external\util::format_string($categories[$patharray[5]]->name, $context);
                    $course->level_five = $patharray[5];
                    array_push($data['uniquelevelfives'], $patharray[5]);
                } else {
                    $course->level_five = "";
                }

                // Get the used Roles the user is enrolled as (teacher, student, ...).
                $coursecontext = \context_course::instance($course->id);
                $usedroles = get_user_roles($coursecontext, $userid, false);
                $allroles = role_fix_names(get_all_roles($coursecontext), $coursecontext, ROLENAME_ALIAS);

                $course->roles = [];
                foreach ($usedroles as $role) {
                    if (isset($allroles[$role->roleid])) {
                        $course->roles[] = $allroles[$role->roleid]->localname;
                    }
                }

                // Used for unenrolling users.
                $enrolments = [];
                $canunenrol = false;
                foreach ($userenrolments[$course->id] ?? [] as $enrolment) {
                    $instance = $DB->get_record('enrol', ['id' => $enrolment->enrolid], '*', MUST_EXIST);
                    $plugin = enrol_get_plugin($instance->enrol);
                    $allowunenrol = $plugin->allow_unenrol($instance);
                    if ($allowunenrol) {
                        $canunenrol = true;
                    }
                    $enrolments[] = [
                        'id' => $enrolment->id,
                        'name' => $plugin->get_instance_name($instance),
                        'canunenrol' => $allowunenrol,
                    ];
                }
                $course->enrolments = $enrolments;
                $course->canunenrol = $canunenrol;
                $course->userid = $userid;

                // Support multilang course fullnames.
                $course->fullname = \core_external\util::format_string($course->fullname, $context);

                $coursesarray[] = (array)$course;
            }
        }
        $data['userscourses'] = $coursesarray;

        // Filters should only appear once in the dropdown-menus.
        $data['uniquelevelones'] = array_filter(array_unique($data['uniquelevelones']));
        $data['uniqueleveltwoes'] = array_filter(array_unique($data['uniqueleveltwoes']));
        $data['uniquelevelthrees'] = array_filter(array_unique($data['uniquelevelthrees']));
        $data['uniquelevelfours'] = array_filter(array_unique($data['uniquelevelfours']));
        $data['uniquelevelfives'] = array_filter(array_unique($data['uniquelevelfives']));

        $context = \context_system::instance();
        if (\has_capability('moodle/user:loginas', $context)) {
            $link = $CFG->wwwroot . "/course/loginas.php?id=1&user=" . $data['userinformation']['id'] . "&sesskey="
                . $USER->sesskey;
            $data['loginaslink'] = $link;
        } else {
            $data['loginaslink'] = false;
        }

        $link = $CFG->wwwroot . "/user/profile.php?id=" . $data['userinformation']['id'];
        $data['profilelink'] = $link;

        $link = $CFG->wwwroot . "/admin/user.php?delete=" . $data['userinformation']['id'] . "&sesskey=" . $USER->sesskey;
        $data['deleteuserlink'] = $link;

        $link = $CFG->wwwroot . "/user/editadvanced.php?id=" . $data['userinformation']['id'];
        $data['edituserlink'] = $link;

        $link = $CFG->wwwroot . "/message/notificationpreferences.php?userid=" . $data['userinformation']['id'];
        $data['usernotificationpreferenceslink'] = $link;

        $data['wwwroot'] = $CFG->wwwroot;

        if (\has_capability('moodle/user:update', $context)) {
            $data['isallowedtoupdateusers'] = true;
        } else {
            $data['isallowedtoupdateusers'] = false;
        }

        $data['config'] = [
            'showusername' => get_config('tool_supporter', 'user_details_showusername'),
            'showidnumber' => get_config('tool_supporter', 'user_details_showidnumber'),
            'showfirstname' => get_config('tool_supporter', 'user_details_showfirstname'),
            'showlastname' => get_config('tool_supporter', 'user_details_showlastname'),
            'showmailadress' => get_config('tool_supporter', 'user_details_showmailadress'),
            'showtimecreated' => get_config('tool_supporter', 'user_details_showtimecreated'),
            'showtimemodified' => get_config('tool_supporter', 'user_details_showtimemodified'),
            'showcurrentlogin' => get_config('tool_supporter', 'user_details_showcurrentlogin'),
            'showsuspension' => get_config('tool_supporter', 'user_details_showsuspension'),
            'showauthtype' => get_config('tool_supporter', 'user_details_showauthtype'),
        ];

        // Get level labels.
        $labels = get_config('tool_supporter', 'level_labels');
        $count = 1; // Root is level 0, so we begin at 1.
        foreach (explode(';', $labels) as $label) {
            $data['label_level_' . $count] = \core_external\util::format_string($label, $context);
            // Each label will be available under {{label_level_0}}, {{label_level_1}}, etc.
            $count++;
        }

        $data['showlevel1'] = get_config('tool_supporter', 'course_table_showlevel1');
        $data['showlevel2'] = get_config('tool_supporter', 'course_table_showlevel2');
        $data['showlevel3'] = get_config('tool_supporter', 'course_table_showlevel3');
        $data['showlevel4'] = get_config('tool_supporter', 'course_table_showlevel4');
        $data['showlevel5'] = get_config('tool_supporter', 'course_table_showlevel5');

        return [$data];
    }

    /**
     * Specifies the return values
     *
     * @return external_multiple_structure the user's courses and information
     */
    public static function get_user_information_returns() {
        return new external_multiple_structure(new external_single_structure([
            'userinformation' => new external_single_structure([
                'id' => new external_value(PARAM_INT, 'id of the user'),
                'username' => new external_value(PARAM_TEXT, 'username of the user'),
                'firstname' => new external_value(PARAM_TEXT, 'firstname of the user'),
                'lastname' => new external_value(PARAM_TEXT, 'lastname of the user'),
                'email' => new external_value(PARAM_TEXT, 'email of the user'),
                'timecreated' => new external_value(PARAM_TEXT, 'timecreated of the user as date'),
                'timemodified' => new external_value(PARAM_TEXT, 'timemodified of the user as date'),
                'currentlogin' => new external_value(PARAM_TEXT, 'last login of the user as date'),
                'lang' => new external_value(PARAM_TEXT, 'lang of the user'),
                'auth' => new external_value(PARAM_TEXT, 'auth of the user'),
                'idnumber' => new external_value(PARAM_TEXT, 'idnumber of the user'),
                'suspended' => new external_value(PARAM_BOOL, 'suspension of the user'),
            ]),
            'config' => new external_single_structure(( [
                'showusername' => new external_value(PARAM_BOOL, "Show username of user in user details"),
                'showidnumber' => new external_value(PARAM_BOOL, "Show idnumber of user in user details"),
                'showfirstname' => new external_value(PARAM_BOOL, "Show first name of user in user details"),
                'showlastname' => new external_value(PARAM_BOOL, "Show last name of user in user details"),
                'showmailadress' => new external_value(PARAM_BOOL, "Show mail adress of user in user details"),
                'showtimecreated' => new external_value(PARAM_BOOL, "Show time created of user in user details"),
                'showtimemodified' => new external_value(PARAM_BOOL, "Show time modified of user in user details"),
                'showcurrentlogin' => new external_value(PARAM_BOOL, "Show last login of user in user details"),
                'showsuspension' => new external_value(PARAM_BOOL, "Show suspension status of user in user details"),
                'showauthtype' => new external_value(PARAM_BOOL, "Show auth type of user in user details"),
            ])),
            'userscourses' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'id of course'),
                'category' => new external_value(PARAM_INT, 'category id of the course'),
                'shortname' => new external_value(PARAM_TEXT, 'short name of the course'),
                'fullname' => new external_value(PARAM_TEXT, 'long name of the course'),
                'startdate' => new external_value(PARAM_INT, 'starting date of the course'),
                'visible' => new external_value(PARAM_INT, 'Is the course visible'),
                'level_one' => new external_value(PARAM_TEXT, 'the parent category name of the course'),
                'level_two' => new external_value(PARAM_TEXT, 'the direct name of the course category'),
                'level_three' => new external_value(PARAM_TEXT, 'the name of level 3 category'),
                'level_four' => new external_value(PARAM_TEXT, 'the name of level 4 category'),
                'level_five' => new external_value(PARAM_TEXT, 'the name of level 5 category'),
                'roles' => new external_multiple_structure(new external_value(PARAM_TEXT, 'array with roles for each course')),
                'enrolments' => new external_multiple_structure(
                    new external_single_structure([
                        'id' => new external_value(PARAM_INT, 'id of a user enrolment'),
                        'name' => new external_value(PARAM_TEXT, 'name of this enrolment method'),
                        'canunenrol' => new external_value(PARAM_BOOL, 'Can this enrolment be manually removed?'),
                    ])
                ),
                'canunenrol' => new external_value(PARAM_BOOL, 'Can the user be unenrolled from at least one method?'),
                'userid' => new external_value(PARAM_INT, 'id of the user (for unenrol actions)'),
                // Additional information which could be added: idnumber, sortorder, defaultgroupingid, groupmode, groupmodeforce,
                // And: ctxid, ctxpath, ctsdepth, ctxinstance, ctxlevel.
            ])),
            'loginaslink' => new external_value(PARAM_TEXT, 'The link to login as the user', VALUE_OPTIONAL),
            'profilelink' => new external_value(PARAM_TEXT, 'The link to the users profile page'),
            'edituserlink' => new external_value(PARAM_TEXT, 'The link to edit the user'),
            'usernotificationpreferenceslink' => new external_value(
                PARAM_TEXT,
                'The link to edit the user\'s notification preferences'
            ),
            'deleteuserlink' => new external_value(PARAM_TEXT, 'The link to delete the user, confirmation required'),
            'uniquelevelones' => new external_multiple_structure(
                new external_value(PARAM_TEXT, 'array with unique first level categories')
            ),
            'uniqueleveltwoes' => new external_multiple_structure(
                new external_value(PARAM_TEXT, 'array with unique second level categories')
            ),
            'uniquelevelthrees' => new external_multiple_structure(
                new external_value(PARAM_TEXT, 'array with unique third level categories')
            ),
            'uniquelevelfours' => new external_multiple_structure(
                new external_value(PARAM_TEXT, 'array with unique fourth level categories')
            ),
            'uniquelevelfives' => new external_multiple_structure(
                new external_value(PARAM_TEXT, 'array with unique fifth level categories')
            ),
            'isallowedtoupdateusers' => new external_value(PARAM_BOOL, "Is the user allowed to update users' globally?"),
            'wwwroot' => new external_value(PARAM_TEXT, "Root URL of this moodle instance"),
            // For now, it is limited to 5 levels and this implementation is ugly.
            'label_level_1' => new external_value(PARAM_TEXT, 'label of first level', VALUE_OPTIONAL),
            'label_level_2' => new external_value(PARAM_TEXT, 'label of second level', VALUE_OPTIONAL),
            'label_level_3' => new external_value(PARAM_TEXT, 'label of third level', VALUE_OPTIONAL),
            'label_level_4' => new external_value(PARAM_TEXT, 'label of fourth level', VALUE_OPTIONAL),
            'label_level_5' => new external_value(PARAM_TEXT, 'label of fifth level', VALUE_OPTIONAL),

            'showlevel1' => new external_value(PARAM_BOOL, "Config setting if level 1 should be displayed"),
            'showlevel2' => new external_value(PARAM_BOOL, "Config setting if level 2 should be displayed"),
            'showlevel3' => new external_value(PARAM_BOOL, "Config setting if level 3 should be displayed"),
            'showlevel4' => new external_value(PARAM_BOOL, "Config setting if level 4 should be displayed"),
            'showlevel5' => new external_value(PARAM_BOOL, "Config setting if level 5 should be displayed"),
        ]));
    }

    // ------------------------------------------------------------------------------------------------------------------------

    /**
     * Returns description of input parameters
     * @return external_function_parameters
     */
    public static function get_users_parameters() {
        return new external_function_parameters(
            []
        );
    }

    /**
     * Wrapper for core function get_users
     * Gets every moodle user
     */
    public static function get_users() {
        global $DB;

        $systemcontext = \context_system::instance();
        self::validate_context($systemcontext);
        \require_capability('moodle/site:viewparticipants', $systemcontext);
        \require_capability('moodle/site:viewuseridentity', $systemcontext);
        \require_capability('moodle/user:viewalldetails', $systemcontext);
        $data = [];
        if (get_config('tool_supporter', 'user_table_excludesuspended')) {
            $data['users'] = $DB->get_records(
                'user',
                ['deleted' => '0', 'suspended' => 0],
                null,
                'id, idnumber, username, firstname, lastname, email, auth'
            );
        } else {
            $data['users'] = $DB->get_records(
                'user',
                ['deleted' => '0'],
                null,
                'id, idnumber, username, firstname, lastname, email, auth'
            );
        }
        foreach ($data['users'] as $user) {
            // Some users (e.g. archived ones) may have no authentication method set.
            $user->auth = $user->auth ?? '';
        }
        return $data;
    }

    /**
     * Specifies return value
     *
     * @return external_single_structure of array of users
     **/
    public static function get_users_returns() {
        return new external_single_structure(
            [
                'users' => new external_multiple_structure(
                    new external_single_structure(
                        [
                            'id' => new external_value(PARAM_INT, 'id of user'),
                            'idnumber' => new external_value(PARAM_TEXT, 'idnumber of user'),
                            'username' => new external_value(PARAM_TEXT, 'username of user'),
                            'firstname' => new external_value(PARAM_TEXT, 'firstname of user'),
                            'lastname' => new external_value(PARAM_TEXT, 'lastname of user'),
                            'email' => new external_value(PARAM_TEXT, 'email adress of user'),
                            'auth' => new external_value(PARAM_TEXT, 'authentication method of user'),
                        ]
                    )
                ),
            ]
        );
    }

    // ------------------------------------------------------------------------------------------------------------------------

    /**
     * Returns description of input parameters
     * @return external_function_parameters
     */
    public static function get_courses_parameters() {
        return new external_function_parameters(
            []
        );
    }
    /**
     * Wrapper for core function get_courses
     *
     * Gets every moodle course
     */
    public static function get_courses() {
        global $DB;

        self::validate_parameters(self::get_courses_parameters(), []);
        $context = \context_system::instance();
        self::validate_context($context);
        // Is the closest to the needed capability. Is used in /course/management.php.
        \require_capability('moodle/course:viewhiddencourses', $context);

        $viewhiddencategories = get_config('tool_supporter', 'course_table_viewhiddenscat');
        if ($viewhiddencategories) {
            $categories = $DB->get_records(
                "course_categories",
                [],
                'sortorder ASC',
                'id, name, parent, depth, path'
            );
        } else {
            // Only show visible categories.
            $categories = $DB->get_records(
                "course_categories",
                ["visible" => "1"],
                'sortorder ASC',
                'id, name, parent, depth, path'
            );
        }

        $viewhiddencourses = get_config('tool_supporter', 'course_table_viewhiddenscourses');
        if ($viewhiddencourses) {
            $courses = $DB->get_records(
                "course",
                null,
                '',
                'id, shortname, fullname, visible, category, startdate'
            );
        } else {
            // Only show visible courses.
            $courses = $DB->get_records(
                "course",
                ["visible" => "1"],
                '',
                'id, shortname, fullname, visible, category, startdate'
            );
        }

        $coursesarray = [];
        foreach ($courses as $course) {
            if ($course->category != 0) {
                $category = $categories[$course->category];
                $patharray = explode("/", $category->path);
                if (isset($patharray[1])) {
                    // Support multilang course categories.
                    $patharray[1] = \core_external\util::format_string($categories[$patharray[1]]->name, $context);
                    $course->level_one = $patharray[1];
                } else {
                    $course->level_one = "";
                }
                if (isset($patharray[2])) {
                    // Support multilang course categories.
                    $patharray[2] = \core_external\util::format_string($categories[$patharray[2]]->name, $context);
                    $course->level_two = $patharray[2];
                } else {
                    $course->level_two = "";
                }
                if (isset($patharray[3])) {
                    // Support multilang course categories.
                    $patharray[3] = \core_external\util::format_string($categories[$patharray[3]]->name, $context);
                    $course->level_three = $patharray[3];
                } else {
                    $course->level_three = "";
                }
                if (isset($patharray[4])) {
                    // Support multilang course categories.
                    $patharray[4] = \core_external\util::format_string($categories[$patharray[4]]->name, $context);
                    $course->level_four = $patharray[4];
                } else {
                    $course->level_four = "";
                }
                if (isset($patharray[5])) {
                    // Support multilang course categories.
                    $patharray[5] = \core_external\util::format_string($categories[$patharray[5]]->name, $context);
                    $course->level_five = $patharray[5];
                } else {
                    $course->level_five = "";
                }

                // Support multilang course fullnames.
                $course->fullname = \core_external\util::format_string($course->fullname, $context);

                // Support multilang course shortnames / clean raw value.
                $course->shortname = \core_external\util::format_string($course->shortname, $context);

                // Convert timestamp to readable format.
                $course->startdate = userdate(
                    $course->startdate,
                    get_string('strftimesecondsdatetimeshort', 'tool_supporter')
                );

                $coursesarray[] = (array)$course;
            }
        }
        $data['courses'] = $coursesarray;

        $data['uniquelevelones'] = [];
        $data['uniqueleveltwoes'] = [];
        $data['uniquelevelthrees'] = [];
        $data['uniquelevelfours'] = [];
        $data['uniquelevelfives'] = [];
        foreach ($categories as $category) {
            if ($category->depth == 1) {
                // Support multilang course categories.
                array_push($data['uniquelevelones'], \core_external\util::format_string($category->name, $context));
            }
            if ($category->depth == 2) {
                // Support multilang course categories.
                array_push($data['uniqueleveltwoes'], \core_external\util::format_string($category->name, $context));
            }
            if ($category->depth == 3) {
                // Support multilang course categories.
                array_push($data['uniquelevelthrees'], \core_external\util::format_string($category->name, $context));
            }
            if ($category->depth == 4) {
                // Support multilang course categories.
                array_push($data['uniquelevelfours'], \core_external\util::format_string($category->name, $context));
            }
            if ($category->depth == 5) {
                // Support multilang course categories.
                array_push($data['uniquelevelfives'], \core_external\util::format_string($category->name, $context));
            }
        }

        // Filters should only appear once in the dropdown-menus.
        $data['uniquelevelones'] = array_filter(array_unique($data['uniquelevelones']));
        $data['uniqueleveltwoes'] = array_filter(array_unique($data['uniqueleveltwoes']));
        $data['uniquelevelthrees'] = array_filter(array_unique($data['uniquelevelthrees']));
        $data['uniquelevelfours'] = array_filter(array_unique($data['uniquelevelfours']));
        $data['uniquelevelfives'] = array_filter(array_unique($data['uniquelevelfives']));

        // Get level labels.
        $labels = get_config('tool_supporter', 'level_labels');
        $count = 1; // Root is level 0, so we begin at 1.
        foreach (explode(';', $labels) as $label) {
            $data['label_level_' . $count] = \core_external\util::format_string($label, $context);
            // Each label will be available under {{label_level_0}}, {{label_level_1}}, etc.
            $count++;
        }

        $data['searchname'] = get_string('searchcourses', 'tool_supporter');
        $data['refreshname'] = get_string('refreshcourses', 'tool_supporter');
        $data['showstartdate'] = get_config('tool_supporter', 'course_table_showstartdate');
        $data['showshortname'] = get_config('tool_supporter', 'course_table_showshortname');
        $data['showfullname'] = get_config('tool_supporter', 'course_table_showfullname');
        $data['showlevel1'] = get_config('tool_supporter', 'course_table_showlevel1');
        $data['showlevel2'] = get_config('tool_supporter', 'course_table_showlevel2');
        $data['showlevel3'] = get_config('tool_supporter', 'course_table_showlevel3');
        $data['showlevel4'] = get_config('tool_supporter', 'course_table_showlevel4');
        $data['showlevel5'] = get_config('tool_supporter', 'course_table_showlevel5');
        $data['showvisible'] = get_config('tool_supporter', 'course_table_showvisibility');

        return $data;
    }

    /**
     * Specifies return values
     *
     * @return external_single_structure of array of courses
     */
    public static function get_courses_returns() {
        return new external_single_structure([
            'courses' => new external_multiple_structure(
                new external_single_structure(
                    [
                        'id' => new external_value(PARAM_INT, 'id of course'),
                        'shortname' => new external_value(PARAM_TEXT, 'shortname of course'),
                        'fullname' => new external_value(PARAM_TEXT, 'course name'),
                        'level_two' => new external_value(PARAM_RAW, 'parent category'),
                        'level_one' => new external_value(PARAM_RAW, 'course category'),
                        'level_three' => new external_value(PARAM_RAW, 'the name of level 3 category'),
                        'level_four' => new external_value(PARAM_RAW, 'the name of level 4 category'),
                        'level_five' => new external_value(PARAM_RAW, 'the name of level 5 category'),
                        'visible' => new external_value(PARAM_INT, 'Is the course visible'),
                        'startdate' => new external_value(PARAM_TEXT, 'startdate of course as readable date format'),
                    ]
                )
            ),
            'uniquelevelones' => new external_multiple_structure(
                new external_value(PARAM_TEXT, 'array with unique category names of all first levels')
            ),
            'uniqueleveltwoes' => new external_multiple_structure(
                new external_value(PARAM_TEXT, 'array with unique category names of all second levels')
            ),
            'uniquelevelthrees' => new external_multiple_structure(
                new external_value(PARAM_TEXT, 'array with unique third level categories')
            ),
            'uniquelevelfours' => new external_multiple_structure(
                new external_value(PARAM_TEXT, 'array with unique fourth level categories')
            ),
            'uniquelevelfives' => new external_multiple_structure(
                new external_value(PARAM_TEXT, 'array with unique fifth level categories')
            ),
            // For now, it is limited to 5 levels and this implementation is ugly.
            'label_level_1' => new external_value(PARAM_TEXT, 'label of first level', VALUE_OPTIONAL),
            'label_level_2' => new external_value(PARAM_TEXT, 'label of second level', VALUE_OPTIONAL),
            'label_level_3' => new external_value(PARAM_TEXT, 'label of third level', VALUE_OPTIONAL),
            'label_level_4' => new external_value(PARAM_TEXT, 'label of fourth level', VALUE_OPTIONAL),
            'label_level_5' => new external_value(PARAM_TEXT, 'label of fifth level', VALUE_OPTIONAL),

            'searchname' => new external_value(PARAM_TEXT, 'search field text'),
            'refreshname' => new external_value(PARAM_TEXT, 'refresh button hover text'),

            'showstartdate'  => new external_value(PARAM_BOOL, "Setting if course startdate should be displayed"),
            'showshortname' => new external_value(PARAM_BOOL, "Config setting if courses shortname should be displayed"),
            'showfullname' => new external_value(PARAM_BOOL, "Config setting if courses fullname should be displayed"),
            'showlevel1' => new external_value(PARAM_BOOL, "Config setting if level 1 should be displayed"),
            'showlevel2' => new external_value(PARAM_BOOL, "Config setting if level 2 should be displayed"),
            'showlevel3' => new external_value(PARAM_BOOL, "Config setting if level 3 should be displayed"),
            'showlevel4' => new external_value(PARAM_BOOL, "Config setting if level 4 should be displayed"),
            'showlevel5' => new external_value(PARAM_BOOL, "Config setting if level 5 should be displayed"),
            'showvisible' => new external_value(PARAM_BOOL, "Config setting if courses visible status should be displayed"),

        ]);
    }

    // ------------------------------------------------------------------------------------------------------------------------

    /**
     * Returns description of input parameters
     * @return external_function_parameters
     */
    public static function get_course_info_parameters() {
        return new external_function_parameters(
            [
                'courseID' => new external_value(PARAM_INT, 'id of course you want to show'),
            ]
        );
    }

    /**
     * Wrapper of core function get_course_info
     *
     * Accumulates and transforms course data to be displayed
     *
     * @param int $courseid Id of the course which needs to be displayed
     * @return array
     * @throws \coding_exception
     * @throws \dml_exception
     * @throws \moodle_exception
     * @throws \required_capability_exception
     * @throws \restricted_context_exception
     * @throws invalid_parameter_exception
     */
    public static function get_course_info($courseid) {
        global $DB, $CFG;

        // Check parameters.
        $params = self::validate_parameters(self::get_course_info_parameters(), ['courseID' => $courseid]);
        $courseid = $params['courseID'];

        $coursecontext = \context_course::instance($courseid);
        self::validate_context($coursecontext);
        // Is the user allowed to change course_settings?
        \require_capability('moodle/course:view', $coursecontext);

        // Get information about the course.
        $select = "SELECT c.id, c.shortname, c.fullname, c.visible, c.timecreated, c.startdate, cat.path
                     FROM {course} c
                     JOIN {course_categories} cat ON c.category = cat.id
                    WHERE c.id = :courseid";
        $coursedetails = $DB->get_record_sql($select, ['courseid' => $courseid]);
        $coursedetails = (array)$coursedetails;
        if ($coursedetails['timecreated'] == 0) {
            $coursedetails['timecreated'] = get_string('never', 'moodle');
        } else {
            $coursedetails['timecreated'] =
                userdate($coursedetails['timecreated'], get_string('strftimesecondsdatetimeshort', 'tool_supporter'));
            // Convert timestamp to readable format.
        }
        // Convert timestamp to readable format.
        $coursedetails['startdate'] =
            userdate($coursedetails['startdate'], get_string('strftimesecondsdatetimeshort', 'tool_supporter'));
        // Support course multilang fullnames.
        $coursedetails['fullname'] = \core_external\util::format_string($coursedetails['fullname'], $coursecontext);

        // Get whole course-path.
        // Extract IDs from path and remove empty values by using array_filter.
        $parentcategoriesids = array_filter(explode('/', $coursedetails['path']));

        // Select the name of all parent categories.
        $parentcatnames = $DB->get_records_list('course_categories', 'id', $parentcategoriesids, null, 'id,name');
        $pathcategories = [];
        foreach ($parentcategoriesids as $catid) {
            if (isset($parentcatnames[$catid])) {
                // Support multilang course categories.
                $pathcategories[] = \core_external\util::format_string($parentcatnames[$catid]->name, $coursecontext);
            }
        }
        $coursedetails['level_one'] = $pathcategories[0];
        isset($pathcategories[1]) ? $coursedetails['level_two'] = $pathcategories[1] : $coursedetails['level_two'] = "";
        isset($pathcategories[2]) ? $coursedetails['level_three'] = $pathcategories[2] : $coursedetails['level_three'] = "";
        isset($pathcategories[3]) ? $coursedetails['level_four'] = $pathcategories[3] : $coursedetails['level_four'] = "";
        isset($pathcategories[4]) ? $coursedetails['level_five'] = $pathcategories[4] : $coursedetails['level_five'] = "";
        $coursedetails['path'] = implode('/', $pathcategories);

        // How many students are enrolled in the course?
        $coursedetails['enrolledUsers'] = \count_enrolled_users($coursecontext, $withcapability = '', $groupid = '0');

        // Get assignable roles in the course.
        $usedrolesincourse = get_assignable_roles($coursecontext);

        // Which roles are used and how many users have this role?
        $roles = [];
        $rolesincourse = [];

        foreach ($usedrolesincourse as $rid => $rname) {
            // Support multilang roles.
            $rolename = \core_external\util::format_string($rname, $coursecontext);
            $rolenumber = \count_role_users($rid, $coursecontext);
            if ($rolenumber != 0) {
                $roles[] = ['roleName' => $rolename, 'roleNumber' => $rolenumber];
                $rolesincourse[] = $rolename;
            }
        }
        asort($rolesincourse);

        // Get userinformation about users in course.
        $usersraw = \get_enrolled_users(
            $coursecontext,
            $withcapability = '',
            $groupid = 0,
            $userfields = 'u.id,u.username,u.firstname, u.lastname',
            '',
            0,
            0
        );
        $users = [];
        $userenrolmentrecords = $DB->get_records_sql(
            'SELECT ue.id, ue.userid, ue.enrolid FROM {user_enrolments} ue
       JOIN {enrol} e ON e.id = ue.enrolid WHERE e.courseid = ?',
            [$courseid]
        );

        $userenrolments = [];
        foreach ($userenrolmentrecords as $record) {
            $userenrolments[$record->userid][] = $record;
        }
        foreach ($usersraw as $u) {
            $u = (array)$u;

            $userlastaccess = $DB->get_field(
                'user_lastaccess',
                'timeaccess',
                ['courseid' => $courseid, 'userid' => $u['id']]
            );

            if ($userlastaccess == 0) {
                $u['lastaccess'] = get_string('never', 'moodle');
            } else {
                $u['lastaccess'] = date('Y-m-d H:i:s', $userlastaccess);
                $u['lastaccess'] = userdate($userlastaccess, get_string('strftimesecondsdatetimeshort', 'tool_supporter'));
            }

            // Find user specific roles, but without parent context (no global roles).
            // A user can have the same role assigned multiple times (e.g. via different
            // enrolment methods), so deduplicate by roleid.
            $rolesofuser = get_user_roles($coursecontext, $u['id'], false);
            $userroles = [];
            foreach ($rolesofuser as $role) {
                $userroles[$role->roleid] = $usedrolesincourse[$role->roleid];
            }
            $u['roles'] = array_values($userroles);

            $enrolments = [];
            $canunenrol = false;
            foreach ($userenrolments[$u['id']] ?? [] as $enrolment) {
                $instance = $DB->get_record('enrol', ['id' => $enrolment->enrolid], '*', MUST_EXIST);
                $plugin = enrol_get_plugin($instance->enrol);
                $allowunenrol = $plugin->allow_unenrol($instance);
                if ($allowunenrol) {
                    $canunenrol = true;
                }
                $enrolments[] = [
                    'id' => $enrolment->id,
                    'name' => $plugin->get_instance_name($instance),
                    'canunenrol' => $allowunenrol,
                ];
            }
            $u['enrolments'] = $enrolments;
            $u['canunenrol'] = $canunenrol;

            $users[] = $u;
        }

        // Get Activities in course.
        $activities = [];
        $modinfo = get_fast_modinfo($courseid);
        $cms = $modinfo->get_cms();
        foreach ($cms as $cm) {
            $section = \get_section_name($courseid, $cm->sectionnum);
            $activity = [
                'section' => \core_external\util::format_string($section, $coursecontext),
                'activity' => get_string('pluginname', $cm->modname),
                'name' => \core_external\util::format_string($cm->name, $coursecontext),
                'visible' => $cm->visible,
            ];
            $activities[] = $activity;
        }

        // Get Enrolment Methods in course.
        $enrolmentmethods = [];
        $instances = enrol_get_instances($courseid, false);
        $plugins = enrol_get_plugins(false);
        // Iterate through enrol plugins and add to the display table.
        foreach ($instances as $instance) {
            $plugin = $plugins[$instance->enrol];

            // Only expose the enrolment password if the current user is allowed to configure this method.
            if (\has_capability('enrol/' . $instance->enrol . ':config', $coursecontext)) {
                $enrolmentmethod['password'] = $instance->password;
            } else {
                $enrolmentmethod['password'] = '';
            }

            $enrolmentmethod['methodname'] = $plugin->get_instance_name($instance);
            $enrolmentmethod['enabled'] = false;
            if (!enrol_is_enabled($instance->enrol) || $instance->status != ENROL_INSTANCE_ENABLED) {
                $enrolmentmethod['enabled'] = true;
            }

            $enrolmentmethod['users_count'] = $DB->count_records('user_enrolments', ['enrolid' => $instance->id]);
            $enrolmentmethods[] = $enrolmentmethod;
        }

        // Get links for navigation.
        $settingslink = $CFG->wwwroot . "/course/edit.php?id=" . $courseid;
        if (\has_capability('moodle/course:delete', $coursecontext)) {
            $deletelink = $CFG->wwwroot . "/course/delete.php?id=" . $courseid;
        } else {
            $deletelink = false;
        }

        if (\has_capability('moodle/course:update', \context_system::instance())) {
            $capupdatecourse = true;
        } else {
            $capupdatecourse = false;
        }

        $courselink = $CFG->wwwroot . "/course/view.php?id=" . $courseid;

        $links = [
            'settingslink' => $settingslink,
            'deletelink' => $deletelink,
            'courselink' => $courselink,
        ];
        $data = [
            'courseDetails' => (array)$coursedetails,
            'rolesincourse' => (array)$rolesincourse,
            'roles' => (array)$roles,
            'users' => (array)$users,
            'activities' => (array)$activities,
            'links' => $links,
            'enrolmentMethods' => (array)$enrolmentmethods,
            'isallowedtoupdatecourse' => $capupdatecourse,
            'wwwroot' => $CFG->wwwroot,
        ];

        $data['config'] = [
            'showshortname' => get_config('tool_supporter', 'course_details_showshortname'),
            'showfullname'  => get_config('tool_supporter', 'course_details_showfullname'),
            'showvisible'  => get_config('tool_supporter', 'course_details_showvisible'),
            'showpath'  => get_config('tool_supporter', 'course_details_showpath'),
            'showtimecreated'  => get_config('tool_supporter', 'course_details_showtimecreated'),
            'showusersamount'  => get_config('tool_supporter', 'course_details_showusersamount'),
            'showrolesandamount'  => get_config('tool_supporter', 'course_details_showrolesandamount'),
            'showid'  => get_config('tool_supporter', 'course_details_showid'),
            'showstartdate'  => get_config('tool_supporter', 'course_details_showstartdate'),
        ];

        return (array)$data;
    }

    /**
     * Specifies return values
     * @return external_single_structure a course with additional information
     */
    public static function get_course_info_returns() {
        return new external_single_structure([
            'courseDetails' => new external_single_structure([
                'id' => new external_value(PARAM_INT, 'id of course'),
                'shortname' => new external_value(PARAM_RAW, 'shortname of course'),
                'fullname' => new external_value(PARAM_RAW, 'course name'),
                'visible' => new external_value(PARAM_BOOL, 'Is the course visible?'),
                'path' => new external_value(PARAM_RAW, 'path to course'),
                'enrolledUsers' => new external_value(PARAM_INT, 'number of users, without teachers'),
                'timecreated' => new external_value(PARAM_TEXT, 'time the course was created as readable date format'),
                'startdate' => new external_value(PARAM_TEXT, 'startdate of course as readable date format'),
                'level_one' => new external_value(PARAM_TEXT, 'first level of the course'),
                'level_two' => new external_value(PARAM_TEXT, 'second level of the course'),
                'level_three' => new external_value(PARAM_TEXT, 'third level of the course'),
                'level_four' => new external_value(PARAM_TEXT, 'fourth level of the course'),
                'level_five' => new external_value(PARAM_TEXT, 'fifth level of the course'),
            ]),
            'config' => new external_single_structure(( [
                'showshortname' => new external_value(PARAM_BOOL, "Config setting if courses shortname should be displayed"),
                'showfullname' => new external_value(PARAM_BOOL, "Config setting if courses fullname should be displayed"),
                'showvisible' => new external_value(PARAM_BOOL, "Config setting if courses visible status should be displayed"),
                'showpath' => new external_value(PARAM_BOOL, "Config setting if courses path should be displayed"),
                'showtimecreated' => new external_value(PARAM_BOOL, "Config setting if courses timecreated should be displayed"),
                'showusersamount' => new external_value(PARAM_BOOL, "Setting if courses total amount of users should be displayed"),
                'showrolesandamount' => new external_value(PARAM_BOOL, "Setting if courses roles and their amount are displayed"),
                'showid'  => new external_value(PARAM_BOOL, "Setting if course id shoud be displayed"),
                'showstartdate'  => new external_value(PARAM_BOOL, "Setting if course startdate should be displayed"),
            ])),
            'rolesincourse' => new external_multiple_structure(new external_value(PARAM_TEXT, 'array with roles used in course')),
            'roles' => new external_multiple_structure(
                new external_single_structure([
                    'roleName' => new external_value(PARAM_RAW, 'name of one role in course'),
                    'roleNumber' => new external_value(PARAM_INT, 'number of participants with role = roleName'),
                ])
            ),
            'users' => new external_multiple_structure(
                new external_single_structure([
                    'id' => new external_value(PARAM_INT, 'id of user'),
                    'username' => new external_value(PARAM_RAW, 'name of user'),
                    'firstname' => new external_value(PARAM_RAW, 'firstname of user'),
                    'lastname' => new external_value(PARAM_RAW, 'lastname of user'),
                    'lastaccess' => new external_value(PARAM_RAW, 'lastaccess of the user to the course'),
                    'roles' => new external_multiple_structure(new external_value(PARAM_TEXT, 'array with roles for each user')),
                    'enrolments' => new external_multiple_structure(
                        new external_single_structure([
                            'id' => new external_value(PARAM_INT, 'id of a user enrolment'),
                            'name' => new external_value(PARAM_TEXT, 'name of this enrolment method'),
                            'canunenrol' => new external_value(PARAM_BOOL, 'Can this enrolment be manually removed?'),
                        ])
                    ),
                    'canunenrol' => new external_value(PARAM_BOOL, 'Can the user be unenrolled from at least one method?'),
                ])
            ),
            'activities' => new external_multiple_structure(
                new external_single_structure([
                    'section' => new external_value(PARAM_RAW, 'Name of section, in which the activity appears'),
                    'activity' => new external_value(PARAM_RAW, 'kind of activity'),
                    'name' => new external_value(PARAM_RAW, 'Name of this activity'),
                    'visible' => new external_value(PARAM_INT, 'Is the activity visible? 1: yes, 0: no'),
                ])
            ),
            'links' => new external_single_structure([
                'settingslink' => new external_value(PARAM_RAW, 'link to the settings of the course'),
                'deletelink' => new external_value(PARAM_RAW, 'link to delete the course if allowed, '
                    . 'additional affirmation needed afterwards', VALUE_OPTIONAL),
                'courselink' => new external_value(PARAM_RAW, 'link to the course'),
            ]),
            'enrolmentMethods' => new external_multiple_structure(
                new external_single_structure([
                    'methodname' => new external_value(PARAM_TEXT, 'Name of the enrolment method'),
                    'enabled' => new external_value(PARAM_BOOL, 'Is method enabled'),
                    'users_count' => new external_value(PARAM_INT, 'Amount of users enrolled with this method'),
                    'password' => new external_value(PARAM_TEXT, 'Password for enrolment method'),
                ])
            ),
            'isallowedtoupdatecourse' => new external_value(PARAM_BOOL, "Is the user allowed to update the course globally?"),
            'wwwroot' => new external_value(PARAM_TEXT, "Root URL of this moodle instance"),
        ]);
    }

    // ------------------------------------------------------------------------------------------------------------------------

    /**
     * Returns description of input parameters
     * @return external_function_parameters
     */
    public static function get_assignable_roles_parameters() {
        return new external_function_parameters([
            'courseID' => new external_value(PARAM_INT, 'id of course you want to show'),
        ]);
    }

    /**
     * Wrapper for core function get_assignable_roles
     *
     * @param int $courseid Id of the course the roles are present
     * @return array
     * @throws \dml_exception
     * @throws \required_capability_exception
     * @throws \restricted_context_exception
     * @throws invalid_parameter_exception
     */
    public static function get_assignable_roles($courseid) {
        global $CFG, $PAGE;

        $coursecontext = \context_course::instance($courseid);
        self::validate_context($coursecontext);

        // Is the user at least allowed to view the course? The actual enrol capability
        // is re-checked when the enrol action is triggered (issue #110).
        \require_capability('moodle/course:view', $coursecontext);

        // Parameter validation.
        self::validate_parameters(self::get_course_info_parameters(), ['courseID' => $courseid]);

        // Get assignable roles in the course.
        require_once($CFG->dirroot . '/enrol/locallib.php');
        $course = get_course($courseid);
        $manager = new \course_enrolment_manager($PAGE, $course);
        $usedroles = $manager->get_assignable_roles();

        $count = 0;
        $arrayofroles = [];
        foreach ($usedroles as $roleid => $rolename) {
            $arrayofroles[$count]['id'] = $roleid;
            $arrayofroles[$count]['name'] = $rolename;
            $count++;
        }

        // Put the student role in first place.
        $studentrole = array_values(get_archetype_roles('student'))[0];
        $count = 0;
        foreach ($arrayofroles as $role) {
            if ($role['id'] == $studentrole->id) {
                unset($arrayofroles[$count]);
                array_unshift($arrayofroles, $role);
            }
            $count++;
        }

        $data = [
            'assignableRoles' => (array)$arrayofroles,
        ];

        return $data;
    }

    /**
     * Specifies return parameters
     * @return external_single_structure the assignable Roles
     */
    public static function get_assignable_roles_returns() {
        return new external_single_structure([
            'assignableRoles' => new external_multiple_structure(
                new external_single_structure([
                    'id' => new external_value(PARAM_INT, 'id of the role'),
                    'name' => new external_value(PARAM_RAW, 'Name of the role'),
                ])
            ),
        ]);
    }

    // ------------------------------------------------------------------------------------------------------------------------

    /**
     * Returns description of input parameters
     * @return external_function_parameters
     */
    public static function toggle_course_visibility_parameters() {
        return new external_function_parameters([
            'courseID' => new external_value(PARAM_INT, 'id of course'),
        ]);
    }

    /**
     * Wrapper for core function toggle_course_visibility
     *
     * @param int $courseid Id of the course which is to be toggled
     * @return array
     * @throws \coding_exception
     * @throws \dml_exception
     * @throws \moodle_exception
     * @throws \required_capability_exception
     * @throws \restricted_context_exception
     * @throws invalid_parameter_exception
     */
    public static function toggle_course_visibility($courseid) {

        $coursecontext = \context_course::instance($courseid);
        self::validate_context($coursecontext);
        // Is the user allowed to change course_settings?
        \require_capability('moodle/course:update', $coursecontext);

        // Checking parameters.
        self::validate_parameters(self::toggle_course_visibility_parameters(), ['courseID' => $courseid]);
        // Security checks.
        $coursecontext = \context_course::instance($courseid);
        self::validate_context($coursecontext);
        // Is the user allowed to change the visibility?
        \require_capability('moodle/course:visibility', $coursecontext);

        $course = self::get_course_info($courseid);
        // Second parameter is the desired visibility value.
        course_change_visibility($courseid, !($course['courseDetails']['visible']));
        $course['courseDetails']['visible'] = !$course['courseDetails']['visible'];

        return $course;
    }

    /**
     * Specifies return parameters
     * @return external_single_structure a course with toggled visibility
     */
    public static function toggle_course_visibility_returns() {
        return self::get_course_info_returns();
    }

    // ------------------------------------------------------------------------------------------------------------------------

    /**
     * Returns description of input parameters
     * @return external_function_parameters
     */
    public static function get_settings_parameters() {
        return new external_function_parameters([]);
    }

    /**
     * Wrapper for core function toggleCourseVisibility
     *
     * @return array: See return-function
     * @throws \dml_exception
     * @throws \restricted_context_exception
     * @throws invalid_parameter_exception
     */
    public static function get_settings() {

        $systemcontext = \context_system::instance();
        self::validate_context($systemcontext);
        // Require at least the baseline capability used throughout this tool.
        \require_capability('moodle/course:viewhiddencourses', $systemcontext);

        $data = [
            'tool_supporter_user_details_pagelength' => get_config('tool_supporter', 'user_details_pagelength'),
            'tool_supporter_user_details_order' => get_config('tool_supporter', 'user_details_order'),
            'tool_supporter_course_details_pagelength' => get_config('tool_supporter', 'course_details_pagelength'),
            'tool_supporter_course_details_order' => get_config('tool_supporter', 'course_details_order'),
            'tool_supporter_user_table_pagelength' => get_config('tool_supporter', 'user_table_pagelength'),
            'tool_supporter_user_table_order' => get_config('tool_supporter', 'user_table_order'),
            'tool_supporter_course_table_pagelength' => get_config('tool_supporter', 'course_table_pagelength'),
            'tool_supporter_course_table_order' => get_config('tool_supporter', 'course_table_order'),
        ];
        return $data;
    }

    /**
     * Specifies return parameters
     * @return external_single_structure a course with toggled visibility
     */
    public static function get_settings_returns() {
        return new external_function_parameters([
            'tool_supporter_user_details_pagelength' => new external_value(PARAM_INT, 'Amount shown per page as set in settings'),
            'tool_supporter_user_details_order' => new external_value(PARAM_TEXT, 'Sorting of ID-Column, either ASC or DESC '),
            'tool_supporter_course_details_pagelength' => new external_value(PARAM_INT, 'Amount shown per page as set in settings'),
            'tool_supporter_course_details_order' => new external_value(PARAM_TEXT, 'Sorting of ID-Column, either ASC or DESC '),
            'tool_supporter_user_table_pagelength' => new external_value(PARAM_INT, 'Amount shown per page as set in settings'),
            'tool_supporter_user_table_order' => new external_value(PARAM_TEXT, 'Sorting of ID-Column, either ASC or DESC '),
            'tool_supporter_course_table_pagelength' => new external_value(PARAM_INT, 'Amount shown per page as set in settings'),
            'tool_supporter_course_table_order' => new external_value(PARAM_TEXT, 'Sorting of ID-Column, either ASC or DESC '),
        ]);
    }


    // ------------------------------------------------------------------------------------------------------------------------

    /**
     * Returns description of input parameters
     * @return external_function_parameters
     */
    public static function duplicate_course_parameters() {
        return new external_function_parameters(
            [
                'courseid' => new external_value(PARAM_INT, 'id of course you want to be duplicated and then shown'),
            ]
        );
    }

    /**
     * Wrapper for core function toggleCourseVisibility
     *
     * @param int $courseid Id of the course
     * @return array: See return-function
     * @throws \dml_exception
     * @throws \restricted_context_exception
     * @throws invalid_parameter_exception
     */
    public static function duplicate_course($courseid) {
        global $DB;
        // Check parameters.
        $params = self::validate_parameters(self::duplicate_course_parameters(), ['courseid' => $courseid]);
        $courseid = $params['courseid'];

        $coursecontext = \context_course::instance($courseid);
        self::validate_context($coursecontext);
        \require_capability('moodle/course:create', \context_system::instance());

        $oldcourse = get_course($courseid);
        $oldcourse = (array)$oldcourse;

        $newcategoryid = $oldcourse["category"];
        $newvisible = $oldcourse["visible"];
        $newfullname = $oldcourse["fullname"] . " - duplicated";

        // Iterate up until we find a shortname that is not taken, to avoid shortnametaken.
        $i = 1;
        do {
            $newshortname = $oldcourse['shortname'] . ' - duplicated ' . $i++;
        } while ($DB->record_exists('course', ['shortname' => $newshortname]));

        $options = [
            ['name' => 'activities', 'value' => 1],
            ['name' => 'blocks', 'value' => 1],
            ['name' => 'filters', 'value' => 1],
            ['name' => 'users', 'value' => 0],
            ['name' => 'role_assignments', 'value' => 0],
            ['name' => 'comments', 'value' => 0],
            ['name' => 'userscompletion', 'value' => 0],
            ['name' => 'logs', 'value' => 0],
            ['name' => 'grade_histories', 'value' => 0],
        ];

        $newcourse = \core_course_external::duplicate_course(
            $courseid,
            $newfullname,
            $newshortname,
            $newcategoryid,
            $newvisible,
            $options
        );

        return $newcourse;
    }

    /**
     * Specifies return parameters
     * @return external_single_structure a course with toggled visibility
     */
    public static function duplicate_course_returns() {
        return new external_single_structure(
            [
                'id'       => new external_value(PARAM_INT, 'course id'),
                'shortname' => new external_value(PARAM_TEXT, 'short name'),
            ]
        );
    }
    // ------------------------------------------------------------------------------------------------------------------------

    /**
     * Returns description of input parameters
     * @return external_function_parameters
     */
    public static function unenrol_user_from_course_parameters() {
        return new external_function_parameters(
            [
                'userid' => new external_value(PARAM_INT, 'id of the user to unenrol'),
                'courseid' => new external_value(PARAM_INT, 'id of the course to unenrol from'),
            ]
        );
    }

    /**
     * Unenrols a user from a course using all of their enrolment methods.
     *
     * @param int $userid Id of the user to unenrol
     * @param int $courseid Id of the course to unenrol from
     * @return array
     * @throws \dml_exception
     * @throws \required_capability_exception
     * @throws \restricted_context_exception
     * @throws invalid_parameter_exception
     */
    public static function unenrol_user_from_course($userid, $courseid) {
        global $DB;

        $params = self::validate_parameters(
            self::unenrol_user_from_course_parameters(),
            ['userid' => $userid, 'courseid' => $courseid]
        );
        $userid = $params['userid'];
        $courseid = $params['courseid'];

        $coursecontext = \context_course::instance($courseid);
        self::validate_context($coursecontext);
        \require_capability('enrol/manual:unenrol', $coursecontext);

        $userenrolments = $DB->get_records_sql(
            'SELECT ue.id, ue.enrolid FROM {user_enrolments} ue
               JOIN {enrol} e ON e.id = ue.enrolid WHERE e.courseid = ? AND ue.userid = ?',
            [$courseid, $userid]
        );

        $removedcount = 0;
        foreach ($userenrolments as $enrolment) {
            $instance = $DB->get_record('enrol', ['id' => $enrolment->enrolid], '*', MUST_EXIST);
            $plugin = enrol_get_plugin($instance->enrol);
            if ($plugin->allow_unenrol($instance)) {
                $plugin->unenrol_user($instance, $userid);
                $removedcount++;
            }
        }

        return ['success' => true, 'removedcount' => $removedcount];
    }

    /**
     * Specifies the return values
     *
     * @return external_single_structure
     */
    public static function unenrol_user_from_course_returns() {
        return new external_single_structure([
            'success' => new external_value(PARAM_BOOL, 'Was the operation successful'),
            'removedcount' => new external_value(PARAM_INT, 'Number of enrolments removed'),
        ]);
    }
}
