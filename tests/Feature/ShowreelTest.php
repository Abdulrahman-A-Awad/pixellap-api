<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\CheckProduction;
use App\Filament\Pages\ManageShowreel;
use App\Jobs\ProcessShowreel;
use App\Models\Setting;
use App\Models\Showreel;
use App\Models\User;
use App\Support\CacheTags;
use App\Support\ShowreelEncoder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/** Showreel: admin page, processing job (fake + real ffmpeg), /site output, tags. */
class ShowreelTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-site-key';

    /** A minimal MP4 (ftyp box): detected as video/mp4. */
    public const MP4 = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom";

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        config(['pixellap.api_site_key' => self::KEY]);
        $this->seed();
    }

    private function site(): array
    {
        return $this->getJson('/api/v1/site?locale=en', ['X-Site-Key' => self::KEY])->assertOk()->json('data.showreel');
    }

    private function attachSource(): int
    {
        return Showreel::current()
            ->addMedia(UploadedFile::fake()->createWithContent('reel.mp4', self::MP4.str_repeat("\x00", 256)))
            ->toMediaCollection('source')->id;
    }

    private function fakeEncoder(?string $failOn = null): FakeShowreelEncoder
    {
        $fake = new FakeShowreelEncoder($failOn);
        $this->app->instance(ShowreelEncoder::class, $fake);

        return $fake;
    }

    public function test_the_section_starts_disabled_and_empty(): void
    {
        $showreel = $this->site();

        $this->assertFalse($showreel['enabled']);
        $this->assertNull($showreel['poster']);
        $this->assertSame(['mp4' => null, 'webm' => null], $showreel['teaser']);
        $this->assertSame(['1080p' => null, '720p' => null], $showreel['full']);
        $this->assertNull($showreel['youtube_url']);
        $this->assertSame(Showreel::STATUS_EMPTY, Showreel::current()->status);
    }

    public function test_the_job_makes_every_file_and_the_site_shows_them_once_enabled(): void
    {
        $fake = $this->fakeEncoder();
        Showreel::current()->update(['teaser_start' => 3.5, 'title' => ['en' => 'Our reel', 'ar' => 'عرضنا']]);
        $source = $this->attachSource();

        ProcessShowreel::dispatchSync($source);

        $showreel = Showreel::current();
        $this->assertSame(Showreel::STATUS_READY, $showreel->status);
        $this->assertSame($source, $showreel->source_media_id);
        $this->assertSame(12.5, $showreel->duration);
        $this->assertTrue($showreel->isPlayable());
        foreach (Showreel::OUTPUTS as $collection) {
            $this->assertNotNull($showreel->getFirstMedia($collection), $collection);
        }
        // The teaser and poster start where the editor said; full versions at 1080 and 720 with audio.
        $this->assertSame(['probe', 'poster@3.5', 'teaser-mp4@3.5', 'teaser-webm@3.5', 'full-720:audio', 'full-1080:audio'], $fake->calls);
        $this->assertDirectoryDoesNotExist(storage_path('app/showreel-tmp/'.basename((string) $fake->lastDir)));

        // Processed but switched off: nothing public yet.
        $this->assertFalse($this->site()['enabled']);

        Setting::where('key', 'showreel_url')->firstOrFail()->update(['value' => 'https://youtu.be/dQw4w9WgXcQ']);
        $showreel->update(['is_enabled' => true]);
        $this->app->terminate();

        $data = $this->site();
        $this->assertTrue($data['enabled']);
        $this->assertSame('Our reel', $data['title']);
        $this->assertSame(12.5, $data['duration']);
        $this->assertStringEndsWith('showreel-teaser.mp4', $data['teaser']['mp4']);
        $this->assertStringEndsWith('showreel-teaser.webm', $data['teaser']['webm']);
        $this->assertStringEndsWith('showreel-1080.mp4', $data['full']['1080p']);
        $this->assertStringEndsWith('showreel-720.mp4', $data['full']['720p']);
        $this->assertStringEndsWith('showreel-poster.webp', $data['poster']);
        $this->assertSame('https://youtu.be/dQw4w9WgXcQ', $data['youtube_url']);
    }

    public function test_a_failed_run_is_stored_and_attaches_nothing(): void
    {
        $this->fakeEncoder(failOn: 'full-1080');
        $source = $this->attachSource();
        Showreel::current()->update(['is_enabled' => true]);

        try {
            ProcessShowreel::dispatchSync($source);
        } catch (RuntimeException) {
            // dispatchSync rethrows after calling failed()
        }

        $showreel = Showreel::current();
        $this->assertSame(Showreel::STATUS_FAILED, $showreel->status);
        $this->assertStringContainsString('encoder exploded at full-1080', (string) $showreel->error);
        $this->assertNull($showreel->getFirstMedia('teaser_mp4'), 'no half set online');
        $this->assertFalse($this->site()['enabled']);
    }

    public function test_a_replaced_master_supersedes_the_old_job(): void
    {
        $fake = $this->fakeEncoder();
        $old = $this->attachSource();
        $new = $this->attachSource(); // singleFile: the old master is gone

        ProcessShowreel::dispatchSync($old);

        $this->assertSame([], $fake->calls, 'the stale job stops before encoding');
        $this->assertNotSame($old, $new);
        $this->assertFalse(Showreel::current()->isPlayable());
    }

    public function test_admin_page_queues_processing_and_respects_permissions(): void
    {
        Bus::fake([ProcessShowreel::class]);
        $admin = User::where('email', CheckProduction::DEFAULT_ADMIN_EMAIL)->firstOrFail();
        $this->actingAs($admin);

        $this->get(ManageShowreel::getUrl())->assertOk()
            ->assertSee('Showreel video')->assertSee('Show showreel section on the home page')
            ->assertSee('Title — English')->assertSee('Title — العربية');

        $source = $this->attachSource();

        // A new teaser start (with a master) queues a run; the switch alone does not.
        Livewire::test(ManageShowreel::class)
            ->fillForm(['teaser_start' => 8, 'is_enabled' => true, 'subtitle.ar' => 'نبذة'])
            ->call('save')
            ->assertHasNoFormErrors();
        Bus::assertDispatched(ProcessShowreel::class, fn (ProcessShowreel $job): bool => $job->sourceMediaId === $source);
        $showreel = Showreel::current();
        $this->assertSame(Showreel::STATUS_QUEUED, $showreel->status);
        $this->assertTrue($showreel->is_enabled);
        $this->assertSame(8.0, $showreel->teaser_start);
        $this->assertSame('نبذة', $showreel->getTranslation('subtitle', 'ar'));

        Livewire::test(ManageShowreel::class)->fillForm(['is_enabled' => false])->call('save');
        Bus::assertDispatchedTimes(ProcessShowreel::class, 1);

        Livewire::test(ManageShowreel::class)->call('reprocess');
        Bus::assertDispatchedTimes(ProcessShowreel::class, 2);

        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        // Same rule as Site settings: no access → sent back to the dashboard, no menu item.
        $this->actingAs($editor)->get(ManageShowreel::getUrl())->assertRedirect();
        $this->get('/admin')->assertDontSee(ManageShowreel::getUrl());
    }

    public function test_tags_and_queue_settings(): void
    {
        $this->assertEqualsCanonicalizing(['site', 'home'], CacheTags::for(Showreel::current()));
        $this->assertGreaterThan((new ProcessShowreel(1))->timeout, (int) config('queue.connections.database.retry_after'));
        $this->assertGreaterThanOrEqual(ManageShowreel::MAX_KB, (int) str_replace('max:', '', collect(config('livewire.temporary_file_upload.rules'))->first(fn ($r) => str_starts_with((string) $r, 'max:'))));
    }

    /** Real ffmpeg (skipped where it is not installed; the server runs `php artisan pixellap:showreel-check`). */
    public function test_real_ffmpeg_pipeline_on_a_tiny_sample(): void
    {
        $encoder = new ShowreelEncoder;
        if (! $encoder->available()) {
            $this->markTestSkipped('ffmpeg is not installed here.');
        }

        $dir = storage_path('framework/testing/showreel-sample');
        @mkdir($dir, 0777, true);
        $sample = "{$dir}/sample.mp4";
        Process::run([(string) config('pixellap.ffmpeg'), '-y', '-loglevel', 'error', '-f', 'lavfi', '-i', 'testsrc2=size=1280x720:rate=25:duration=3',
            '-f', 'lavfi', '-i', 'sine=frequency=440:duration=3', '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-shortest', $sample])->throw();

        $source = Showreel::current()->addMedia($sample)->toMediaCollection('source')->id;
        ProcessShowreel::dispatchSync($source);

        $showreel = Showreel::current();
        $this->assertSame(Showreel::STATUS_READY, $showreel->status, (string) $showreel->error);
        $this->assertEqualsWithDelta(3.0, $showreel->duration, 0.3);
        $this->assertLessThanOrEqual(Showreel::TEASER_MAX_BYTES, $showreel->getFirstMedia('teaser_mp4')->size);
        $this->assertTrue($encoder->probe($showreel->getFirstMedia('full_720')->getPath())['audio']);
        $this->assertFalse($encoder->probe($showreel->getFirstMedia('teaser_mp4')->getPath())['audio'], 'teaser is muted');
    }
}

/** Writes tiny valid-looking files instead of running ffmpeg; records what the job asked for. */
class FakeShowreelEncoder extends ShowreelEncoder
{
    /** @var list<string> */
    public array $calls = [];

    public ?string $lastDir = null;

    public function __construct(private readonly ?string $failOn = null) {}

    public function probe(string $source): array
    {
        $this->calls[] = 'probe';

        return ['duration' => 12.5, 'width' => 1920, 'height' => 1080, 'audio' => true];
    }

    public function teaser(string $source, float $start, string $output, string $format): void
    {
        $this->write("teaser-{$format}@{$start}", $output, $format === 'webm'
            ? "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04\x42\xF3\x81\x08\x42\x82\x84webm".str_repeat("\x00", 64)
            : ShowreelTest::MP4.str_repeat("\x00", 64));
    }

    public function full(string $source, string $output, int $height, bool $audio): void
    {
        $this->write("full-{$height}".($audio ? ':audio' : ''), $output, ShowreelTest::MP4.str_repeat("\x00", 64));
    }

    public function poster(string $source, float $start, string $output): void
    {
        $image = imagecreatetruecolor(16, 9);
        ob_start();
        imagewebp($image);
        $this->write("poster@{$start}", $output, (string) ob_get_clean());
    }

    public function available(): bool
    {
        return true;
    }

    private function write(string $call, string $output, string $bytes): void
    {
        $this->calls[] = $call;
        $this->lastDir = dirname($output);
        if ($this->failOn !== null && str_starts_with($call, $this->failOn)) {
            throw new RuntimeException("encoder exploded at {$this->failOn}");
        }
        file_put_contents($output, $bytes);
    }
}
