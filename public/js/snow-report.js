/*
    The /snow page: a photo, where it was taken, what the path is like, send.

    Where the photo was taken is found in this order:
    1. the photo's own GPS (EXIF), read here before the photo is made smaller;
    2. the phone's position, when the photo was just taken and the fix is good enough;
    3. a pin the visitor sets by moving a small map under it.
    The place can always be corrected on the map. Only a smaller copy of the photo is sent,
    drawn on a canvas, so no metadata of the phone leaves it.
*/
(function() {
    var config = window.SNOW;
    // a phone fix worse than this (metres) is not used without asking
    var GOOD_ACCURACY = 100;
    // the phone's position stands for the photo's place only if the photo is this fresh
    var FRESH_PHOTO = 15 * 60 * 1000;

    var state = {
        photo: null,
        taken_at: null,
        lat: null,
        lon: null,
        source: null,
        sending: false,
        // counts photo picks, see onPhoto()
        pick: 0
    };
    var map = null;

    function $(id) {
        return document.getElementById(id);
    }

    function show(id, visible) {
        $(id).classList.toggle('d-none', !visible);
    }

    function translatePage() {
        document.querySelectorAll('[data-i18n]').forEach(function(element) {
            element.textContent = i18n(element.getAttribute('data-i18n'));
        });
    }

    // @retake: the photo itself was refused, so the way on is a new one
    function showError(message, retake) {
        $('error').textContent = message;
        if (retake) {
            var again = document.createElement('button');
            again.type = 'button';
            again.className = 'btn btn-primary btn-block mt-2';
            again.textContent = '📷 ' + i18n('Take a photo now');
            again.addEventListener('click', function() {
                $('photo-camera').click();
            });
            $('error').appendChild(again);
        }
        show('error', !!message);
    }

    /* ---- photo ---- */

    function onPhoto(event, from_camera) {
        var file = event.target.files && event.target.files[0];
        event.target.value = '';
        if (!file) {
            return;
        }
        // the newest pick wins: what an earlier one finds out later is dropped
        var pick = ++state.pick;
        clearPhoto();
        // EXIF sits at the start of a JPEG, its block is at most 64 kB
        file.slice(0, 512 * 1024).arrayBuffer().then(function(head) {
            if (pick != state.pick) {
                return;
            }
            var exif = SnowCore.readExif(head);
            var taken = SnowCore.photoTime(exif);
            // the phone's position may stand for the photo's place only when the time is the photo's own
            var known_time = taken != null || from_camera;
            // a photo just taken with the camera button and without EXIF time was taken now
            if (taken == null && from_camera) {
                taken = new Date();
            }
            // a gallery photo without EXIF time (sent through a messenger, a screenshot): the file's date,
            // which is when it arrived rather than when it was taken, good enough to refuse old ones
            if (taken == null && file.lastModified) {
                taken = new Date(file.lastModified);
            }
            if (taken != null && Date.now() - taken.getTime() > config.max_photo_age_hours * 3600 * 1000) {
                showError(i18n('The photo is older than %{hours} hours. Please report with a fresh photo.', {hours: config.max_photo_age_hours}), true);
                return;
            }
            // the file's date only keeps old photos out, it is not sent as the time the photo was taken
            state.taken_at = known_time ? taken : null;
            return shrink(file, config.photo_size).then(function(blob) {
                if (pick != state.pick) {
                    return;
                }
                state.photo = blob;
                var image = $('preview-image');
                image.src = URL.createObjectURL(blob);
                $('preview-time').textContent = state.taken_at ? i18n('Photo taken') + ' ' + SnowCore.formatTime(state.taken_at, config.language, true) : '';
                show('preview', true);
                // the photo takes its room first, so that scrolling to the next step lands right
                return image.decode().catch(function() {}).then(function() {
                    if (pick != state.pick) {
                        return;
                    }
                    show('step-location', true);
                    findLocation(exif, state.taken_at, pick);
                    updateSend();
                });
            });
        }).catch(function() {
            if (pick == state.pick) {
                showError(i18n('This photo cannot be read. Please try a JPG photo.'), true);
            }
        });
    }

    // back to the start: no photo, no place, nothing to send
    function clearPhoto() {
        // the previous preview's copy is let go
        if ($('preview-image').src.indexOf('blob:') == 0) {
            URL.revokeObjectURL($('preview-image').src);
        }
        state.photo = null;
        state.taken_at = null;
        showError('');
        resetLocation();
        ['preview', 'step-location', 'step-state', 'send'].forEach(function(id) {
            show(id, false);
        });
        updateSend();
    }

    /*
        A JPEG of at most @size pixels on its longer side. The browser turns the photo upright as it
        draws it (EXIF orientation), and the canvas keeps no metadata.
    */
    function shrink(file, size) {
        return new Promise(function(resolve, reject) {
            var url = URL.createObjectURL(file);
            var image = new Image();
            image.onload = function() {
                var scale = Math.min(1, size / Math.max(image.naturalWidth, image.naturalHeight));
                var canvas = document.createElement('canvas');
                canvas.width = Math.round(image.naturalWidth * scale);
                canvas.height = Math.round(image.naturalHeight * scale);
                canvas.getContext('2d').drawImage(image, 0, 0, canvas.width, canvas.height);
                URL.revokeObjectURL(url);
                canvas.toBlob(function(blob) {
                    blob ? resolve(blob) : reject(new Error('canvas'));
                }, 'image/jpeg', 0.85);
            };
            image.onerror = function() {
                URL.revokeObjectURL(url);
                reject(new Error('decode'));
            };
            image.src = url;
        });
    }

    /* ---- location ---- */

    function resetLocation() {
        state.lat = state.lon = state.source = null;
        setPicking(false);
    }

    /*
        The map is moved under the pin only while picking, and is taller then. Leaflet is told the new
        size, or it would keep measuring the centre from the old one and the place saved would not be
        the one under the pin. @center (and @zoom) is put under the pin, or else what was under it stays.
    */
    function setPicking(on, center, zoom) {
        var visible = map && map.getContainer().offsetHeight > 0;
        var keep = visible ? map.getCenter() : null;
        show('picking', on);
        $('picker').classList.toggle('picking', on);
        $('picker').classList.toggle('border-primary', on);
        if (!map) {
            return;
        }
        if (map.getContainer().offsetHeight > 0) {
            map.invalidateSize(false);
            if (center || keep) {
                map.setView(center || keep, zoom || map.getZoom(), {animate: false});
            }
        }
        ['dragging', 'touchZoom', 'doubleClickZoom', 'scrollWheelZoom', 'boxZoom', 'keyboard'].forEach(function(handler) {
            if (map[handler]) {
                on ? map[handler].enable() : map[handler].disable();
            }
        });
        map.getContainer().classList.toggle('snow-map-locked', !on);
    }

    function findLocation(exif, taken, pick) {
        if (exif && exif.lat != null && SnowCore.inBoundingBox(config.bounding_box, exif.lat, exif.lon)) {
            setLocation(exif.lat, exif.lon, 'exif');
            return;
        }
        // where the phone is now says where the photo was taken only if it was just taken
        var fresh = taken != null && Date.now() - taken.getTime() < FRESH_PHOTO;
        if (!navigator.geolocation) {
            startPicking(null, fresh ? 'denied' : 'old');
            return;
        }
        setStatus('locating', i18n('Finding your location…'));
        navigator.geolocation.getCurrentPosition(function(position) {
            if (pick != state.pick) {
                return;
            }
            var lat = position.coords.latitude;
            var lon = position.coords.longitude;
            var inside = SnowCore.inBoundingBox(config.bounding_box, lat, lon);
            if (fresh && inside && position.coords.accuracy <= GOOD_ACCURACY) {
                setLocation(lat, lon, 'device', position.coords.accuracy);
            } else {
                // a vague fix or an older photo: start the pin near the visitor, they set it
                startPicking(inside ? [lat, lon] : null, fresh ? 'vague' : 'old');
            }
        }, function() {
            if (pick == state.pick) {
                startPicking(null, fresh ? 'denied' : 'old');
            }
        }, {enableHighAccuracy: true, timeout: 12000, maximumAge: 60000});
    }

    var STATUS_CLASSES = {found: 'text-success font-weight-bold', picking: 'font-weight-bold', locating: 'text-muted'};

    function setStatus(kind, text, editable) {
        var status = $('location-status');
        status.className = 'snow-location-status ' + STATUS_CLASSES[kind];
        status.textContent = '';
        var label = document.createElement('span');
        label.textContent = text;
        status.appendChild(label);
        if (editable) {
            var change = document.createElement('button');
            change.type = 'button';
            change.className = 'btn btn-link';
            change.textContent = i18n('Change');
            change.addEventListener('click', function() {
                startPicking([state.lat, state.lon], 'change');
            });
            status.appendChild(change);
        }
    }

    function setLocation(lat, lon, source, accuracy) {
        state.lat = lat;
        state.lon = lon;
        state.source = source;
        var texts = {
            exif: i18n('Location from the photo'),
            device: i18n('Your current location') + (accuracy ? ' (±' + Math.round(accuracy) + ' m)' : ''),
            map: i18n('Location set on the map')
        };
        setStatus('found', '📍 ' + texts[source] + ' ✓', true);
        ensureMap();
        setPicking(false, [lat, lon], 17);
        show('step-state', true);
        show('send', true);
        $('step-state').scrollIntoView({behavior: 'smooth', block: 'start'});
        updateSend();
    }

    function startPicking(center, reason) {
        state.lat = state.lon = state.source = null;
        var texts = {
            denied: i18n('The location is not available. Set the place on the map.'),
            vague: i18n('The location is not precise enough. Set the place on the map.'),
            old: i18n('The photo has no location. Set the place on the map.'),
            change: i18n('Set the place on the map.')
        };
        setStatus('picking', '📍 ' + texts[reason]);
        // the map first, so that picking can unlock it
        ensureMap();
        setPicking(true, center || config.center, center ? 17 : config.zoom);
        show('step-state', false);
        show('send', false);
        $('step-location').scrollIntoView({behavior: 'smooth', block: 'start'});
        updateSend();
    }

    function ensureMap() {
        if (map) {
            map.invalidateSize();
            return map;
        }
        // with a view from the start, so that its centre can always be asked for
        map = L.map('picker-map', {zoomControl: false, attributionControl: true, zoomSnap: 0.5}).setView(config.center, config.zoom);
        L.tileLayer(config.tiles.url, config.tiles.options || {}).addTo(map);
        L.control.zoom({position: 'bottomright'}).addTo(map);
        // the bike paths, the same data the map draws, so that the pin can be put on the path
        if (config.paths_url) {
            fetch(config.paths_url, {headers: {'Accept': 'application/json'}}).then(function(response) {
                return response.json();
            }).then(function(data) {
                var renderer = L.canvas();
                (data.paths || []).forEach(function(path) {
                    L.polyline(path.nodes, {renderer: renderer, color: '#0056b3', weight: 3, opacity: 0.6, interactive: false}).addTo(map);
                });
            }).catch(function() {
                // without the paths the tiles still show the streets
            });
        }
        return map;
    }

    /* ---- send ---- */

    function selectedState() {
        var checked = document.querySelector('input[name=state]:checked');
        return checked ? checked.value : null;
    }

    // the chosen state's button is filled, in the app's own primary colour
    function markState() {
        document.querySelectorAll('input[name=state]').forEach(function(input) {
            input.parentNode.classList.toggle('btn-primary', input.checked);
            input.parentNode.classList.toggle('btn-outline-primary', !input.checked);
        });
    }

    function updateSend() {
        $('send').disabled = state.sending || !state.photo || state.lat == null || !selectedState();
    }

    function send() {
        if ($('send').disabled) {
            return;
        }
        state.sending = true;
        updateSend();
        showError('');
        $('send').textContent = i18n('Sending…');
        var data = new FormData();
        data.append('photo', state.photo, 'snow.jpg');
        data.append('state', selectedState());
        data.append('lat', state.lat.toFixed(7));
        data.append('lon', state.lon.toFixed(7));
        data.append('location_source', state.source);
        if (state.taken_at) {
            data.append('taken_at', state.taken_at.toISOString());
        }
        post(data).then(function(result) {
            // the page outlived its session (left open, or opened from the home screen): new token, once
            if (result.status != 419) {
                return result;
            }
            return refreshToken().then(function() {
                return post(data);
            });
        }).then(function(result) {
            if (result.status == 200 && result.body.success) {
                done(result.body);
                return;
            }
            // a photo the server found too old or too large: offer a new one
            var refused = result.body && result.body.errors && (result.body.errors.taken_at || result.body.errors.photo);
            showError(errorText(result), !!refused);
        }).catch(function() {
            showError(i18n('Sending failed. Please try again.'));
        }).finally(function() {
            state.sending = false;
            $('send').textContent = i18n('Send report');
            updateSend();
        });
    }

    function post(data) {
        return fetch(config.report_url, {
            method: 'POST',
            body: data,
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content
            },
            credentials: 'same-origin'
        }).then(function(response) {
            return response.json().catch(function() {
                return {};
            }).then(function(body) {
                return {status: response.status, body: body};
            });
        });
    }

    // a fresh session and token from the page itself
    function refreshToken() {
        return fetch(window.location.pathname, {credentials: 'same-origin', cache: 'no-store'}).then(function(response) {
            return response.text();
        }).then(function(html) {
            var match = html.match(/name="csrf-token" content="([^"]+)"/);
            if (match) {
                document.querySelector('meta[name=csrf-token]').content = match[1];
            }
        });
    }

    function errorText(result) {
        if (result.status == 429) {
            return i18n('Too many reports from here. Please try again later.');
        }
        var errors = result.body && result.body.errors ? result.body.errors : {};
        var codes = [].concat(errors.lat || [], errors.taken_at || [], errors.photo || []);
        if (codes.indexOf('photo_too_large') != -1 || codes.indexOf('photo_unreadable') != -1) {
            return i18n('This photo cannot be read. Please try a JPG photo.');
        }
        if (codes.indexOf('outside_area') != -1) {
            return i18n('The place is outside the area of the map.');
        }
        if (codes.indexOf('photo_too_old') != -1) {
            return i18n('The photo is older than %{hours} hours. Please report with a fresh photo.', {hours: config.max_photo_age_hours});
        }
        if (codes.indexOf('no_location') != -1) {
            return i18n('Set the place on the map.');
        }
        return i18n('Sending failed. Please try again.');
    }

    function done(body) {
        var hash = '#map=18/' + body.lat.toFixed(5) + '/' + body.lon.toFixed(5) + '&l=' + config.layer + '&m=' + body.id;
        $('show-on-map').href = config.map_url.replace(/\/$/, '') + '/' + hash;
        show('snow-form', false);
        show('snow-done', true);
        window.scrollTo(0, 0);
    }

    function again() {
        state.pick++;
        clearPhoto();
        document.querySelectorAll('input[name=state]').forEach(function(input) {
            input.checked = false;
        });
        markState();
        show('snow-done', false);
        show('snow-form', true);
    }

    translatePage();
    // off season the page only says when reporting opens again, in the page's language
    if (!config.open) {
        var opens = document.querySelector('.snow-date');
        var day = opens.getAttribute('data-date').split('-');
        opens.textContent = new Intl.DateTimeFormat(config.language, {day: 'numeric', month: 'long'}).format(new Date(+day[0], +day[1] - 1, +day[2]));
        return;
    }
    $('photo-camera').addEventListener('change', function(event) {
        onPhoto(event, true);
    });
    $('photo-gallery').addEventListener('change', function(event) {
        onPhoto(event, false);
    });
    $('picked').addEventListener('click', function() {
        var center = map.getCenter();
        setLocation(center.lat, center.lng, 'map');
    });
    document.querySelectorAll('input[name=state]').forEach(function(input) {
        input.addEventListener('change', function() {
            markState();
            updateSend();
        });
    });
    $('send').addEventListener('click', send);
    $('again').addEventListener('click', again);
})();
