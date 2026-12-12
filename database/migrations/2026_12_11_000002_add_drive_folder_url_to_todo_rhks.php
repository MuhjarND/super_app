<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddDriveFolderUrlToTodoRhks extends Migration
{
    public function up()
    {
        Schema::table('todo_rhks', function (Blueprint $table) {
            $table->text('drive_folder_url')->nullable();
        });
    }

    public function down()
    {
        Schema::table('todo_rhks', function (Blueprint $table) {
            $table->dropColumn('drive_folder_url');
        });
    }
}
