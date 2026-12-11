<?php

declare(strict_types=1);

use App\Models\UiString;
use Illuminate\Database\Migrations\Migration;

/**
 * The showreel player strings (group showreel) on existing installations.
 * Only keys that do not exist yet are created (editors' changes are never touched).
 */
return new class extends Migration
{
    private const GROUP = 'showreel';

    public function up(): void
    {
        /** @var array<string, array<string, array{0: string, 1: string}>> $groups */
        $groups = require database_path('seeders/data/ui_strings.php');

        foreach ($groups[self::GROUP] ?? [] as $key => [$en, $ar]) {
            $group = self::GROUP;
            $fullKey = "{$group}.{$key}";
            UiString::withoutEvents(fn () => UiString::query()->firstOrCreate(
                ['key' => $fullKey],
                ['group' => $group, 'value' => ['en' => $en, 'ar' => $ar]],
            ));
        }
    }

    public function down(): void
    {
        // Content rows: left in place (they may have been edited since).
    }
};
