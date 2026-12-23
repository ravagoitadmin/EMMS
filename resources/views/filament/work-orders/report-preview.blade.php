{{--
    The work order report as a page to read, shrunk to the width of the screen. It is in a frame of its own, so its
    styles stay inside it; the frame may not run scripts.
--}}
<div
    wire:ignore
    x-data="{
        fit() {
            const frame = this.$refs.page
            const body = frame.contentDocument?.body

            if (! body || ! this.$el.clientWidth) {
                return
            }

            const scale = Math.min(1, this.$el.clientWidth / frame.offsetWidth)

            frame.style.height = body.scrollHeight + 'px'
            frame.style.transform = `scale(${scale})`
            this.$root.style.height = body.scrollHeight * scale + 'px'
        },
    }"
    x-init="new ResizeObserver(() => fit()).observe($el)"
    style="overflow: hidden; background: #fff;"
>
    <iframe
        x-ref="page"
        x-on:load="fit()"
        sandbox="allow-same-origin"
        srcdoc="{{ $html }}"
        title="Report ng Work Order"
        style="width: 773px; height: 1000px; border: 0; transform-origin: top left;"
    ></iframe>
</div>
