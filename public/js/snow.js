/*
    The snow layer on the map (config map.snow): reports of bike paths that are not cleared.

    The layer is loaded from /snow/data (a whole season, checked again on every load) instead of
    the day cached /data/layer, and shown through a time window: the last 24 hours, 3 or 7 days, the whole
    season, or one chosen day. The window is kept in the address as &snow=7d or &snow=2026-12-01.
    It plugs into main.js through core.layer_handlers.
*/
var snow = (function() {
    var WINDOWS = ['24h', '3d', '7d', 'season'];
    var WINDOW_LABELS = {'24h': '24 h', '3d': '3 days', '7d': '7 days', 'season': 'Season'};
    var DAY = 24 * 3600 * 1000;
    // reports this close (metres) count as the same spot: one marker on the map, one history
    var NEARBY = 30;
    // rows of a spot's history shown before "show all"
    var HISTORY_ROWS = 10;

    var settings = null;
    var current = null;
    var control = null;
    var map_ref = null;
    // the snow markers, so that filtering does not go through every marker of the map
    var reports = [];
    // how many reports the window holds, as the panel says
    var reported = 0;
    // the id of a report shown outside the window only because it is open, it goes when it is closed
    var kept = null;
    var relative_format = null;

    function init(map, config) {
        settings = config;
        map_ref = map;
        current = SnowCore.isWindow(config.window) ? config.window : '3d';
        var from_link = new URLSearchParams(window.location.hash.replace('#', '')).get('snow');
        if (SnowCore.isWindow(from_link)) {
            current = from_link;
        }
        core.layer_handlers[config.layer] = {
            url: 'snow/data',
            parsed: onParsed,
            markerClasses: markerClasses,
            content: buildContent
        };
        core.fragment_params.push(function() {
            return isOn() && current != settings.window ? 'snow=' + current : '';
        });
        core.language_handlers.push(function() {
            relative_format = null;
            removeControl();
            updateControl();
            return false;
        });
        map.on('overlayadd overlayremove', updateControl);
        // a report kept outside the window while it was open goes once it is closed or another one opens
        map.on('selectionchange', function() {
            if (kept != null && String(core.options.marker_id) !== kept) {
                apply();
            }
        });
        document.addEventListener('click', onRemoveClick);
        document.addEventListener('click', onTimelineClick);
    }

    function layerKey() {
        return getLayerKey(settings.layer);
    }

    // the photo, a visitor's upload like the editable layer's
    function photoUrl(filename) {
        return core.storage_path + 'storage/uploads/' + filename;
    }

    function isOn() {
        return core.layers[layerKey()] != undefined && map_ref.hasLayer(core.layers[layerKey()]);
    }

    function markerClasses(marker) {
        var time = SnowCore.reportTime(marker);
        var older = time != null && Date.now() - time > DAY;
        return 'snow-marker snow-state-' + (settings.states[marker.type] ? marker.type : 1) + (older ? ' snow-older' : '');
    }

    function onParsed() {
        reports = [];
        for (var id in core.markers) {
            if (String(core.markers[id].options.layer_id) === String(settings.layer)) {
                reports.push(core.markers[id]);
                // the count is drawn whenever the marker is put on the map
                core.markers[id].on('add', showCount);
            }
        }
        apply();
    }

    /*
        Puts one marker per spot on the layer: of the reports in the window within NEARBY metres of
        each other, the newest, with how many there are. A report linked to or opened (&m=) is the one
        its spot shows, whatever the window. The tap search keeps its own list of markers, so it is renewed.
    */
    function apply() {
        var group = core.layers[layerKey()];
        var tapped = core.tap_layers[layerKey()];
        if (tapped) {
            removeTapLayer(layerKey());
        }
        var range = SnowCore.windowRange(current);
        var open = core.options.marker_id;
        kept = null;
        var in_window = reports.filter(function(marker) {
            return SnowCore.inWindow(marker.options.marker_data, range);
        });
        reported = in_window.length;
        reports.forEach(function(marker) {
            if (String(marker.options.orig_id) === String(open) && in_window.indexOf(marker) == -1) {
                kept = String(open);
                in_window.push(marker);
            }
        });
        var shown = {};
        SnowCore.groupSpots(in_window.map(function(marker) {
            return marker.options.marker_data;
        }), NEARBY, open).forEach(function(spot) {
            shown[spot.shown.id] = spot.count;
        });
        reports.forEach(function(marker) {
            var count = shown[marker.options.orig_id];
            marker.options.snow_count = count;
            if (count != undefined && !group.hasLayer(marker)) {
                group.addLayer(marker);
            } else if (count == undefined && group.hasLayer(marker)) {
                group.removeLayer(marker);
            }
            showCount.call(marker);
        });
        if (tapped) {
            addTapLayer(layerKey());
        }
        updateControl();
    }

    // a small number on a marker that stands for more reports at its spot
    function showCount() {
        var element = this.getElement ? this.getElement() : null;
        var dot = element ? element.querySelector('.snow-marker') : null;
        if (!dot) {
            return;
        }
        if (this.options.snow_count > 1) {
            dot.setAttribute('data-count', this.options.snow_count);
        } else {
            dot.removeAttribute('data-count');
        }
    }

    function setWindow(mode) {
        if (!SnowCore.isWindow(mode)) {
            return;
        }
        current = mode;
        apply();
        rewriteFragment();
    }

    /* ---- the control: time windows, a day, and a way to report ---- */

    function removeControl() {
        if (control) {
            control.remove();
            control = null;
        }
    }

    function updateControl() {
        if (!isOn()) {
            removeControl();
            return;
        }
        if (!control) {
            control = new (L.Control.extend({
                options: {position: 'topright'},
                onAdd: buildControl
            }))();
            control.addTo(map_ref);
        }
        var container = control.getContainer();
        container.querySelectorAll('[data-window]').forEach(function(button) {
            // the chosen one filled, in the app's own primary colour
            var on = button.getAttribute('data-window') == current;
            button.classList.toggle('btn-primary', on);
            button.classList.toggle('btn-outline-primary', !on);
        });
        var is_day = WINDOWS.indexOf(current) == -1;
        var day = container.querySelector('input[type=date]');
        day.classList.toggle('border-primary', is_day);
        day.value = is_day ? current : '';
        // the window chosen, for the folded panel
        container.querySelector('.snow-filter-current').textContent = is_day ? SnowCore.formatDay(current, core.config.language) : i18n(WINDOW_LABELS[current]);
        // every report in the window, also those a spot's marker stands for
        container.querySelector('.snow-filter-count').textContent = i18n('%{n} reports', {n: reported});
    }

    function buildControl() {
        // the look of Leaflet's layers control, with the app's small Bootstrap buttons
        var container = L.DomUtil.create('div', 'leaflet-control-layers leaflet-control-layers-expanded snow-filter');
        L.DomEvent.disableClickPropagation(container);
        L.DomEvent.disableScrollPropagation(container);
        /*
            On a phone it starts folded to its title row (the window and the count), so it does not
            cover a quarter of the map; the title row unfolds and folds it.
        */
        if (window.matchMedia && window.matchMedia('(max-width: 575.98px)').matches) {
            container.classList.add('snow-filter-folded');
        }
        var title = L.DomUtil.create('button', 'snow-filter-title', container);
        title.type = 'button';
        L.DomUtil.create('span', '', title).textContent = '❄';
        L.DomUtil.create('span', 'snow-filter-name', title).textContent = i18n('Winter maintenance');
        L.DomUtil.create('span', 'snow-filter-current', title);
        L.DomUtil.create('span', 'snow-filter-count', title);
        L.DomEvent.on(title, 'click', function() {
            container.classList.toggle('snow-filter-folded');
        });
        var windows = L.DomUtil.create('div', 'snow-filter-windows', container);
        WINDOWS.forEach(function(mode) {
            var button = L.DomUtil.create('button', 'btn btn-sm btn-outline-primary', windows);
            button.type = 'button';
            button.setAttribute('data-window', mode);
            button.textContent = i18n(WINDOW_LABELS[mode]);
            L.DomEvent.on(button, 'click', function() {
                setWindow(mode);
            });
        });
        var day_row = L.DomUtil.create('label', 'snow-filter-day', container);
        L.DomUtil.create('span', '', day_row).textContent = i18n('Day');
        var day = L.DomUtil.create('input', 'form-control form-control-sm', day_row);
        day.type = 'date';
        day.max = localDay(new Date());
        L.DomEvent.on(day, 'change', function() {
            if (day.value) {
                setWindow(day.value);
            }
        });
        // what a pale marker means, with one to show it
        var older = L.DomUtil.create('div', 'snow-filter-older small text-muted', container);
        L.DomUtil.create('span', 'snow-marker snow-state-1 snow-older', older).setAttribute('aria-hidden', 'true');
        L.DomUtil.create('span', '', older).textContent = ' ' + i18n('Pale: older than 24 hours');
        var report = L.DomUtil.create('a', 'btn btn-sm btn-primary btn-block mt-2', container);
        report.href = 'snow';
        report.textContent = '+ ' + i18n('Report a snowy path');
        return container;
    }

    function localDay(date) {
        var pad = function(n) {
            return (n < 10 ? '0' : '') + n;
        };
        return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate());
    }

    /* ---- sidebar ---- */

    function stateName(type) {
        return i18n(settings.states[type] || settings.states[1]);
    }

    // the state as on the map: its marker, and its name
    function badge(type) {
        return '<span class="snow-marker snow-state-' + escapeHtml(String(type)) + '" aria-hidden="true"></span> ' + escapeHtml(stateName(type));
    }

    function relative(time) {
        var minutes = Math.round((time - Date.now()) / 60000);
        if (relative_format == null) {
            relative_format = new Intl.RelativeTimeFormat(core.config.language, {numeric: 'auto'});
        }
        if (Math.abs(minutes) < 60) {
            return relative_format.format(minutes, 'minute');
        }
        if (Math.abs(minutes) < 48 * 60) {
            return relative_format.format(Math.round(minutes / 60), 'hour');
        }
        return relative_format.format(Math.round(minutes / 1440), 'day');
    }

    // written on every open: "2 hours ago" and the reports around it change
    function buildContent(marker) {
        var time = SnowCore.reportTime(marker);
        var sources = {exif: 'from the photo', device: 'phone location', map: 'set on the map'};
        // how old it is right in the heading: on a phone the photo pushes everything else down
        var content = '<div class="snow-sidebar"><h2>' + badge(marker.type) + (time != null ? ' <small class="text-muted">· ' + escapeHtml(relative(time)) + '</small>' : '') + shareButton() + '</h2>';
        if (marker.filename) {
            content = content + '<a href="' + safeUrl(photoUrl(marker.filename)) + '" target="_blank"><img src="' + safeUrl(photoUrl(marker.filename)) + '" alt="' + escapeHtml(stateName(marker.type)) + '" class="img-fluid"></a>';
        }
        content = content + '<dl>';
        if (time != null) {
            content = content + '<dt>' + i18n(marker.taken_at ? 'Photo taken' : 'Reported on') + '</dt><dd>' + escapeHtml(SnowCore.formatTime(new Date(time), core.config.language, true)) + ' (' + escapeHtml(relative(time)) + ')</dd>';
        }
        if (sources[marker.location_source]) {
            content = content + '<dt>' + i18n('Location') + '</dt><dd>' + i18n(sources[marker.location_source]) + '</dd>';
        }
        content = content + '</dl>' + buildTimeline(marker);
        if (settings.admin) {
            content = content + '<button type="button" class="btn btn-outline-danger btn-sm snow-remove" data-id="' + escapeHtml(String(marker.id)) + '">' + i18n('Remove report') + '</button>';
        }
        return content + '</div>';
    }

    // how the spot changed: every report of the season within NEARBY metres, whatever the window, newest first
    function buildTimeline(marker) {
        var rows = reports.filter(function(other) {
            var data = other.options.marker_data;
            // measured as the map's spots are
            return SnowCore.distance(marker.lat, marker.lon, data.lat, data.lon) <= NEARBY;
        }).map(function(other) {
            return other.options.marker_data;
        }).sort(function(a, b) {
            return SnowCore.reportTime(b) - SnowCore.reportTime(a);
        });
        if (rows.length < 2) {
            return '';
        }
        var html = '<strong>' + i18n('At this spot') + '</strong><table class="table table-sm snow-timeline">';
        rows.forEach(function(row, index) {
            var time = SnowCore.reportTime(row);
            // the newest ten, the rest behind "show all"
            var classes = (String(row.id) === String(marker.id) ? 'current' : '') + (index >= HISTORY_ROWS ? ' d-none snow-timeline-more' : '');
            html = html + '<tr data-snow-id="' + escapeHtml(String(row.id)) + '"' + (classes.trim() ? ' class="' + classes.trim() + '"' : '') + '>';
            html = html + '<td>' + (time != null ? escapeHtml(SnowCore.formatTime(new Date(time), core.config.language)) : '') + '</td><td>' + badge(row.type) + '</td>';
            html = html + '<td>' + (row.filename ? '<img src="' + safeUrl(photoUrl(row.filename)) + '" alt="" loading="lazy">' : '') + '</td></tr>';
        });
        html = html + '</table>';
        if (rows.length > HISTORY_ROWS) {
            html = html + '<button type="button" class="btn btn-sm btn-outline-primary mb-3 snow-timeline-all">' + escapeHtml(i18n('Show all (%{n})', {n: rows.length})) + '</button>';
        }
        return html;
    }

    function onTimelineClick(event) {
        var all = event.target.closest('.snow-timeline-all');
        if (all) {
            qsa('.snow-timeline-more').forEach(function(row) {
                row.classList.remove('d-none');
            });
            all.remove();
            return;
        }
        var row = event.target.closest('.snow-timeline tr[data-snow-id]');
        if (!row || row.classList.contains('current')) {
            return;
        }
        var id = row.getAttribute('data-snow-id');
        // an older report may be outside the window: it is shown while open (see apply)
        core.options.marker_id = id;
        apply();
        openMarker(id);
    }

    // admins take down a report that does not belong on the map
    function onRemoveClick(event) {
        var button = event.target.closest('.snow-remove');
        if (!button) {
            return;
        }
        if (!button.classList.contains('toconfirm')) {
            button.classList.add('toconfirm');
            button.textContent = i18n('Click again to remove.');
            return;
        }
        var id = button.getAttribute('data-id');
        var token = qs('input[name="_token"]');
        button.disabled = true;
        fetch('snow/' + encodeURIComponent(id) + '/remove', {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': token ? token.value : ''
            },
            credentials: 'same-origin'
        }).then(function(response) {
            return response.json();
        }).then(function(data) {
            if (!data.success) {
                throw new Error('not removed');
            }
            var marker = core.markers[id];
            if (marker) {
                core.layers[layerKey()].removeLayer(marker);
                reports = reports.filter(function(report) {
                    return report !== marker;
                });
                delete core.markers[id];
            }
            closeSidebar();
            // another report of its spot, if any, takes its place
            apply();
        }).catch(function() {
            button.disabled = false;
            showSidebarMessage(i18n('Something failed. Please try again.'));
        });
    }

    return {
        init: init
    };
})();
