<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('candles', function (Blueprint $table) {
            $table->id();
            $table->string('market');
            $table->string('interval');
            $table->decimal('open', 20, 8);
            $table->decimal('high', 20, 8);
            $table->decimal('low', 20, 8);
            $table->decimal('close', 20, 8);
            $table->decimal('volume', 30, 8)->default(0);
            $table->timestamp('timestamp');
            $table->timestamps();

            $table->unique(['market', 'interval', 'timestamp']);
            $table->index(['market', 'interval', 'timestamp']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('candles');
    }
};
