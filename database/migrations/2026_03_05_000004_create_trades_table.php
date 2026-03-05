<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trades', function (Blueprint $table) {
            $table->id();
            $table->string('market');
            $table->enum('side', ['buy', 'sell']);
            $table->decimal('amount', 20, 8);
            $table->decimal('price', 20, 8);
            $table->enum('status', ['open', 'filled', 'cancelled', 'failed'])->default('open');
            $table->timestamp('timestamp');
            $table->timestamps();

            $table->index(['market', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trades');
    }
};
