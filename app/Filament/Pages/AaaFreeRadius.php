<?php

namespace App\Filament\Pages;

class AaaFreeRadius extends AaaInventoryPage
{
    protected static ?string $title = 'FreeRADIUS';
    protected static ?string $slug = 'aaa/freeradius';
    protected static ?string $navigationIcon = 'heroicon-o-shield-check';
    protected static ?int $navigationSort = 4;
    protected static string $mode = 'freeradius';
    protected static array $categories = ['radius_user', 'radius_group', 'radius_membership'];
}
