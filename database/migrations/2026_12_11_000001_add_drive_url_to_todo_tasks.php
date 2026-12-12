<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddDriveUrlToTodoTasks extends Migration
{
    public function up()
    {
        Schema::table('todo_tasks', function (Blueprint $table) {
            $table->text('drive_url')->nullable();
        });
    }

    public function down()
    {
        Schema::table('todo_tasks', function (Blueprint $table) {
            $table->dropColumn('drive_url');
        });
    }
}
