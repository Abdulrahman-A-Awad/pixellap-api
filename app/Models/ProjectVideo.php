<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\VideoProvider;
use App\Models\Concerns\HasWebpMedia;
use App\Models\Concerns\IsContent;
use App\Models\Concerns\IsSortable;
use App\Support\MimeTypes;
use App\Support\VideoUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Spatie\EloquentSortable\Sortable;
use Spatie\MediaLibrary\HasMedia;
use Throwable;

/**
 * A project video: a YouTube / Vimeo link (`url`; provider + canonical URL derived from it on save,
 * thumbnail downloaded automatically into `thumbnail`) or an uploaded short clip (provider "file":
 * media `file` + `poster`).
 */
class ProjectVideo extends Model implements HasMedia, Sortable
{
    use HasWebpMedia;
    use IsContent;
    use IsSortable;

    protected $fillable = ['project_id', 'provider', 'url', 'title', 'sort'];

    /** @var list<string> */
    public array $translatable = ['title'];

    protected function casts(): array
    {
        return [
            'provider' => VideoProvider::class,
            'sort' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        // Links: the provider and a canonical URL always come from the pasted URL.
        static::saving(function (ProjectVideo $video): void {
            if ($video->provider === VideoProvider::File) {
                $video->url = null;

                return;
            }
            $parsed = VideoUrl::parse($video->url);
            if ($parsed !== null) {
                $video->provider = $parsed['provider'];
                $video->url = $parsed['url'];
            }
        });

        static::saved(function (ProjectVideo $video): void {
            if ($video->isLink() && ($video->wasChanged('url') || $video->wasRecentlyCreated || ! $video->hasMedia('thumbnail'))) {
                $video->refreshThumbnail();
            }
        });
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function isLink(): bool
    {
        return $this->provider !== VideoProvider::File && filled($this->url);
    }

    /** Sort within the project. */
    public function buildSortQuery(): Builder
    {
        return static::query()->where('project_id', $this->project_id);
    }

    /** Downloads the provider's thumbnail into `thumbnail` (replacing the old one). Never throws. */
    public function refreshThumbnail(): bool
    {
        $url = VideoUrl::thumbnailUrl((string) $this->url);
        if ($url === null) {
            return false;
        }

        try {
            $response = Http::timeout(10)->get($url);
            $type = (string) $response->header('Content-Type');
            if (! $response->successful() || ! str_starts_with($type, 'image/')) {
                return false;
            }
            $extension = str_contains($type, 'png') ? 'png' : (str_contains($type, 'webp') ? 'webp' : 'jpg');
            $this->addMediaFromString($response->body())
                ->usingFileName("thumbnail-{$this->id}.{$extension}")
                ->toMediaCollection('thumbnail');

            return true;
        } catch (Throwable $e) {
            Log::warning('Video thumbnail download failed.', ['video' => $this->id, 'error' => $e->getMessage()]);

            return false;
        }
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('thumbnail')->singleFile()->acceptsMimeTypes(MimeTypes::IMAGES);
        $this->addMediaCollection('file')->singleFile()->acceptsMimeTypes(MimeTypes::VIDEOS);
        $this->addMediaCollection('poster')->singleFile()->acceptsMimeTypes(MimeTypes::IMAGES);
    }

    protected function webpCollections(): array
    {
        return ['thumbnail', 'poster'];
    }
}
