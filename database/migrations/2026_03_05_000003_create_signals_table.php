<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('signals', function (Blueprint $table) {
            $table->id();
            $table->string('market');
            $table->enum('type', ['buy', 'sell']);
            $table->decimal('price', 20, 8);
            $table->string('reason')->nullable();
            $table->timestamp('timestamp');
            $table->timestamps();

            $table->index(['market', 'timestamp']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signals');
    }
};
