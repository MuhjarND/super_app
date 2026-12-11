<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddRhkAndPriorityToTodoTasks extends Migration
{
    public function up()
    {
        Schema::create('todo_rhks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->unsignedSmallInteger('year');
            $table->string('name');
            $table->timestamps();
            $table->unique(['user_id', 'year', 'name']);
        });
        Schema::table('todo_tasks', function (Blueprint $table) {
            $table->foreignId('todo_rhk_id')->nullable()->constrained('todo_rhks')->onDelete('set null');
            $table->string('priority', 12)->default('medium');
        });

        DB::table('todo_tasks')->select('id', 'user_id', 'period', 'indicator')
            ->where('indicator', '!=', '')->chunkById(200, function ($tasks) {
                foreach ($tasks as $task) {
                    $key = ['user_id' => $task->user_id, 'year' => substr($task->period, 0, 4), 'name' => trim($task->indicator)];
                    if ($key['name'] === '') {
                        continue;
                    }
                    DB::table('todo_rhks')->insertOrIgnore($key + ['created_at' => now(), 'updated_at' => now()]);
                    DB::table('todo_tasks')->where('id', $task->id)->update([
                        'todo_rhk_id' => DB::table('todo_rhks')->where($key)->value('id'),
                    ]);
                }
            });
    }

    public function down()
    {
        Schema::table('todo_tasks', function (Blueprint $table) {
            $table->dropForeign(['todo_rhk_id']);
        });
        Schema::table('todo_tasks', function (Blueprint $table) {
            $table->dropColumn(['todo_rhk_id', 'priority']);
        });
        Schema::dropIfExists('todo_rhks');
    }
}
