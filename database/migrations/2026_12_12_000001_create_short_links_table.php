<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateShortLinksTable extends Migration
{
    public function up()
    {
        Schema::create('short_links', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('alias', 64)->unique();
            $table->text('destination_url');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['user_id', 'id']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('short_links');
    }
}
