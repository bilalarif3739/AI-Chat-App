<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('open_router_credentials')) {
            return;
        }

        if (DB::table('open_router_credentials')->exists()) {
            throw new \RuntimeException(
                'Cannot drop open_router_credentials while it contains data.'
            );
        }

        Schema::drop('open_router_credentials');
    }

    public function down(): void
    {
        Schema::create('open_router_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->text('api_key');
            $table->timestamps();
        });
    }
};
