(function () {
    'use strict';

    var form = document.getElementById('ttn-sms-campaign-form');
    if (!form) {
        return;
    }

    var controls = document.getElementById('ttn-sms-controls');
    var search = document.getElementById('ttn-sms-search');
    var count = document.getElementById('ttn-sms-selected-count');
    var error = document.getElementById('ttn-sms-selection-error');
    var json = document.getElementById('ttn-sms-recipient-json');
    var rows = Array.prototype.slice.call(form.querySelectorAll('.ttn-sms-recipient'));
    var checkboxes = Array.prototype.slice.call(form.querySelectorAll('.ttn-sms-recipient-check'));

    controls.hidden = false;

    function updateCount() {
        var selected = checkboxes.filter(function (checkbox) { return checkbox.checked; });
        var hiddenCount = selected.filter(function (checkbox) {
            return checkbox.closest('.ttn-sms-recipient').hidden;
        }).length;
        count.textContent = selected.length + ' selected' + (hiddenCount ? ' (' + hiddenCount + ' hidden)' : '');
        if (selected.length) {
            error.textContent = '';
        }
    }

    search.addEventListener('input', function () {
        var query = search.value.trim().toLowerCase();
        rows.forEach(function (row) {
            row.hidden = row.textContent.toLowerCase().indexOf(query) === -1;
        });
        updateCount();
    });

    document.getElementById('ttn-sms-select-visible').addEventListener('click', function () {
        rows.forEach(function (row) {
            if (!row.hidden) {
                row.querySelector('.ttn-sms-recipient-check').checked = true;
            }
        });
        updateCount();
    });

    document.getElementById('ttn-sms-clear').addEventListener('click', function () {
        checkboxes.forEach(function (checkbox) { checkbox.checked = false; });
        updateCount();
    });

    checkboxes.forEach(function (checkbox) {
        checkbox.addEventListener('change', updateCount);
    });

    form.addEventListener('submit', function (event) {
        var selected = checkboxes.filter(function (checkbox) { return checkbox.checked; });
        if (!selected.length) {
            event.preventDefault();
            error.textContent = 'Select at least one recipient before reviewing your campaign.';
            var firstVisible = checkboxes.filter(function (checkbox) {
                return !checkbox.closest('.ttn-sms-recipient').hidden;
            })[0];
            (firstVisible || search).focus();
            return;
        }
        json.value = JSON.stringify(selected.map(function (checkbox) { return checkbox.value; }));
        checkboxes.forEach(function (checkbox) { checkbox.disabled = true; });
    });

    window.addEventListener('pageshow', function () {
        checkboxes.forEach(function (checkbox) { checkbox.disabled = false; });
        json.value = '';
        updateCount();
    });
    updateCount();
}());
