<?php

namespace App\Filament\Resources\Lessees;

use App\Filament\Resources\Lessees\Pages\ManageLessees;
use App\Models\Lessee;
use BackedEnum;
use Closure;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class LesseeResource extends Resource
{
    protected static ?string $model = Lessee::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static ?string $recordTitleAttribute = 'company_name';

    protected static string|UnitEnum|null $navigationGroup = 'Asset Details';

    protected static ?int $navigationSort = 3;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            ...static::fields(),
            Toggle::make('is_active')
                ->label('Active')
                ->helperText('Switch off a lessee you no longer deploy to. It stays in the history.')
                ->default(true),
        ]);
    }

    /**
     * The fields for a new lessee. The Deploy form reuses them to add a lessee on the spot.
     *
     * @return array<int, Component>
     */
    public static function fields(): array
    {
        return [
            TextInput::make('company_name')
                ->label('Company name')
                ->required()
                ->maxLength(255)
                // Checked against the lessees table, ignoring capitals and extra spaces. In the Deploy form the
                // record is the equipment, not a lessee, so only a lessee being edited is left out.
                ->rule(fn (?Model $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                    if (Lessee::nameIsTaken(is_string($value) ? $value : null, $record instanceof Lessee ? $record->getKey() : null)) {
                        $fail('A lessee with this company name already exists.');
                    }
                }),
            TextInput::make('contact_person')
                ->maxLength(255),
            TextInput::make('contact_number')
                ->tel()
                ->maxLength(50),
            TextInput::make('email')
                ->email()
                ->maxLength(255),
            Textarea::make('address')
                ->rows(2)
                ->columnSpanFull(),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('company_name')->label('Company')->searchable()->sortable(),
                TextColumn::make('contact_person')->searchable()->toggleable(),
                TextColumn::make('contact_number')->toggleable(),
                TextColumn::make('email')->toggleable(),
                IconColumn::make('is_active')->label('Active')->boolean(),
            ])
            ->defaultSort('company_name')
            ->filters([
                TernaryFilter::make('is_active')->label('Active'),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make()
                    ->modalDescription('A lessee that was already used cannot be deleted. Switch it off instead.'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageLessees::route('/'),
        ];
    }
}
