<?php

namespace App\Filament\Pages;

class AaaUserManager extends AaaInventoryPage
{
    protected static ?string $title = 'MikroTik User Manager';
    protected static ?string $slug = 'aaa/user-manager';
    protected static ?string $navigationIcon = 'heroicon-o-user-group';
    protected static ?int $navigationSort = 3;
    protected static string $mode = 'user_manager';
    protected static array $categories = ['um_user', 'um_group', 'um_profile', 'um_limitation', 'um_assignment'];
}
