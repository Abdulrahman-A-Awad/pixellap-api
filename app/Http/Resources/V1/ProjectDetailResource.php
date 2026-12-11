<?php

declare(strict_types=1);

namespace App\Http\Resources\V1;

use App\Enums\VideoProvider;
use App\Models\Project;
use App\Models\ProjectVideo;
use App\Models\Service;
use App\Services\PublicContent;
use App\Support\ServiceAnchors;
use Illuminate\Http\Request;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * GET /projects/{slug}: the card fields + the story, sub-services (with their anchor on the category
 * page), the gallery in order, the videos, the share image, related projects (same category) and the
 * next project (display order, wraps around).
 *
 * @property Project $resource
 */
class ProjectDetailResource extends Resource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $project = $this->resource;
        $content = app(PublicContent::class);
        $card = (new ProjectCardResource($project))->toArray($request);

        // Anchors are computed over the category's visible services (exactly as on the category page).
        $categoryServices = $project->serviceCategory?->services()->visible()->ordered()->get() ?? collect();
        $anchors = ServiceAnchors::for($categoryServices);

        $cover = $project->getFirstMedia('cover');
        $next = $content->nextProject($project);

        return [
            ...$card,
            'description' => self::text($project->description), // HTML (rich editor)
            'seo' => [
                'title' => self::text($project->seo_title),
                'description' => self::text($project->seo_description),
            ],
            'services' => $project->services
                ->filter(fn (Service $s): bool => isset($anchors[$s->id]))
                ->sortBy(fn (Service $s): int => (int) $s->sort)
                ->map(fn (Service $s): array => ['title' => (string) $s->title, 'anchor' => $anchors[$s->id]])
                ->values()
                ->all(),
            'gallery' => $project->media
                ->where('collection_name', Project::GALLERY)
                ->sortBy('order_column')
                ->map(fn (Media $m) => new ProjectImageResource($m))
                ->values(),
            'videos' => $project->videos
                ->filter(fn (ProjectVideo $v): bool => $v->provider !== VideoProvider::File || $v->hasMedia('file'))
                ->map(fn (ProjectVideo $v) => new ProjectVideoResource($v))
                ->values(),
            // 1200×630 JPG crop of the cover for link previews (null until generated / without a cover).
            'og_image' => $cover !== null && $cover->hasGeneratedConversion('og') ? $cover->getFullUrl('og') : null,
            'related' => ProjectCardResource::collection($content->relatedProjects($project)),
            'next' => $next === null ? null : [
                'slug' => $next->slug,
                'title' => (string) $next->title,
                'cover' => ProjectImageResource::fromModel($next, 'cover'),
            ],
            'updated_at' => $project->updated_at?->toIso8601String(),
        ];
    }
}
