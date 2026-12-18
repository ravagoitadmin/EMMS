{{-- Phones, on a page that shows one record: the Actions button floats at the bottom right, and a swipe to the left or
right presses the Next or Previous button; at either end a short note says there is no more. The script lives here, not in an HTML attribute, so it can never show as text. --}}
@auth
    <style>
        @media (max-width: 1023px) {
            /* The whole menu floats, not only its button, so the list of actions opens next to it. */
            .fi-dropdown:has(> .fi-dropdown-trigger > .ems-floating-actions),
            .fi-ac > .ems-floating-actions {
                position: fixed; inset-inline-end: 1rem; bottom: calc(4.75rem + env(safe-area-inset-bottom)); z-index: 20;
            }

            .fi-btn.ems-floating-actions { min-height: 3rem; padding-inline: 1.25rem; border-radius: 999px; box-shadow: 0 6px 16px rgba(0, 0, 0, 0.3); }

            .fi-btn.ems-floating-actions.ems-floating-menu { background: var(--primary-600); color: #fff; }
            .fi-btn.ems-floating-actions.ems-floating-menu svg { color: #fff; }

            /* Only the icon. The words are shrunk away, not removed, so screen readers still say them. */
            .fi-btn.ems-floating-actions:has(> .fi-icon:not(.fi-loading-indicator)) { width: 3.5rem; height: 3.5rem; padding: 0; gap: 0; justify-content: center; font-size: 0; }
            .fi-btn.ems-floating-actions > .fi-icon { width: 1.5rem; height: 1.5rem; }

            /* Room to scroll the last lines out from under the floating button. */
            .fi-page:has(.ems-floating-actions) { padding-bottom: 4.5rem; }
        }

        /* The note shown when a swipe has nowhere to go. It sits above the floating button. */
        .ems-swipe-end {
            position: fixed; inset-inline: 1rem; bottom: calc(9rem + env(safe-area-inset-bottom)); z-index: 30;
            max-width: 22rem; margin-inline: auto; padding: 0.75rem 1rem; border-radius: 0.75rem; pointer-events: none;
            background: #1f2937; border: 1px solid rgba(255, 255, 255, 0.2); box-shadow: 0 6px 16px rgba(0, 0, 0, 0.3);
            color: #fff; font-size: 1rem; line-height: 1.4; text-align: center;
        }
    </style>

    <script>
        // Listens once: moving between pages runs this again, but the document stays the same.
        if (! window.emsRecordSwipe) {
            window.emsRecordSwipe = true;

            (() => {
                let start = null;

                const scrollsSideways = (element) => {
                    for (; element && element !== document.body; element = element.parentElement) {
                        if (element.scrollWidth > element.clientWidth && ['auto', 'scroll'].includes(getComputedStyle(element).overflowX)) {
                            return true;
                        }
                    }

                    return false;
                };

                const sayThereIsNoMore = (message) => {
                    document.querySelector('.ems-swipe-end')?.remove();

                    const note = document.createElement('div');
                    note.className = 'ems-swipe-end';
                    note.setAttribute('role', 'status');
                    note.textContent = message;
                    document.body.appendChild(note);

                    setTimeout(() => note.remove(), 3500);
                };

                const recordButton = (direction) => document.querySelector('[data-record-nav="' + direction + '"]');

                document.addEventListener('touchstart', (event) => {
                    start = null;

                    const touch = event.touches[0];

                    // The very edges of the screen are left to the phone's own "back" gesture.
                    if (event.touches.length !== 1 || touch.clientX < 24 || touch.clientX > window.innerWidth - 24) {
                        return;
                    }

                    // Typing, signing, pop-up windows, photo viewers and sideways scrolling keep their own swipes.
                    if (event.target.closest('input, textarea, select, canvas, [contenteditable], .fi-modal, .fi-sidebar, .fi-dropdown-panel, .viewer-container, [data-no-swipe]') || scrollsSideways(event.target)) {
                        return;
                    }

                    start = { x: touch.clientX, y: touch.clientY, at: Date.now() };
                }, { passive: true });

                document.addEventListener('touchend', (event) => {
                    if (! start) {
                        return;
                    }

                    const x = event.changedTouches[0].clientX - start.x;
                    const y = event.changedTouches[0].clientY - start.y;
                    const quick = Date.now() - start.at < 700;

                    start = null;

                    if (! quick || Math.abs(x) < 80 || Math.abs(x) < Math.abs(y) * 2) {
                        return;
                    }

                    const toNext = x < 0;
                    const button = recordButton(toNext ? 'next' : 'previous');

                    // A page without these buttons is not a record page.
                    if (! button) {
                        return;
                    }

                    if (button.hasAttribute('href')) {
                        button.click();

                        return;
                    }

                    // Without a neighbour the button has no link: say why nothing happens, and which way still works.
                    const canGoTheOtherWay = recordButton(toNext ? 'previous' : 'next')?.hasAttribute('href');

                    sayThereIsNoMore(toNext
                        ? 'This is the last one. There is nothing after it.' + (canGoTheOtherWay ? ' Swipe right to go back.' : '')
                        : 'This is the first one. There is nothing before it.' + (canGoTheOtherWay ? ' Swipe left to see the next one.' : ''));
                }, { passive: true });
            })();
        }
    </script>
@endauth
