<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The home page showreel (one row). The uploaded file is media `source`; a queued job (ffmpeg)
 * generates the teaser loop, the full 1080p / 720p files and the poster as other media collections.
 * Starts DISABLED: the section shows only once it is switched on AND processing has finished.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('showreels', function (Blueprint $table): void {
            $table->id();
            $table->json('title')->nullable();
            $table->json('subtitle')->nullable();
            $table->boolean('is_enabled')->default(false);
            $table->decimal('teaser_start', 7, 2)->default(0); // seconds into the source
            $table->string('status', 16)->default('empty'); // empty | queued | processing | ready | failed
            $table->text('error')->nullable();
            $table->unsignedBigInteger('source_media_id')->nullable(); // the source the outputs were made from
            $table->decimal('duration', 9, 2)->nullable();
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });

        DB::table('showreels')->insert(['id' => 1, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        Schema::dropIfExists('showreels');
    }
};
