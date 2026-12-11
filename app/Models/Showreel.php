<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\IsContent;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * The home page showreel — a single row (`Showreel::current()`).
 *
 * Media: `source` = the uploaded master (MP4 / MOV, up to 500 MB). App\Jobs\ProcessShowreel (ffmpeg)
 * writes the website files into their own collections: `teaser_mp4` / `teaser_webm` (muted 15 s loop,
 * 1280 px, ≤ 4 MB), `full_1080` / `full_720` (H.264 + AAC, faststart) and `poster` (WebP, the teaser's
 * first frame). They are generated files, not spatie conversions (those are image-only).
 *
 * The website shows the section only when `is_enabled` AND the files are ready (`isPlayable()`).
 */
class Showreel extends Model implements HasMedia
{
    use InteractsWithMedia;
    use IsContent;

    public const STATUS_EMPTY = 'empty';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    /** Generated collections (all single file). */
    public const OUTPUTS = ['teaser_mp4', 'teaser_webm', 'full_1080', 'full_720', 'poster'];

    public const SOURCE_MIMES = ['video/mp4', 'video/quicktime'];

    /** Teaser length in seconds. */
    public const TEASER_SECONDS = 15;

    /** Teaser size budget (bytes). */
    public const TEASER_MAX_BYTES = 4 * 1024 * 1024;

    protected $fillable = [
        'title', 'subtitle', 'is_enabled', 'teaser_start', 'status', 'error', 'source_media_id',
        'duration', 'width', 'height', 'processed_at',
    ];

    /** @var list<string> */
    public array $translatable = ['title', 'subtitle'];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'teaser_start' => 'float',
            'duration' => 'float',
            'width' => 'integer',
            'height' => 'integer',
            'processed_at' => 'datetime',
        ];
    }

    public static function current(): self
    {
        return static::query()->firstOrCreate(['id' => 1]);
    }

    /** Ready to show: processed from the CURRENT source, with every website file present. */
    public function isPlayable(): bool
    {
        $source = $this->getFirstMedia('source');

        return $this->status === self::STATUS_READY
            && $source !== null
            && (int) $this->source_media_id === (int) $source->id
            && collect(self::OUTPUTS)->every(fn (string $c): bool => $this->getFirstMedia($c) !== null);
    }

    public function isBusy(): bool
    {
        return in_array($this->status, [self::STATUS_QUEUED, self::STATUS_PROCESSING], true);
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('source')->singleFile()->acceptsMimeTypes(self::SOURCE_MIMES);
        $this->addMediaCollection('teaser_mp4')->singleFile();
        $this->addMediaCollection('teaser_webm')->singleFile();
        $this->addMediaCollection('full_1080')->singleFile();
        $this->addMediaCollection('full_720')->singleFile();
        $this->addMediaCollection('poster')->singleFile();
    }
}
