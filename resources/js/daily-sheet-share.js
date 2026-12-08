import { toPng } from 'html-to-image';

/**
 * Makes the daily sheet as a PNG in the browser, so the server needs no headless browser. On a phone the image
 * goes straight to the system share sheet (WhatsApp and the rest); elsewhere it downloads.
 */
document.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-sheet-png]');

    if (button === null) {
        return;
    }

    const node = document.querySelector(button.dataset.sheetPng);
    const name = `daily-sheet-${button.dataset.date}.png`;

    button.disabled = true;

    try {
        const dataUrl = await toPng(node, { pixelRatio: 2, backgroundColor: '#ffffff', cacheBust: true });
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
