<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environments', function (Blueprint $table) {
            $table->json('ondemand_moves')->nullable()->after('proxy_imported_at');
            $table->timestamp('ondemand_moved_at')->nullable()->after('ondemand_moves');
        });
    }

    public function down(): void
    {
        Schema::table('environments', function (Blueprint $table) {
            $table->dropColumn(['ondemand_moves', 'ondemand_moved_at']);
        });
    }
};
