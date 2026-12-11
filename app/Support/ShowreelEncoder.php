<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Showreel;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * ffmpeg / ffprobe for the showreel (binaries from config pixellap.ffmpeg / pixellap.ffprobe). Every
 * method writes ONE output file and throws a RuntimeException with ffmpeg's error output on failure.
 * Low priority (`nice`) on Linux and 2 threads, so encoding never starves the website on the 2-core box.
 *
 *   teaser   muted loop: `TEASER_SECONDS` from `start`, ≤ 1280 px wide, 30 fps, H.264 (MP4, faststart) or
 *            VP9 (WebM), bitrate-capped to stay under 4 MB (re-encoded once at a lower rate if not)
 *   full     H.264 CRF 23 (veryfast) ≤ {height} px + AAC stereo, faststart (1080 / 720)
 *   poster   WebP still of the frame at `start`, ≤ 1920 px wide
 *
 * Tests swap this class for a fake (app()->instance) — the job never calls ffmpeg directly.
 */
class ShowreelEncoder
{
    /** Seconds one ffmpeg run may take (a 500 MB master at 1080p on 2 cores). */
    public const PROCESS_TIMEOUT = 3000;

    /**
     * @return array{duration: float, width: int|null, height: int|null, audio: bool}
     */
    public function probe(string $source): array
    {
        $result = $this->run([$this->ffprobe(), '-v', 'error', '-print_format', 'json', '-show_format', '-show_streams', $source]);
        $data = json_decode($result, true);
        if (! is_array($data)) {
            throw new RuntimeException('ffprobe returned no data.');
        }
        $streams = collect($data['streams'] ?? []);
        $video = $streams->firstWhere('codec_type', 'video');
        if ($video === null) {
            throw new RuntimeException('The file has no video stream.');
        }

        return [
            'duration' => (float) ($data['format']['duration'] ?? $video['duration'] ?? 0),
            'width' => isset($video['width']) ? (int) $video['width'] : null,
            'height' => isset($video['height']) ? (int) $video['height'] : null,
            'audio' => $streams->contains('codec_type', 'audio'),
        ];
    }

    /** @param  'mp4'|'webm'  $format */
    public function teaser(string $source, float $start, string $output, string $format): void
    {
        foreach ([1800, 1100] as $kbps) {
            $this->ffmpeg([
                '-ss', $this->seconds($start), '-t', (string) Showreel::TEASER_SECONDS, '-i', $source,
                '-an', '-sn', '-dn',
                '-vf', "scale='min(1280,iw)':-2:flags=lanczos,fps=30,format=yuv420p",
                ...($format === 'mp4'
                    ? ['-c:v', 'libx264', '-preset', 'slow', '-crf', '26', '-maxrate', "{$kbps}k", '-bufsize', ($kbps * 2).'k',
                        '-profile:v', 'high', '-movflags', '+faststart']
                    : ['-c:v', 'libvpx-vp9', '-b:v', "{$kbps}k", '-maxrate', (int) ($kbps * 1.1).'k', '-crf', '34',
                        '-row-mt', '1', '-deadline', 'good', '-cpu-used', '4']),
                $output,
            ]);
            if (filesize($output) <= Showreel::TEASER_MAX_BYTES) {
                return;
            }
        }
        throw new RuntimeException(sprintf('The %s teaser is still over 4 MB (%.1f MB).', $format, filesize($output) / 1048576));
    }

    public function full(string $source, string $output, int $height, bool $audio): void
    {
        $this->ffmpeg([
            '-i', $source,
            '-map', '0:v:0', ...($audio ? ['-map', '0:a:0'] : []),
            '-vf', "scale=-2:'trunc(min({$height},ih)/2)*2',format=yuv420p",
            '-c:v', 'libx264', '-preset', 'veryfast', '-crf', $height >= 1080 ? '23' : '24', '-profile:v', 'high',
            ...($audio ? ['-c:a', 'aac', '-b:a', $height >= 1080 ? '160k' : '128k', '-ac', '2'] : ['-an']),
            '-movflags', '+faststart',
            $output,
        ]);
    }

    public function poster(string $source, float $start, string $output): void
    {
        $this->ffmpeg([
            '-ss', $this->seconds($start), '-i', $source,
            '-frames:v', '1', '-vf', "scale='min(1920,iw)':-2",
            '-c:v', 'libwebp', '-quality', '82',
            $output,
        ]);
    }

    /** @param  list<string>  $args */
    private function ffmpeg(array $args): void
    {
        $this->run([$this->ffmpegBinary(), '-y', '-hide_banner', '-loglevel', 'error', '-threads', '2', ...$args]);
        $output = end($args);
        if (! is_string($output) || ! is_file($output) || filesize($output) === 0) {
            throw new RuntimeException('ffmpeg produced no file: '.basename((string) $output));
        }
    }

    /** @param  list<string>  $command */
    private function run(array $command): string
    {
        if (PHP_OS_FAMILY === 'Linux' && is_executable('/usr/bin/nice')) {
            $command = ['/usr/bin/nice', '-n', '10', ...$command];
        }
        $result = Process::timeout(self::PROCESS_TIMEOUT)->run($command);
        if ($result->failed()) {
            $error = trim($result->errorOutput()) ?: trim($result->output()) ?: 'exit code '.$result->exitCode();
            throw new RuntimeException(mb_substr($error, -1500));
        }

        return $result->output();
    }

    private function seconds(float $value): string
    {
        return number_format(max(0, $value), 2, '.', '');
    }

    private function ffmpegBinary(): string
    {
        return (string) config('pixellap.ffmpeg', 'ffmpeg');
    }

    private function ffprobe(): string
    {
        return (string) config('pixellap.ffprobe', 'ffprobe');
    }

    /** Is ffmpeg callable here? (tests / the admin warning) */
    public function available(): bool
    {
        try {
            return Process::timeout(10)->run([$this->ffmpegBinary(), '-version'])->successful();
        } catch (\Throwable) {
            return false;
        }
    }
}
