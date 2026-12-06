<?php

namespace App\Http\Middleware;

use App\Services\SnowSettings;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/*
    Out of the winter season (map.snow.season) the snow layer is taken out of the map for the request:
    not in the layers control, not among the default layers, not in the page's config. /snow says when
    reporting opens again.
*/
class SnowSeason
{
    public function handle(Request $request, Closure $next)
    {
        $snow = SnowSettings::get();
        if ($snow and ! $snow['open']) {
            config([
                'map.layers' => Arr::except(config('map.layers'), [$snow['layer']]),
                'map.default_layers' => array_values(array_filter(config('map.default_layers', []), function ($layer) use ($snow) {
                    return (string) $layer !== (string) $snow['layer'];
                })),
            ]);
        }

        return $next($request);
    }
}
