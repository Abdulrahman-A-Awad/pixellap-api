<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\VideoProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * YouTube / Vimeo links pasted in the admin: validation, canonical URL and the thumbnail.
 *
 * Accepted: youtube.com/watch?v=, youtu.be/, youtube.com/shorts|embed|live/, vimeo.com/{id}[/{hash}],
 * player.vimeo.com/video/{id}. Mirrors the website's lib/video.ts parser.
 */
final class VideoUrl
{
    /**
     * @return array{provider: VideoProvider, id: string, hash: ?string, url: string}|null
     */
    public static function parse(?string $raw): ?array
    {
        $raw = trim((string) $raw);
        $parts = $raw === '' ? false : parse_url($raw);
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true) || ! isset($parts['host'])) {
            return null;
        }

        $host = (string) preg_replace('/^(www\.|m\.)/', '', strtolower($parts['host']));
        $path = $parts['path'] ?? '';
        parse_str($parts['query'] ?? '', $query);

        $id = null;
        if ($host === 'youtu.be') {
            $id = explode('/', ltrim($path, '/'))[0] ?: null;
        } elseif (in_array($host, ['youtube.com', 'youtube-nocookie.com'], true)) {
            $id = is_string($query['v'] ?? null) ? $query['v'] : null;
            if ($id === null && preg_match('#^/(?:embed|shorts|live)/([\w-]{6,})#', $path, $m) === 1) {
                $id = $m[1];
            }
        }
        if ($id !== null && preg_match('/^[\w-]{6,20}$/', $id) === 1) {
            return ['provider' => VideoProvider::YouTube, 'id' => $id, 'hash' => null, 'url' => "https://www.youtube.com/watch?v={$id}"];
        }

        if (in_array($host, ['vimeo.com', 'player.vimeo.com'], true)
            && preg_match('#^(?:/video)?/(\d{5,})(?:/([\da-f]{6,}))?#', $path, $m) === 1) {
            $hash = ($m[2] ?? '') !== '' ? $m[2] : (is_string($query['h'] ?? null) ? $query['h'] : null);

            return [
                'provider' => VideoProvider::Vimeo,
                'id' => $m[1],
                'hash' => $hash,
                'url' => 'https://vimeo.com/'.$m[1].($hash ? "/{$hash}" : ''),
            ];
        }

        return null;
    }

    /**
     * Thumbnail image URL for a link (largest available), or null when it cannot be found.
     * YouTube: maxresdefault, falling back to hqdefault (always exists). Vimeo: oEmbed thumbnail.
     */
    public static function thumbnailUrl(string $raw): ?string
    {
        $video = self::parse($raw);
        if ($video === null) {
            return null;
        }

        try {
            if ($video['provider'] === VideoProvider::YouTube) {
                $max = "https://i.ytimg.com/vi/{$video['id']}/maxresdefault.jpg";

                return Http::timeout(8)->head($max)->successful() ? $max : "https://i.ytimg.com/vi/{$video['id']}/hqdefault.jpg";
            }

            $response = Http::timeout(8)->acceptJson()->get('https://vimeo.com/api/oembed.json', [
                'url' => $video['url'],
                'width' => 1280,
            ]);
            $thumb = $response->successful() ? $response->json('thumbnail_url') : null;

            return is_string($thumb) && str_starts_with($thumb, 'https://') ? $thumb : null;
        } catch (Throwable $e) {
            Log::warning('Video thumbnail lookup failed.', ['url' => $raw, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
