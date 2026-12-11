<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\VideoProvider;
use App\Models\Concerns\HasWebpMedia;
use App\Models\Concerns\IsContent;
use App\Models\Concerns\IsSortable;
use App\Support\MimeTypes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Spatie\EloquentSortable\Sortable;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Portfolio project ("Our work"). One service category, optional client and sub-services.
 *
 * Media: `cover` (single) and `gallery` (many, ordered by media.order_column; per-photo alt text and
 * caption in custom properties `alt` / `caption` = {en, ar}). Conversions on top of thumb/md/lg:
 * `xl` 2560 w (gallery, lightbox), `og` 1200×630 JPG crop (cover, link previews) and `blur` 32 w
 * (cover + gallery, inline placeholder). The original file is always kept.
 *
 * Videos: project_videos rows — YouTube / Vimeo links and uploaded short clips (provider "file").
 */
class Project extends Model implements HasMedia, Sortable
{
    use HasWebpMedia {
        registerMediaConversions as registerWebpConversions;
    }
    use IsContent;
    use IsSortable;

    /** Marker in the title of seeded sample projects (the readiness check flags them). */
    public const SAMPLE_MARKER = 'Sample — replace';

    public const GALLERY = 'gallery';

    protected $fillable = [
        'slug', 'title', 'summary', 'description', 'service_category_id', 'client_id', 'year',
        'is_featured', 'seo_title', 'seo_description', 'sort', 'is_visible',
    ];

    /** @var list<string> */
    public array $translatable = ['title', 'summary', 'description', 'seo_title', 'seo_description'];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'is_featured' => 'boolean',
            'sort' => 'integer',
            'is_visible' => 'boolean',
        ];
    }

    /** @return BelongsTo<ServiceCategory, $this> */
    public function serviceCategory(): BelongsTo
    {
        return $this->belongsTo(ServiceCategory::class);
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsToMany<Service, $this> */
    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class);
    }

    /** @return HasMany<ProjectVideo, $this> every video, in display order */
    public function videos(): HasMany
    {
        return $this->hasMany(ProjectVideo::class)->orderBy('sort')->orderBy('id');
    }

    /** @return HasMany<ProjectVideo, $this> YouTube / Vimeo links (admin repeater) */
    public function videoLinks(): HasMany
    {
        return $this->hasMany(ProjectVideo::class)->whereIn('provider', VideoProvider::linkValues())->orderBy('sort');
    }

    /** @return HasMany<ProjectVideo, $this> uploaded short clips (admin repeater) */
    public function shortVideos(): HasMany
    {
        return $this->hasMany(ProjectVideo::class)->where('provider', VideoProvider::File->value)->orderBy('sort');
    }

    /** @return MorphMany<Media, $this> gallery photos as rows (admin "Photos" relation manager) */
    public function galleryMedia(): MorphMany
    {
        return $this->morphMany(Media::class, 'model')->where('collection_name', self::GALLERY)->orderBy('order_column');
    }

    /**
     * Projects with at least one photo / video ("Photos" / "Videos" filter on the website).
     *
     * @param  Builder<static>  $query
     */
    public function scopeOfType(Builder $query, ?string $type): void
    {
        match ($type) {
            'photo' => $query->whereHas('media', fn (Builder $q) => $q->where('collection_name', self::GALLERY)),
            'video' => $query->whereHas('videos'),
            default => null,
        };
    }

    public function isSample(): bool
    {
        return collect($this->getTranslations('title'))->contains(fn (?string $t): bool => str_contains((string) $t, self::SAMPLE_MARKER));
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('cover')->singleFile()->acceptsMimeTypes(MimeTypes::IMAGES);
        $this->addMediaCollection(self::GALLERY)->acceptsMimeTypes(MimeTypes::IMAGES);
    }

    protected function webpCollections(): array
    {
        return ['cover', self::GALLERY];
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->registerWebpConversions($media);

        $this->addMediaConversion('xl')->format('webp')->width(2560)->nonQueued()->performOnCollections(self::GALLERY);
        $this->addMediaConversion('og')->format('jpg')->fit(Fit::Crop, 1200, 630)->quality(82)->nonQueued()->performOnCollections('cover');
        $this->addMediaConversion('blur')->format('webp')->width(32)->quality(40)->nonQueued()->performOnCollections('cover', self::GALLERY);
    }

    /** Sub-services must belong to the project's category (kept in sync when the category changes). */
    public function syncServicesToCategory(): void
    {
        $foreign = $this->services()->where('services.service_category_id', '!=', $this->service_category_id)->pluck('services.id');
        if ($foreign->isNotEmpty()) {
            $this->services()->detach($foreign->all());
        }
    }
}
