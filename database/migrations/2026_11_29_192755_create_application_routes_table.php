<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('application_routes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->string('application');
            $table->string('role', 32);
            $table->string('host', 253);
            $table->string('upstream');
            $table->boolean('main')->default(false);
            $table->string('via', 16)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();

            $table->unique(['environment_id', 'application', 'role']);
            $table->unique(['environment_id', 'host']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('application_routes');
    }
};
