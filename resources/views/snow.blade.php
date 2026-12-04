<!doctype html>
<html lang="{{config('map.language')}}" class="snow-page">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <title>{{config('map.name')}}</title>
        <link rel="shortcut icon" href="{{asset('images/'.config('map.image'))}}"/>
        <link rel="stylesheet" href="{{asset('css/bootstrap.min.css')}}" />
        <link rel="stylesheet" href="{{asset('css/leaflet.css')}}" />
        <link rel="stylesheet" href="{{asset('css/main.css')}}">
        <link rel="stylesheet" href="{{asset(config('map.stylesheet'))}}">
        <link rel="stylesheet" href="{{asset('css/snow.css')}}?v={{filemtime(public_path('css/snow.css'))}}">
    </head>
    <body>
        <header class="bg-light border-bottom">
            <div class="snow-main py-2">
                <a href="{{route('map')}}" class="btn btn-link px-0">‹ <span data-i18n="Map">Map</span></a>
                <h1 class="h5 mb-0" data-i18n="Report a snowy bike path">Report a snowy bike path</h1>
            </div>
        </header>
        @if (! $snow['open'])
            <main class="snow-main py-3">
                <div class="alert alert-info">
                    <span data-i18n="Reporting is closed until">Reporting is closed until</span>
                    <strong class="snow-date" data-date="{{$snow['opens']->toDateString()}}">{{$snow['opens']->toDateString()}}</strong>.
                </div>
                <a class="btn btn-primary btn-block" href="{{route('map')}}" data-i18n="Show on the map">Show on the map</a>
            </main>
        @else
            <main class="snow-main py-3" id="snow-form">
                <section class="mb-4">
                    <label class="btn btn-primary btn-lg btn-block mb-0">
                        <span aria-hidden="true">📷</span> <span data-i18n="Take a photo">Take a photo</span>
                        <input type="file" accept="image/*" capture="environment" id="photo-camera" hidden>
                    </label>
                    <label class="btn btn-link btn-block mb-0">
                        <span data-i18n="or choose one from the gallery">or choose one from the gallery</span>
                        <input type="file" accept="image/*" id="photo-gallery" hidden>
                    </label>
                    <figure class="d-none mt-2 mb-0" id="preview">
                        <img alt="" class="img-fluid rounded snow-preview" id="preview-image">
                        <figcaption class="small text-muted mt-1" id="preview-time"></figcaption>
                    </figure>
                </section>

                <section class="mb-4 d-none" id="step-location">
                    <div class="snow-location-status" id="location-status" aria-live="polite"></div>
                    <div class="snow-picker border rounded" id="picker">
                        <div id="picker-map"></div>
                        <div class="snow-pin" aria-hidden="true"></div>
                    </div>
                    <div class="d-none" id="picking">
                        <p class="small my-2" data-i18n="Move the map so that the pin points at the place in the photo">Move the map so that the pin points at the place in the photo</p>
                        <button type="button" class="btn btn-primary btn-block" id="picked" data-i18n="This is the place">This is the place</button>
                    </div>
                </section>

                <section class="mb-4 d-none" id="step-state">
                    <h2 class="h6" data-i18n="What is the path like?">What is the path like?</h2>
                    <div class="snow-states" role="radiogroup">
                        @foreach ($states as $value => $state)
                            <label class="btn btn-outline-primary btn-lg mb-0 snow-state">
                                <input type="radio" name="state" value="{{$value}}" class="sr-only">
                                <span class="snow-marker snow-state-{{$value}}" aria-hidden="true"></span>
                                <span data-i18n="{{$state}}">{{$state}}</span>
                            </label>
                        @endforeach
                    </div>
                </section>

                <div class="alert alert-danger d-none" id="error" role="alert"></div>

                <button type="button" class="btn btn-primary btn-lg btn-block d-none" id="send" disabled data-i18n="Send report">Send report</button>
            </main>

            <main class="snow-main py-3 d-none" id="snow-done">
                <div class="alert alert-success" data-i18n="Thank you! The report is on the map.">Thank you! The report is on the map.</div>
                <a class="btn btn-primary btn-lg btn-block" id="show-on-map" href="{{route('map')}}" data-i18n="Show on the map">Show on the map</a>
                <button type="button" class="btn btn-outline-primary btn-block" id="again" data-i18n="Report another">Report another</button>
            </main>
        @endif

        <script src="{{asset('js/leaflet.js')}}"></script>
        <script src="{{asset('js/i18n.min.js')}}"></script>
        <script src="{{asset('translations/'.config('map.language').'.js')}}"></script>
        <script src="{{asset('js/snow-core.js')}}?v={{filemtime(public_path('js/snow-core.js'))}}"></script>
        <script>
            i18n.translator.add(translation);
            window.SNOW = {!! json_encode([
                'open' => $snow['open'],
                'report_url' => route('snow.report'),
                'map_url' => route('map'),
                'layer' => $snow['layer'],
                'language' => config('map.language'),
                'bounding_box' => config('map.bounding_box'),
                'center' => config('map.center'),
                'zoom' => config('map.zoom'),
                'tiles' => ['url' => config('map.layers.0.url'), 'options' => config('map.layers.0.options', [])],
                'paths_url' => isset(config('map.layers')[$snow['paths'] ?? '']) ? route('data.layer', ['id' => $snow['paths']]) : null,
                'max_photo_age_hours' => $snow['max_photo_age_hours'],
                'photo_size' => $snow['photo_size'],
            ]) !!};
        </script>
        <script src="{{asset('js/snow-report.js')}}?v={{filemtime(public_path('js/snow-report.js'))}}"></script>
    </body>
</html>
