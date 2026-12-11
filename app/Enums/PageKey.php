<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

enum PageKey: string implements HasLabel
{
    case About = 'about';
    case Services = 'services';
    case Contact = 'contact';
    case Work = 'work';

    public function label(): string
    {
        return match ($this) {
            self::About => 'About',
            self::Services => 'Services',
            self::Contact => 'Contact',
            self::Work => 'Our work',
        };
    }

    public function getLabel(): string
    {
        return __($this->label());
    }
}
