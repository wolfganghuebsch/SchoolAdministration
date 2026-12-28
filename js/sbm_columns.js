/*
 * SchoolAdministration, Klassengeschäfte › Einrichten: rows of column title
 * and kind (Abhaken / Text / Text ohne Erinnerung) with + and −. A column
 * with entries keeps its kind (select disabled, kind in a hidden field). Uses the core wizard input
 * (ServiceFormWizardInput.js) like the subject rows of the Notenabfrage;
 * a new row gets no id (it is a new column).
 */
(function () {
    'use strict';
    if (window.xsaSbmColumns || typeof ilWizardInput === 'undefined') {
        return;
    }
    window.xsaSbmColumns = true;

    var wizard = $.extend({}, ilWizardInput, {
        tag_container: 'div.xsa-sbmcols',
        tag_row: 'div.wzdrow',
        tag_button: 'xsasbmcol',

        getRowFromEvent: function (e) {
            return $(e.target).closest(this.tag_row);
        },

        getContainerFromEvent: function (e) {
            return $(e.target).closest(this.tag_container);
        },

        cleanRow: function (row) {
            $(row).find('input:text').val('');
            $(row).find('input.xsa-sbmcol-id').val('');
            // a copy of a locked row is a new column: its kind can be chosen
            $(row).find('input.xsa-sbmcol-kind, .xsa-sbmcol-locked').remove();
            var select = $(row).find('select');
            select.prop('disabled', false).attr('name', select.attr('data-name')).prop('selectedIndex', 0);
        },

        reindexRows: function (rootel) {
            var that = this;
            $(rootel).find(this.tag_row).each(function (index) {
                $(this).find('input, select').each(function () {
                    if ($(this).attr('name')) {
                        that.handleId(this, 'name', index);
                    }
                    if ($(this).attr('data-name')) {
                        that.handleId(this, 'data-name', index);
                    }
                    $(this).attr('id', $(this).attr('id').replace(/_\d+_(id|title|kind|lock)$/, '_' + index + '_$1'));
                });
            });
        }
    });

    $(function () {
        wizard.init();
    });
})();
