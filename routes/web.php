<?php

use App\Http\Controllers\LoginController;
use App\Http\Controllers\MasterplanController;
use App\Http\Controllers\SnowController;
use Illuminate\Support\Facades\Route;

Route::get('/', [MasterplanController::class, 'map'])->name('map');
Route::get('/issues', [MasterplanController::class, 'issues'])->name('issues');
Route::get('/navigation/demo', [MasterplanController::class, 'navigationDemo'])->name('navigation.demo');

Route::prefix('data')->middleware('cache.headers:public;max_age=86400;immutable;etag')->group(function () {
    Route::get('layer/{id}/{type?}', [MasterplanController::class, 'getLayer'])->name('data.layer');
    Route::get('navigation', [MasterplanController::class, 'getNavigationSupport'])->name('data.navigation');
    Route::post('save', [MasterplanController::class, 'saveData'])->name('data.save');
    Route::post('edit', [MasterplanController::class, 'editData'])->name('data.edit');
});

// snow reports, see map.snow; outside the data group, whose day long caching would hide new reports
Route::prefix('snow')->group(function () {
    Route::get('/', [SnowController::class, 'form'])->name('snow');
    Route::post('report', [SnowController::class, 'report'])->name('snow.report');
    Route::get('data', [SnowController::class, 'data'])->middleware('cache.headers:public;no_cache;etag')->name('snow.data');
    Route::post('{id}/remove', [SnowController::class, 'remove'])->whereNumber('id')->name('snow.remove');
});
// the report page under more addresses, each in its language (map.snow.urls, e.g. /sneh in Slovak)
foreach ((array) config('map.snow.urls', []) as $url => $language) {
    Route::get($url, [SnowController::class, 'form'])->defaults('language', $language);
}

Route::prefix('refresh')->middleware(\App\Http\Middleware\RefreshAccess::class)->group(function () {
    Route::get('osm/{force?}', [MasterplanController::class, 'refreshOSMData'])->name('refresh.osm');
    Route::get('googlesheet/{force?}', [MasterplanController::class, 'refreshGooglesheetData'])->name('refresh.googlesheet');
    Route::get('bikeshare/{force?}', [MasterplanController::class, 'refreshBikeshareData'])->name('refresh.bikeshare');
    Route::get('feed/{force?}', [MasterplanController::class, 'refreshFeedData'])->name('refresh.feed');
});

Route::prefix('login')->group(function () {
    Route::get('{provider}', [LoginController::class, 'redirectToProvider'])->name('login');
    Route::get('{provider}/callback', [LoginController::class, 'handleProviderCallback'])->name('login.callback');
});

Route::prefix('admin')->group(function () {
    Route::get('/', [MasterplanController::class, 'admin'])->name('admin');
});
