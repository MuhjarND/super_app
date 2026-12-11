<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateTodoTasksTable extends Migration
{
    public function up()
    {
        Schema::create('todo_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->date('period');
            $table->string('indicator');
            $table->string('title', 500);
            $table->string('unit', 50);
            $table->decimal('target_quantity', 12, 2);
            $table->decimal('target_quality', 5, 2);
            $table->decimal('target_credit', 12, 2)->nullable();
            $table->decimal('actual_quantity', 12, 2)->nullable();
            $table->decimal('actual_quality', 5, 2)->nullable();
            $table->decimal('actual_credit', 12, 2)->nullable();
            $table->string('status', 20);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'period']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('todo_tasks');
    }
}
