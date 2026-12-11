<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/** Where a project video lives: a YouTube / Vimeo link, or an uploaded short clip. */
enum VideoProvider: string implements HasLabel
{
    case YouTube = 'youtube';
    case Vimeo = 'vimeo';
    case File = 'file';

    public function label(): string
    {
        return match ($this) {
            self::YouTube => 'YouTube',
            self::Vimeo => 'Vimeo',
            self::File => 'Uploaded video',
        };
    }

    public function getLabel(): string
    {
        return __($this->label());
    }

    /** @return list<string> */
    public static function linkValues(): array
    {
        return [self::YouTube->value, self::Vimeo->value];
    }
}
