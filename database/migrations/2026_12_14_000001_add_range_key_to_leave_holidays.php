<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddRangeKeyToLeaveHolidays extends Migration
{
    public function up()
    {
        Schema::table('leave_holidays', function (Blueprint $table) {
            $table->uuid('range_key')->nullable()->index();
        });
    }

    public function down()
    {
        Schema::table('leave_holidays', function (Blueprint $table) {
            $table->dropIndex(['range_key']);
            $table->dropColumn('range_key');
        });
    }
}
