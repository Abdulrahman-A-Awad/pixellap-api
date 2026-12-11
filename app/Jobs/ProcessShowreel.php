<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Showreel;
use App\Services\RevalidationService;
use App\Support\ShowreelEncoder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Turns the uploaded showreel master into the website files (see App\Support\ShowreelEncoder):
 * teaser MP4 + WebM, full 1080p + 720p, poster. Status: queued → processing → ready | failed (the error
 * is stored and shown in the admin, and logged). Outputs are built in a temp folder and attached only when
 * ALL of them succeeded, so a failed run never leaves half a set online.
 *
 * One try, up to an hour (config/queue.php retry_after is above that, so it is never run twice at once).
 * A newer upload supersedes a running job: it stops before attaching anything.
 */
class ProcessShowreel implements ShouldQueue
{
    use Queueable;

    public int $timeout = 3600;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $sourceMediaId) {}

    public function handle(ShowreelEncoder $encoder, RevalidationService $revalidation): void
    {
        $showreel = Showreel::current();
        $source = $showreel->getFirstMedia('source');
        if ($source === null || $source->id !== $this->sourceMediaId) {
            return; // replaced or removed since it was queued
        }

        $showreel->forceFill(['status' => Showreel::STATUS_PROCESSING, 'error' => null])->saveQuietly();

        $dir = storage_path('app/showreel-tmp/'.Str::uuid());
        File::ensureDirectoryExists($dir);

        try {
            $input = $source->getPath();
            $info = $encoder->probe($input);
            $start = min(max(0.0, (float) $showreel->teaser_start), max(0.0, $info['duration'] - 1));

            $files = [
                'teaser_mp4' => "{$dir}/showreel-teaser.mp4",
                'teaser_webm' => "{$dir}/showreel-teaser.webm",
                'full_1080' => "{$dir}/showreel-1080.mp4",
                'full_720' => "{$dir}/showreel-720.mp4",
                'poster' => "{$dir}/showreel-poster.webp",
            ];
            $encoder->poster($input, $start, $files['poster']);
            $encoder->teaser($input, $start, $files['teaser_mp4'], 'mp4');
            $encoder->teaser($input, $start, $files['teaser_webm'], 'webm');
            $encoder->full($input, $files['full_720'], 720, $info['audio']);
            $encoder->full($input, $files['full_1080'], 1080, $info['audio']);

            // Superseded while encoding? Keep nothing.
            $showreel->refresh();
            if ($showreel->getFirstMedia('source')?->id !== $this->sourceMediaId) {
                return;
            }

            foreach ($files as $collection => $path) {
                $showreel->addMedia($path)->toMediaCollection($collection);
            }

            $showreel->forceFill([
                'status' => Showreel::STATUS_READY,
                'error' => null,
                'source_media_id' => $this->sourceMediaId,
                'duration' => round($info['duration'], 2),
                'width' => $info['width'],
                'height' => $info['height'],
                'processed_at' => now(),
            ])->save(); // logged + revalidates site / home

            $revalidation->flush(); // outside a request nothing else flushes the collected tags
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function failed(Throwable $exception): void
    {
        Log::error('Showreel processing failed.', ['media' => $this->sourceMediaId, 'error' => $exception->getMessage()]);

        $showreel = Showreel::current();
        if ($showreel->getFirstMedia('source')?->id === $this->sourceMediaId) {
            $showreel->forceFill([
                'status' => Showreel::STATUS_FAILED,
                'error' => mb_substr($exception->getMessage(), 0, 2000),
            ])->saveQuietly();
        }
    }
}
