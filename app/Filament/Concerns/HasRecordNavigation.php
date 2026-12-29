<?php

namespace App\Filament\Concerns;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Adds Previous / Next buttons to a ViewRecord page header, and tucks the page's other header buttons into one
 * "Actions" menu so the header stays tidy. The Previous / Next buttons show only an icon.
 *
 * On a phone the menu floats at the bottom right and a swipe presses Previous or Next (see the
 * filament.navigation.record-page-mobile view, which finds them by the marks set here).
 *
 * Neighbours are found with the resource's own query (so role/department scoping
 * and nested-resource parents are respected) using keyset pagination: one small
 * indexed query per direction, no list is loaded into memory.
 *
 * To follow a list's default sort, override getRecordNavigationOrder().
 */
trait HasRecordNavigation
{
    /** @var array<int, Action>|null */
    protected ?array $recordNavigationActions = null;

    /** @var array<string, string|int|null> */
    protected array $adjacentRecordKeys = [];

    /**
     * @return array{0: string, 1: 'asc'|'desc'} [column, direction] matching the list's sort
     */
    protected function getRecordNavigationOrder(): array
    {
        return [$this->getRecord()->getKeyName(), 'asc'];
    }

    protected function getRecordNavigationQuery(): Builder
    {
        $resource = static::getResource();

        $query = $resource::getEloquentQuery()->setEagerLoads([]);

        if ($parentRecord = $this->getParentRecord()) {
            $query = $resource::scopeEloquentQueryToParent($query, $parentRecord);
        }

        return $query;
    }

    /**
     * @param  'previous'|'next'  $direction
     */
    protected function getAdjacentRecordKey(string $direction): string|int|null
    {
        if (! array_key_exists($direction, $this->adjacentRecordKeys)) {
            $this->adjacentRecordKeys[$direction] = $this->findAdjacentRecordKey($direction);
        }

        return $this->adjacentRecordKeys[$direction];
    }

    protected function findAdjacentRecordKey(string $direction): string|int|null
    {
        $record = $this->getRecord();

        [$column, $sort] = $this->getRecordNavigationOrder();

        $keyName = $record->getKeyName();
        // As the database holds it, so a date column is compared with a date.
        $value = $record->getAttributes()[$column] ?? null;

        // "Next" = the next row down the list, so it depends on the list's sort direction.
        $towardLarger = ($direction === 'next') === ($sort === 'asc');
        $operator = $towardLarger ? '>' : '<';
        $order = $towardLarger ? 'asc' : 'desc';

        $qualifiedKey = $record->qualifyColumn($keyName);
        $query = $this->getRecordNavigationQuery();

        if ($column === $keyName || $value === null) {
            $query
                ->where($qualifiedKey, $operator, $record->getKey())
                ->orderBy($qualifiedKey, $order);
        } else {
            $qualifiedColumn = $record->qualifyColumn($column);

            // Keyset condition with the primary key as tie-breaker, so records that
            // share the same timestamp are neither skipped nor repeated.
            $query
                ->where(fn (Builder $query) => $query
                    ->where($qualifiedColumn, $operator, $value)
                    ->orWhere(fn (Builder $query) => $query
                        ->where($qualifiedColumn, $value)
                        ->where($qualifiedKey, $operator, $record->getKey())))
                ->orderBy($qualifiedColumn, $order)
                ->orderBy($qualifiedKey, $order);
        }

        return $query->value($qualifiedKey);
    }

    protected function makeRecordNavigationAction(string $direction): Action
    {
        $isNext = $direction === 'next';
        $key = $this->getAdjacentRecordKey($direction);

        return Action::make($direction.'Record')
            ->label($isNext ? 'Next' : 'Previous')
            ->tooltip($isNext ? 'Go to the next record' : 'Go to the previous record')
            ->icon($isNext ? Heroicon::OutlinedChevronRight : Heroicon::OutlinedChevronLeft)
            ->iconButton()
            ->color('gray')
            // A soft background and border that read on both the light and the dark theme.
            ->extraAttributes(['style' => 'background-color: rgba(128, 128, 128, 0.16); border: 1px solid rgba(128, 128, 128, 0.4); border-radius: 0.5rem; margin: 0; width: 2.25rem; height: 2.25rem;', 'data-record-nav' => $direction])
            ->url($key === null ? null : $this->getRecordNavigationUrl($key))
            ->disabled($key === null);
    }

    protected function getRecordNavigationUrl(string|int $key): string
    {
        return static::getResource()::getUrl('view', ['record' => $key], shouldGuessMissingParameters: true);
    }

    protected function getActionsMenuLabel(): string
    {
        return 'Actions';
    }

    /**
     * Puts the page's own header actions into one "Actions" menu. A page with a single action keeps it as a plain
     * button, and groups a page already has are kept inside the menu as sections.
     */
    public function cacheInteractsWithHeaderActions(): void
    {
        $actions = array_values($this->getHeaderActions());

        if (count($actions) > 1) {
            // A group inside the menu is listed in it, between dividers, instead of opening a second "Actions" button.
            foreach ($actions as $action) {
                if ($action instanceof ActionGroup) {
                    $action->dropdown(false);
                }
            }

            $actions = [
                ActionGroup::make($actions)
                    ->label($this->getActionsMenuLabel())
                    ->icon(Heroicon::OutlinedEllipsisVertical)
                    ->button()
                    ->color('gray')
                    ->extraAttributes(['class' => 'ems-floating-menu']),
            ];
        }

        // A phone shows only the icon of what floats, so a page's only button needs one.
        if (count($actions) === 1 && $actions[0] instanceof Action && $actions[0]->getIcon() === null) {
            $actions[0]->icon($actions[0] instanceof EditAction ? Heroicon::OutlinedPencilSquare : Heroicon::OutlinedBolt);
        }

        // What floats on a phone: the menu, or the page's only button.
        foreach ($actions as $action) {
            $action->extraAttributes(['class' => 'ems-floating-actions'], merge: true);
        }

        foreach ($actions as $action) {
            if ($action instanceof ActionGroup) {
                $action->livewire($this);

                if (! $action->getDropdownPlacement()) {
                    $action->dropdownPlacement('bottom-end');
                }

                $this->mergeCachedActions($action->getFlatActions());
                $this->cachedHeaderActions[] = $action;

                continue;
            }

            $this->cacheAction($action);
            $this->cachedHeaderActions[] = $action;
        }
    }

    public function getCachedHeaderActions(): array
    {
        $this->recordNavigationActions ??= array_map(
            fn (Action $action): Action => $this->cacheAction($action),
            [
                $this->makeRecordNavigationAction('previous'),
                $this->makeRecordNavigationAction('next'),
            ],
        );

        return [
            ...$this->recordNavigationActions,
            ...parent::getCachedHeaderActions(),
        ];
    }

    /**
     * Guards every button on a view page against an out-of-date page. The record is read from the database again on
     * each request, so when someone else (or another tab) already moved it on and the button no longer applies, the
     * action is not run: the user is told what happened and the page is reloaded with the current status.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function callMountedAction(array $arguments = []): mixed
    {
        $action = $this->getMountedAction();

        if ($action && $action->isHidden()) {
            Notification::make()
                ->title('This page was out of date')
                ->body('Someone else (or another tab of yours) already changed this record, so that action is no longer available. The page is reloading with its current status.')
                ->warning()
                ->send();

            $this->unmountAction();
            $this->redirect(url()->previous());

            return null;
        }

        return parent::callMountedAction($arguments);
    }
}
