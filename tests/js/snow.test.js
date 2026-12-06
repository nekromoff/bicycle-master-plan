/*
    node --test tests/js

    Snow reports: EXIF read from JPEGs built here byte by byte, in both byte orders,
    and the time windows the map filters reports by.
*/

var test = require('node:test');
var assert = require('node:assert');
var snow = require('../../public/js/snow-core.js');

/*
    A JPEG header with an EXIF block: IFD0 (orientation, pointers), the EXIF IFD (time taken,
    its offset) and the GPS IFD. Only what readExif() looks at, no picture.
*/
function buildJpeg(options) {
    var little = options.little !== false;
    var bytes = [];
    function u16(value) {
        return little ? [value & 0xFF, value >> 8 & 0xFF] : [value >> 8 & 0xFF, value & 0xFF];
    }
    function u32(value) {
        var b = [value >>> 24 & 0xFF, value >>> 16 & 0xFF, value >>> 8 & 0xFF, value & 0xFF];
        return little ? b.reverse() : b;
    }
    function ascii(text) {
        var out = [];
        for (var i = 0; i < text.length; i++) {
            out.push(text.charCodeAt(i));
        }
        out.push(0);
        return out;
    }
    // [degrees, minutes, seconds] as rationals: seconds with a denominator of 100, as phones write them
    function dms(value) {
        value = Math.abs(value);
        var degrees = Math.floor(value);
        var minutes = Math.floor((value - degrees) * 60);
        var seconds = Math.round(((value - degrees) * 60 - minutes) * 60 * 100);
        return [].concat(u32(degrees), u32(1), u32(minutes), u32(1), u32(seconds), u32(100));
    }
    /*
        Lays out IFDs one after the other, each followed by its out of line values.
        entries: [tag, type, count, inline bytes | {data: bytes}]
    */
    var tiff = [];
    var pending = [];
    function ifd(entries) {
        var start = tiff.length;
        var data_at = start + 2 + entries.length * 12 + 4;
        var body = [].concat(u16(entries.length));
        var data = [];
        entries.forEach(function(entry) {
            body = body.concat(u16(entry[0]), u16(entry[1]), u32(entry[2]));
            var value = entry[3];
            if (value && value.pointer) {
                pending.push({at: start + body.length, name: value.pointer});
                body = body.concat(u32(0));
            } else if (value && value.data) {
                body = body.concat(u32(8 + data_at + data.length));
                data = data.concat(value.data);
            } else {
                var inline = value.slice(0, 4);
                while (inline.length < 4) {
                    inline.push(0);
                }
                body = body.concat(inline);
            }
        });
        body = body.concat(u32(0));
        tiff = tiff.concat(body, data);
        return 8 + start;
    }
    var ifd0 = [[0x0112, 3, 1, u16(options.orientation || 1)]];
    if (options.dateTime) {
        ifd0.push([0x8769, 4, 1, {pointer: 'exif'}]);
    }
    if (options.lat != undefined) {
        ifd0.push([0x8825, 4, 1, {pointer: 'gps'}]);
    }
    var positions = {};
    ifd(ifd0);
    if (options.dateTime) {
        var exif_entries = [[0x9003, 2, 20, {data: ascii(options.dateTime)}]];
        if (options.offset) {
            exif_entries.push([0x9011, 2, 7, {data: ascii(options.offset)}]);
        }
        positions.exif = ifd(exif_entries);
    }
    if (options.lat != undefined) {
        positions.gps = ifd([
            [1, 2, 2, ascii(options.lat < 0 ? 'S' : 'N')],
            [2, 5, 3, {data: dms(options.lat)}],
            [3, 2, 2, ascii(options.lon < 0 ? 'W' : 'E')],
            [4, 5, 3, {data: dms(options.lon)}]
        ]);
    }
    pending.forEach(function(p) {
        var value = u32(positions[p.name]);
        for (var i = 0; i < 4; i++) {
            tiff[p.at + i] = value[i];
        }
    });
    var header = little ? [0x49, 0x49].concat(u16(42), u32(8)) : [0x4D, 0x4D].concat(u16(42), u32(8));
    var app1 = [0x45, 0x78, 0x69, 0x66, 0, 0].concat(header, tiff);
    bytes = [0xFF, 0xD8, 0xFF, 0xE0, 0x00, 0x10, 0x4A, 0x46, 0x49, 0x46, 0, 1, 1, 0, 0, 1, 0, 1, 0, 0];
    bytes = bytes.concat([0xFF, 0xE1, (app1.length + 2) >> 8, (app1.length + 2) & 0xFF], app1);
    bytes = bytes.concat([0xFF, 0xDA, 0x00, 0x02, 0xFF, 0xD9]);
    return new Uint8Array(bytes).buffer;
}

test('reads GPS and time from a little endian EXIF block (Android)', function() {
    var exif = snow.readExif(buildJpeg({lat: 48.1486, lon: 17.1077, dateTime: '2026:12:01 07:42:13', offset: '+01:00', orientation: 6}));
    assert.ok(Math.abs(exif.lat - 48.1486) < 1e-5, exif.lat);
    assert.ok(Math.abs(exif.lon - 17.1077) < 1e-5, exif.lon);
    assert.strictEqual(exif.dateTime, '2026:12:01 07:42:13');
    assert.strictEqual(exif.offset, '+01:00');
});

test('reads a big endian EXIF block (iPhone, many cameras)', function() {
    var exif = snow.readExif(buildJpeg({little: false, lat: 48.1159, lon: 17.0995, dateTime: '2026:11:30 16:05:00'}));
    assert.ok(Math.abs(exif.lat - 48.1159) < 1e-5);
    assert.ok(Math.abs(exif.lon - 17.0995) < 1e-5);
    assert.strictEqual(exif.offset, null);
});

test('south and west references give negative degrees', function() {
    var exif = snow.readExif(buildJpeg({lat: -33.9, lon: -70.6}));
    assert.ok(exif.lat < 0 && exif.lon < 0);
});

test('a photo without GPS has no position but keeps its time', function() {
    var exif = snow.readExif(buildJpeg({dateTime: '2026:12:01 07:42:13'}));
    assert.strictEqual(exif.lat, null);
    assert.strictEqual(exif.lon, null);
    assert.strictEqual(exif.dateTime, '2026:12:01 07:42:13');
});

test('zeros written by a camera without a fix are no position', function() {
    var exif = snow.readExif(buildJpeg({lat: 0, lon: 0}));
    assert.strictEqual(exif.lat, null);
});

test('not a JPEG, or a JPEG without EXIF, gives null', function() {
    assert.strictEqual(snow.readExif(new Uint8Array([0x89, 0x50, 0x4E, 0x47]).buffer), null);
    assert.strictEqual(snow.readExif(new Uint8Array([0xFF, 0xD8, 0xFF, 0xDA, 0, 2]).buffer), null);
});

test('a truncated EXIF block does not throw', function() {
    var full = new Uint8Array(buildJpeg({lat: 48.1, lon: 17.1, dateTime: '2026:12:01 07:42:13'}));
    var cut = full.slice(0, 60).buffer;
    assert.doesNotThrow(function() {
        snow.readExif(cut);
    });
});

test('photo time uses the EXIF offset when there is one', function() {
    var date = snow.photoTime({dateTime: '2026:12:01 07:42:13', offset: '+01:00'});
    assert.strictEqual(date.toISOString(), '2026-12-01T06:42:13.000Z');
});

test('photo time without an offset is the device local time', function() {
    var date = snow.photoTime({dateTime: '2026:12:01 07:42:13', offset: null});
    assert.strictEqual(date.getHours(), 7);
    assert.strictEqual(date.getDate(), 1);
    assert.strictEqual(snow.photoTime({dateTime: null}), null);
});

test('time windows', function() {
    var now = Date.parse('2026-12-04T12:00:00Z');
    var report = function(iso) {
        return {created_at: iso};
    };
    var day = snow.windowRange('24h', now);
    assert.ok(snow.inWindow(report('2026-12-04T01:00:00Z'), day));
    assert.ok(!snow.inWindow(report('2026-12-03T11:00:00Z'), day));
    assert.ok(snow.inWindow(report('2026-12-01T13:00:00Z'), snow.windowRange('3d', now)));
    assert.ok(!snow.inWindow(report('2026-12-01T11:00:00Z'), snow.windowRange('3d', now)));
    assert.ok(snow.inWindow(report('2026-11-28T00:00:00Z'), snow.windowRange('7d', now)));
    assert.ok(snow.inWindow(report('2025-12-01T00:00:00Z'), snow.windowRange('season', now)));
});

test('a day window covers that local day only', function() {
    var range = snow.windowRange('2026-12-02');
    var noon = new Date(2026, 11, 2, 12).toISOString();
    var day_before = new Date(2026, 11, 1, 23, 59).toISOString();
    var day_after = new Date(2026, 11, 3, 0, 0).toISOString();
    assert.ok(snow.inWindow({created_at: noon}, range));
    assert.ok(!snow.inWindow({created_at: day_before}, range));
    assert.ok(!snow.inWindow({created_at: day_after}, range));
});

test('the photo time wins over the upload time', function() {
    var range = snow.windowRange('2026-12-02');
    var marker = {taken_at: new Date(2026, 11, 2, 8).toISOString(), created_at: new Date(2026, 11, 3, 9).toISOString()};
    assert.ok(snow.inWindow(marker, range));
});

test('only known windows are accepted', function() {
    ['24h', '3d', '7d', 'season', '2026-12-01'].forEach(function(mode) {
        assert.ok(snow.isWindow(mode), mode);
    });
    ['1d', '', 'week', '2026-13-01', '2026-02-30', undefined].forEach(function(mode) {
        assert.ok(!snow.isWindow(mode), String(mode));
    });
});

test('reports within 30 m are one spot showing the newest, with a count', function() {
    // about 11 m and 22 m north of the first, and one 200 m away
    var reports = [
        {id: 1, lat: '48.14000', lon: '17.11000', type: 1, created_at: '2026-12-01T08:00:00Z'},
        {id: 2, lat: '48.14010', lon: '17.11000', type: 4, created_at: '2026-12-02T08:00:00Z'},
        {id: 3, lat: '48.14020', lon: '17.11000', type: 3, created_at: '2026-12-01T12:00:00Z'},
        {id: 4, lat: '48.14180', lon: '17.11000', type: 1, created_at: '2026-11-30T08:00:00Z'}
    ];
    var spots = snow.groupSpots(reports, 30);
    assert.strictEqual(spots.length, 2);
    var busy = spots.find(function(spot) {
        return spot.count == 3;
    });
    assert.strictEqual(busy.shown.id, 2);
    assert.strictEqual(spots.find(function(spot) {
        return spot.count == 1;
    }).shown.id, 4);
});

test('the open report is the one its spot shows', function() {
    var reports = [
        {id: 1, lat: '48.14000', lon: '17.11000', created_at: '2026-12-01T08:00:00Z'},
        {id: 2, lat: '48.14010', lon: '17.11000', created_at: '2026-12-02T08:00:00Z'}
    ];
    var spots = snow.groupSpots(reports, 30, '1');
    assert.strictEqual(spots.length, 1);
    assert.strictEqual(spots[0].shown.id, 1);
    assert.strictEqual(spots[0].count, 2);
});

test('distance in metres, also from the strings the API sends', function() {
    var metres = snow.distance('48.14000', '17.11000', '48.14010', '17.11000');
    assert.ok(Math.abs(metres - 11.1) < 0.1, metres);
    assert.ok(Math.abs(snow.distance(48.14, 17.11, 48.14, 17.1101) - 7.4) < 0.1);
});

test('bounding box', function() {
    var box = '48.086565298417796,16.9573974609375,48.253026757626124,17.238235473632812';
    assert.ok(snow.inBoundingBox(box, 48.1486, 17.1077));
    assert.ok(!snow.inBoundingBox(box, 48.72, 21.26));
    assert.ok(snow.inBoundingBox('', 0, 0));
});
