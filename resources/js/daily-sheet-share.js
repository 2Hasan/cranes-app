import { toBlob } from 'html-to-image';

/**
 * A picture's width in pixels, unless the sheets on the page ask for more in data-width or a name needs more to stay on
 * one line. It is the same on a phone and on a computer, however narrow the screen is.
 */
const PICTURE_WIDTH = 900;

/** The widest a picture is made for its names. A name that needs more goes on a second line. */
const WIDEST_FOR_NAMES = 1500;

/** The space around a picture's sheets and between them. */
const GAP = 20;

/** The days in each picture, as on each page of the PDF. */
const DAYS_IN_PICTURE = 2;

/** The most files a browser shares at once. */
const MOST_PICTURES = 10;

/** Which sheets go in each picture, in order: so many whole days if they fit in a height, and one at least. */
function split(heights, mostDays, tallest) {
    const pictures = [];
    let used = Infinity;

    heights.forEach((height, index) => {
        if (used + GAP + height > tallest || pictures.at(-1).length === mostDays) {
            pictures.push([]);
            used = GAP;
        }

        pictures.at(-1).push(index);
        used += GAP + height;
    });

    return pictures;
}

/** The width that keeps every name of these sheets on one line. The sheets are in a holder on the page. */
function widthForNames(holder, sheets) {
    holder.style.whiteSpace = 'nowrap';

    const widths = sheets.flatMap((sheet) => [...sheet.querySelectorAll('td.name')]
        .filter((cell) => cell.textContent.trim() !== '')
        .map((cell) => {
            const name = document.createRange();
            const { paddingLeft, paddingRight } = getComputedStyle(cell);

            name.selectNodeContents(cell.firstChild);

            const needed = name.getBoundingClientRect().width + parseFloat(paddingLeft) + parseFloat(paddingRight) + 2;

            return Math.ceil((needed * sheet.offsetWidth) / cell.offsetWidth) + 2 * GAP;
        }));

    holder.style.whiteSpace = '';

    return Math.min(WIDEST_FOR_NAMES, Math.max(0, ...widths));
}

/**
 * Copies of the sheets laid out at the picture's width, outside the screen, an element for each picture. Those on the
 * page are made smaller to fit a phone, and a picture of them would be too small to read.
 *
 * WhatsApp shrinks every picture until its longer side is about 1600 pixels. A picture is no taller than it is wide, so
 * all of them are shrunk alike and the writing is as large in one as in the next.
 */
function layOut() {
    const holder = document.createElement('div');
    const page = document.querySelector('#daily-sheet-printable');
    let width = Number(page.dataset.width) || PICTURE_WIDTH;
    const sheets = [...page.querySelectorAll(':scope > .sheet')].map((sheet) => sheet.cloneNode(true));
    const picture = (content) => {
        const element = document.createElement('div');

        element.style.cssText = `box-sizing: border-box; display: grid; gap: ${GAP}px; width: ${width}px; padding: ${GAP}px; background: #ffffff; color: #000000; font-family: Arial, Tahoma, sans-serif;`;
        element.append(...content);

        return element;
    };

    holder.style.cssText = 'position: fixed; top: 0; left: -10000px;';
    holder.append(picture(sheets));
    document.body.append(holder);

    width = Math.max(width, widthForNames(holder, sheets));
    holder.replaceChildren(picture(sheets));

    const heights = sheets.map((sheet) => sheet.offsetHeight);
    let mostDays = DAYS_IN_PICTURE;
    let tallest = width;
    let days = split(heights, mostDays, tallest);

    while (days.length > MOST_PICTURES) {
        mostDays += 1;
        tallest *= 1.25;
        days = split(heights, mostDays, tallest);
    }

    const pictures = days.map((indexes) => picture(indexes.map((index) => sheets[index])));

    holder.replaceChildren(...pictures);

    return { holder, pictures };
}

/** Tells the page how many pictures are made, and gives it the files when it has to show a button for them. */
function report(made, total, files = null) {
    window.dispatchEvent(new CustomEvent('sheet-pictures', { detail: { made, total, files } }));
}

function download(file) {
    const link = document.createElement('a');

    link.href = URL.createObjectURL(file);
    link.download = file.name;
    link.click();
    setTimeout(() => URL.revokeObjectURL(link.href), 60000);
}

/** Opens the phone's share window on the pictures. When it only opens on a tap, the page shows a button for it. */
window.sharePictures = async (files) => {
    try {
        await navigator.share({ files });
        report(0, 0);
    } catch (error) {
        if (error.name === 'NotAllowedError') {
            report(files.length, files.length, files);
        } else if (error.name !== 'AbortError') {
            // The user closing the share window is not an error.
            throw error;
        } else {
            report(0, 0);
        }
    }
};

/**
 * Makes the sheets on the page as PNG pictures in the browser, so the server needs no headless browser. On a phone they
 * go straight to the system share window (WhatsApp and the rest); elsewhere they download.
 */
window.shareSheet = async (label) => {
    const { holder, pictures } = layOut();
    const files = [];

    try {
        for (const picture of pictures) {
            report(files.length, pictures.length);

            // The sheet is set in the device's own fonts, so the page's web font is not fetched for it.
            const blob = await toBlob(picture, { pixelRatio: 2, backgroundColor: '#ffffff', skipFonts: true });
            const name = pictures.length > 1 ? `${label}-${files.length + 1}` : label;

            files.push(new File([blob], `${name}.png`, { type: 'image/png' }));
        }
    } finally {
        holder.remove();
        report(0, 0);
    }

    if (window.matchMedia('(pointer: coarse)').matches && navigator.canShare?.({ files })) {
        await window.sharePictures(files);

        return;
    }

    for (const file of files) {
        download(file);
        // Browsers drop some of the files when they all start at once.
        await new Promise((resolve) => setTimeout(resolve, 300));
    }
};
