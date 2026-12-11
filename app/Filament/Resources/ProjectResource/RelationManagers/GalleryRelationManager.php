<?php

declare(strict_types=1);

namespace App\Filament\Resources\ProjectResource\RelationManagers;

use App\Filament\Concerns\RevalidatesOnReorder;
use App\Filament\Support\Fields;
use App\Models\Project;
use Filament\Forms\Form;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * "Photos" tab of a project: the gallery as rows — drag to reorder, alt text + caption per photo
 * (EN | AR, stored in the media custom properties `alt` / `caption`), delete. New photos are uploaded
 * in the form above. Permissions follow the PROJECT (Media has no policy of its own).
 */
class GalleryRelationManager extends RelationManager
{
    use RevalidatesOnReorder;

    protected static string $relationship = 'galleryMedia';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('Photos');
    }

    public static function getModelLabel(): string
    {
        return __('Photo');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Photos');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return auth()->user()?->can('view', $ownerRecord) ?? false;
    }

    protected function can(string $action, ?Model $record = null): bool
    {
        $owner = $this->getOwnerRecord();

        return auth()->user()?->can(in_array($action, ['viewAny', 'view'], true) ? 'view' : 'update', $owner) ?? false;
    }

    public function form(Form $form): Form
    {
        return $form->columns(1)->schema([
            Fields::bilingual('alt', 'Alt text', help: __('Describes the photo for screen readers and Google. Empty = the project name.'), maxLength: 200),
            Fields::bilingual('caption', 'Caption (optional)', help: __('Shown under the photo in the full-screen viewer.'), maxLength: 200),
        ]);
    }

    public function table(Table $table): Table
    {
        $prop = fn (Media $record, string $name, string $locale): string => trim((string) (((array) $record->getCustomProperty($name, []))[$locale] ?? ''));

        return $table
            ->reorderable('order_column')
            ->defaultSort('order_column')
            ->paginated([24, 48, 'all'])
            ->columns([
                Tables\Columns\ImageColumn::make('preview')
                    ->label('Photo')
                    ->state(fn (Media $record): string => $record->hasGeneratedConversion('thumb') ? $record->getUrl('thumb') : $record->getUrl())
                    ->width(96)
                    ->height(64)
                    ->extraImgAttributes(['class' => 'px-cover-thumb']),
                Tables\Columns\TextColumn::make('alt_en')->label(__('Alt text').' (EN)')
                    ->state(fn (Media $record): string => $prop($record, 'alt', 'en'))->placeholder('—')->limit(60)->wrap(),
                Tables\Columns\TextColumn::make('alt_ar')->label(__('Alt text').' (AR)')
                    ->state(fn (Media $record): string => $prop($record, 'alt', 'ar'))->placeholder('—')->limit(60)->wrap()
                    ->extraAttributes(['dir' => 'rtl', 'lang' => 'ar']),
                Tables\Columns\TextColumn::make('caption_en')->label(__('Caption').' (EN)')
                    ->state(fn (Media $record): string => $prop($record, 'caption', 'en'))->placeholder('—')->limit(60)->wrap()
                    ->toggleable(),
            ])
            ->actions([
                Tables\Actions\EditAction::make()
                    ->label(__('Alt text & caption'))
                    ->modalHeading(__('Alt text & caption'))
                    ->fillForm(fn (Media $record): array => [
                        'alt' => (array) $record->getCustomProperty('alt', []),
                        'caption' => (array) $record->getCustomProperty('caption', []),
                    ])
                    ->using(function (Media $record, array $data): Media {
                        $clean = fn (mixed $v): array => array_map(fn ($s): string => trim((string) $s), array_intersect_key((array) $v, ['en' => 1, 'ar' => 1]));
                        $record->setCustomProperty('alt', $clean($data['alt'] ?? []));
                        $record->setCustomProperty('caption', $clean($data['caption'] ?? []));
                        $record->save(); // MediaObserver revalidates the project

                        return $record;
                    }),
                Tables\Actions\DeleteAction::make(),
            ])
            ->emptyStateHeading(__('No photos yet'))
            ->emptyStateDescription(__('Upload photos in the Gallery field above, then save.'));
    }

    public function isReadOnly(): bool
    {
        $owner = $this->getOwnerRecord();

        return ! ($owner instanceof Project && (auth()->user()?->can('update', $owner) ?? false));
    }
}
