/* Keep the exact format choices consistent with the selected media category. */
(function () {
    'use strict';
    document.querySelectorAll('.eim-format-filter').forEach(function (fieldset) {
        var form = fieldset.closest('form');
        var select = form && form.querySelector('select[name="eim_media"], select[name="eim_media_type"]');
        if (!select) { return; }
        var labels = fieldset.querySelectorAll('[data-eim-format-category]');
        var empty = fieldset.querySelector('.eim-format-empty');
        function update() {
            var count = 0;
            labels.forEach(function (label) {
                var visible = select.value === 'all' || label.dataset.eimFormatCategory === select.value;
                var input = label.querySelector('input');
                label.hidden = !visible;
                input.disabled = !visible;
                if (!visible) { input.checked = false; } else { count++; }
            });
            if (empty) { empty.hidden = count !== 0; }
        }
        select.addEventListener('change', update);
        update();
    });
}());
(function () {
    'use strict';
    var picker = document.querySelector('[data-eim-pick-csv]');
    var zone = document.getElementById('eim-drop-zone');
    if (picker && zone) {
        picker.addEventListener('click', function () { zone.click(); });
    }
}());

(function () {
    'use strict';
    var routes = document.querySelectorAll('input[name="eim_route"]');
    if (!routes.length) { return; }
    function updateRoute() {
        var selected = document.querySelector('input[name="eim_route"]:checked');
        if (!selected) { return; }
        document.querySelectorAll('[data-eim-route-panel]').forEach(function (panel) {
            panel.hidden = panel.dataset.eimRoutePanel !== selected.value;
        });
    }
    routes.forEach(function (route) { route.addEventListener('change', updateRoute); });
    updateRoute();
}());
