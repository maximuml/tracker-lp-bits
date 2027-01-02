<?php

declare(strict_types=1);

namespace App\Filament\Resources\User;

use App\Filament\Resources\User\BonusLogResource\Pages\ManageBonusLogs;
use App\Models\BonusLogs;
use App\Repositories\BonusCalculationRepository;
use App\Support\Cast;
use App\Support\UserDisplay;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

class BonusLogResource extends Resource
{
    protected static ?string $model = BonusLogs::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-rectangle-stack';

    protected static string|\UnitEnum|null $navigationGroup = 'User';

    protected static ?int $navigationSort = 10;

    public static function getNavigationLabel(): string
    {
        return __('admin.sidebar.bonus_log');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                //
            ]);
    }

    public static function table(Table $table): Table
    {
        /** @var array<int|string, string> $categoryOptions */
        $categoryOptions = BonusLogs::listCategoryOptions();
        /** @var array<int|string, string> $businessTypeOptions */
        $businessTypeOptions = BonusLogs::listBusinessTypeOptions();

        return $table
            ->records(fn (int $page, int $recordsPerPage, array $filters, BonusCalculationRepository $rep) => self::listRecords($rep, $page, $recordsPerPage, $filters))
            ->columns([
                TextColumn::make('uid')
                    ->formatStateUsing(fn ($state) => UserDisplay::adminUsername(Cast::toInt($state)))
                    ->label(__('label.username')),
                TextColumn::make('business_type_text')
                    ->label(__('bonus-log.fields.business_type')),
                TextColumn::make('old_total_value')
                    ->label(__('bonus-log.fields.old_total_value'))
                    ->formatStateUsing(fn ($state) => Cast::toFloat($state) >= 0 ? number_format(Cast::toFloat($state)) : '-'),
                TextColumn::make('value')
                    ->formatStateUsing(function ($record) {
                        /** @var BonusLogs $record */
                        return Cast::toFloat($record->old_total_value) > Cast::toFloat($record->new_total_value) ? '-'.number_format(Cast::toFloat($record->value)) : '+'.number_format(Cast::toFloat($record->value));
                    })
                    ->label(__('bonus-log.fields.value')),
                TextColumn::make('new_total_value')
                    ->label(__('bonus-log.fields.new_total_value'))
                    ->formatStateUsing(fn ($state) => Cast::toFloat($state) >= 0 ? number_format(Cast::toFloat($state)) : '-'),
                TextColumn::make('comment')
                    ->label(__('label.comment')),
                TextColumn::make('created_at')
                    ->label(__('label.created_at')),
            ])
            ->filters([
                SelectFilter::make('category')
                    ->options($categoryOptions)
                    ->default(BonusLogs::CATEGORY_COMMON)
                    ->selectablePlaceholder(false)
                    ->label(__('bonus-log.category')),
                SelectFilter::make('business_type')
                    ->options($businessTypeOptions)
                    ->label(__('bonus-log.fields.business_type'))
                    ->searchable(true),
                Filter::make('uid')
                    ->schema([
                        TextInput::make('uid')
                            ->label(__('label.username'))
                            ->placeholder('UID'),
                    ])->query(function (Builder $query, array $data) {
                        return $query->when($data['uid'], fn (Builder $query, $value) => $query->where('uid', $value));
                    }),
            ])
            ->recordActions([
            ])
            ->toolbarActions([
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageBonusLogs::route('/'),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $filters
     * @return LengthAwarePaginator<int, BonusLogs>
     */
    private static function listRecords(BonusCalculationRepository $rep, int $page, int $perPage, array $filters = []): LengthAwarePaginator
    {
        /** @var array{value?: mixed} $categoryFilter */
        $categoryFilter = is_array($filters['category'] ?? null) ? $filters['category'] : [];
        /** @var array{value?: mixed} $userIdFilter */
        $userIdFilter = is_array($filters['userId'] ?? null) ? $filters['userId'] : [];
        /** @var array{value?: mixed} $businessTypeFilter */
        $businessTypeFilter = is_array($filters['businessType'] ?? null) ? $filters['businessType'] : [];
        $category = Cast::toStr(($categoryFilter['value'] ?? null) ?: BonusLogs::CATEGORY_COMMON);
        $userId = Cast::toInt($userIdFilter['value'] ?? 0);
        $businessType = Cast::toInt($businessTypeFilter['value'] ?? 0);
        $list = $rep->getList($category, $userId, $businessType, $page, $perPage);
        $count = $rep->getCount($category, $userId, $businessType);

        return new LengthAwarePaginator($list, $count, $perPage, $page);
    }
}
