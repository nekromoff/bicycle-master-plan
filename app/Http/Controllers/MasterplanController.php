<?php

namespace App\Http\Controllers;

use App\Helpers\Helper;
use App\Models\Cycleway;
use App\Models\Marker;
use App\Models\MarkersRelation;
use App\Models\Path;
use App\Models\Relation;
use App\Services\CyclewayNormalizer;
use App\Services\NavigationSupport;
use App\Services\PathJoiner;
use Google\Client as GoogleClient;
use Google\Service\Sheets as GoogleServiceSheets;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Kris\LaravelFormBuilder\FormBuilder;
use Revolution\Google\Sheets\SheetsClient;

class MasterplanController extends Controller
{
    /** @var array<int|string, array{lat: float, lon: float}> */
    protected array $nodes = [];

    /** @var array<int, array<string, mixed>> */
    protected array $paths = [];

    /** @var array<int|string, object> */
    protected array $relations = [];

    /** @var array<int|string, int|string> */
    protected array $parents = [];

    /** @var array<int|string, object> */
    protected array $markers_new = [];

    protected int|string|false $editable_layer_id = false;

    /** @var array<int|string, mixed>|false */
    protected array|false $editable_types = false;

    /** @var array<string, string>|false */
    protected array|false $editable_allowed_filetypes = false;

    protected ?Collection $markers = null;

    protected ?Collection $paths_db = null;

    protected ?Collection $cycleways = null;

    public function map(FormBuilder $formBuilder, Request $request)
    {
        $email = '';
        $user = Auth::user();
        if ($user) {
            $email = $user->email;
        }
        $this->initialize();
        $form = $formBuilder->create(\App\Forms\AddMarkerForm::class, [
            'url' => route('data.save'),
            'method' => 'POST',
            'data' => [
                'editable_layer_id' => $this->editable_layer_id,
                'email' => $email,
            ],
        ]);

        return view('masterplan', compact('form'));
    }

    /* plays a shared route with a fake position, to try the turn by turn guidance at a desk; only with navigation configured */
    public function navigationDemo()
    {
        if (!config('map.navigation')) {
            abort(404);
        }

        return view('navigation-demo');
    }

    public function issues(Request $request)
    {
        $this->initialize();
        $markers = Marker::with('relations')->where(['layer_id' => $this->editable_layer_id, 'approved' => 1, 'deleted' => 0])->orderBy('type')->orderBy('created_at')->get();

        return view('issues', ['markers' => $markers, 'editable_layer_id' => $this->editable_layer_id, 'editable_types' => $this->editable_types]);
    }

    private function initialize(): void
    {
        $this->nodes = [];
        $this->paths = [];
        $this->relations = [];
        $this->parents = [];
        $this->editable_layer_id = Helper::getEditableLayerId();
        $this->editable_types = Helper::getEditableLayerTypes();
        $this->editable_allowed_filetypes = Helper::getEditableLayerAllowedUploadFiletypes();
    }

    public function getLayer(Request $request)
    {
        $this->initialize();
        // only a layer, and a type, the config knows
        $layers = config('map.layers');
        if (! ctype_digit((string) $request->id) or ! isset($layers[$request->id]) or $layers[$request->id]['type'] == 'base') {
            abort(404);
        }
        if (isset($request->type) and (! ctype_digit((string) $request->type) or ! isset($layers[$request->id]['types'][$request->type]))) {
            abort(404);
        }
        $markers = Marker::with(['relations', 'markerRelations.child'])->select()->where(['approved' => 1, 'deleted' => 0, 'layer_id' => $request->id]);
        if (isset($request->type)) {
            $markers = $markers->where('type', $request->type);
        }
        if ($request->id == $this->editable_layer_id) {
            $markers->addSelect(DB::raw('DATE(created_at) as date_reported'));
        }
        $this->markers = $markers->get();

        $paths_db = Path::where('layer_id', $request->id);
        if (isset($request->type)) {
            $paths_db = $paths_db->where('type', $request->type);
        }
        $this->paths_db = $paths_db->get();
        $this->cycleways = Cycleway::get()->keyBy('id');

        $layer = $layers[$request->id];
        $this->processMapFeatures($layer, $request->id, $request->type);
        if ($this->markers_new) {
            $this->markers = $this->markers->union(collect($this->markers_new));
        }

        $content['markers'] = $this->markers;
        $content['paths'] = $this->paths;
        $content['cycleways'] = $this->cycleways;

        return response()->json($content);
    }

    /**
     * The ordinary roads navigation routes over between the paths of its layer,
     * in the compact form NavigationSupport builds.
     */
    public function getNavigationSupport()
    {
        $content = (new NavigationSupport)->content();
        if ($content === null) {
            return response()->json(['points' => [], 'ways' => []]);
        }

        return response($content)->header('Content-Type', 'application/json');
    }

    public function saveData(Request $request)
    {
        $this->initialize();
        $content['success'] = 0;
        if (! $this->editable_layer_id) {
            return response()->json($content);
        }
        $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:5000',
            'email' => 'nullable|email|max:255',
            'lat' => 'required|numeric|between:-90,90',
            'lon' => 'required|numeric|between:-180,180',
            'type' => ['nullable', 'integer', Rule::in(array_keys($this->editable_types ?: []))],
            'original_id' => 'nullable|integer',
            // the type is read from the file's content, not from what the browser claims
            'file' => 'nullable|file|max:10240|mimetypes:'.implode(',', array_keys($this->editable_allowed_filetypes ?: [])),
        ]);
        DB::beginTransaction();
        $user = Auth::user();
        if ($this->editable_layer_id) {
            $file = $request->file('file');
            $filename = '';
            $url = '';
            if ($file and $this->editable_allowed_filetypes) {
                foreach ($this->editable_allowed_filetypes as $filetype => $db_column) {
                    if ($file->getMimeType() == trim($filetype)) {
                        $path = Storage::putFile('public/uploads', $file);
                        if ($db_column == 'filename') {
                            $filename = basename($path);
                        } else {
                            $url = asset('storage/uploads/'.basename($path));
                        }
                        break;
                    }
                }
            }
            if (isset($request->name) and $request->name) {
                $marker = new Marker;
                $marker->layer_id = $this->editable_layer_id;
                $marker->type = 0;
                if (isset($request->type)) {
                    $marker->type = $request->type;
                }
                $marker->lat = $request->lat;
                $marker->lon = $request->lon;
                $marker->name = $request->name;
                $marker->description = $request->description ? $request->description : '';
                $marker->filename = $filename;
                $marker->url = $url;
                $marker->email = $request->email ? $request->email : '';
                // force user email for authenticated users
                if ($user) {
                    $marker->email = $user->email;
                }
                $marker->approved = 0;
                // auto approve for admins
                if ($user and in_array($user->email, config('map.admins')) === true) {
                    $marker->approved = 1;
                }
                $marker->outdated = 0;
                $marker->deleted = 0;
                $marker->save();
                if ($request->original_id) {
                    // only a visible marker of the editable layer can be updated
                    $original_marker = Marker::where(['id' => $request->original_id, 'layer_id' => $this->editable_layer_id, 'approved' => 1, 'deleted' => 0])->first();
                    if ($original_marker and $original_marker->id) {
                        MarkersRelation::where('marker_id', $request->original_id)->update(['marker_id' => $marker->id]);
                        $marker_relation = new MarkersRelation;
                        $marker_relation->marker_id = $marker->id;
                        $marker_relation->related_marker_id = $request->original_id;
                        $marker_relation->save();
                        $original_marker->outdated = 1;
                        // auto delete for admins
                        if ($user and in_array($user->email, config('map.admins')) === true) {
                            $original_marker->deleted = 1;
                        }
                        $original_marker->save();
                    }
                }
                $content['success'] = 1;
            }
        }
        DB::commit();

        return response()->json($content);
    }

    public function editData(Request $request)
    {
        $this->initialize();
        $user = Auth::user();
        $content['success'] = 0;
        $request->validate(['id' => 'required|integer']);
        // only a visible marker of the editable layer can be reported
        $marker = $this->editable_layer_id ? Marker::where(['id' => $request->id, 'layer_id' => $this->editable_layer_id, 'approved' => 1, 'deleted' => 0])->first() : null;
        if ($marker) {
            $marker->outdated = 1;
            // auto delete for admins
            if ($user and in_array($user->email, config('map.admins')) === true) {
                $marker->deleted = 1;
            }
            $marker->save();
            $content['success'] = 1;
        }

        return response()->json($content);
    }

    public function refreshOSMData(Request $request)
    {
        $bounding_box = config('map.bounding_box');
        $osm_data = config('map.osm_data');
        if (is_array($osm_data)) {
            foreach ($osm_data as $data) {
                $filename = 'osm/'.$data['file'];
                $data = str_replace('{{bbox}}', $bounding_box, $data['data']);
                if (isset($request->force) or ! Storage::exists($filename) or Storage::lastModified($filename) < time() - 86400) {
                    $this->fetchAndSaveOverpassData($filename, $data);
                }
            }
        }
        // built here, so that the first visitor to start navigating does not wait for it
        (new NavigationSupport)->content();
    }

    public function fetchAndSaveOverpassData($filename, $data): void
    {
        $servers = (array) config('map.osm_server');
        $content = null;
        foreach ($servers as $server) {
            // Overpass prefers POST for long queries
            $response = $this->fetchUrl($server, http_build_query(['data' => $data]));
            if ($response !== null and json_decode($response) !== null) {
                $content = $response;
                break;
            }
            Log::warning('Overpass fetch failed, trying next server', ['server' => $server, 'file' => $filename]);
        }
        if ($content === null) {
            // keep previously downloaded data instead of overwriting it with an empty/error response
            Log::error('Overpass fetch failed on all servers, keeping existing data', ['file' => $filename]);

            return;
        }
        Storage::put($filename, $content);
    }

    /**
     * Fetch a remote URL with our user agent, returning null instead of throwing when it fails.
     */
    protected function fetchUrl(string $url, ?string $post_data = null): ?string
    {
        $options = [
            'http' => [
                'header' => "User-agent: bicycle-master-plan (https://github.com/nekromoff/bicycle-master-plan)\r\n",
                'timeout' => 300,
                // return the body instead of throwing on 4xx/5xx, so callers can decide what to do
                'ignore_errors' => true,
            ],
        ];
        if ($post_data !== null) {
            $options['http']['method'] = 'POST';
            $options['http']['header'] .= "Content-type: application/x-www-form-urlencoded\r\n";
            $options['http']['content'] = $post_data;
        }
        $response = @file_get_contents($url, false, stream_context_create($options));
        $status = null;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $matches)) {
                $status = (int) $matches[1];
            }
        }
        if ($response === false or ($status !== null and $status !== 200)) {
            Log::warning('Fetch failed', ['url' => $url, 'status' => $status]);

            return null;
        }

        return $response;
    }

    public function refreshBikeshareData(Request $request)
    {
        $bikeshares = config('bikeshare.bikeshares');
        foreach ($bikeshares as $bikeshare_key => $bikeshare) {
            $stands = [];
            foreach ((array) $bikeshare['url'] as $url) {
                $content = $this->fetchUrl(trim($url));
                $feed_stands = $content === null ? null : json_decode($content, true);
                if (! is_array($feed_stands)) {
                    Log::warning('Bikeshare feed unavailable or invalid, skipping', ['bikeshare' => $bikeshare_key, 'url' => trim($url)]);

                    continue;
                }
                $stands = array_merge($stands, $feed_stands);
            }
            // if dot notation used, access deeply nested array
            if ($bikeshare['stands']) {
                $stands = Arr::get($stands, $bikeshare['stands']);
            }
            foreach ((array) $stands as $stand) {
                $name = $bikeshare_key;
                if ($bikeshare['name']) {
                    $name = trim($stand[$bikeshare['name']]);
                }
                $description = '';
                if ($bikeshare['description']) {
                    $description = trim($stand[$bikeshare['description']]);
                }
                if ($bikeshare['bicycle_count']) {
                    $description = trim($stand[$bikeshare['bicycle_count']])."\n".$description;
                }
                // a third party's feed, shown as markup on the map, so no tags of its own
                $description = strip_tags($description);
                if (is_array($bikeshare['coords'])) {
                    $array = Arr::dot($stand);
                    $lat = $array[$bikeshare['coords'][0]];
                    $lon = $array[$bikeshare['coords'][1]];
                } else {
                    $coords = explode(',', $stand[$bikeshare['coords']]);
                    $lat = trim($coords[0]);
                    $lon = trim($coords[1]);
                }
                $filename = '';
                if ($bikeshare['filename']) {
                    $filename = trim($stand[$bikeshare['filename']]);
                }
                Marker::updateOrCreate(['layer_id' => $bikeshare['layer_id'], 'type' => $bikeshare['type'], 'lat' => $lat, 'lon' => $lon, 'name' => $name], ['description' => $description, 'url' => '', 'filename' => $filename, 'email' => '', 'approved' => 1, 'outdated' => 0, 'deleted' => 0]);
            }
        }
    }

    public function refreshGooglesheetData(Request $request)
    {
        $sheets = self::createGoogleServiceSheets();
        $rows = $sheets->spreadsheet(config('google.SPREADSHEET_FILE'))->sheet(config('google.SPREADSHEET_SHEET'))->all();
        $structure = config('google.SHEET_STRUCTURE');
        $map_details = config('google.MAP_DETAILS');
        for ($i = 1; $i < count($rows); $i++) {
            $name = trim($rows[$i][$structure['name']]);
            $coords = trim($rows[$i][$structure['coords']]);
            $url = trim($rows[$i][$structure['url']]);
            $coords = explode(',', $coords);
            // skip records without coords
            if (count($coords) > 1 and $coords[0]) {
                $lat = trim($coords[0]);
                $lon = trim($coords[1]);
                if (is_array($structure['description'])) {
                    $description = '';
                    foreach ($structure['description'] as $key => $column) {
                        $temp_desc = trim($rows[$i][$column]);
                        if ($temp_desc) {
                            $description .= $temp_desc;
                            // add line break, if not last one
                            if ($key < count($structure['description']) - 1) {
                                $description .= '<br>';
                            }
                        }
                    }
                } else {
                    $description = trim($rows[$i][$structure['description']]);
                }
                $cycleways = explode(',', trim($rows[$i][$structure['cycleways']]));
                $marker = Marker::updateOrCreate(['layer_id' => $map_details['layer_id'], 'type' => $map_details['type'], 'lat' => $lat, 'lon' => $lon, 'name' => $name], ['description' => $description, 'url' => $url, 'filename' => '', 'email' => '', 'approved' => 1, 'outdated' => 0, 'deleted' => 0]);
                foreach ($cycleways as $cycleway) {
                    $cycleway = trim($cycleway);
                    // skip records with cycleways not filled (#N/A in Google sheets)
                    if ($cycleway and $cycleway != '#N/A') {
                        $cycleway_record = Cycleway::updateOrCreate(['sign' => $cycleway], ['name' => $cycleway, 'description' => '', 'url' => '']);
                        Relation::updateOrCreate(['marker_id' => $marker->id, 'cycleway_id' => $cycleway_record->id]);
                    }
                }
            }
        }
    }

    public function refreshFeedData(Request $request)
    {
        $sheets = self::createGoogleServiceSheets();
        foreach (config('feed.feeds') as $feed) {
            if ($feed['type'] == 'google_sheet') {
                $layer_id = $feed['layer_id'];
                $rows = $sheets->spreadsheet($feed['url'])->sheet('markers')->all();
                foreach ($rows as $key => $row) {
                    if (! $key) {
                        continue;
                    }
                    $name = $row[$feed['name']];
                    $description = trim($row[$feed['description']]);
                    $filename = trim($row[$feed['filename']]);
                    $link = trim($row[$feed['link']]);
                    if (is_array($feed['coords'])) {
                        $lat = trim($row[$feed['coords'][0]]);
                        $lon = trim($row[$feed['coords'][1]]);
                    } else {
                        $coords = explode(',', $row[$feed['coords']]);
                        $lat = trim($coords[0]);
                        $lon = trim($coords[1]);
                    }
                    $marker = Marker::updateOrCreate(['layer_id' => $layer_id, 'type' => 1, 'lat' => $lat, 'lon' => $lon, 'name' => $name], ['description' => $description, 'filename' => $filename, 'url' => $link, 'email' => '', 'approved' => 1, 'outdated' => 0, 'deleted' => 0]);
                    if (isset($row[$feed['cycleways']])) {
                        $cycleways = explode(',', trim($row[$feed['cycleways']]));
                        foreach ($cycleways as $cycleway) {
                            $cycleway = trim($cycleway);
                            // skip records with cycleways not filled (#N/A in Google sheets)
                            if ($cycleway and $cycleway != '#N/A') {
                                $cycleway_record = Cycleway::updateOrCreate(['sign' => $cycleway], ['name' => $cycleway, 'description' => '', 'url' => '']);
                                Relation::updateOrCreate(['marker_id' => $marker->id, 'cycleway_id' => $cycleway_record->id]);
                            }
                        }
                    }
                }
            }
        }
    }

    private static function createGoogleServiceSheets(): SheetsClient
    {
        $client = new GoogleClient;
        $client->setApplicationName(config('google.APPLICATION_NAME'));
        $client->setClientId(config('google.CLIENT_ID'));
        $client->setScopes([config('google.SPREADSHEETS_SCOPE')]);
        $client->setAuthConfig(config('google.KEY_FILE'));
        $client->useApplicationDefaultCredentials();
        if ($client->isAccessTokenExpired()) {
            $client->refreshTokenWithAssertion();
        }
        $service = new GoogleServiceSheets($client);
        $sheets = new SheetsClient;
        $sheets->setService($service);

        return $sheets;
    }

    /**
     * Markers from an OSM extract.
     *
     * Bicycle parking is mapped as a point where it is a stand or two, and as an area
     * where it is a shed, a building or a fenced compound - which arrives as a way, or
     * as a multipolygon relation. An area is placed at the centre of its outline, the
     * closest a pin can get to a shape.
     *
     * The nodes making up those outlines come back untagged, because the query asks for
     * the geometry as well. They are corners, not places, and are skipped.
     */
    private function markersFromOsm(string $filename, int|string $layer_id, int|string $type): void
    {
        $result = json_decode(Storage::get($filename));
        $nodes = [];
        $ways = [];
        foreach ($result->elements as $item) {
            if ($item->type == 'node') {
                $nodes[$item->id] = [$item->lat, $item->lon];
            } elseif ($item->type == 'way') {
                $ways[$item->id] = $item->nodes;
            }
        }
        foreach ($result->elements as $item) {
            if ($item->type == 'node') {
                if (! isset($item->tags)) {
                    continue;
                }
                $this->addOsmMarker($layer_id, $type, $item->id, $item->lat, $item->lon, (array) $item->tags);
            } elseif ($item->type == 'way' and isset($item->tags)) {
                $centre = $this->centre($this->coordinates($item->nodes, $nodes));
                if ($centre) {
                    // a way and a node can share an id, so an area keeps its own prefix
                    $this->addOsmMarker($layer_id, $type, 'w'.$item->id, $centre[0], $centre[1], (array) $item->tags);
                }
            } elseif ($item->type == 'relation' and isset($item->tags)) {
                $coordinates = [];
                foreach ($item->members as $member) {
                    if ($member->type == 'way' and isset($ways[$member->ref])) {
                        $coordinates = array_merge($coordinates, $this->coordinates($ways[$member->ref], $nodes));
                    } elseif ($member->type == 'node' and isset($nodes[$member->ref])) {
                        $coordinates[] = $nodes[$member->ref];
                    }
                }
                $centre = $this->centre($coordinates);
                if ($centre) {
                    $this->addOsmMarker($layer_id, $type, 'r'.$item->id, $centre[0], $centre[1], (array) $item->tags);
                }
            }
        }
    }

    /** @param array<string, mixed> $tags */
    private function addOsmMarker(int|string $layer_id, int|string $type, int|string $osm_id, float $lat, float $lon, array $tags): void
    {
        $marker_new_id = $layer_id.'-'.$osm_id;
        $marker = ['id' => $marker_new_id, 'lat' => $lat, 'lon' => $lon, 'name' => '', 'description' => '', 'type' => $type, 'layer_id' => $layer_id];
        if ($tags) {
            $marker['info'] = $tags;
        }
        $this->markers_new[$marker_new_id] = (object) $marker;
    }

    /**
     * @param  list<int|string>  $node_ids
     * @param  array<int|string, array{0: float, 1: float}>  $nodes
     * @return list<array{0: float, 1: float}>
     */
    private function coordinates(array $node_ids, array $nodes): array
    {
        $coordinates = [];
        foreach ($node_ids as $node_id) {
            if (isset($nodes[$node_id])) {
                $coordinates[] = $nodes[$node_id];
            }
        }

        return $coordinates;
    }

    /**
     * @param  list<array{0: float, 1: float}>  $coordinates
     * @return array{0: float, 1: float}|null
     */
    private function centre(array $coordinates): ?array
    {
        if (! $coordinates) {
            return null;
        }
        $lat = 0.0;
        $lon = 0.0;
        foreach ($coordinates as $coordinate) {
            $lat += $coordinate[0];
            $lon += $coordinate[1];
        }

        return [$lat / count($coordinates), $lon / count($coordinates)];
    }

    private function processMapFeatures($layer, $layer_id, $type): void
    {
        $i = count($this->paths);
        if ($layer['type'] == 'path' and isset($layer['file'])) {
            $filename = 'osm/'.$layer['file'];
            $content = Storage::get($filename);
            $result = json_decode($content);
            $data = $result->elements;
            // preprocess nodes
            foreach ($data as $item) {
                if ($item->type == 'node') {
                    $this->nodes[$item->id] = ['lat' => $item->lat, 'lon' => $item->lon];
                } elseif ($item->type == 'relation') {
                    $this->relations[$item->id] = $item->tags;
                    foreach ($item->members as $member) {
                        if (! isset($this->parents[$member->ref])) {
                            $this->parents[$member->ref] = $item->id;
                        } elseif (isset($this->parents[$member->ref]) and isset($this->relations[$this->parents[$member->ref]]->state) and $this->relations[$this->parents[$member->ref]]->state == 'proposed') {
                            // overwrite proposed with completed in case of multiple relations
                            $this->parents[$member->ref] = $item->id;
                        } elseif (isset($this->parents[$member->ref]) and isset($this->relations[$this->parents[$member->ref]]->state) and $this->relations[$this->parents[$member->ref]]->state == 'completed') {
                            // do nothing (we don't want to overwrite completed with proposed in case of multiple relations)
                        }
                    }
                }
            }
            foreach ($data as $item) {
                if ($item->type == 'way') {
                    foreach ($item->nodes as $key => $node) {
                        if (isset($this->parents[$item->id])) {
                            $relation_id = $this->parents[$item->id];
                            $this->paths[$i]['info'] = (array) $this->relations[$relation_id];
                        }
                        $this->paths[$i]['nodes'][] = [$this->nodes[$node]['lat'], $this->nodes[$node]['lon']];
                    }
                    if (isset($item->tags)) {
                        $this->paths[$i]['info'] = (array) $item->tags;
                    }
                    // resolve side-specific cycleway tagging into left/right features
                    // (info is the way's own tags, or the parent relation's where it has none)
                    if (isset($this->paths[$i]['info'])) {
                        $normalizer = new CyclewayNormalizer;
                        $tags = $this->paths[$i]['info'];
                        /*
                            A way that says it carries no cycling infrastructure has
                            nothing to draw. A member of a route relation is drawn for
                            belonging to that route, whatever its own tags say, so the
                            planned network is never thinned by this.
                        */
                        if (! isset($this->parents[$item->id]) and ! $normalizer->isDrawable($tags)) {
                            unset($this->paths[$i]);

                            continue;
                        }
                        $sides = $normalizer->sides($tags);
                        if ($sides) {
                            $this->paths[$i]['sides'] = $sides;
                        }
                        $this->paths[$i]['info'] = $normalizer->centreTags($tags, $sides);
                        // only the keys that moved onto a side feature, so the client can
                        // put the whole tag set back together without shipping it twice
                        $moved = array_diff_key($tags, $this->paths[$i]['info']);
                        if ($moved) {
                            $this->paths[$i]['side_tags'] = $moved;
                        }
                    }
                    $this->paths[$i]['layer_id'] = $layer_id;
                    $this->paths[$i]['id'] = $layer_id.'-'.$item->id;
                    $i++;
                }
            }
            // OSM splits a street on any tag change, so put the pieces back together
            $this->paths = (new PathJoiner)->join($this->paths);
        } elseif ($layer['type'] == 'path') {
            $temp_paths = $this->paths_db;
            $temp_paths = $temp_paths->where('layer_id', $layer_id);
            foreach ($temp_paths as $path) {
                $this->paths[$i]['id'] = $layer_id.'-'.$path->id;
                $this->paths[$i]['layer_id'] = $path->layer_id;
                $this->paths[$i]['info']['name'] = $path->name;
                $this->paths[$i]['info']['description'] = $path->description;
                $this->paths[$i]['info']['class'] = $layer['class'];
                $this->paths[$i]['nodes'][] = [$path->lat_start, $path->lon_start];
                $this->paths[$i]['nodes'][] = [$path->lat_end, $path->lon_end];
                $i++;
            }
        } elseif ($layer['type'] == 'marker') {
            if (isset($layer['file'])) {
                $this->markersFromOsm('osm/'.$layer['file'], $layer_id, 999);
            } elseif (isset($layer['types']) and is_array($layer['types'][$type])) {
                if (isset($layer['types'][$type]['file'])) {
                    $this->markersFromOsm('osm/'.$layer['types'][$type]['file'], $layer_id, $type);
                }
            }
        } elseif ($layer['type'] == 'combined') {
            $temp_paths = $this->paths_db;
            $temp_paths = $temp_paths->where('layer_id', $layer_id);
            foreach ($temp_paths as $path) {
                $this->paths[$i]['id'] = $layer_id.'-'.$path->id;
                $this->paths[$i]['layer_id'] = $path->layer_id;
                $this->paths[$i]['info']['name'] = $path->name;
                $this->paths[$i]['info']['description'] = $path->description;
                $this->paths[$i]['info']['class'] = $layer['class'];
                $this->paths[$i]['nodes'][] = [$path->lat_start, $path->lon_start];
                $this->paths[$i]['nodes'][] = [$path->lat_end, $path->lon_end];
                $i++;
            }
        }
    }

    public function admin(Request $request)
    {
        $this->initialize();
        $user = Auth::user();
        if ($user and in_array($user->email, config('map.admins')) === true) {
            $markers['submitted'] = Marker::with('relations')->where(['layer_id' => $this->editable_layer_id, 'approved' => 0, 'deleted' => 0])->orderBy('type')->orderBy('created_at')->get();
            $markers['outdated'] = Marker::with('relations')->where(['layer_id' => $this->editable_layer_id, 'approved' => 1, 'outdated' => 1, 'deleted' => 0])->orderBy('type')->orderBy('created_at')->get();

            return view('admin', ['markers' => $markers, 'editable_layer_id' => $this->editable_layer_id, 'editable_types' => $this->editable_types]);
        }

        return redirect()->route('login', ['provider' => 'google']);
    }
}
