<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Lock della scheda assistito: impedisce che più operatori modifichino
     * contemporaneamente lo stesso assistito (moduli Ascolto e Assistiti).
     */
    public function up(): void
    {
        Schema::create('customer_locks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')
                ->unique()
                ->constrained()
                ->onDelete('cascade');
            $table->foreignId('user_id')
                ->constrained()
                ->onDelete('cascade');
            $table->uuid('token');
            $table->string('module', 50);
            $table->timestamp('locked_at');
            $table->timestamp('heartbeat_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_locks');
    }
};
