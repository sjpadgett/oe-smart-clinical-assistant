/**
 * Closes the patient when OpenEMR's dialog closes.
 *
 * The dialog removes the app's frame without telling the app, so the page submits its own Close
 * form as it goes away. In a tab of its own the app can't tell a reload from closing, so there the
 * patient stays open until Close or the end of the sign-in.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @link      https://github.com/sjpadgett/oe-smart-clinical-assistant
 * @author    Jerry Padgett
 * @copyright Copyright (c) 2026 Jerry Padgett
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
(function () {
    'use strict';

    const form = document.querySelector('form[action="close.php"]');
    if (!form || window.self === window.top) {
        return;
    }
    // Set when the app itself is moving to another of its pages, such as after Refresh.
    let staying = false;
    document.addEventListener('submit', function () {
        staying = true;
    });
    document.addEventListener('click', function (event) {
        const link = event.target.closest('a[href]');
        staying = staying || (link !== null && link.target === '');
    });
    window.addEventListener('pagehide', function () {
        if (!staying) {
            navigator.sendBeacon(form.action, new FormData(form));
        }
    });
}());
