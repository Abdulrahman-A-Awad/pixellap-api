<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\VideoProvider;
use App\Filament\Resources\ProjectResource\Pages;
use App\Filament\Resources\ProjectResource\RelationManagers;
use App\Filament\Support\Fields;
use App\Filament\Support\NavGroup;
use App\Filament\Support\TableKit;
use App\Models\Client;
use App\Models\Project;
use App\Models\ProjectVideo;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\User;
use App\Support\ArabicSearch;
use App\Support\MimeTypes;
use App\Support\VideoUrl;
use Closure;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Group;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Portfolio ("Our work"): one project = cover, gallery, videos, category, optional sub-services
 * and client. English | Arabic side by side (no language switcher). Photo alt texts and captions
 * are edited in the "Photos" tab under the form (RelationManagers\GalleryRelationManager).
 */
class ProjectResource extends Resource
{
    protected static ?string $model = Project::class;

    protected static ?string $navigationIcon = 'heroicon-o-photo';

    /** Content group: Home Page (1), Services (2), Portfolio (3), Pages (4). */
    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'title';

    public static function getGloballySearchableAttributes(): array
    {
        return ['title', 'summary', 'slug'];
    }

    protected static function applyGlobalSearchAttributeConstraints(Builder $query, string $search): void
    {
        ArabicSearch::apply($query, $search, translatable: ['title', 'summary'], plain: ['slug']);
    }

    public static function getGlobalSearchResultTitle(Model $record): string
    {
        return (string) $record->title;
    }

    public static function getGlobalSearchResultDetails(Model $record): array
    {
        return [__('Page address') => "\u{2066}/work/{$record->slug}\u{2069}"];
    }

    public static function getNavigationGroup(): ?string
    {
        return __(NavGroup::CONTENT);
    }

    public static function getNavigationLabel(): string
    {
        return __('Portfolio');
    }

    public static function getModelLabel(): string
    {
        return __('Project');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Projects');
    }

    /** Slugs are URLs: once created, only a super admin may change them. */
    private static function slugLocked(string $operation): bool
    {
        $user = auth()->user();

        return $operation !== 'create' && ! ($user instanceof User && $user->isSuperAdmin());
    }

    public static function form(Form $form): Form
    {
        return $form
            ->columns(3)
            ->schema([
                Group::make()->columnSpan(['default' => 3, 'lg' => 2])->schema([
                    self::contentSection(),
                    self::photosSection(),
                    self::videoLinksSection(),
                    self::shortVideosSection(),
                    Section::make(__('Google & sharing'))
                        ->collapsible()
                        ->collapsed()
                        ->schema([
                            Fields::bilingual('seo_title', 'Page title for Google', help: __('Up to 60–70 characters. Leave empty to use the title.'), maxLength: 70),
                            Fields::bilingual('seo_description', 'Page description for Google', 'textarea', __('Up to 160 characters. Leave empty to use the short summary.'), rows: 2,
                                tap: fn (Field $field) => $field->maxLength(170)),
                        ]),
                ]),
                Group::make()->columnSpan(['default' => 3, 'lg' => 1])->schema([
                    self::detailsSection(),
                    Section::make()->schema([
                        Toggle::make('is_featured')
                            ->label('Featured on the home page')
                            ->helperText(__('Shown in “Selected work” on the home page (the first 6 featured projects).')),
                        Fields::visible(),
                    ]),
                ]),
            ]);
    }

    private static function contentSection(): Section
    {
        return Section::make(__('Content'))
            ->description(__('English and Arabic side by side. Empty Arabic shows a warning; the website then uses the English text.'))
            ->schema([
                Fields::bilingual('title', 'Project name', help: __('Shown on the project card and as the page title.'), required: true, maxLength: 160,
                    tap: fn (Field $field, string $locale) => $locale === 'en' ? $field
                        ->live(onBlur: true)
                        ->afterStateUpdated(function (Set $set, Get $get, ?string $state, string $operation): void {
                            if ($operation === 'create' && blank($get('slug'))) {
                                $set('slug', Str::slug((string) $state));
                            }
                        }) : null),
                TextInput::make('slug')
                    ->label('Page address')
                    ->required()
                    ->maxLength(100)
                    ->regex(ServiceCategoryResource::SLUG_REGEX)
                    ->unique(ignoreRecord: true)
                    ->prefix('/work/')
                    ->disabled(fn (string $operation): bool => self::slugLocked($operation))
                    ->dehydrated(fn (string $operation): bool => ! self::slugLocked($operation))
                    ->helperText(fn (string $operation): string => self::slugLocked($operation)
                        ? __('Locked after creation because it is part of the page URL.')
                        : __('Lowercase English letters, numbers and dashes. Generated from the English title.')),
                Fields::bilingual('summary', 'Short summary', 'textarea', __('One or two sentences on the card and under the page title.'), rows: 2,
                    tap: fn (Field $field) => $field->maxLength(300)),
                Fields::bilingual('description', 'The story', 'rich', __('The brief, the idea and the result. Shown on the project page.')),
            ]);
    }

    private static function photosSection(): Section
    {
        return Section::make(__('Photos'))
            ->description(__('Drag to reorder. Alt text and captions: the “Photos” tab under this form, after saving.'))
            ->schema([
                Fields::image('cover')->label('Cover photo')->required()
                    ->helperText(__('Landscape, at least 2000 px wide. The card, the page header and link previews.')),
                SpatieMediaLibraryFileUpload::make(Project::GALLERY)
                    ->collection(Project::GALLERY)
                    ->label('Gallery')
                    ->multiple()
                    ->reorderable()
                    ->appendFiles()
                    ->panelLayout('grid')
                    ->image()
                    ->acceptedFileTypes(MimeTypes::IMAGES)
                    ->maxSize(Fields::IMAGE_MAX_KB)
                    ->maxFiles(60)
                    ->downloadable()
                    ->helperText(__('JPG, PNG or WebP, up to 10 MB each. The original is kept; the website gets sizes up to 2560 px.')),
            ]);
    }

    private static function videoLinksSection(): Section
    {
        return Section::make(__('Video links'))
            ->description(__('Paste a YouTube or Vimeo link. The thumbnail is fetched automatically when you save.'))
            ->collapsible()
            ->schema([
                Repeater::make('videoLinks')
                    ->hiddenLabel()
                    ->relationship('videoLinks')
                    ->orderColumn('sort')
                    ->reorderable()
                    ->collapsible()
                    ->defaultItems(0)
                    ->addActionLabel(__('Add a video link'))
                    ->itemLabel(function (array $state): ?string {
                        $video = VideoUrl::parse(is_string($state['url'] ?? null) ? $state['url'] : null);

                        return $video === null ? null : $video['provider']->getLabel();
                    })
                    ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => [
                        ...$data,
                        'provider' => (VideoUrl::parse($data['url'] ?? null)['provider'] ?? VideoProvider::YouTube)->value,
                    ])
                    ->schema([
                        TextInput::make('url')
                            ->label('Link')
                            ->required()
                            ->url()
                            ->maxLength(500)
                            ->placeholder('https://www.youtube.com/watch?v=…')
                            ->extraInputAttributes(['dir' => 'ltr'])
                            ->live(onBlur: true)
                            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (VideoUrl::parse(is_string($value) ? $value : null) === null) {
                                    $fail(__('Use a YouTube or Vimeo video link.'));
                                }
                            })
                            ->hint(fn (?string $state): ?string => ($v = VideoUrl::parse($state)) ? $v['provider']->getLabel() : null)
                            ->hintIcon(fn (?string $state): ?string => VideoUrl::parse($state) ? 'heroicon-m-check-circle' : null)
                            ->hintColor('success'),
                        Fields::bilingual('title', 'Video title (optional)', maxLength: 160),
                        Placeholder::make('thumbnail_preview')
                            ->label('Thumbnail')
                            ->content(fn (?ProjectVideo $record): HtmlString => self::thumbnailPreview($record, 'thumbnail')),
                    ]),
            ]);
    }

    private static function shortVideosSection(): Section
    {
        return Section::make(__('Short videos'))
            ->description(__('Silent clips that play inline on the project page (MP4 or WebM, up to 40 MB each), each with a poster image.'))
            ->collapsible()
            ->schema([
                Repeater::make('shortVideos')
                    ->hiddenLabel()
                    ->relationship('shortVideos')
                    ->orderColumn('sort')
                    ->reorderable()
                    ->collapsible()
                    ->defaultItems(0)
                    ->addActionLabel(__('Add a short video'))
                    ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => [...$data, 'provider' => VideoProvider::File->value])
                    ->columns(2)
                    ->schema([
                        SpatieMediaLibraryFileUpload::make('file')
                            ->collection('file')
                            ->label('Video file')
                            ->required()
                            ->acceptedFileTypes(MimeTypes::VIDEOS)
                            ->maxSize(Fields::VIDEO_MAX_KB)
                            // No download on page load: the admin never fetches the clip to preview it.
                            ->previewable(false)
                            ->openable(),
                        Fields::image('poster')->label('Poster image')
                            ->helperText(__('A still frame, shown before the clip plays.')),
                        Group::make([Fields::bilingual('title', 'Video title (optional)', maxLength: 160)])->columnSpanFull(),
                    ]),
            ]);
    }

    private static function detailsSection(): Section
    {
        return Section::make(__('Details'))->schema([
            Select::make('service_category_id')
                ->label('Service')
                ->required()
                ->relationship('serviceCategory', 'slug', fn (Builder $query) => $query->orderBy('sort'))
                ->getOptionLabelFromRecordUsing(fn (ServiceCategory $record): string => (string) $record->title)
                ->native(false)
                ->live()
                // Sub-services belong to one category: changing it clears them.
                ->afterStateUpdated(fn (Set $set) => $set('services', []))
                ->helperText(__('Decides the filter on “Our work” and the service page the project shows on.')),
            Select::make('services')
                ->label('Sub-services (optional)')
                ->multiple()
                ->relationship('services', 'id', fn (Builder $query, Get $get) => $query
                    ->where('service_category_id', $get('service_category_id') ?: 0)
                    ->orderBy('sort'))
                ->getOptionLabelFromRecordUsing(fn (Service $record): string => (string) $record->title)
                ->preload()
                ->disabled(fn (Get $get): bool => blank($get('service_category_id')))
                ->helperText(__('What we delivered. Choose the service first.')),
            Select::make('client_id')
                ->label('Client (optional)')
                ->relationship('client', 'name', fn (Builder $query) => $query->orderBy('sort'))
                ->getOptionLabelFromRecordUsing(fn (Client $record): string => $record->name)
                ->searchable()
                ->preload()
                ->helperText(__('Clients are added under Home Page → Clients.')),
            TextInput::make('year')
                ->label('Year (optional)')
                ->integer()
                ->minValue(1990)
                ->maxValue((int) date('Y') + 1),
        ]);
    }

    private static function thumbnailPreview(?ProjectVideo $record, string $collection): HtmlString
    {
        $media = $record?->getFirstMedia($collection);
        if ($media === null) {
            return new HtmlString('<span class="px-muted">'.e(__('Fetched automatically when you save.')).'</span>');
        }
        $src = $media->hasGeneratedConversion('thumb') ? $media->getUrl('thumb') : $media->getUrl();

        return new HtmlString('<img src="'.e($src).'" alt="" class="px-video-thumb" loading="lazy">');
    }

    public static function table(Table $table): Table
    {
        [$titleEn, $titleAr] = TableKit::bilingualColumns('title', 'Project');

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['media', 'serviceCategory', 'client'])->withCount('videos'))
            ->reorderable('sort')
            ->defaultSort('sort')
            ->columns([
                Tables\Columns\SpatieMediaLibraryImageColumn::make('cover')
                    ->label('Cover')
                    ->collection('cover')
                    ->conversion('thumb')
                    ->width(72)
                    ->height(48)
                    ->extraImgAttributes(['class' => 'px-cover-thumb']),
                // Left-to-right isolate: the URL path stays readable in the Arabic admin.
                $titleEn->description(fn (Project $record): string => "\u{2066}/work/{$record->slug}\u{2069}"),
                $titleAr,
                Tables\Columns\TextColumn::make('serviceCategory.title')
                    ->label('Service')
                    ->state(fn (Project $record): string => (string) $record->serviceCategory?->title)
                    ->badge()
                    ->color('gray'),
                Tables\Columns\TextColumn::make('client.name')->label('Client')->placeholder('—'),
                Tables\Columns\TextColumn::make('photos_count')
                    ->label('Photos')
                    ->state(fn (Project $record): int => $record->media->where('collection_name', Project::GALLERY)->count())
                    ->icon('heroicon-m-photo')
                    ->alignCenter(),
                Tables\Columns\TextColumn::make('videos_count')
                    ->label('Videos')
                    ->icon('heroicon-m-play-circle')
                    ->alignCenter(),
                Tables\Columns\ToggleColumn::make('is_featured')
                    ->label('Featured')
                    ->disabled(fn (Model $record): bool => ! (auth()->user()?->can('update', $record) ?? false)),
                TableKit::visibleToggle(),
                Tables\Columns\TextColumn::make('sort')->label('Order')->numeric()->alignCenter()
                    ->toggleable(isToggledHiddenByDefault: false),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('service_category_id')
                    ->label('Service')
                    ->options(fn (): array => ServiceCategory::query()->orderBy('sort')->get()
                        ->mapWithKeys(fn (ServiceCategory $c): array => [$c->id => (string) $c->title])->all()),
                Tables\Filters\TernaryFilter::make('is_featured')->label('Featured'),
                TableKit::visibleFilter(),
            ])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\DeleteBulkAction::make(),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\GalleryRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProjects::route('/'),
            'create' => Pages\CreateProject::route('/create'),
            'edit' => Pages\EditProject::route('/{record}/edit'),
        ];
    }
}
