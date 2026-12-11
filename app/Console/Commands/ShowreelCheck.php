<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Showreel;
use App\Support\ShowreelEncoder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Throwable;

/**
 * Dry run of the showreel pipeline on THIS machine: generates a 4 s 1080p test clip with sound (ffmpeg
 * lavfi), runs every encode the job runs (probe, poster, teaser MP4 + WebM, full 720p + 1080p) in a temp
 * folder and prints the results. Touches no database row and no media; the folder is deleted.
 */
class ShowreelCheck extends Command
{
    protected $signature = 'pixellap:showreel-check';

    protected $description = 'Check that ffmpeg can produce every showreel file (temp folder, no data touched)';

    public function handle(ShowreelEncoder $encoder): int
    {
        if (! $encoder->available()) {
            $this->error('ffmpeg is not available (config pixellap.ffmpeg = '.config('pixellap.ffmpeg').').');

            return self::FAILURE;
        }

        $dir = storage_path('app/showreel-check/'.Str::uuid());
        File::ensureDirectoryExists($dir);
        $source = "{$dir}/sample.mp4";

        try {
            $made = Process::timeout(120)->run([
                (string) config('pixellap.ffmpeg'), '-y', '-hide_banner', '-loglevel', 'error',
                '-f', 'lavfi', '-i', 'testsrc2=size=1920x1080:rate=30:duration=4',
                '-f', 'lavfi', '-i', 'sine=frequency=440:duration=4',
                '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-shortest', $source,
            ]);
            if ($made->failed()) {
                $this->error('Could not generate the test clip: '.trim($made->errorOutput()));

                return self::FAILURE;
            }

            $started = microtime(true);
            $info = $encoder->probe($source);
            $this->line(sprintf('probe      %.2f s, %dx%d, audio: %s', $info['duration'], $info['width'], $info['height'], $info['audio'] ? 'yes' : 'no'));

            $steps = [
                'poster' => fn (string $out) => $encoder->poster($source, 1, $out),
                'teaser_mp4' => fn (string $out) => $encoder->teaser($source, 1, $out, 'mp4'),
                'teaser_webm' => fn (string $out) => $encoder->teaser($source, 1, $out, 'webm'),
                'full_720' => fn (string $out) => $encoder->full($source, $out, 720, $info['audio']),
                'full_1080' => fn (string $out) => $encoder->full($source, $out, 1080, $info['audio']),
            ];
            foreach ($steps as $name => $run) {
                $out = $dir.'/'.$name.($name === 'poster' ? '.webp' : ($name === 'teaser_webm' ? '.webm' : '.mp4'));
                $t = microtime(true);
                $run($out);
                $probe = $name === 'poster' ? null : $encoder->probe($out);
                $this->line(sprintf(
                    '%-10s %7.1f KB  %5.1f s%s',
                    $name,
                    filesize($out) / 1024,
                    microtime(true) - $t,
                    $probe ? sprintf('  %dx%d, %.1f s, audio: %s', $probe['width'], $probe['height'], $probe['duration'], $probe['audio'] ? 'yes' : 'no') : '',
                ));
            }

            $this->info(sprintf('✓ All showreel files produced in %.1f s (teaser limit %d MB).', microtime(true) - $started, Showreel::TEASER_MAX_BYTES / 1048576));

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('✗ '.$e->getMessage());

            return self::FAILURE;
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
