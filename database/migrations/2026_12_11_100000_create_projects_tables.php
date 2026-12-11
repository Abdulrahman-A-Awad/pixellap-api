<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Portfolio ("Our work"): projects, their optional sub-services and their videos.
 *
 * - projects: one case study, in one service category, optionally for a client.
 *   Media (spatie): cover (single), gallery (many, ordered by media.order_column).
 * - project_service: the sub-services the project used (same category, optional).
 * - project_videos: YouTube / Vimeo links (url) and uploaded short videos (provider "file":
 *   the file + poster are media of the video row, so each clip has its own poster, title and order).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table): void {
            $table->id();
            $table->string('slug')->unique(); // English only, shared by both locales
            $table->json('title');
            $table->json('summary')->nullable();
            $table->json('description')->nullable(); // rich text (HTML)
            $table->foreignId('service_category_id')->constrained()->restrictOnDelete();
            $table->foreignId('client_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('year')->nullable();
            $table->boolean('is_featured')->default(false)->index();
            $table->json('seo_title')->nullable();
            $table->json('seo_description')->nullable();
            $table->unsignedInteger('sort')->default(0)->index();
            $table->boolean('is_visible')->default(true)->index();
            $table->timestamps();
        });

        Schema::create('project_service', function (Blueprint $table): void {
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->primary(['project_id', 'service_id']);
        });

        Schema::create('project_videos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 16); // youtube | vimeo | file
            $table->string('url', 500)->nullable(); // links only; uploaded clips are media
            $table->json('title')->nullable();
            $table->unsignedInteger('sort')->default(0)->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('project_videos');
        Schema::dropIfExists('project_service');
        Schema::dropIfExists('projects');
    }
};
