<?php

namespace App\Filament\Pages;

class AaaMikrotikLocal extends AaaInventoryPage
{
    protected static ?string $title = 'MikroTik Local';
    protected static ?string $slug = 'aaa/mikrotik-local';
    protected static ?string $navigationIcon = 'heroicon-o-wifi';
    protected static ?int $navigationSort = 2;
    protected static string $mode = 'mikrotik_local';
    protected static array $categories = ['hotspot_user', 'hotspot_profile', 'ppp_secret', 'ppp_profile', 'system_user', 'system_group'];
}
