<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\PageKey;
use App\Models\Client;
use App\Models\Faq;
use App\Models\HomeSection;
use App\Models\Page;
use App\Models\PageBlock;
use App\Models\ProcessStep;
use App\Models\Project;
use App\Models\ProjectVideo;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\Setting;
use App\Models\Showreel;
use App\Models\Stat;
use App\Models\UiString;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Single source of truth: which cache tags a content change invalidates.
 * Used for the local API cache AND the Next.js revalidation webhook.
 *
 *   site, home, categories, sitemap, category:{slug}, page:{key}, projects, project:{slug}
 */
final class CacheTags
{
    public const SITE = 'site';

    public const HOME = 'home';

    public const CATEGORIES = 'categories';

    public const SITEMAP = 'sitemap';

    /** Every project list (GET /projects, related rows, the /work page). */
    public const PROJECTS = 'projects';

    public static function category(string $slug): string
    {
        return "category:{$slug}";
    }

    public static function page(string $key): string
    {
        return "page:{$key}";
    }

    public static function project(string $slug): string
    {
        return "project:{$slug}";
    }

    /**
     * Every tag currently in use (for a full refresh).
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            self::SITE, self::HOME, self::CATEGORIES, self::SITEMAP, self::PROJECTS,
            ...ServiceCategory::query()->pluck('slug')->map(fn (string $slug) => self::category($slug))->all(),
            ...Project::query()->pluck('slug')->map(fn (string $slug) => self::project($slug))->all(),
            ...array_map(fn (PageKey $key) => self::page($key->value), PageKey::cases()),
        ];
    }

    /**
     * Tags affected by a change to $model (including its previous parent/slug when changed).
     *
     * @return list<string>
     */
    public static function for(Model $model): array
    {
        $tags = match (true) {
            $model instanceof Setting, $model instanceof UiString => [self::SITE, self::HOME],
            // /site carries the showreel; the home page renders it.
            $model instanceof Showreel => [self::SITE, self::HOME],
            $model instanceof HomeSection => [self::HOME, self::SITEMAP],
            $model instanceof Stat, $model instanceof ProcessStep => [self::HOME],
            // Client names show on project cards.
            $model instanceof Client => [self::HOME, self::PROJECTS],
            $model instanceof Faq => self::forFaq($model),
            // Category titles show on project cards (chips) as well.
            $model instanceof ServiceCategory => [
                self::SITE, self::HOME, self::CATEGORIES, self::SITEMAP, self::PROJECTS,
                ...self::categoryTags([$model->slug, $model->getOriginal('slug')]),
            ],
            $model instanceof Service => [
                self::HOME, self::CATEGORIES, self::SITEMAP, self::PROJECTS,
                ...self::categoryTagsForIds([$model->service_category_id, $model->getOriginal('service_category_id')]),
            ],
            $model instanceof Page => [self::page($model->key->value), self::SITEMAP],
            $model instanceof PageBlock => self::forPageBlock($model),
            $model instanceof Project => self::forProject($model),
            $model instanceof ProjectVideo => self::forProjectVideo($model),
            // Media rows changed directly (e.g. gallery reorder / alt text): the owner's tags.
            $model instanceof Media => $model->model instanceof Model ? self::for($model->model) : [],
            default => [],
        };

        return array_values(array_unique($tags));
    }

    /**
     * A project shows on /work, its own page, the home "Selected work" row, its category page (and the
     * previous one when moved) and in the sitemap; related rows on other project pages use `projects`.
     *
     * @return list<string>
     */
    private static function forProject(Project $project): array
    {
        return [
            // `site`: the "Our work" nav item appears / disappears with the first / last visible project.
            self::PROJECTS, self::HOME, self::SITEMAP, self::SITE,
            ...array_map(fn (string $slug) => self::project($slug), array_values(array_unique(array_filter([$project->slug, $project->getOriginal('slug')])))),
            ...self::categoryTagsForIds([$project->service_category_id, $project->getOriginal('service_category_id')]),
        ];
    }

    /** @return list<string> */
    private static function forProjectVideo(ProjectVideo $video): array
    {
        $project = Project::query()->find($video->project_id);

        return $project === null ? [self::PROJECTS] : self::forProject($project);
    }

    /** @return list<string> */
    private static function forFaq(Faq $faq): array
    {
        $ids = [$faq->service_category_id, $faq->getOriginal('service_category_id')];
        $tags = self::categoryTagsForIds($ids);

        // A null category (now or before the change) means it is/was a home page FAQ.
        if (in_array(null, $ids, true)) {
            $tags[] = self::HOME;
        }

        return $tags;
    }

    /** @return list<string> */
    private static function forPageBlock(PageBlock $block): array
    {
        $key = Page::query()->whereKey($block->page_id)->value('key');

        return $key === null ? [] : [self::page($key instanceof PageKey ? $key->value : (string) $key), self::SITEMAP];
    }

    /**
     * @param  array<int, int|string|null>  $ids
     * @return list<string>
     */
    private static function categoryTagsForIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids)));

        return $ids === []
            ? []
            : self::categoryTags(ServiceCategory::query()->whereKey($ids)->pluck('slug')->all());
    }

    /**
     * @param  array<int, string|null>  $slugs
     * @return list<string>
     */
    private static function categoryTags(array $slugs): array
    {
        return array_map(
            fn (string $slug) => self::category($slug),
            array_values(array_unique(array_filter($slugs))),
        );
    }
}
