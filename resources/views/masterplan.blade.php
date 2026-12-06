@php($snow = \App\Services\SnowSettings::get())
<!doctype html>
<html lang="{{config('map.language')}}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">
        <title>{{config('map.name')}}</title>
        <link rel="shortcut icon" href="{{asset('images/'.config('map.image'))}}"/>
        <link rel="stylesheet" href="{{asset('css/bootstrap.min.css')}}" />
        <link rel="stylesheet" href="{{asset('css/leaflet.css')}}" />
        <link rel="stylesheet" href="{{asset('css/MarkerCluster.Default.css')}}" />
        <link rel="stylesheet" href="{{asset('css/easy-button.css')}}" />
        <link rel="stylesheet" href="{{asset('css/main.css')}}">
        <link rel="stylesheet" href="{{asset(config('map.stylesheet'))}}">
        @if (config('map.navigation'))
            <link rel="stylesheet" href="{{asset('css/navigation.css')}}?v={{filemtime(public_path('css/navigation.css'))}}">
        @endif
        @if ($snow['open'] ?? false)
            <link rel="stylesheet" href="{{asset('css/snow.css')}}?v={{filemtime(public_path('css/snow.css'))}}">
        @endif
        <link rel="canonical" href="{{secure_url('/')}}" />
        <meta name="description" content="{{substr(strip_tags(Helper::intro()),0,300)}}">
        <meta property="og:title" content="{{config('map.name')}}">
        <meta property="og:description" content="{{substr(strip_tags(Helper::intro()),0,255)}}">
        <meta property="og:image" content="{{asset('images/'.config('map.image'))}}">
        <meta property="og:url" content="{{secure_url('/')}}">
        <meta property="og:type" content="website">
        <meta name="twitter:title" content="{{config('map.name')}}">
        <meta name="twitter:description" content="{{substr(strip_tags(Helper::intro()),0,150)}}">
        <meta name="twitter:image" content="{{ asset('images/'.config('map.image')) }}">
        <meta name="twitter:card" content="summary_large_image">
    </head>
    <body>
        <div id="sidebar">
            <div class="row bg-light d-md-none">
                <div class="col">
                    <button class="btn btn-sm btn-light btn-block close">▽</button>
                </div>
            </div>
            <div class="row h-100 no-gutters bg-light">
                <div class="col-md-2 col-xl-1 d-none d-md-block">
                    <button class="btn h-100 btn-lg btn-light btn-block close">▷</button>
                </div>
                <div class="col-md-10 col-xl-11 bg-white p-3" id="sidebar-content">
                </div>
            </div>
        </div>
        <div id="map"></div>
        <script src="{{asset('js/leaflet.js')}}"></script>
        <script src="{{asset('js/leaflet.markercluster.js')}}"></script>
        <script src="{{asset('js/easy-button.js')}}"></script>
        <script src="{{asset('js/leaflet.markercluster.layersupport.js')}}"></script>
        <script src="{{asset('js/leaflet.textpath.js')}}"></script>
        <script src="{{asset('js/leaflet.geometryutil.js')}}"></script>
        <script src="{{asset('js/leaflet.almostover.js')}}"></script>
        <script src="{{asset('js/leaflet.polylineoffset.js')}}"></script>
        <script src="{{asset('js/i18n.min.js')}}"></script>
        <script src="{{asset('translations/'.config('map.language').'.js')}}"></script>
        <script src="{{asset('js/waynames.js')}}"></script>
        <script src="{{asset('js/crosssection.js')}}"></script>
        <script src="{{asset('js/main.js')}}"></script>
        @if (config('map.navigation'))
            <script src="{{asset('js/guidance.js')}}?v={{filemtime(public_path('js/guidance.js'))}}"></script>
            <script src="{{asset('js/navigation.js')}}?v={{filemtime(public_path('js/navigation.js'))}}"></script>
        @endif
        @if ($snow['open'] ?? false)
            <script src="{{asset('js/snow-core.js')}}?v={{filemtime(public_path('js/snow-core.js'))}}"></script>
            <script src="{{asset('js/snow.js')}}?v={{filemtime(public_path('js/snow.js'))}}"></script>
        @endif
        <script>
        i18n.translator.add(translation);
        core.config={!! json_encode(Helper::publicConfig()) !!};
        core.default_language=core.config.default_language;
        core.editable_layer_id=getEditableLayerId();
        core.storage_path='{{asset('...')}}'.replace('...','');
        {{-- every translation file there is can be switched to, see switchLanguage() --}}
        core.languages={!! json_encode(array_values(array_map(function ($file) { return basename($file, '.js'); }, glob(public_path('translations/*.js'))))) !!};
        @foreach (config('map.layers') as $layer_id=>$layer)
            @if ($layer['type']=='base')
                var base = L.tileLayer('{{$layer['url']}}', {
                    {!!Helper::jsGetOptions($layer['options'])!!}
                });
            @elseif ($layer['type']=='path')
                @if (isset($layer['types']))
                    @foreach ($layer['types'] as $type_id=>$type)
                        core.layers.layer{{$layer_id}}_type{{$type_id}} = L.layerGroup();
                    @endforeach
                @else
                    core.layers.layer{{$layer_id}} = L.layerGroup();
                @endif
            @elseif ($layer['type']=='combined')
                core.layers.layer{{$layer_id}} = L.layerGroup();
            @elseif ($layer['type']=='marker')
                @if (isset($layer['types']))
                    @foreach ($layer['types'] as $type_id=>$type)
                        core.layers.layer{{$layer_id}}_type{{$type_id}} = L.layerGroup();
                        @if (isset($type['cluster']) and $type['cluster']==true)
                            core.clusters.layer{{$layer_id}}_type{{$type_id}} = L.markerClusterGroup.layerSupport({
                                {!!Helper::jsGetOptions($type['options'])!!}
                            });
                        @endif
                    @endforeach
                @else
                    core.layers.layer{{$layer_id}} = L.layerGroup();
                @endif
            @endif
        @endforeach
        core.options.zoom={{ config('map.zoom') }};
        core.options.center=[{{ config('map.center')[0] }},{{config('map.center')[1] }}];
        forceOptions();
        var map = L.map('map', {
            center: core.options.center,
            zoom: core.options.zoom,
            // added bottom right further down, together with the location button
            zoomControl: false,
            zoomSnap: 0.5,
            zoomDelta: 0.5,
            tap: false, // fixes Safari issues with popups
            tapTolerance: 20,
            // how far from a line or marker a tap still counts, fingers are less precise than a mouse
            almostDistance: L.Browser.mobile ? 25 : 10,
            // tracked on desktop as well, so the cursor can show what a click would hit
            almostOnMouseMove: !L.Browser.mobile,
            layers: [
                @foreach (config('map.default_layers') as $layer)
                    @if ($layer!='base')
                        @if (strpos($layer, '/') !== false)
                            core.layers.layer{{explode('/',$layer)[0]}}_type{{explode('/',$layer)[1]}}
                        @else
                            core.layers.layer{{$layer}}
                        @endif
                    @else
                        {{$layer}}
                    @endif
                    @if (!$loop->last)
                        ,
                    @endif
                @endforeach
            ]
        });
        var baselayers = {
            'base': {{config('map.default_layers')[0]}}
        };
        var overlays = {
            {!!Helper::jsGetOverlays()!!}
        };
        core.layers_control = L.control.layers(baselayers, overlays, {
            hideSingleBase: true
        }).addTo(map);
        /*
            Bottom corners stack upwards: a control added later sits above the ones added
            before it, so the zoom goes first and the location button lands right above it.
        */
        var zoom_control = L.control.zoom({
            position: 'bottomright',
            zoomInTitle: i18n('Zoom in'),
            zoomOutTitle: i18n('Zoom out')
        }).addTo(map);
        // the page's own tooltips instead of the browser's delayed ones
        zoom_control.getContainer().querySelectorAll('a').forEach(function(button) {
            button.setAttribute('data-toggle', 'tooltip');
            button.setAttribute('data-i18n-title', button.classList.contains('leaflet-control-zoom-in') ? 'Zoom in' : 'Zoom out');
            button.setAttribute('data-placement', 'left');
        });
        L.easyButton('<span class="locate" data-toggle="tooltip" data-placement="left" data-i18n-title="My location" title="'+ i18n("My location")+'">◎</span>', locateUser, {
            position: 'bottomright'
        }).addTo(map);
        L.control.scale({imperial: false}).addTo(map);
        if (!getCookie('intro_off')) {
            openHelp(introContent());
            map.setView([core.options.center[0], core.options.center[1]], core.options.zoom);
        }
        @if ($snow['open'] ?? false)
            snow.init(map, {!! json_encode(['layer' => $snow['layer'], 'window' => $snow['window'], 'admin' => Helper::isAdmin(), 'states' => \App\Http\Controllers\SnowController::STATES]) !!});
        @endif
        {!!Helper::jsSetupClusters()!!}
        {{-- before the UI buttons: top corners stack downwards, so navigation lands above help --}}
        @if (config('map.navigation'))
            navigation.init(map, core.config.navigation);
        @endif
        {!!Helper::jsSetupUI()!!}
    </script>
    <div id="form" class="d-none">
        {!! form($form) !!}
    </div>
    </body>
</html>
