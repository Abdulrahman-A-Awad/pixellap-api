<?php

declare(strict_types=1);

use App\Enums\HomeSectionKey;
use App\Enums\PageKey;
use App\Models\HomeSection;
use App\Models\Page;
use App\Models\UiString;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Arr;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Portfolio on existing installations (fresh installs get the same from the seeders):
 * - the interface strings (nav.work + the `work` group) — only keys that do not exist yet;
 * - the home section `work` ("Selected work"), placed right after "Our services";
 * - the page `work` (/work hero + SEO);
 * - the Shield permissions for projects: admin gets all of them, content_editor everything but delete
 *   (same rules as ShieldPermissionSeeder). Roles that do not exist yet are skipped.
 *
 * Never overwrites rows editors may have changed. Model events are muted (no revalidation from a migration).
 */
return new class extends Migration
{
    public function up(): void
    {
        HomeSection::withoutEvents(function (): void {
            $this->uiStrings();
            $this->homeSection();
            $this->page();
        });
        $this->permissions();
    }

    private function uiStrings(): void
    {
        /** @var array<string, array<string, array{0: string, 1: string}>> $groups */
        $groups = require database_path('seeders/data/ui_strings.php');

        $keys = ['nav.work', ...array_map(fn (string $k): string => "work.{$k}", array_keys($groups['work'] ?? []))];
        foreach ($keys as $fullKey) {
            [$group, $key] = explode('.', $fullKey, 2);
            if (! isset($groups[$group][$key])) {
                continue;
            }
            [$en, $ar] = $groups[$group][$key];
            UiString::query()->firstOrCreate(['key' => $fullKey], ['group' => $group, 'value' => ['en' => $en, 'ar' => $ar]]);
        }
    }

    private function homeSection(): void
    {
        if (HomeSection::query()->where('key', HomeSectionKey::Work->value)->exists()) {
            return;
        }

        /** @var array<string, mixed> $data */
        $data = (require database_path('seeders/data/home.php'))['sections']['work'];
        $after = (int) (HomeSection::query()->where('key', HomeSectionKey::Services->value)->value('sort') ?? 0);
        HomeSection::query()->where('sort', '>', $after)->increment('sort');

        HomeSection::query()->create([...$data, 'key' => HomeSectionKey::Work->value, 'sort' => $after + 1]);
    }

    private function page(): void
    {
        /** @var array<string, mixed> $data */
        $data = (require database_path('seeders/data/pages.php'))[PageKey::Work->value];
        Page::query()->firstOrCreate(['key' => PageKey::Work->value], Arr::except($data, ['blocks']));
    }

    private function permissions(): void
    {
        $prefixes = (array) config('filament-shield.permission_prefixes.resource', []);
        if ($prefixes === []) {
            return;
        }

        $names = array_map(fn (string $prefix): string => "{$prefix}_project", $prefixes);
        foreach ($names as $name) {
            Permission::findOrCreate($name, 'web');
        }

        $admin = Role::query()->where(['name' => 'admin', 'guard_name' => 'web'])->first();
        $admin?->givePermissionTo($names);

        $editor = Role::query()->where(['name' => 'content_editor', 'guard_name' => 'web'])->first();
        $editor?->givePermissionTo(array_map(
            fn (string $prefix): string => "{$prefix}_project",
            array_values(array_intersect(['view_any', 'view', 'create', 'update', 'reorder'], $prefixes)),
        ));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Content rows and permissions are left in place (they may have been edited / assigned since).
    }
};
