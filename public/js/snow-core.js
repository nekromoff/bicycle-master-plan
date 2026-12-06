/*
    Snow reports: the parts without a map or a page, so they can be tested in Node (npm test).

    - readExif(), photoTime()  where and when a JPEG photo was taken, from its EXIF block
    - isWindow(), windowRange(), inWindow()  the time windows the map shows: 24h, 3d, 7d, season
      or one day (YYYY-MM-DD)
    - reportTime(), formatTime(), formatDay()  when a report was made, written for people
    - groupSpots(), distance()  reports within a few metres of each other as one spot
    - inBoundingBox()  whether a position is inside the map's Overpass style bounding box
*/
(function(root, factory) {
    if (typeof module === 'object' && module.exports) {
        module.exports = factory();
    } else {
        root.SnowCore = factory();
    }
}(typeof self !== 'undefined' ? self : this, function() {

    var TAG_EXIF_IFD = 0x8769;
    var TAG_GPS_IFD = 0x8825;
    var TAG_DATETIME = 0x0132;
    var TAG_DATETIME_ORIGINAL = 0x9003;
    var TAG_OFFSET_TIME_ORIGINAL = 0x9011;
    var GPS_LATITUDE_REF = 1;
    var GPS_LATITUDE = 2;
    var GPS_LONGITUDE_REF = 3;
    var GPS_LONGITUDE = 4;

    var TYPE_SIZES = {1: 1, 2: 1, 3: 2, 4: 4, 5: 8, 7: 1, 9: 4, 10: 8};

    /*
        @buffer ArrayBuffer of the whole file, or at least its first segments
        Returns {lat, lon, dateTime, offset}: lat/lon in degrees or null, dateTime the
        "YYYY:MM:DD HH:MM:SS" text or null, offset like "+01:00" or null. Null when it is not a
        JPEG or has no EXIF. A broken EXIF block gives null fields rather than an exception.
    */
    function readExif(buffer) {
        var view = new DataView(buffer);
        if (view.byteLength < 4 || view.getUint16(0) !== 0xFFD8) {
            return null;
        }
        var offset = 2;
        while (offset + 4 <= view.byteLength) {
            var marker = view.getUint16(offset);
            if ((marker & 0xFF00) !== 0xFF00) {
                return null;
            }
            // start of scan: the picture itself follows, no more metadata
            if (marker === 0xFFDA) {
                return null;
            }
            var length = view.getUint16(offset + 2);
            if (marker === 0xFFE1 && offset + 10 <= view.byteLength && view.getUint32(offset + 4) === 0x45786966 && view.getUint16(offset + 8) === 0) {
                try {
                    return readTiff(view, offset + 10, Math.min(view.byteLength, offset + 2 + length));
                } catch (error) {
                    return emptyExif();
                }
            }
            offset = offset + 2 + length;
        }
        return null;
    }

    function emptyExif() {
        return {lat: null, lon: null, dateTime: null, offset: null};
    }

    function readTiff(view, start, end) {
        var order = view.getUint16(start);
        if (order !== 0x4949 && order !== 0x4D4D) {
            throw new Error('not TIFF');
        }
        var little = order === 0x4949;
        var tiff = {view: view, start: start, end: end, little: little};
        var ifd0 = readIfd(tiff, view.getUint32(start + 4, little));
        var result = emptyExif();
        if (ifd0[TAG_DATETIME] != undefined) {
            result.dateTime = ifd0[TAG_DATETIME];
        }
        if (ifd0[TAG_EXIF_IFD] != undefined) {
            var exif = readIfd(tiff, ifd0[TAG_EXIF_IFD][0]);
            if (exif[TAG_DATETIME_ORIGINAL] != undefined) {
                result.dateTime = exif[TAG_DATETIME_ORIGINAL];
            }
            if (exif[TAG_OFFSET_TIME_ORIGINAL] != undefined) {
                result.offset = exif[TAG_OFFSET_TIME_ORIGINAL];
            }
        }
        if (ifd0[TAG_GPS_IFD] != undefined) {
            var gps = readIfd(tiff, ifd0[TAG_GPS_IFD][0]);
            result.lat = gpsDegrees(gps[GPS_LATITUDE], gps[GPS_LATITUDE_REF], 'S', 90);
            result.lon = gpsDegrees(gps[GPS_LONGITUDE], gps[GPS_LONGITUDE_REF], 'W', 180);
        }
        if (result.dateTime != null && !/^\d{4}:\d\d:\d\d \d\d:\d\d:\d\d/.test(result.dateTime)) {
            result.dateTime = null;
        }
        if (result.offset != null && !/^[+-]\d\d:\d\d$/.test(result.offset)) {
            result.offset = null;
        }
        return result;
    }

    // degrees + minutes/60 + seconds/3600, negative to the south and the west
    function gpsDegrees(values, ref, negative_ref, limit) {
        if (values == undefined || values.length < 3) {
            return null;
        }
        for (var i = 0; i < 3; i++) {
            if (!isFinite(values[i])) {
                return null;
            }
        }
        var degrees = values[0] + values[1] / 60 + values[2] / 3600;
        if (ref != undefined && ref.trim().toUpperCase() === negative_ref) {
            degrees = -degrees;
        }
        // a camera without a fix writes zeros
        if (degrees === 0 || Math.abs(degrees) > limit) {
            return null;
        }
        return degrees;
    }

    // tag => value: numbers as an array, ASCII as a trimmed string, rationals as numbers
    function readIfd(tiff, ifd_offset) {
        var view = tiff.view;
        var at = tiff.start + ifd_offset;
        var tags = {};
        if (at + 2 > tiff.end) {
            return tags;
        }
        var count = view.getUint16(at, tiff.little);
        for (var i = 0; i < count; i++) {
            var entry = at + 2 + i * 12;
            if (entry + 12 > tiff.end) {
                break;
            }
            var tag = view.getUint16(entry, tiff.little);
            var type = view.getUint16(entry + 2, tiff.little);
            var values = view.getUint32(entry + 4, tiff.little);
            var size = TYPE_SIZES[type];
            if (size == undefined) {
                continue;
            }
            var data = entry + 8;
            if (size * values > 4) {
                data = tiff.start + view.getUint32(entry + 8, tiff.little);
            }
            if (data + size * values > tiff.end) {
                continue;
            }
            tags[tag] = readValue(tiff, type, data, values);
        }
        return tags;
    }

    function readValue(tiff, type, data, values) {
        var view = tiff.view;
        if (type === 2) {
            var text = '';
            for (var c = 0; c < values; c++) {
                var code = view.getUint8(data + c);
                if (code === 0) {
                    break;
                }
                text = text + String.fromCharCode(code);
            }
            return text.trim();
        }
        var out = [];
        for (var v = 0; v < values; v++) {
            if (type === 3) {
                out.push(view.getUint16(data + v * 2, tiff.little));
            } else if (type === 4) {
                out.push(view.getUint32(data + v * 4, tiff.little));
            } else if (type === 9) {
                out.push(view.getInt32(data + v * 4, tiff.little));
            } else if (type === 5 || type === 10) {
                // rational: unsigned (5) or signed (10) numerator and denominator
                var get = type === 5 ? 'getUint32' : 'getInt32';
                var denominator = view[get](data + v * 8 + 4, tiff.little);
                out.push(denominator === 0 ? NaN : view[get](data + v * 8, tiff.little) / denominator);
            } else {
                out.push(view.getUint8(data + v));
            }
        }
        return out;
    }

    /*
        The moment a photo was taken. EXIF keeps the local time without a zone; newer phones add
        OffsetTimeOriginal. Without it, the time is read in the device's own zone, which is the
        rider's when they report a photo they have just taken.
    */
    function photoTime(exif) {
        if (exif == null || exif.dateTime == null) {
            return null;
        }
        var m = exif.dateTime.match(/^(\d{4}):(\d\d):(\d\d) (\d\d):(\d\d):(\d\d)/);
        if (!m) {
            return null;
        }
        var date;
        if (exif.offset) {
            date = new Date(m[1] + '-' + m[2] + '-' + m[3] + 'T' + m[4] + ':' + m[5] + ':' + m[6] + exif.offset);
        } else {
            date = new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], +m[6]);
        }
        return isNaN(date.getTime()) ? null : date;
    }

    var DAY = 24 * 3600 * 1000;
    var SPANS = {'24h': DAY, '3d': 3 * DAY, '7d': 7 * DAY};

    function isWindow(mode) {
        return typeof mode === 'string' && (SPANS[mode] != undefined || mode === 'season' || /^\d{4}-\d\d-\d\d$/.test(mode) && !isNaN(dayStart(mode)));
    }

    // local midnight of a YYYY-MM-DD day
    function dayStart(day) {
        var parts = day.split('-');
        var date = new Date(+parts[0], +parts[1] - 1, +parts[2]);
        if (date.getFullYear() !== +parts[0] || date.getMonth() !== +parts[1] - 1 || date.getDate() !== +parts[2]) {
            return NaN;
        }
        return date.getTime();
    }

    /*
        [from, to) in milliseconds. A day runs from its local midnight to the next one,
        counted with the calendar so that the day of a clock change is still the whole day.
    */
    function windowRange(mode, now) {
        now = now == undefined ? Date.now() : now;
        if (SPANS[mode] != undefined) {
            return [now - SPANS[mode], Infinity];
        }
        if (mode === 'season') {
            return [-Infinity, Infinity];
        }
        var start = dayStart(mode);
        var next = new Date(start);
        next.setDate(next.getDate() + 1);
        return [start, next.getTime()];
    }

    // when the report was made: the photo's own time, or when it was uploaded; parsed once, kept on the report
    function reportTime(marker) {
        if (marker._time !== undefined) {
            return marker._time;
        }
        var value = marker.taken_at ? marker.taken_at : marker.created_at;
        // Laravel writes microseconds, which not every browser parses
        var time = typeof value === 'string' ? Date.parse(value.replace(/(\.\d{3})\d+/, '$1')) : NaN;
        marker._time = isNaN(time) ? null : time;
        return marker._time;
    }

    // a YYYY-MM-DD day as "1 Dec" in the language
    function formatDay(day, language) {
        var parts = day.split('-');
        return new Intl.DateTimeFormat(language, {day: 'numeric', month: 'short'}).format(new Date(+parts[0], +parts[1] - 1, +parts[2]));
    }

    // "1 Dec, 07:42", with the weekday in front when asked; one formatter per language, made once
    var formatters = {};

    function formatTime(date, language, with_weekday) {
        var key = language + (with_weekday ? '+' : '');
        if (formatters[key] == undefined) {
            var options = {day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit'};
            if (with_weekday) {
                options.weekday = 'short';
            }
            formatters[key] = new Intl.DateTimeFormat(language, options);
        }
        return formatters[key].format(date);
    }

    function inWindow(marker, range) {
        var time = reportTime(marker);
        return time != null && time >= range[0] && time < range[1];
    }

    /*
        Reports at one spot, so that the map shows what each place is like now instead of a stack of
        markers: newest first, a report joins the first spot whose newest report is within @metres, or
        starts a new spot. Each spot shows its newest report, or the one with @open_id while it is open.
        Returns [{lat, lon, shown: report, count: reports at the spot}].
    */
    function groupSpots(reports, metres, open_id) {
        var sorted = reports.slice().sort(function(a, b) {
            return reportTime(b) - reportTime(a);
        });
        var spots = [];
        sorted.forEach(function(report) {
            var lat = parseFloat(report.lat);
            var lon = parseFloat(report.lon);
            for (var i = 0; i < spots.length; i++) {
                if (distance(lat, lon, spots[i].lat, spots[i].lon) <= metres) {
                    spots[i].count++;
                    if (open_id != undefined && String(report.id) === String(open_id)) {
                        spots[i].shown = report;
                    }
                    return;
                }
            }
            spots.push({lat: lat, lon: lon, shown: report, count: 1});
        });
        return spots;
    }

    // metres between two points, flat earth: plenty for tens of metres; numbers or the API's strings
    function distance(lat1, lon1, lat2, lon2) {
        var x = (lon2 - lon1) * Math.cos((Number(lat1) + Number(lat2)) / 2 * Math.PI / 180);
        return Math.sqrt(x * x + (lat2 - lat1) * (lat2 - lat1)) * 111320;
    }

    // bounding box as Overpass writes it: "south,west,north,east"
    function inBoundingBox(bounding_box, lat, lon) {
        if (!bounding_box) {
            return true;
        }
        var box = String(bounding_box).split(',').map(parseFloat);
        if (box.length !== 4 || box.some(isNaN)) {
            return true;
        }
        return lat >= box[0] && lat <= box[2] && lon >= box[1] && lon <= box[3];
    }

    return {
        readExif: readExif,
        photoTime: photoTime,
        isWindow: isWindow,
        windowRange: windowRange,
        reportTime: reportTime,
        formatTime: formatTime,
        formatDay: formatDay,
        groupSpots: groupSpots,
        distance: distance,
        inWindow: inWindow,
        inBoundingBox: inBoundingBox
    };
}));
