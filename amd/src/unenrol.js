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
 * This module provides functionality to unenrol users from courses
 *
 * @module     tool_supporter/unenrol
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
define(['jquery', 'core/ajax', 'core/notification', 'core/templates'], function ($, Ajax, Notification, Templates) {
    var initialised = false;

    var refreshCourseDetails = function (courseid) {
        Ajax.call([{
            methodname: 'tool_supporter_get_course_info',
            args: { courseID: courseid },
        }])[0].done(function (data) {
            Templates.render('tool_supporter/course_detail', data).done(function (html, js) {
                $('[data-region="course_details"]').replaceWith(html);
                $('[data-region="course_details"]').show();
                Templates.runTemplateJS(js);
            }).fail(Notification.exception);
        }).fail(Notification.exception);
    };

    return {
        init: function () {
            if (initialised) {
                return;
            }
            initialised = true;

            $(document).on('click', '.tool_supporter-unenrol-user', function (e) {
                e.preventDefault();
                e.stopPropagation();
                var userid = $(this).data('userid');
                var courseid = $(this).data('courseid');

                Notification.confirm(
                    M.util.get_string('unenroltitle', 'tool_supporter'),
                    M.util.get_string('unenrolconfirm', 'tool_supporter'),
                    M.util.get_string('yes', 'moodle'),
                    M.util.get_string('no', 'moodle'),
                    function () {
                        Ajax.call([{
                            methodname: 'tool_supporter_unenrol_user_from_course',
                            args: { userid: userid, courseid: courseid },
                        }])[0].done(function () {
                            refreshCourseDetails(courseid);
                        }).fail(Notification.exception);
                    }
                );
            });
        }
    };
});