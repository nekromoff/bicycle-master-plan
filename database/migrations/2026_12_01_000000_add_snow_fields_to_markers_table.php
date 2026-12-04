<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
    Snow reports (config map.snow) are markers like any other, with two things more:
    when the photo was taken, which may be hours before it was sent, and where the
    position came from - the photo itself, the phone, or a pin set on the map.
*/
class AddSnowFieldsToMarkersTable extends Migration
{
    public function up()
    {
        Schema::table('markers', function (Blueprint $table) {
            $table->timestamp('taken_at')->nullable();
            $table->string('location_source', 10)->nullable();
            // the map loads one layer's reports since the season began
            $table->index(['layer_id', 'created_at']);
        });
    }

    public function down()
    {
        Schema::table('markers', function (Blueprint $table) {
            $table->dropIndex(['layer_id', 'created_at']);
            $table->dropColumn(['taken_at', 'location_source']);
        });
    }
}
