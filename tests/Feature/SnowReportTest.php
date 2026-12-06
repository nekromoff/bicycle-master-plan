<?php

namespace Tests\Feature;

use App\Services\SnowSettings;
use App\Models\Marker;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/*
    Snow reports (map.snow): sending, refusing, the season's data and removal by an admin.
    The snow setup is given here, so the tests do not depend on the city's config/map.php.
*/
class SnowReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config([
            // rate limits counted in memory, per test, not in the app's file cache
            'cache.limiter' => 'array',
            'map.layers.98' => ['type' => 'marker', 'name' => 'Snow', 'class' => 'snow'],
            'map.snow' => ['layer' => 98, 'rate_limit' => 1000],
            'map.admins' => ['admin@example.com'],
            'map.bounding_box' => '48.086565298417796,16.9573974609375,48.253026757626124,17.238235473632812',
        ]);
        Carbon::setTestNow(Carbon::parse('2026-12-01 08:00:00', 'Europe/Bratislava'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function photo(): UploadedFile
    {
        return UploadedFile::fake()->image('snow.jpg', 800, 600);
    }

    private function report(array $fields)
    {
        return $this->postJson('/snow/report', $fields + ['photo' => $this->photo(), 'state' => 1]);
    }

    public function testThePageIsThere()
    {
        $this->get('/snow')->assertOk()->assertSee('csrf-token', false);
    }

    public function testAReportIsOnTheMapAtOnce()
    {
        $this->report(['lat' => 48.1486, 'lon' => 17.1077, 'location_source' => 'device', 'taken_at' => '2026-12-01T06:30:00Z', 'state' => 2])
            ->assertOk()->assertJson(['success' => 1]);
        $marker = Marker::sole();
        $this->assertSame(98, (int) $marker->layer_id);
        $this->assertSame(2, (int) $marker->type);
        $this->assertSame(1, (int) $marker->approved);
        $this->assertSame('device', $marker->location_source);
        $this->assertSame('2026-12-01 06:30:00', $marker->taken_at->utc()->format('Y-m-d H:i:s'));
        Storage::disk('local')->assertExists('public/uploads/'.$marker->filename);
        $this->getJson('/snow/data')->assertOk()->assertJsonCount(1, 'markers')->assertJsonPath('markers.0.id', $marker->id);
    }

    public function testThePhotoPlacesAReportSentWithoutAPosition()
    {
        $photo = new UploadedFile(base_path('tests/fixtures/snow-gps.jpg'), 'snow.jpg', 'image/jpeg', null, true);
        $this->postJson('/snow/report', ['photo' => $photo, 'state' => 1])->assertOk();
        $marker = Marker::sole();
        $this->assertEqualsWithDelta(48.1486, (float) $marker->lat, 0.00001);
        $this->assertEqualsWithDelta(17.1077, (float) $marker->lon, 0.00001);
        $this->assertSame('exif', $marker->location_source);
        // 07:42:13 at +01:00
        $this->assertSame('2026-12-01 06:42:13', $marker->taken_at->utc()->format('Y-m-d H:i:s'));
    }

    public function testReportsThatCannotBePlacedOrAreOldAreRefused()
    {
        $this->report([])->assertStatus(422)->assertJsonPath('errors.lat.0', 'no_location');
        $this->report(['lat' => 48.7164, 'lon' => 21.2611])->assertStatus(422)->assertJsonPath('errors.lat.0', 'outside_area');
        $this->report(['lat' => 48.1486, 'lon' => 17.1077, 'taken_at' => '2026-11-28T08:00:00Z'])->assertStatus(422)->assertJsonPath('errors.taken_at.0', 'photo_too_old');
        $this->report(['lat' => 48.1486, 'lon' => 17.1077, 'state' => 9])->assertStatus(422);
        $this->assertSame(0, Marker::count());
    }

    public function testASmallFileClaimingAHugePictureIsRefusedBeforeDecoding()
    {
        // a PNG header saying 20000 x 20000 pixels, about 1.6 GB for GD, in a few dozen bytes
        $path = tempnam(sys_get_temp_dir(), 'snow').'.png';
        $ihdr = 'IHDR'.pack('NNCCCCC', 20000, 20000, 8, 2, 0, 0, 0);
        file_put_contents($path, "\x89PNG\r\n\x1a\n".pack('N', 13).$ihdr.pack('N', crc32($ihdr)).pack('N', 0).'IEND'.pack('N', crc32('IEND')));
        $photo = new UploadedFile($path, 'huge.png', 'image/png', null, true);
        $this->postJson('/snow/report', ['photo' => $photo, 'state' => 1, 'lat' => 48.1486, 'lon' => 17.1077])
            ->assertStatus(422)->assertJsonPath('errors.photo.0', 'photo_too_large');
        $this->assertSame(0, Marker::count());
    }

    public function testOnlySavedReportsCountTowardsTheLimit()
    {
        config(['map.snow.rate_limit' => 2]);
        $this->report(['lat' => 48.7164, 'lon' => 21.2611])->assertStatus(422);
        $this->report(['lat' => 48.7164, 'lon' => 21.2611])->assertStatus(422);
        $this->report(['lat' => 48.1486, 'lon' => 17.1077])->assertOk();
        $this->report(['lat' => 48.1486, 'lon' => 17.1077])->assertOk();
        $this->report(['lat' => 48.1486, 'lon' => 17.1077])->assertStatus(429);
        $this->assertSame(2, Marker::count());
    }

    public function testAPhotoTimeInTheFutureBecomesNow()
    {
        $this->report(['lat' => 48.1486, 'lon' => 17.1077, 'taken_at' => '2026-12-05T08:00:00Z'])->assertOk();
        $this->assertTrue(Marker::sole()->taken_at->equalTo(Carbon::now()));
    }

    public function testATimeWithoutAnOffsetIsTheMapsLocalTime()
    {
        $this->report(['lat' => 48.1486, 'lon' => 17.1077, 'taken_at' => '2026-12-01T07:00:00'])->assertOk();
        $this->assertSame('2026-12-01 06:00:00', Marker::sole()->taken_at->utc()->toDateTimeString());
    }

    public function testAPhotoThatCannotBeSavedWithoutItsMetadataIsRefused()
    {
        // a JPEG header that says 800 × 600, with no picture after it
        $whole = $this->photo();
        $head = substr(file_get_contents($whole->getRealPath()), 0, 400);
        $photo = UploadedFile::fake()->createWithContent('broken.jpg', $head);
        $this->postJson('/snow/report', ['photo' => $photo, 'state' => 1, 'lat' => 48.1486, 'lon' => 17.1077])
            ->assertStatus(422)->assertJsonPath('errors.photo.0', 'photo_unreadable');
        $this->assertSame(0, Marker::count());
        $this->assertSame([], Storage::allFiles('public/uploads'));
    }

    public function testOnlyAdminsRemoveReports()
    {
        $this->report(['lat' => 48.1486, 'lon' => 17.1077])->assertOk();
        $marker = Marker::sole();

        $this->postJson("/snow/{$marker->id}/remove")->assertForbidden();
        $visitor = User::forceCreate(['name' => 'Visitor', 'email' => 'visitor@example.com', 'password' => 'x']);
        $this->actingAs($visitor)->postJson("/snow/{$marker->id}/remove")->assertForbidden();
        $this->assertSame(0, (int) $marker->fresh()->deleted);

        $this->actingAs($visitor)->get('/')->assertOk()->assertSee('"admin":false', false);
        $admin = User::forceCreate(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'x']);
        // the map shows admins the remove button
        $this->actingAs($admin)->get('/')->assertOk()->assertSee('"admin":true', false);
        $this->actingAs($admin)->postJson("/snow/{$marker->id}/remove")->assertOk()->assertJson(['success' => 1]);
        $this->assertSame(1, (int) $marker->fresh()->deleted);
        // the photo is no longer served either
        Storage::disk('local')->assertMissing('public/uploads/'.$marker->filename);
        $this->getJson('/snow/data')->assertOk()->assertJsonCount(0, 'markers');
    }

    public function testReportsOfOtherLayersAreNotRemoved()
    {
        $other = Marker::forceCreate(['layer_id' => 99, 'type' => 1, 'lat' => 48.1, 'lon' => 17.1, 'name' => 'tip', 'description' => '', 'filename' => '', 'url' => '', 'email' => '', 'approved' => 1, 'outdated' => 0, 'deleted' => 0]);
        $admin = User::forceCreate(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'x']);
        $this->actingAs($admin)->postJson("/snow/{$other->id}/remove")->assertNotFound();
        $this->assertSame(0, (int) $other->fresh()->deleted);
    }

    public function testOnlyThisSeasonsReportsAreShown()
    {
        // the default season starts on 15 November; the test's now is 1 December 2026
        Marker::forceCreate(['layer_id' => 98, 'type' => 1, 'lat' => 48.1, 'lon' => 17.1, 'name' => '', 'description' => '', 'filename' => '', 'url' => '', 'email' => '', 'approved' => 1, 'outdated' => 0, 'deleted' => 0, 'created_at' => '2026-11-10 12:00:00']);
        $this->report(['lat' => 48.1486, 'lon' => 17.1077])->assertOk();
        $this->getJson('/snow/data')->assertOk()->assertJsonCount(1, 'markers');
    }

    public function testOffSeasonTheModuleClosesAndThePageSaysWhenItOpens()
    {
        Carbon::setTestNow(Carbon::parse('2026-07-01 12:00:00', 'Europe/Bratislava'));
        $this->get('/snow')->assertOk()->assertSee('Reporting is closed until')->assertSee('2026-11-15');
        $this->getJson('/snow/data')->assertNotFound();
        $this->report(['lat' => 48.1486, 'lon' => 17.1077])->assertNotFound();
        // the layer is not on the map at all
        $this->get('/')->assertOk()->assertDontSee('snow.init(')->assertDontSee('core.layers.layer98');
    }

    // routes are read when the app starts: an address added to map.snow.urls needs them read again
    private function withUrls(array $urls): void
    {
        config(['map.snow.urls' => $urls]);
        $router = $this->app['router'];
        $router->setRoutes(new \Illuminate\Routing\RouteCollection);
        $router->middleware('web')->group(base_path('routes/web.php'));
        $router->getRoutes()->refreshNameLookups();
    }

    public function testAnotherAddressShowsThePageInItsLanguage()
    {
        $this->withUrls(['sneh' => 'sk']);
        // in Slovak even for a visitor who switched the map to English, whose choice stays
        $this->withUnencryptedCookie('language', 'en')->get('/sneh')
            ->assertOk()->assertSee('lang="sk"', false)->assertSee('translations/sk.js')->assertCookieMissing('language');
        $this->withUnencryptedCookie('language', 'en')->get('/snow')->assertOk()->assertSee('lang="en"', false);
        Carbon::setTestNow(Carbon::parse('2026-07-01 12:00:00', 'Europe/Bratislava'));
        $this->get('/sneh')->assertOk()->assertSee('Reporting is closed until');
        config(['map.snow' => null]);
        $this->get('/sneh')->assertNotFound();
    }

    public function testTheSeasonRunsOverNewYear()
    {
        $season = ['from' => '11-15', 'to' => '03-31'];
        $at = function ($day) use ($season) {
            return SnowSettings::season($season, 'Europe/Bratislava', Carbon::parse($day.' 12:00', 'Europe/Bratislava'));
        };
        $january = $at('2027-01-10');
        $this->assertTrue($january['open']);
        $this->assertSame('2026-11-15', $january['season_start']->toDateString());
        $this->assertTrue($at('2026-11-15')['open']);
        $this->assertTrue($at('2027-03-31')['open']);
        $april = $at('2027-04-01');
        $this->assertFalse($april['open']);
        $this->assertSame('2027-11-15', $april['opens']->toDateString());
        // a season within one year
        $spring = SnowSettings::season(['from' => '03-01', 'to' => '05-31'], 'UTC', Carbon::parse('2026-07-01'));
        $this->assertFalse($spring['open']);
        $this->assertSame('2027-03-01', $spring['opens']->toDateString());
        // 02-29 is the last day of February in other years, not 1 March
        $leap = ['from' => '11-15', 'to' => '02-29'];
        $this->assertTrue(SnowSettings::season($leap, 'UTC', Carbon::parse('2027-02-28 12:00'))['open']);
        $this->assertFalse(SnowSettings::season($leap, 'UTC', Carbon::parse('2027-03-01 12:00'))['open']);
        $this->assertTrue(SnowSettings::season($leap, 'UTC', Carbon::parse('2028-02-29 12:00'))['open']);
    }

    public function testSwitchedOffWithoutConfig()
    {
        config(['map.snow' => null]);
        $this->get('/snow')->assertNotFound();
        $this->getJson('/snow/data')->assertNotFound();
    }
}
