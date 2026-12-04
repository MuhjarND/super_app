<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddPtaPublicationToSuratMasuks extends Migration
{
    public function up()
    {
        Schema::table('surat_masuks', function (Blueprint $table) {
            $table->boolean('pengirim_badilag')->default(false);
            $table->timestamp('pta_announcement_at')->nullable()->index();
        });
    }

    public function down()
    {
        Schema::table('surat_masuks', function (Blueprint $table) {
            $table->dropIndex(['pta_announcement_at']);
            $table->dropColumn(['pengirim_badilag', 'pta_announcement_at']);
        });
    }
}
