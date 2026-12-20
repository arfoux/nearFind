<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Administrative regions (kota/kabupaten) resolved from reverse geocoding.
     * The boundary stores the GeoJSON geometry used for server-side
     * point-in-polygon validation; it is fetched lazily from OSM/Nominatim and
     * cached per region. Two default regions keep the Bandung/Cimahi dummy
     * rows and existing profiles readable before their next location update.
     */
    public function up(): void
    {
        Schema::create('regions', function (Blueprint $table) {
            $table->string('id', 64)->primary();
            $table->string('label', 120);
            $table->string('osm_type', 16)->nullable();
            $table->string('osm_id', 32)->nullable();
            $table->longText('boundary')->nullable();
            $table->timestamps();
        });

        $now = now();

        DB::table('regions')->insert([
            [
                'id' => 'kota-bandung',
                'label' => 'Kota Bandung',
                'osm_type' => 'relation',
                'osm_id' => '13290062',
                'boundary' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 'kota-cimahi',
                'label' => 'Kota Cimahi',
                'osm_type' => 'relation',
                'osm_id' => '14935961',
                'boundary' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);

        // Existing rows from before the region column are the Bandung/Cimahi
        // dummy needs; give them their region so support does not depend on a
        // live geocoder lookup for legacy rows.
        DB::table('needs')
            ->whereNull('region')
            ->whereBetween('latitude', [-6.99, -6.82])
            ->whereBetween('longitude', [107.57, 107.76])
            ->update(['region' => 'kota-bandung']);

        DB::table('needs')
            ->whereNull('region')
            ->whereBetween('latitude', [-6.95, -6.80])
            ->whereBetween('longitude', [107.48, 107.57])
            ->update(['region' => 'kota-cimahi']);
    }

    public function down(): void
    {
        Schema::dropIfExists('regions');
    }
};
