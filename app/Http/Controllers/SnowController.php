<?php

namespace App\Http\Controllers;

use App\Helpers\Helper;
use App\Models\Marker;
use App\Services\SnowPhoto;
use App\Services\SnowSettings;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/*
    Snow reports: a photo of a bike path that is not cleared, sent from the /snow page, shown on
    the map's snow layer straight away. Admins remove what does not belong there afterwards.
    Switched on by map.snow in config/map.php, see the README.
*/
class SnowController extends Controller
{
    // marker type => state of the path, in English as the translation files key it
    public const STATES = [1 => 'Snow', 2 => 'Ice / frozen', 3 => 'Partly cleared', 4 => 'Cleared'];

    public const LOCATION_SOURCES = ['exif', 'device', 'map'];

    // off season the page says when reporting opens again; under an address of map.snow.urls, in its @language
    public function form(?string $language = null)
    {
        $snow = $this->snow(true);
        // for this page only: the language the visitor chose for the map (cookie) stays as it is
        if ($this->isLanguage($language)) {
            config(['map.language' => $language]);
        }

        return view('snow', ['snow' => $snow, 'states' => self::STATES]);
    }

    public function report(Request $request)
    {
        $snow = $this->snow();
        $request->validate([
            // the page sends a JPEG made in the browser, other senders may send the phone's original
            'photo' => 'required|file|max:15360|mimetypes:image/jpeg,image/png,image/webp',
            'state' => ['required', 'integer', Rule::in(array_keys(self::STATES))],
            'lat' => 'nullable|required_with:lon|numeric|between:-90,90',
            'lon' => 'nullable|required_with:lat|numeric|between:-180,180',
            'location_source' => ['nullable', Rule::in(self::LOCATION_SOURCES)],
            'taken_at' => 'nullable|date',
        ]);
        // the slot is taken before the slow photo work, so that reports sent all at once cannot slip through
        // together; a refused report gives it back, so a rider whose first tries were refused can still send
        $limit_key = 'snow-report:'.$request->ip();
        if (RateLimiter::hit($limit_key, 3600) > (int) $snow['rate_limit']) {
            RateLimiter::decrement($limit_key, 3600);

            return response()->json(['message' => 'too_many'], 429);
        }
        try {
            $marker = $this->save($request, $snow);
        } catch (\Throwable $e) {
            RateLimiter::decrement($limit_key, 3600);
            throw $e;
        }

        return response()->json(['success' => 1, 'id' => $marker->id, 'lat' => $marker->lat, 'lon' => $marker->lon]);
    }

    // the photo checked, placed in place and time, and saved as an approved marker
    private function save(Request $request, array $snow): Marker
    {
        $file = $request->file('photo');
        // the size is read from the header: a small file can claim a huge picture that GD would run out of memory on
        $size = @getimagesize($file->getRealPath());
        if (! $size or $size[0] * $size[1] > SnowPhoto::MAX_PIXELS) {
            throw ValidationException::withMessages(['photo' => 'photo_too_large']);
        }
        $exif = SnowPhoto::read($file->getRealPath(), $snow['timezone']);

        // where: what the page worked out, otherwise the photo's own GPS
        if ($request->filled('lat')) {
            $lat = (float) $request->lat;
            $lon = (float) $request->lon;
            $source = $request->location_source ?: 'map';
        } elseif ($exif['lat'] !== null) {
            $lat = $exif['lat'];
            $lon = $exif['lon'];
            $source = 'exif';
        } else {
            throw ValidationException::withMessages(['lat' => 'no_location']);
        }
        if (! $this->inBoundingBox($lat, $lon)) {
            throw ValidationException::withMessages(['lat' => 'outside_area']);
        }

        // when: the time the photo was taken (validated as a date), never in the future, and not from an older snowfall
        $now = Carbon::now('UTC');
        // a time sent without an offset is the map's local time, like an EXIF time without one
        $taken_at = ($request->filled('taken_at') ? Carbon::parse($request->taken_at, $snow['timezone'])->utc() : $exif['taken_at'])?->min($now);
        if ($taken_at?->lessThan($now->copy()->subHours($snow['max_photo_age_hours']))) {
            throw ValidationException::withMessages(['taken_at' => 'photo_too_old']);
        }

        $marker = new Marker;
        $marker->layer_id = $snow['layer'];
        $marker->type = (int) $request->state;
        $marker->lat = $lat;
        $marker->lon = $lon;
        $marker->name = '';
        $marker->description = '';
        $marker->url = '';
        $marker->email = '';
        // a photo that cannot be saved again without its metadata is not published as sent
        $marker->filename = SnowPhoto::store($file, $exif['orientation'], (int) $snow['photo_size'])
            ?? throw ValidationException::withMessages(['photo' => 'photo_unreadable']);
        // shown at once, admins take down what does not belong there
        $marker->approved = 1;
        $marker->outdated = 0;
        $marker->deleted = 0;
        $marker->taken_at = $taken_at;
        $marker->location_source = $source;
        $marker->save();

        return $marker;
    }

    /**
     * The season's reports, the map filters them by time itself. Unlike /data/layer, checked again on
     * every load (an unchanged answer is a short 304), so that a report just sent is on the map.
     */
    public function data()
    {
        $snow = $this->snow();
        $markers = Marker::where(['layer_id' => $snow['layer'], 'approved' => 1, 'deleted' => 0])
            ->where('created_at', '>=', $snow['season_start']->copy()->utc())
            ->orderBy('created_at')
            ->get(['id', 'layer_id', 'type', 'lat', 'lon', 'filename', 'created_at', 'taken_at', 'location_source']);

        return response()->json(['markers' => $markers, 'paths' => []]);
    }

    // also off season, so that admins can still tidy up after the winter
    public function remove(Request $request, $id)
    {
        $snow = $this->snow(true);
        abort_unless(Helper::isAdmin(), 403);
        $marker = Marker::where(['id' => $id, 'layer_id' => $snow['layer']])->firstOrFail();
        $marker->deleted = 1;
        $marker->save();
        // the photo is what may not be shown (a face, a number plate), so it goes too, not only the marker
        if ($marker->filename) {
            Storage::delete('public/uploads/'.$marker->filename);
        }

        return response()->json(['success' => 1]);
    }

    // a language the map has texts for, as the Language middleware checks it
    private function isLanguage($code): bool
    {
        return is_string($code) and preg_match('/^[a-z]{2,3}$/', $code) and is_file(public_path('translations/'.$code.'.js'));
    }

    // the snow setup, or a 404 while it is switched off (or out of season, unless @closed_ok)
    private function snow(bool $closed_ok = false): array
    {
        $snow = SnowSettings::get();
        abort_unless($snow and ($snow['open'] or $closed_ok), 404);

        return $snow;
    }

    private function inBoundingBox(float $lat, float $lon): bool
    {
        $box = array_map('floatval', explode(',', (string) config('map.bounding_box')));
        if (count($box) != 4) {
            return true;
        }

        return $lat >= $box[0] and $lat <= $box[2] and $lon >= $box[1] and $lon <= $box[3];
    }
}
