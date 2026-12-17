<?php

namespace App\Filament\Pages;

use App\Services\WazuhManagerClient;
use App\Support\WazuhAgentInventory;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Livewire\Attributes\Locked;

class SocWazuh extends Page
{
    protected static ?string $title = 'SOC Wazuh';
    protected static ?string $slug = 'soc/wazuh';
    protected static ?string $navigationGroup = 'Infrastruktur';
    protected static ?string $navigationIcon = 'heroicon-o-shield-check';
    protected static string $view = 'filament.pages.soc-wazuh';

    #[Locked]
    public ?array $snapshot = null;

    public static function canAccess(): bool
    {
        return WazuhManagerClient::allowed(auth()->user());
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canAccess();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refresh')->label('Periksa koneksi & agent')
                ->icon('heroicon-o-arrow-path')->action(fn () => $this->refreshInventory()),
            Action::make('previous')->label('Sebelumnya')
                ->visible(fn () => ($this->snapshot['offset'] ?? 0) > 0 && ($this->snapshot['status'] ?? null) === 'connected')
                ->action(fn () => $this->previousPage()),
            Action::make('next')->label('Berikutnya')
                ->visible(fn () => $this->hasNextPage())
                ->action(fn () => $this->nextPage()),
        ];
    }

    public function refreshInventory(): void
    {
        $this->loadInventory(0);
    }

    public function previousPage(): void
    {
        abort_unless(static::canAccess(), 403);
        if (($this->snapshot['status'] ?? null) === 'connected' && $this->snapshot['offset'] > 0) {
            $this->loadInventory(max(0, $this->snapshot['offset'] - WazuhManagerClient::PAGE_SIZE));
        }
    }

    public function nextPage(): void
    {
        abort_unless(static::canAccess(), 403);
        if ($this->hasNextPage()) {
            $this->loadInventory($this->snapshot['offset'] + WazuhManagerClient::PAGE_SIZE);
        }
    }

    private function hasNextPage(): bool
    {
        return ($this->snapshot['status'] ?? null) === 'connected'
            && $this->snapshot['offset'] + WazuhManagerClient::PAGE_SIZE < $this->snapshot['total'];
    }

    private function loadInventory(int $offset): void
    {
        abort_unless(static::canAccess(), 403);
        $this->snapshot = app(WazuhManagerClient::class)->inventory(auth()->user(), $offset);
        if ($this->snapshot['status'] === 'connected') {
            $this->snapshot['agents'] = WazuhAgentInventory::reconcile($this->snapshot['agents'], auth()->user());
        }
    }
}
