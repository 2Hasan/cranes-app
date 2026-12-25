import { toPng } from 'html-to-image';

/** The picture's width in pixels. It is the same on a phone and on a computer, however narrow the screen is. */
const PICTURE_WIDTH = 900;

/**
 * A copy of the sheet laid out at the picture's width, outside the screen. The one on the page is made smaller to fit
 * a phone, and a picture of it would be too small to read.
 */
function sheetCopy() {
    const holder = document.createElement('div');
    const copy = document.getElementById('daily-sheet-printable').cloneNode(true);

    holder.style.cssText = `position: fixed; top: 0; left: -10000px; width: ${PICTURE_WIDTH}px;`;
    copy.removeAttribute('id');
    copy.style.cssText = `box-sizing: border-box; width: ${PICTURE_WIDTH}px; padding: 20px; background: #ffffff; color: #000000; font-family: Arial, Tahoma, sans-serif;`;
    holder.append(copy);
    document.body.append(holder);

    return { holder, copy };
}

/**
 * Makes the daily sheet as a PNG in the browser, so the server needs no headless browser. On a phone the image goes
 * straight to the system share sheet (WhatsApp and the rest); elsewhere it downloads.
 */
window.shareSheet = async (label) => {
    const { holder, copy } = sheetCopy();

    try {
        // The sheet is set in the device's own fonts, so the page's web font is not fetched for it.
        const dataUrl = await toPng(copy, { pixelRatio: 2, backgroundColor: '#ffffff', skipFonts: true });
        const file = new File([await (await fetch(dataUrl)).blob()], `${label}.png`, { type: 'image/png' });
        const onPhone = window.matchMedia('(pointer: coarse)').matches;

        if (onPhone && navigator.canShare && navigator.canShare({ files: [file] })) {
            await navigator.share({ files: [file], title: label });
        } else {
            const link = document.createElement('a');

            link.href = dataUrl;
            link.download = file.name;
            link.click();
        }
    } catch (error) {
        // The user closing the share sheet is not an error.
        if (error.name !== 'AbortError') {
            throw error;
        }
    } finally {
        holder.remove();
    }
};
