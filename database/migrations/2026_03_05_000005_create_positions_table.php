<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('positions', function (Blueprint $table) {
            $table->id();
            $table->string('market');
            $table->enum('side', ['long', 'short']);
            $table->decimal('amount', 20, 8);
            $table->decimal('entry_price', 20, 8);
            $table->decimal('current_price', 20, 8)->nullable();
            $table->decimal('pnl', 20, 8)->nullable();
            $table->enum('status', ['open', 'closed'])->default('open');
            $table->timestamps();

            $table->index(['market', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('positions');
    }
};
