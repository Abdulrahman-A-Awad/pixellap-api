<?php

declare(strict_types=1);

namespace App\Http\Resources\V1;

use App\Enums\VideoProvider;
use App\Models\ProjectVideo;
use Illuminate\Http\Request;

/**
 * One project video:
 *  - youtube / vimeo: `url` = canonical watch URL (the website builds the privacy-friendly embed),
 *    `thumbnail` = downloaded provider thumbnail (MediaAsset) or null, `file` = null
 *  - file: `url` = null, `file` = {url, mime} of the uploaded clip, `thumbnail` = its poster
 *
 * @property ProjectVideo $resource
 */
class ProjectVideoResource extends Resource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $video = $this->resource;
        $isFile = $video->provider === VideoProvider::File;
        $file = $isFile ? $video->getFirstMedia('file') : null;

        return [
            'id' => $video->id,
            'provider' => $video->provider->value,
            'title' => self::text($video->title),
            'url' => $isFile ? null : self::text($video->url),
            'file' => $file === null ? null : ['url' => $file->getFullUrl(), 'mime' => $file->mime_type],
            'thumbnail' => MediaResource::fromModel($video, $isFile ? 'poster' : 'thumbnail'),
        ];
    }
}
