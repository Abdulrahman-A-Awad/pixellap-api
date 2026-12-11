<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Enums\HomeSectionKey;
use App\Enums\VideoProvider;
use App\Models\Client;
use App\Models\HomeSection;
use App\Models\Project;
use App\Models\ProjectVideo;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Services\RevalidationService;
use App\Support\CacheTags;
use App\Support\VideoUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Portfolio: GET /projects, /projects/{slug}, the home `work` section, category projects, sitemap, tags. */
class PortfolioApiTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-site-key';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        // Never reach YouTube / Vimeo from tests: an unfaked lookup throws, which the model logs and ignores.
        Http::preventStrayRequests();
        config(['pixellap.api_site_key' => self::KEY]);
        $this->seed();
    }

    private function api(string $uri, string $locale = 'en'): TestResponse
    {
        $sep = str_contains($uri, '?') ? '&' : '?';

        return $this->getJson("/api/v1/{$uri}{$sep}locale={$locale}", ['X-Site-Key' => self::KEY]);
    }

    private function category(string $slug = 'brand-identity-design'): ServiceCategory
    {
        return ServiceCategory::where('slug', $slug)->firstOrFail();
    }

    /** @param  array<string, mixed>  $attributes */
    private function project(string $slug, array $attributes = [], int $photos = 0, ?ServiceCategory $category = null): Project
    {
        $project = Project::create([
            'slug' => $slug,
            'title' => ['en' => "Project {$slug}", 'ar' => "مشروع {$slug}"],
            'summary' => ['en' => "Summary {$slug}", 'ar' => "ملخص {$slug}"],
            'service_category_id' => ($category ?? $this->category())->id,
            ...$attributes,
        ]);
        $project->addMedia(UploadedFile::fake()->image('cover.jpg', 400, 200))->toMediaCollection('cover');
        for ($i = 1; $i <= $photos; $i++) {
            $project->addMedia(UploadedFile::fake()->image("photo-{$i}.jpg", 300, 200))->toMediaCollection(Project::GALLERY);
        }

        return $project;
    }

    /* ─────────────────────────────── GET /projects ─────────────────────────────── */

    public function test_projects_are_paginated_visible_only_and_carry_totals(): void
    {
        foreach (range(1, 13) as $i) {
            $this->project("p-{$i}", ['sort' => $i], photos: $i === 1 ? 2 : 0);
        }
        $this->project('hidden', ['is_visible' => false, 'sort' => 99]);
        $hiddenCategory = $this->category('training-workshops');
        $this->project('in-hidden-category', ['sort' => 100], category: $hiddenCategory);
        $hiddenCategory->updateQuietly(['is_visible' => false]);

        $first = $this->api('projects')->assertOk();
        $first->assertJsonPath('data.page', 1)
            ->assertJsonPath('data.per_page', 12)
            ->assertJsonPath('data.total', 13)
            ->assertJsonPath('data.last_page', 2)
            ->assertJsonPath('data.items.0.slug', 'p-1')
            ->assertJsonPath('data.items.0.title', 'Project p-1')
            ->assertJsonPath('data.items.0.category.slug', 'brand-identity-design')
            ->assertJsonPath('data.items.0.photos_count', 2)
            ->assertJsonPath('data.items.0.videos_count', 0)
            ->assertJsonPath('data.totals', ['projects' => 13, 'photos' => 2, 'videos' => 0]);
        $this->assertCount(12, $first->json('data.items'));
        $this->assertStringContainsString('/storage/', $first->json('data.items.0.cover.url'));
        $this->assertArrayHasKey('placeholder', $first->json('data.items.0.cover'));

        $second = $this->api('projects?page=2')->assertOk();
        $this->assertSame(['p-13'], collect($second->json('data.items'))->pluck('slug')->all());

        $this->api('projects', 'ar')->assertJsonPath('data.items.0.title', 'مشروع p-1');
    }

    public function test_projects_filter_by_category_and_media_type(): void
    {
        $photo = $this->project('with-photos', ['sort' => 1], photos: 1);
        $video = $this->project('with-video', ['sort' => 2], category: $this->category('media-content-production'));
        $video->videos()->create(['provider' => VideoProvider::YouTube, 'url' => 'https://youtu.be/dQw4w9WgXcQ']);

        $slugs = fn (string $q): array => collect($this->api("projects?{$q}")->assertOk()->json('data.items'))->pluck('slug')->all();

        $this->assertSame(['with-photos'], $slugs('category=brand-identity-design'));
        $this->assertSame(['with-video'], $slugs('category=media-content-production'));
        $this->assertSame([], $slugs('category=does-not-exist'));
        $this->assertSame(['with-photos'], $slugs('type=photo'));
        $this->assertSame(['with-video'], $slugs('type=video'));
        $this->assertSame([], $slugs('type=video&category=brand-identity-design'));

        $this->api('projects?type=audio')->assertStatus(422);
        $this->api('projects?category=Bad%20Slug')->assertStatus(422);
        $this->assertSame(1, $this->api('projects')->json('data.totals.videos'));
        $this->assertNotNull($photo->fresh());
    }

    /* ────────────────────────────── GET /projects/{slug} ────────────────────────────── */

    public function test_project_detail_has_story_gallery_videos_services_related_and_next(): void
    {
        $category = $this->category();
        $client = Client::create(['name' => 'Desert Bloom', 'is_visible' => true]);
        $project = $this->project('main', ['sort' => 1, 'client_id' => $client->id, 'year' => 2026,
            'description' => ['en' => '<p>The story.</p>', 'ar' => '<p>القصة.</p>']], photos: 2);
        $this->project('second', ['sort' => 2]);
        $this->project('third', ['sort' => 3]);
        $this->project('elsewhere', ['sort' => 4], category: $this->category('digital-marketing'));

        $logo = Service::where('service_category_id', $category->id)->get()->first(fn (Service $s) => $s->getTranslation('title', 'en') === 'Logo Design');
        $project->services()->attach($logo);

        // Gallery: custom order + per-photo alt / caption.
        [$a, $b] = $project->getMedia(Project::GALLERY)->all();
        $b->update(['order_column' => 0]);
        $a->setCustomProperty('alt', ['en' => 'Logo on a box', 'ar' => 'الشعار على علبة'])
            ->setCustomProperty('caption', ['en' => 'Final packaging'])->save();

        $project->videos()->create(['provider' => VideoProvider::YouTube, 'url' => 'https://www.youtube.com/shorts/dQw4w9WgXcQ', 'title' => ['en' => 'Teaser'], 'sort' => 1]);
        $clip = $project->videos()->create(['provider' => VideoProvider::File, 'sort' => 2]);
        $clip->addMedia(UploadedFile::fake()->createWithContent('clip.mp4', "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom".str_repeat("\x00", 64)))->toMediaCollection('file');
        $project->videos()->create(['provider' => VideoProvider::File, 'sort' => 3]); // no file yet: skipped

        $res = $this->api('projects/main')->assertOk();
        $res->assertJsonPath('data.slug', 'main')
            ->assertJsonPath('data.client', 'Desert Bloom')
            ->assertJsonPath('data.year', 2026)
            ->assertJsonPath('data.description', '<p>The story.</p>')
            ->assertJsonPath('data.services', [['title' => 'Logo Design', 'anchor' => 'logo-design']])
            ->assertJsonPath('data.gallery.1.alt', 'Logo on a box')
            ->assertJsonPath('data.gallery.1.caption', 'Final packaging')
            ->assertJsonPath('data.gallery.0.alt', 'Project main')
            ->assertJsonPath('data.videos.0.provider', 'youtube')
            ->assertJsonPath('data.videos.0.url', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ')
            ->assertJsonPath('data.videos.0.title', 'Teaser')
            ->assertJsonPath('data.videos.1.provider', 'file')
            ->assertJsonPath('data.videos.1.url', null)
            ->assertJsonPath('data.videos.1.file.mime', 'video/mp4')
            ->assertJsonPath('data.videos_count', 2)
            ->assertJsonPath('data.next.slug', 'second');
        $this->assertCount(2, $res->json('data.videos'));
        $this->assertSame(['second', 'third'], collect($res->json('data.related'))->pluck('slug')->all());
        $this->assertNotNull($res->json('data.gallery.0.xl'));
        $this->assertStringEndsWith('.jpg', (string) $res->json('data.og_image'));
        $this->assertSame('الشعار على علبة', $this->api('projects/main', 'ar')->json('data.gallery.1.alt'));

        // The last project wraps around to the first.
        $this->api('projects/elsewhere')->assertJsonPath('data.next.slug', 'main')->assertJsonPath('data.related', []);
    }

    public function test_hidden_projects_return_404(): void
    {
        $this->project('secret', ['is_visible' => false]);

        $this->api('projects/secret')->assertNotFound();
        $this->api('projects/nope')->assertNotFound();
    }

    /* ──────────────────────── Home, category page, sitemap ──────────────────────── */

    public function test_home_work_section_lists_up_to_six_featured_projects(): void
    {
        foreach (range(1, 7) as $i) {
            $this->project("f-{$i}", ['is_featured' => true, 'sort' => $i]);
        }
        $this->project('not-featured', ['sort' => 0]);

        $work = collect($this->api('home')->assertOk()->json('data'))->firstWhere('key', 'work');

        $this->assertNotNull($work);
        $this->assertSame('Selected work', $work['eyebrow']);
        $this->assertSame('/work', $work['cta']['url']);
        $this->assertSame(['f-1', 'f-2', 'f-3', 'f-4', 'f-5', 'f-6'], collect($work['projects'])->pluck('slug')->all());
        $this->assertNull($work['image']);

        // Placed right after "Our services".
        $keys = HomeSection::query()->ordered()->pluck('key')->map(fn (HomeSectionKey $k) => $k->value)->all();
        $this->assertSame(array_search('services', $keys, true) + 1, array_search('work', $keys, true));
    }

    public function test_category_detail_includes_its_projects(): void
    {
        foreach (range(1, 7) as $i) {
            $this->project("c-{$i}", ['sort' => $i]);
        }
        $this->project('other', category: $this->category('digital-marketing'));

        $projects = $this->api('service-categories/brand-identity-design')->assertOk()->json('data.projects');

        $this->assertCount(6, $projects);
        $this->assertSame('c-1', $projects[0]['slug']);
        $this->assertSame([], $this->api('service-categories/training-workshops')->json('data.projects'));
    }

    public function test_sitemap_lists_the_work_page_and_every_visible_project(): void
    {
        $this->project('listed');
        $this->project('unlisted', ['is_visible' => false]);

        $paths = collect($this->api('sitemap')->json('data'))->pluck('path');

        foreach (['/en/work', '/ar/work', '/en/work/listed', '/ar/work/listed'] as $path) {
            $this->assertContains($path, $paths);
        }
        $this->assertNotContains('/en/work/unlisted', $paths);
    }

    public function test_the_portfolio_hides_itself_while_no_project_is_visible(): void
    {
        $sitemap = fn (): array => collect($this->api('sitemap')->json('data'))->pluck('path')->all();

        $this->api('site')->assertJsonPath('data.nav.has_work', false);
        $this->assertNotContains('/en/work', $sitemap());

        $project = $this->project('first', ['is_visible' => false]);
        $this->assertContains('site', CacheTags::for($project), 'the nav refreshes with the first visible project');
        $this->app->terminate();
        $this->api('site')->assertJsonPath('data.nav.has_work', false);

        $project->update(['is_visible' => true]);
        $this->app->terminate();
        $this->api('site')->assertJsonPath('data.nav.has_work', true);
        $this->assertContains('/en/work', $sitemap());
        $this->assertContains('/ar/work/first', $sitemap());

        // A visible project in a hidden category does not count.
        $project->serviceCategory->update(['is_visible' => false]);
        $this->app->terminate();
        $this->api('site')->assertJsonPath('data.nav.has_work', false);
    }

    /* ────────────────────────────── Revalidation tags ────────────────────────────── */

    public function test_project_changes_revalidate_lists_its_page_home_sitemap_and_categories(): void
    {
        $project = $this->project('tagged');

        $this->assertEqualsCanonicalizing(
            ['projects', 'home', 'sitemap', 'site', 'project:tagged', 'category:brand-identity-design'],
            CacheTags::for($project),
        );

        // Moved to another category with a new slug: old and new pages both refresh.
        $project->fill(['slug' => 'renamed', 'service_category_id' => $this->category('digital-marketing')->id]);
        $this->assertEqualsCanonicalizing(
            ['projects', 'home', 'sitemap', 'site', 'project:renamed', 'project:tagged', 'category:digital-marketing', 'category:brand-identity-design'],
            CacheTags::for($project),
        );
        $project->save();

        // Videos and gallery photos refresh their project.
        $video = $project->videos()->create(['provider' => VideoProvider::Vimeo, 'url' => 'https://vimeo.com/123456789']);
        $this->assertContains('project:renamed', CacheTags::for($video));
        $this->assertContains('project:renamed', CacheTags::for($project->getFirstMedia('cover')));

        // A client rename refreshes the project lists (cards show the client).
        $this->assertContains('projects', CacheTags::for(new Client));
        $this->assertContains('projects', CacheTags::all());
        $this->assertContains('project:renamed', CacheTags::all());

        $this->assertContains('projects', app(RevalidationService::class)->pending());
    }

    public function test_responses_are_cached_until_a_project_changes(): void
    {
        $project = $this->project('cached');
        $this->app->terminate(); // flush the creation's revalidation first
        $first = $this->api('projects/cached')->json('meta.generated_at');

        $project->updateQuietly(['title' => ['en' => 'Quiet', 'ar' => 'هادئ']]);
        $this->travel(2)->seconds();
        $this->api('projects/cached')->assertJsonPath('meta.generated_at', $first);

        $project->update(['title' => ['en' => 'Loud', 'ar' => 'واضح']]);
        $this->app->terminate();
        $this->api('projects/cached')->assertJsonPath('data.title', 'Loud');
        $this->api('projects')->assertJsonPath('data.items.0.title', 'Loud');
    }

    /* ─────────────────────────────── Video links ─────────────────────────────── */

    public function test_video_urls_are_parsed_and_normalised(): void
    {
        $cases = [
            'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=10' => ['youtube', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'https://youtu.be/dQw4w9WgXcQ' => ['youtube', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'https://m.youtube.com/shorts/dQw4w9WgXcQ' => ['youtube', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'https://vimeo.com/123456789' => ['vimeo', 'https://vimeo.com/123456789'],
            'https://vimeo.com/123456789/abcdef1234' => ['vimeo', 'https://vimeo.com/123456789/abcdef1234'],
            'https://player.vimeo.com/video/123456789?h=abcdef1234' => ['vimeo', 'https://vimeo.com/123456789/abcdef1234'],
        ];
        foreach ($cases as $raw => [$provider, $url]) {
            $parsed = VideoUrl::parse($raw);
            $this->assertNotNull($parsed, $raw);
            $this->assertSame($provider, $parsed['provider']->value, $raw);
            $this->assertSame($url, $parsed['url'], $raw);
        }
        foreach (['', 'not a url', 'https://example.com/video.mp4', 'ftp://youtu.be/dQw4w9WgXcQ', 'https://vimeo.com/channels'] as $bad) {
            $this->assertNull(VideoUrl::parse($bad), $bad);
        }
    }

    public function test_saving_a_link_sets_the_provider_and_downloads_the_thumbnail(): void
    {
        Http::fake([
            'i.ytimg.com/vi/dQw4w9WgXcQ/maxresdefault.jpg' => Http::response(UploadedFile::fake()->image('t.jpg', 1280, 720)->getContent(), 200, ['Content-Type' => 'image/jpeg']),
            'vimeo.com/api/oembed.json*' => Http::response(['thumbnail_url' => 'https://i.vimeocdn.com/video/1.jpg']),
            'i.vimeocdn.com/*' => Http::response(UploadedFile::fake()->image('v.jpg', 640, 360)->getContent(), 200, ['Content-Type' => 'image/jpeg']),
        ]);
        $project = $this->project('videos');

        // The admin may pick the wrong provider: the URL decides.
        $youtube = $project->videos()->create(['provider' => VideoProvider::Vimeo, 'url' => 'https://youtu.be/dQw4w9WgXcQ']);
        $this->assertSame(VideoProvider::YouTube, $youtube->provider);
        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $youtube->url);
        $this->assertTrue($youtube->hasMedia('thumbnail'));

        $vimeo = $project->videos()->create(['provider' => VideoProvider::YouTube, 'url' => 'https://vimeo.com/123456789']);
        $this->assertSame(VideoProvider::Vimeo, $vimeo->provider);
        $this->assertTrue($vimeo->fresh()->hasMedia('thumbnail'));

        $this->api('projects/videos')->assertJsonPath('data.videos.0.thumbnail.width', 1280);

        // Uploaded clips never keep a URL.
        $clip = $project->videos()->create(['provider' => VideoProvider::File, 'url' => 'https://youtu.be/dQw4w9WgXcQ']);
        $this->assertNull($clip->url);
        $this->assertFalse($clip->hasMedia('thumbnail'));
    }

    public function test_a_failed_thumbnail_lookup_never_blocks_the_save(): void
    {
        Http::fake(['*' => Http::response('', 500)]);

        $video = $this->project('broken')->videos()->create(['provider' => VideoProvider::YouTube, 'url' => 'https://youtu.be/dQw4w9WgXcQ']);

        $this->assertTrue($video->exists);
        $this->assertFalse($video->hasMedia('thumbnail'));
        $this->assertInstanceOf(ProjectVideo::class, $video);
    }
}
