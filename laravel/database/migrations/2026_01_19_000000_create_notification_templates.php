<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64);
            $table->string('locale', 35);
            $table->unsignedInteger('version');
            $table->string('subject', 200)->nullable();
            $table->string('short_content', 200)->nullable();
            $table->text('content')->nullable();
            $table->text('html_content')->nullable();
            $table->timestampTz('created_at');
            $table->unique(['code', 'locale', 'version']);
        });
        Schema::table('messages', function (Blueprint $table): void {
            $table->string('templateCode', 64)->nullable();
            $table->string('templateLocale', 35)->nullable();
            $table->unsignedInteger('templateVersion')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('messages', fn (Blueprint $table) => $table->dropColumn(['templateCode', 'templateLocale', 'templateVersion']));
        Schema::dropIfExists('notification_templates');
    }
};
