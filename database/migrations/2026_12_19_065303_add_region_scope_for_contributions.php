<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A profile has one home region (set from the first detected location) and
     * a visit history for regions the warga has physically been in. Needs keep
     * the region derived from their pin at submission time so support checks do
     * not depend on the client-supplied `area` text.
     */
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            $table->string('region', 64)->nullable()->after('username');
        });

        Schema::table('needs', function (Blueprint $table) {
            $table->string('region', 64)->nullable()->after('longitude');
            $table->index('region');
        });

        Schema::create('profile_visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('profile_id')->constrained('profiles')->cascadeOnDelete();
            $table->string('region', 64);
            $table->timestamps();

            $table->unique(['profile_id', 'region']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profile_visits');

        Schema::table('needs', function (Blueprint $table) {
            $table->dropIndex(['region']);
            $table->dropColumn('region');
        });

        Schema::table('profiles', function (Blueprint $table) {
            $table->dropColumn('region');
        });
    }
};
