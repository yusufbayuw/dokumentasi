<?php

namespace App\Filament\Resources;

use App\Filament\Resources\LantaiResource\Pages;
use App\Filament\Resources\LantaiResource\RelationManagers;
use App\Models\Lantai;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class LantaiResource extends Resource
{
    protected static ?string $model = Lantai::class;

    protected static ?string $navigationIcon = 'heroicon-o-map';
    protected static ?string $navigationGroup = 'Lokasi';

    protected static ?string $navigationLabel = 'Lantai';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'lantai';
    public static function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\Select::make('gedung_id')
                    ->required()
                    ->relationship('gedung', 'nama')
                    ->label('Gedung'),
                Forms\Components\TextInput::make('nama')
                    ->required()
                    ->maxLength(255),
                Forms\Components\TextInput::make('keterangan')
                    ->maxLength(255),
                Forms\Components\FileUpload::make('image_path')
                    ->label('Denah Lantai'),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->headerActions(\App\Support\MenuXlsx::actions(
                'lantai', ['id', 'gedung_id', 'gedung.nama', 'nama', 'keterangan', 'ruangan_count', 'created_at', 'updated_at'],
                fn (): bool => static::canViewAny(),
            ))
            ->columns([
                Tables\Columns\TextColumn::make('gedung.nama')
                    ->sortable(),
                Tables\Columns\TextColumn::make('nama')
                    ->searchable(),
                Tables\Columns\TextColumn::make('keterangan')
                    ->searchable(),
                Tables\Columns\TextColumn::make('ruangan_count')
                    ->counts('ruangan')
                    ->label('Ruangan')
                    ->badge()
                    ->sortable(),
                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                Tables\Columns\ImageColumn::make('image_path')
                    ->label('Denah'),
            ])
            ->filters([
                //
            ])
            ->actions([
                static::floorPlanAction(),
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function floorPlanAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('viewFloorPlan')
            ->label('Lihat denah')->icon('heroicon-o-photo')
            ->visible(fn (Lantai $record): bool => filled($record->image_path) && static::canView($record))
            ->modalHeading(fn (Lantai $record): string => 'Denah — '.$record->nama)
            ->modalContent(function (Lantai $record) {
                abort_unless(static::canView($record), 403);
                // Resolve the existing image using the same disk and visibility
                // as the inventory thumbnail, without exposing arbitrary file paths.
                $url = null;
                if (filled($record->image_path)) {
                    try {
                        $url = Tables\Columns\ImageColumn::make('image_path')->getImageUrl($record->image_path);
                    } catch (\Throwable) {
                        // Missing/unavailable storage is handled inside the viewer.
                    }
                }

                return view('filament.pages.modals.floor-plan', ['url' => $url, 'floor' => $record]);
            })
            ->modalSubmitAction(false)->modalCancelActionLabel('Tutup')->modalWidth('7xl');
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\RuangansRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLantais::route('/'),
            'create' => Pages\CreateLantai::route('/create'),
            'edit' => Pages\EditLantai::route('/{record}/edit'),
        ];
    }
}
