<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\VideoProvider;
use App\Models\HomeSection;
use App\Models\Project;
use App\Models\ProjectVideo;
use App\Models\Service;
use App\Models\ServiceCategory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Three SAMPLE portfolio projects (titles start with "Sample — replace") so /work, a project page, the
 * home "Selected work" row and the brand identity page render before real projects exist. The
 * readiness widget keeps flagging them until they are replaced.
 *
 * Images: copies of photos already on the site (the brand identity pack: category covers, About
 * photos, service photos). Video: a copy of the home hero loop (wide) with its poster, when present.
 *
 * Opt-in, NOT part of DatabaseSeeder:  php artisan db:seed --class=SampleProjectSeeder [--force]
 * Idempotent: matched by slug; media are only added to a project that has no cover yet.
 */
class SampleProjectSeeder extends Seeder
{
    /** @var list<array{slug: string, title: array{en: string, ar: string}, summary: array{en: string, ar: string}, services: list<string>, photos: int, video: bool, year: int}> */
    private const PROJECTS = [
        [
            'slug' => 'sample-lavender-rebrand',
            'title' => ['en' => 'Sample — replace: Lavender rebrand', 'ar' => 'عينة للاستبدال: إعادة تصميم هوية لافندر'],
            'summary' => [
                'en' => 'Sample project. Replace it with a real case study: a few words on the brief and the result.',
                'ar' => 'مشروع تجريبي. استبدله بدراسة حالة حقيقية: كلمات قليلة عن المطلوب والنتيجة.',
            ],
            'services' => ['Visual Identity Design', 'Logo Design', 'Brand Guidelines'],
            'photos' => 6,
            'video' => false,
            'year' => 2026,
        ],
        [
            'slug' => 'sample-pearl-packaging',
            'title' => ['en' => 'Sample — replace: Pearl packaging shoot', 'ar' => 'عينة للاستبدال: تصوير تغليف بيرل'],
            'summary' => [
                'en' => 'Sample project. Packaging design and a product photo shoot, shown as a gallery.',
                'ar' => 'مشروع تجريبي. تصميم تغليف وجلسة تصوير منتجات تُعرض في معرض صور.',
            ],
            'services' => ['Packaging Design', 'Graphic Design'],
            'photos' => 5,
            'video' => false,
            'year' => 2025,
        ],
        [
            'slug' => 'sample-brand-film',
            'title' => ['en' => 'Sample — replace: Brand motion film', 'ar' => 'عينة للاستبدال: فيلم الهوية المتحركة'],
            'summary' => [
                'en' => 'Sample project with a short video and stills. Replace it with a real film project.',
                'ar' => 'مشروع تجريبي يضم مقطع فيديو قصيراً وصوراً ثابتة. استبدله بمشروع فيديو حقيقي.',
            ],
            'services' => ['Visual Identity Design', 'Marketing & Advertising Materials'],
            'photos' => 3,
            'video' => true,
            'year' => 2026,
        ],
    ];

    public function run(): void
    {
        $category = ServiceCategory::query()->where('slug', 'brand-identity-design')->first()
            ?? ServiceCategory::query()->orderBy('sort')->first();
        if ($category === null) {
            $this->command?->warn('No service category: run the main seeders first.');

            return;
        }

        $pool = $this->imagePool();
        $offset = 0;

        foreach (self::PROJECTS as $index => $data) {
            /** @var Project $project */
            $project = Project::query()->firstOrCreate(['slug' => $data['slug']], [
                'title' => $data['title'],
                'summary' => $data['summary'],
                'description' => [
                    'en' => '<p>'.$data['summary']['en'].'</p><p>Write the story here: the challenge, the idea and what changed for the client.</p>',
                    'ar' => '<p>'.$data['summary']['ar'].'</p><p>اكتب القصة هنا: التحدي والفكرة وما الذي تغيّر لدى العميل.</p>',
                ],
                'service_category_id' => $category->id,
                'year' => $data['year'],
                'is_featured' => true,
                'is_visible' => true,
                'sort' => $index + 1,
            ]);

            $project->services()->syncWithoutDetaching(
                Service::query()->where('service_category_id', $category->id)
                    ->get()
                    ->filter(fn (Service $s): bool => in_array($s->getTranslation('title', 'en'), $data['services'], true))
                    ->pluck('id')
                    ->all(),
            );

            if ($project->hasMedia('cover') || $pool->isEmpty()) {
                continue;
            }

            // Cover + gallery: consecutive images of the pool, rotating so the projects differ.
            $take = fn (int $n): Collection => collect(range(0, $n - 1))->map(fn (int $i) => $pool[($offset + $i) % $pool->count()]);
            $images = $take($data['photos'] + 1);
            $offset += 2;

            $images->first()->copy($project, 'cover');
            $images->skip(1)->each(fn (Media $media) => $media->copy($project, Project::GALLERY));

            if ($data['video']) {
                $this->copyHeroVideo($project);
            }
        }
    }

    /**
     * Raster photos already on the site (never project media), oldest first.
     *
     * @return Collection<int, Media>
     */
    private function imagePool(): Collection
    {
        return Media::query()
            ->whereIn('collection_name', ['cover', 'image', 'hero'])
            ->whereNotIn('model_type', [Project::class, ProjectVideo::class])
            ->where('mime_type', 'like', 'image/%')
            ->where('mime_type', '!=', 'image/svg+xml')
            ->orderBy('id')
            ->get()
            ->values();
    }

    private function copyHeroVideo(Project $project): void
    {
        $hero = HomeSection::query()->where('key', 'hero')->first();
        $file = $hero?->getFirstMedia(HomeSection::HERO_MEDIA['wide']['mp4']) ?? $hero?->getFirstMedia(HomeSection::HERO_MEDIA['wide']['webm']);
        if ($file === null || $project->videos()->exists()) {
            return;
        }

        $video = $project->videos()->create([
            'provider' => VideoProvider::File,
            'title' => ['en' => 'Sample clip', 'ar' => 'مقطع تجريبي'],
            'sort' => 1,
        ]);
        $file->copy($video, 'file');
        $hero->getFirstMedia(HomeSection::HERO_MEDIA['wide']['poster'])?->copy($video, 'poster');
    }
}
