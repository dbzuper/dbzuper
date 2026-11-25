<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('database_renames', function (Blueprint $table) {
            $table->id();
            $table->foreignId('saved_connection_id')->constrained('connections')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Database names compare exactly: see add_database_scope.
            $mysql = in_array(Schema::getConnection()->getDriverName(), ['mysql', 'mariadb'], true);
            foreach (['old_name', 'new_name'] as $name) {
                $column = $table->string($name, 255);
                if ($mysql) {
                    $column->collation('utf8mb4_bin');
                }
            }
            $table->string('status', 16);
            $table->unsignedInteger('step')->default(0);
            $table->json('definitions')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('dismissed_at')->nullable();
            $table->timestamps();
            $table->index(['saved_connection_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('database_renames');
    }
};
