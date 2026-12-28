/*
 * SchoolAdministration, Schüler*innen › Tabelle bearbeiten: completes
 * js/grade_grid.js (keys, paste, marks). Only changed cells are sent (so
 * a big table stays below the input limit of PHP), "Ganze Spalte
 * ändern" shows only the value fields its action needs, the tick box in
 * the header ticks all rows.
 */
(function () {
    'use strict';
    if (window.xsaDataGrid) {
        return;
    }
    window.xsaDataGrid = true;

    function toggleFields(select) {
        var tools = select.closest('.xsa-grid-tools');
        if (!tools) {
            return;
        }
        Array.prototype.forEach.call(tools.querySelectorAll('[data-xsa-for]'), function (group) {
            var show = group.getAttribute('data-xsa-for').split(' ').indexOf(select.value) >= 0;
            group.hidden = !show;
            group.style.display = show ? '' : 'none';
        });
    }

    document.addEventListener('change', function (event) {
        if (event.target && event.target.id === 'xsa_grid_action') {
            toggleFields(event.target);
        }
    });
    document.addEventListener('DOMContentLoaded', function () {
        var select = document.getElementById('xsa_grid_action');
        if (select) {
            toggleFields(select);
        }
    });

    // tick box in the header: all rows
    document.addEventListener('change', function (event) {
        var box = event.target;
        if (box && box.classList && box.classList.contains('xsa-sel-all')) {
            var table = box.closest('table');
            Array.prototype.forEach.call(table.querySelectorAll('input.xsa-sel-row'), function (row) {
                row.checked = box.checked;
            });
        }
    });

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form.querySelector || !form.querySelector('table.xsa-data-grid')) {
            return;
        }
        Array.prototype.forEach.call(form.querySelectorAll('table.xsa-data-grid input.xsa-grade'), function (input) {
            if (input.value === input.defaultValue) {
                input.disabled = true;
            }
        });
    });
}());
