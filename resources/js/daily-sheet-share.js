import { toPng } from 'html-to-image';

/**
 * Makes the daily sheet as a PNG in the browser, so the server needs no headless browser. On a phone the image
 * goes straight to the system share sheet (WhatsApp and the rest); elsewhere it downloads.
 */
/**
 * The whole sheet's size, not the part a phone shows: its tables are wider than a phone's screen, and the picture
 * only keeps the box it is given, so a box the size of the screen cuts the sheet off.
 */
function sheetSize(node) {
    const style = getComputedStyle(node);
    const padding = parseFloat(style.paddingLeft) + parseFloat(style.paddingRight);
    const tableWidths = [...node.querySelectorAll('.sheet-table')].map((table) => table.offsetWidth + padding);

    return {
        width: Math.ceil(Math.max(node.scrollWidth, ...tableWidths)),
        height: Math.ceil(node.scrollHeight),
    };
}

document.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-sheet-png]');

    if (button === null) {
        return;
    }

    const node = document.querySelector(button.dataset.sheetPng);
    const name = `daily-sheet-${button.dataset.date}.png`;

    button.disabled = true;

    try {
        const { width, height } = sheetSize(node);
        const dataUrl = await toPng(node, {
            pixelRatio: 2,
            backgroundColor: '#ffffff',
            cacheBust: true,
            width,
            height,
            style: { width: `${width}px`, height: `${height}px`, overflow: 'visible' },
        });
        const file = new File([await (await fetch(dataUrl)).blob()], name, { type: 'image/png' });
        const onPhone = window.matchMedia('(pointer: coarse)').matches;

        if (onPhone && navigator.canShare && navigator.canShare({ files: [file] })) {
            await navigator.share({ files: [file], title: name });
        } else {
            const link = document.createElement('a');

            link.href = dataUrl;
            link.download = name;
            link.click();
        }
    } catch (error) {
        // The user closing the share sheet is not an error.
        if (error.name !== 'AbortError') {
            throw error;
        }
    } finally {
        button.disabled = false;
    }
});
