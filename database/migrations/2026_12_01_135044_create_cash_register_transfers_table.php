<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('cash_register_transfers', function (Blueprint $table) {
            $table->uuid('uuid')->primary();
            $table->string('code')->unique();

            $table->foreignUuid('establishment_uuid')
                ->constrained('establishments', 'uuid')
                ->cascadeOnDelete();

            $table->foreignUuid('cash_register_uuid')
                ->nullable()
                ->constrained('cash_registers', 'uuid')
                ->nullOnDelete();

            $table->foreignUuid('cash_register_session_uuid')
                ->nullable()
                ->constrained('cash_registers_sessions', 'uuid')
                ->nullOnDelete();

            $table->decimal('amount', 15, 2)->default(0);
            $table->string('status')->default('pending');

            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('cash_register_transfers');
    }
};
