<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\CheckProduction;
use App\Enums\VideoProvider;
use App\Filament\Resources\ProjectResource;
use App\Filament\Resources\ProjectResource\Pages\CreateProject;
use App\Filament\Resources\ProjectResource\Pages\EditProject;
use App\Filament\Resources\ProjectResource\Pages\ListProjects;
use App\Filament\Resources\ProjectResource\RelationManagers\GalleryRelationManager;
use App\Filament\Support\PermissionMatrix;
use App\Models\Project;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\User;
use App\Support\ActivityDescriber;
use App\Support\WebsiteReadiness;
use Database\Seeders\SampleProjectSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/** Portfolio admin: resource, side-by-side fields, video links, photos tab, permissions, samples, readiness. */
class AdminPortfolioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Http::preventStrayRequests();
        $this->seed();
    }

    private function superAdmin(): User
    {
        return User::where('email', CheckProduction::DEFAULT_ADMIN_EMAIL)->firstOrFail();
    }

    private function userWithRole(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function category(string $slug = 'brand-identity-design'): ServiceCategory
    {
        return ServiceCategory::where('slug', $slug)->firstOrFail();
    }

    private function project(string $slug = 'demo'): Project
    {
        $project = Project::create([
            'slug' => $slug,
            'title' => ['en' => 'Demo project', 'ar' => 'مشروع تجريبي'],
            'service_category_id' => $this->category()->id,
        ]);
        $project->addMedia(UploadedFile::fake()->image('cover.jpg', 400, 200))->toMediaCollection('cover');

        return $project;
    }

    public function test_resource_pages_render_with_side_by_side_fields(): void
    {
        $this->actingAs($this->superAdmin());
        $project = $this->project();

        $html = $this->get('/admin')->assertOk()->getContent();
        $this->assertStringContainsString('Portfolio', $html);
        $this->assertLessThan(strpos($html, '/admin/pages'), strpos($html, '/admin/projects'), 'Portfolio sits before Pages');

        $this->get(ProjectResource::getUrl('index'))->assertOk()->assertSee('Demo project')->assertSee('/work/demo');
        $this->get(ProjectResource::getUrl('create'))->assertOk()
            ->assertSee('Project name — English')->assertSee('Project name — العربية')
            ->assertSee('Video links')->assertSee('Short videos');
        $this->get(ProjectResource::getUrl('edit', ['record' => $project]))->assertOk()->assertSee('Photos');

        Livewire::test(EditProject::class, ['record' => $project->getKey()])->assertActionDoesNotExist('localeSwitcher');
    }

    public function test_cover_is_required_and_the_slug_comes_from_the_english_title(): void
    {
        $this->actingAs($this->superAdmin());

        Livewire::test(CreateProject::class)
            ->fillForm(['title.en' => 'Desert Bloom Launch', 'service_category_id' => $this->category()->id])
            ->assertSet('data.slug', 'desert-bloom-launch')
            ->call('create')
            ->assertHasFormErrors(['cover' => 'required']);
    }

    public function test_saving_keeps_both_languages_and_sub_services_follow_the_category(): void
    {
        $this->actingAs($this->superAdmin());
        $project = $this->project();
        $logo = Service::where('service_category_id', $this->category()->id)->firstOrFail();
        $other = Service::where('service_category_id', $this->category('digital-marketing')->id)->firstOrFail();

        Livewire::test(EditProject::class, ['record' => $project->getKey()])
            ->fillForm(['title.en' => 'Renamed', 'services' => [$logo->id], 'year' => 2025, 'is_featured' => true])
            ->call('save')
            ->assertHasNoFormErrors();

        $project->refresh();
        $this->assertSame('Renamed', $project->getTranslation('title', 'en'));
        $this->assertSame('مشروع تجريبي', $project->getTranslation('title', 'ar'), 'untouched Arabic kept');
        $this->assertSame([$logo->id], $project->services()->pluck('services.id')->all());
        $this->assertTrue($project->is_featured);
        $this->assertSame(2025, $project->year);

        // A sub-service of another category never stays attached.
        $project->services()->attach($other);
        $project->syncServicesToCategory();
        $this->assertSame([$logo->id], $project->services()->pluck('services.id')->all());
    }

    public function test_video_links_are_validated_and_their_provider_is_detected(): void
    {
        $this->actingAs($this->superAdmin());
        $project = $this->project();

        Livewire::test(EditProject::class, ['record' => $project->getKey()])
            ->set('data.videoLinks', ['bad' => ['url' => 'https://example.com/clip', 'title' => ['en' => '', 'ar' => '']]])
            ->call('save')
            ->assertHasFormErrors(['videoLinks.bad.url']);

        Livewire::test(EditProject::class, ['record' => $project->getKey()])
            ->set('data.videoLinks', ['ok' => ['url' => 'https://youtu.be/dQw4w9WgXcQ', 'title' => ['en' => 'Teaser', 'ar' => '']]])
            ->call('save')
            ->assertHasNoFormErrors();

        $video = $project->videos()->sole();
        $this->assertSame(VideoProvider::YouTube, $video->provider);
        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ', $video->url);
        $this->assertSame('Teaser', $video->getTranslation('title', 'en'));
    }

    public function test_photos_tab_edits_alt_text_and_caption(): void
    {
        $this->actingAs($this->superAdmin());
        $project = $this->project();
        $photo = $project->addMedia(UploadedFile::fake()->image('p.jpg', 300, 200))->toMediaCollection(Project::GALLERY);

        Livewire::test(GalleryRelationManager::class, ['ownerRecord' => $project, 'pageClass' => EditProject::class])
            ->assertCanSeeTableRecords([$photo])
            ->callTableAction('edit', $photo, data: [
                'alt' => ['en' => 'Box on a table', 'ar' => 'علبة على طاولة'],
                'caption' => ['en' => 'Final', 'ar' => ''],
            ])
            ->assertHasNoTableActionErrors();

        $photo->refresh();
        $this->assertSame(['en' => 'Box on a table', 'ar' => 'علبة على طاولة'], $photo->getCustomProperty('alt'));
        $this->assertSame('Final', $photo->getCustomProperty('caption')['en']);
    }

    public function test_roles_matrix_and_permissions(): void
    {
        $this->assertArrayHasKey('portfolio', PermissionMatrix::areas());
        $this->assertSame('portfolio', ActivityDescriber::subjects()[Project::class]['area']);

        $project = $this->project();

        $editor = $this->userWithRole('content_editor');
        $this->assertTrue($editor->can('viewAny', Project::class));
        $this->assertTrue($editor->can('create', Project::class));
        $this->assertTrue($editor->can('update', $project));
        $this->assertFalse($editor->can('delete', $project), 'editors never delete');

        $admin = $this->userWithRole('admin');
        $this->assertTrue($admin->can('delete', $project));

        $this->actingAs($this->userWithRole('sales'))->get(ProjectResource::getUrl('index'))->assertForbidden();
        $this->actingAs($editor);
        Livewire::test(ListProjects::class)->assertTableActionHidden('delete', $project);
    }

    public function test_activity_log_names_projects(): void
    {
        $this->actingAs($this->superAdmin());
        $this->project('logged');

        $activity = Activity::query()->where('subject_type', Project::class)->latest('id')->firstOrFail();
        $this->assertStringContainsString('added a project: Demo project', ActivityDescriber::sentence($activity));
    }

    public function test_sample_seeder_is_idempotent_and_flagged_by_readiness(): void
    {
        $this->category()->addMedia(UploadedFile::fake()->image('cover.jpg', 800, 400))->toMediaCollection('cover');
        $this->category('digital-marketing')->addMedia(UploadedFile::fake()->image('c2.jpg', 800, 400))->toMediaCollection('cover');

        $this->seed(SampleProjectSeeder::class);
        $this->seed(SampleProjectSeeder::class);

        $samples = Project::query()->get();
        $this->assertCount(3, $samples);
        $this->assertTrue($samples->every(fn (Project $p): bool => $p->isSample() && $p->is_featured && $p->hasMedia('cover')));
        $this->assertGreaterThan(0, $samples->first()->getMedia(Project::GALLERY)->count());

        WebsiteReadiness::forget();
        $check = collect(WebsiteReadiness::checks())->firstWhere('key', 'projects');
        $this->assertFalse($check['ok']);
        $this->assertContains('Sample — replace: Lavender rebrand', $check['detail']);
    }
}
