function initializeMultiDelete(options) {
    var $deleteButton = $(options.buttonSelector);
    var checkboxClass = options.checkboxClass;
    var deleteUrl = options.deleteUrl;

    function toggleDeleteButton() {
        var checkedCount = $('.' + checkboxClass + ':checked').length;
        $deleteButton.prop('disabled', checkedCount === 0);
    }

    function updateSelectAll(table) {
        var $tableCheckboxes = table.find('.' + checkboxClass);
        var $selectAllInTable = table.find('.select-all');
        $selectAllInTable.prop('checked', $tableCheckboxes.length > 0 && $tableCheckboxes.length === $tableCheckboxes.filter(':checked').length);
    }

    $(document).on('change', '.' + checkboxClass, function() {
        updateSelectAll($(this).closest('table'));
        toggleDeleteButton();
    });

    // Shift-click range selection, like in a file manager: a normal click sets
    // the anchor, and each shift-click makes the range between the anchor and
    // the clicked checkbox (in the order currently shown in the table) take the
    // anchor's state. Checkboxes outside that range go back to the state they
    // had when the anchor was clicked, so a later shift-click replaces the
    // range of the previous one instead of adding to it.
    var anchor = null;
    var baseline = null; // [checkbox, checked] pairs as they were after the anchor click

    $(document).on('click', '.' + checkboxClass, function(e) {
        var table = $(this).closest('table');
        var $tableCheckboxes = table.find('.' + checkboxClass);
        if (!e.shiftKey || !anchor || !$.contains(table[0], anchor) ||
            $tableCheckboxes.index(anchor) === -1) {
            anchor = this;
            baseline = $tableCheckboxes.map(function () {
                return [[this, this.checked]];
            }).get();
            return;
        }

        $.each(baseline, function (_, item) {
            item[0].checked = item[1];
        });
        var start = $tableCheckboxes.index(anchor);
        var end = $tableCheckboxes.index(this);
        $tableCheckboxes
            .slice(Math.min(start, end), Math.max(start, end) + 1)
            .prop('checked', anchor.checked);

        // Shift-click also selects text in most browsers.
        if (window.getSelection) {
            window.getSelection().removeAllRanges();
        }
        updateSelectAll(table);
        toggleDeleteButton();
    });

    $(document).on('change', '.select-all', function() {
        anchor = null;
        var table = $(this).closest('table');
        table.find('.' + checkboxClass).prop('checked', $(this).is(':checked'));
        toggleDeleteButton();
    });

    toggleDeleteButton();

    $deleteButton.on('click', function () {
        var ids = $('.' + checkboxClass + ':checked').map(function () {
            return 'ids[]=' + $(this).val();
        }).get();
        if (ids.length === 0) return;

        var url = deleteUrl + '?' + ids.join('&');

        var $tempLink = $('<a>', {
            'href': url,
            'data-ajax-modal': ''
        }).hide().appendTo('body');

        $tempLink.trigger('click');
        $tempLink.remove();
    });
}
