<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_runs', function (Blueprint $table) {
            $table->date('date_from')->nullable();
            $table->date('date_to')->nullable();
            $table->unsignedInteger('notion_queries')->default(0);
            $table->unsignedInteger('notion_jobs')->default(0);
            $table->unsignedInteger('notion_pages')->default(0);
            $table->unsignedInteger('notion_blocks')->default(0);
            $table->unsignedInteger('notion_bytes')->default(0);
            $table->json('notion_state')->nullable();
            $table->json('notion_traversal')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sync_runs', function (Blueprint $table) {
            $table->dropColumn([
                'date_from', 'date_to', 'notion_queries', 'notion_jobs',
                'notion_pages', 'notion_blocks', 'notion_bytes', 'notion_state', 'notion_traversal',
            ]);
        });
    }
};
