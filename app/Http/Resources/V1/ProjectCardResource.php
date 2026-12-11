<?php

declare(strict_types=1);

namespace App\Http\Resources\V1;

use App\Enums\VideoProvider;
use App\Models\Project;
use App\Models\ProjectVideo;
use Illuminate\Http\Request;

/**
 * A project as a card (GET /projects, home "Selected work", category pages, related projects).
 * Expects `media`, `serviceCategory`, `client` and `videos.media` eager loaded (PublicContent::projectQuery()).
 *
 * @property Project $resource
 */
class ProjectCardResource extends Resource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $project = $this->resource;
        $category = $project->serviceCategory;
        /** @var ProjectVideo|null $clip */
        $clip = $project->videos->first(fn (ProjectVideo $v): bool => $v->provider === VideoProvider::File && $v->hasMedia('file'));
        $file = $clip?->getFirstMedia('file');

        return [
            'slug' => $project->slug,
            'title' => (string) $project->title,
            'summary' => self::text($project->summary),
            'category' => $category === null ? null : ['slug' => $category->slug, 'title' => (string) $category->title],
            'client' => self::text($project->client?->is_visible ? $project->client->name : null),
            'year' => $project->year,
            'is_featured' => $project->is_featured,
            'cover' => ProjectImageResource::fromModel($project, 'cover'),
            'photos_count' => $project->media->where('collection_name', Project::GALLERY)->count(),
            // A clip row without its file yet is not counted (the detail skips it too).
            'videos_count' => $project->videos->filter(fn (ProjectVideo $v): bool => $v->provider !== VideoProvider::File || $v->hasMedia('file'))->count(),
            // First uploaded short clip: a muted hover preview on the card.
            'preview' => $file === null ? null : ['url' => $file->getFullUrl(), 'mime' => $file->mime_type],
        ];
    }
}
