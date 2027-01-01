<?php

namespace App\Filament\Pages;

use App\Domain\Pack\PackCatalogService;
use App\Domain\Pack\PackInstallException;
use App\Filament\Support\AdminPage;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Url;
use Throwable;

/**
 * INIT2 pack catalogue: ordered summaries from PackCatalogService (MOLD last)
 * plus a read-only manifest detail view. No package registry rows are mutated.
 */
class PackCatalog extends AdminPage
{
    protected string $view = 'filament.pages.pack-catalog';

    protected static ?string $slug = 'packs';

    public function getTitle(): string|Htmlable
    {
        return __('Industry Pack Catalog');
    }

    public static function getNavigationLabel(): string|Htmlable
    {
        return __('Industry Pack Catalog');
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cube';

    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return __('Platform Management');
    }

    protected static ?int $navigationSort = 2;

    protected static string $requiredPermission = 'admin:pack:read';

    protected static string $permissionResource = 'pack';

    #[Url]
    public string $packId = '';

    #[Url]
    public string $version = '';

    public function showPack(string $packId, string $version = ''): void
    {
        $this->packId = $packId;
        $this->version = $version;
    }

    public function clearPack(): void
    {
        $this->packId = '';
        $this->version = '';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        $catalog = app(PackCatalogService::class);
        $packs = [];
        $detail = null;
        $error = null;

        try {
            $packs = $catalog->list('published');
        } catch (Throwable $exception) {
            $error = $exception->getMessage();
        }

        if ($this->packId !== '' && $error === null) {
            try {
                $detail = $catalog->show($this->packId, $this->version !== '' ? $this->version : null);
            } catch (PackInstallException $exception) {
                $error = $exception->getMessage();
            }
        }

        return [
            'packs' => $packs,
            'detail' => $detail,
            'error' => $error,
        ];
    }
}
