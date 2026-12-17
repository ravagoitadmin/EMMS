<?php

namespace App\Filament\Concerns;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Adds Previous / Next buttons to a ViewRecord page header, and tucks the page's other header buttons into one
 * "Actions" menu so the header stays tidy. The Previous / Next buttons show only an icon; on a touch screen a swipe
 * to the left goes to the next record and a swipe to the right to the previous one.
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
        $value = $record->getAttribute($column);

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

        $action = Action::make($direction.'Record')
            ->label($isNext ? 'Next' : 'Previous')
            ->tooltip($isNext ? 'Go to the next record' : 'Go to the previous record')
            ->icon($isNext ? Heroicon::OutlinedChevronRight : Heroicon::OutlinedChevronLeft)
            ->iconButton()
            ->color('gray')
            ->url($key === null ? null : $this->getRecordNavigationUrl($key))
            ->disabled($key === null);

        // One of the two buttons carries the swipe listener for the whole page.
        return $isNext ? $action->extraAttributes(['x-data' => $this->getRecordSwipeScript()]) : $action;
    }

    protected function getRecordNavigationUrl(string|int $key): string
    {
        return static::getResource()::getUrl('view', ['record' => $key], shouldGuessMissingParameters: true);
    }

    /**
     * Alpine component for the swipe: left = next record, right = previous record. It ignores swipes that start in a
     * form field, a scrolling table or a modal, and anything that is not a quick, mostly horizontal movement.
     */
    protected function getRecordSwipeScript(): string
    {
        $previous = $this->getAdjacentRecordKey('previous');
        $next = $this->getAdjacentRecordKey('next');

        $urls = json_encode([
            'previous' => $previous === null ? null : $this->getRecordNavigationUrl($previous),
            'next' => $next === null ? null : $this->getRecordNavigationUrl($next),
        ], JSON_UNESCAPED_SLASHES);

        return '{ urls: '.$urls.', x: 0, y: 0, at: 0, ok: false, onStart: null, onEnd: null,
            start(e) {
                const t = e.touches[0];
                this.x = t.clientX; this.y = t.clientY; this.at = Date.now();
                this.ok = e.touches.length === 1
                    && ! e.target.closest(\'input, textarea, select, [contenteditable], .fi-modal, .fi-ta-content, .overflow-x-auto, [data-no-swipe]\');
            },
            end(e) {
                if (! this.ok) { return; }
                this.ok = false;
                const t = e.changedTouches[0], dx = t.clientX - this.x, dy = t.clientY - this.y;
                if (Date.now() - this.at > 700 || Math.abs(dx) < 80 || Math.abs(dx) < Math.abs(dy) * 2) { return; }
                const url = dx < 0 ? this.urls.next : this.urls.previous;
                if (! url) { return; }
                window.Livewire && window.Livewire.navigate ? window.Livewire.navigate(url) : window.location.assign(url);
            },
            init() {
                this.onStart = (e) => this.start(e); this.onEnd = (e) => this.end(e);
                document.addEventListener(\'touchstart\', this.onStart, { passive: true });
                document.addEventListener(\'touchend\', this.onEnd, { passive: true });
            },
            destroy() {
                document.removeEventListener(\'touchstart\', this.onStart);
                document.removeEventListener(\'touchend\', this.onEnd);
            } }';
    }

    /**
     * Puts the page's own header actions into one "Actions" menu. A page with a single action keeps it as a plain
     * button, and groups a page already has are kept inside the menu as sections.
     */
    public function cacheInteractsWithHeaderActions(): void
    {
        $actions = array_values($this->getHeaderActions());

        if (count($actions) > 1) {
            $actions = [
                ActionGroup::make($actions)
                    ->label('Actions')
                    ->icon(Heroicon::OutlinedEllipsisVertical)
                    ->button()
                    ->color('gray'),
            ];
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
}
