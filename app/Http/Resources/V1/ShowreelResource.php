<?php

declare(strict_types=1);

namespace App\Http\Resources\V1;

use App\Models\Setting;
use App\Models\Showreel;
use App\Support\VideoUrl;
use Illuminate\Http\Request;

/**
 * `showreel` in GET /site. `enabled` is true only when the editor switched it on AND the files made
 * from the current master are ready; every URL is null otherwise (the website renders nothing).
 *
 *   { enabled, title, subtitle, duration, poster, teaser: {mp4, webm}, full: {1080p, 720p}, youtube_url }
 *
 * `youtube_url` = the Site settings showreel link when it is a YouTube / Vimeo link (shown as
 * "Watch on YouTube"), independent of `enabled`.
 *
 * @property Showreel $resource
 */
class ShowreelResource extends Resource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $showreel = $this->resource;
        $ready = $showreel->is_enabled && $showreel->isPlayable();
        $url = fn (string $collection): ?string => $ready ? $showreel->getFirstMedia($collection)?->getFullUrl() : null;
        $link = (string) Setting::get('showreel_url');

        return [
            'enabled' => $ready,
            'title' => $ready ? self::text($showreel->title) : null,
            'subtitle' => $ready ? self::text($showreel->subtitle) : null,
            'duration' => $ready ? $showreel->duration : null,
            'poster' => $url('poster'),
            'teaser' => ['mp4' => $url('teaser_mp4'), 'webm' => $url('teaser_webm')],
            // String keys ("1080" would become an int key and the JSON object a list).
            'full' => ['1080p' => $url('full_1080'), '720p' => $url('full_720')],
            'youtube_url' => VideoUrl::parse($link) !== null ? $link : null,
        ];
    }
}
