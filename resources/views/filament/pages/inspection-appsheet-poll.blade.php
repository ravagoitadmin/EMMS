@if ($isWaitingForAppSheet)
    <div wire:poll.5s="refreshAppSheetState"></div>
@endif
