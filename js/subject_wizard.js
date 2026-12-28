/*
 * SchoolAdministration, Notenabfrage "Fächer": rows of subject and teacher
 * with + and −. Uses the core wizard input (ServiceFormWizardInput.js);
 * the core text wizard does not handle a select in the row, hence this
 * small extension.
 */
(function () {
    'use strict';
    if (window.xsaSubjectWizard || typeof ilWizardInput === 'undefined') {
        return;
    }
    window.xsaSubjectWizard = true;

    var wizard = $.extend({}, ilWizardInput, {
        tag_container: 'div.xsa-subjwzd',
        tag_row: 'div.wzdrow',
        tag_button: 'xsasubj',

        getRowFromEvent: function (e) {
            return $(e.target).closest(this.tag_row);
        },

        getContainerFromEvent: function (e) {
            return $(e.target).closest(this.tag_container);
        },

        cleanRow: function (row) {
            $(row).find('input:text').val('');
            $(row).find('select').prop('selectedIndex', 0);
        },

        reindexRows: function (rootel) {
            var that = this;
            $(rootel).find(this.tag_row).each(function (index) {
                $(this).find('input:text, select').each(function () {
                    that.handleId(this, 'name', index);
                    $(this).attr('id', $(this).attr('id').replace(/_\d+_(title|usr)$/, '_' + index + '_$1'));
                });
            });
        }
    });

    $(function () {
        wizard.init();
    });
})();
