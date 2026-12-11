<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wallpapers', function (Blueprint $table) {
            $table->string('notion_image_sha256', 64)->nullable();
            $table->boolean('uses_imported_notion_image')->default(false);
        });
        DB::table('wallpapers')->where('source', 'notion')->where('state', 'imported')
            ->whereNull('chosen_proposal_id')->whereNull('image_path')->whereNull('image_sha256')
            ->update(['uses_imported_notion_image' => true]);
    }

    public function down(): void
    {
        Schema::table('wallpapers', function (Blueprint $table) {
            $table->dropColumn(['notion_image_sha256', 'uses_imported_notion_image']);
        });
    }
};
