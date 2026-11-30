<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proxy_configurations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('environment_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('mode', 16);
            $table->string('email', 254)->nullable();
            $table->string('domain', 253)->nullable();
            $table->string('dns_provider', 32)->nullable();
            $table->string('resolvers')->nullable();
            $table->unsignedInteger('http_port')->default(80);
            $table->unsignedInteger('https_port')->nullable();
            $table->string('image')->nullable();
            $table->boolean('managed')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('proxy_configurations');
    }
};
