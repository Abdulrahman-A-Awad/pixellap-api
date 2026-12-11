<?php

declare(strict_types=1);

namespace App\Http\Resources\V1;

use Illuminate\Http\Request;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * A project photo (cover or gallery): the MediaAsset shape plus
 *  - placeholder: tiny blurred WebP as a data: URI (the `blur` conversion, ~0.5 KB) or null
 *  - xl:          2560 px WebP (gallery only; falls back to lg / the original), for the lightbox
 *  - caption:     per-photo caption in the current locale (gallery), or null
 *
 * @property Media $resource
 */
class ProjectImageResource extends MediaResource
{
    public static function fromModel(HasMedia $model, string $collection): ?self
    {
        $media = $model->getFirstMedia($collection);

        return $media === null ? null : new self($media);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $media = $this->resource;
        $base = parent::toArray($request);

        return [
            ...$base,
            'xl' => $media->hasGeneratedConversion('xl')
                ? $media->getFullUrl('xl')
                : ($base['conversions']['lg'] ?? $base['url']),
            'placeholder' => self::placeholder($media),
            'caption' => self::localized($media->getCustomProperty('caption')),
        ];
    }

    private static function placeholder(Media $media): ?string
    {
        if (! $media->hasGeneratedConversion('blur')) {
            return null;
        }

        try {
            $path = $media->getPath('blur');
            $bytes = is_file($path) ? file_get_contents($path) : false;

            return $bytes === false || strlen($bytes) > 4096 ? null : 'data:image/webp;base64,'.base64_encode($bytes);
        } catch (Throwable) {
            return null;
        }
    }
}
