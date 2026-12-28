import { isDark } from '@/look/lookStore';
import { show } from '@/routes/ask/pictures';
import type { AskPicture } from '@/types/ask';

/** The colors that a drawing may name. The page fills them in, so a drawing follows every look. */
const COLORS = ['--text', '--text-2', '--text-3', '--border', '--border-strong', '--panel', '--panel-2', '--accent', '--accent-soft', '--accent-ink', '--ok', '--ok-soft', '--warn', '--warn-soft', '--fail', '--fail-soft', '--info', '--info-soft'];
const FONT_WEIGHTS = ['400', '600'];

const SVG = 'http://www.w3.org/2000/svg';

/** What a drawing is made of; mirrors `AskPictures::ELEMENTS`. */
const ELEMENTS = new Set(['svg', 'g', 'defs', 'symbol', 'use', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'textPath', 'marker', 'linearGradient', 'radialGradient', 'stop', 'clipPath', 'mask', 'pattern', 'title', 'desc', 'style', 'filter', 'feGaussianBlur', 'feOffset', 'feMerge', 'feMergeNode', 'feDropShadow']);

/** Whether a part of a drawing only draws: it cannot run something or lead somewhere. */
const isDrawn = (element: Element): boolean => element.namespaceURI === SVG && ELEMENTS.has(element.localName)
    && [...element.attributes].every(({ localName, value }) => !/^on/i.test(localName) && (localName !== 'href' || value.trim().startsWith('#')));

const drawings = new Map<number, Promise<string>>();

/** The SVG text of a drawing. One that did not load is asked for again. */
function readDrawing(id: number): Promise<string> {
    const known = drawings.get(id) ?? fetch(show.url(id), { credentials: 'same-origin' }).then((response) => (response.ok ? response.text() : Promise.reject(new Error(String(response.status)))));
    drawings.set(id, known);
    known.catch(() => drawings.delete(id));

    return known;
}

export const forgetDrawings = (): void => drawings.clear();

let fonts: Promise<string> | null = null;

/** The font of the page as data: an image cannot load one. Without it the drawing uses the font of the computer. */
function fontFaces(): Promise<string> {
    const family = getComputedStyle(document.body).fontFamily.split(',')[0].replace(/["']/g, '').trim();
    const rules = [...document.styleSheets].flatMap((sheet) => {
        try {
            return [...sheet.cssRules].map((rule) => ({ rule, base: sheet.href ?? document.baseURI }));
        } catch {
            return [];
        }
    });

    return Promise.all(rules.map(async ({ rule, base }) => {
        const address = rule instanceof CSSFontFaceRule && rule.style.getPropertyValue('font-family').replace(/["']/g, '').trim() === family && FONT_WEIGHTS.includes(rule.style.getPropertyValue('font-weight')) ? /url\(["']?([^"')]+\.woff2)["']?\)/.exec(rule.style.getPropertyValue('src'))?.[1] : undefined;

        if (address === undefined) {
            return '';
        }
        const file = await (await fetch(new URL(address, base))).blob();
        const data = await new Promise<string>((resolve, reject) => {
            const reader = new FileReader();
            reader.onload = () => resolve(String(reader.result));
            reader.onerror = () => reject(reader.error ?? new Error('unread'));
            reader.readAsDataURL(file);
        });

        return `@font-face{font-family:"Yak drawing";font-weight:${(rule as CSSFontFaceRule).style.getPropertyValue('font-weight')};src:url(${data})}`;
    })).then((faces) => faces.join('')).catch(() => '');
}

/**
 * A drawing in the colors and the font of the page, as an image. It only ever shows as an image, where a browser runs no
 * script and loads nothing from elsewhere.
 */
export async function paintedDrawing({ id, width, height }: Pick<AskPicture, 'id' | 'width' | 'height'>): Promise<Blob> {
    const svg = await readDrawing(id);
    fonts ??= fontFaces();
    const look = getComputedStyle(document.documentElement);
    const colors = COLORS.map((name) => `${name}:${look.getPropertyValue(name)}`).join(';');
    const drawing = new DOMParser().parseFromString(svg, 'image/svg+xml');
    const root = drawing.documentElement;

    // The server checked it. A browser that reads it in another way shows nothing.
    if (root.localName !== 'svg' || ![...drawing.querySelectorAll('*')].every(isDrawn)) {
        throw new Error('Not a drawing');
    }
    const style = drawing.createElementNS(SVG, 'style');
    style.textContent = `${await fonts}svg{color-scheme:${isDark() ? 'dark' : 'light'};${colors};background:var(--panel);font-family:"Yak drawing",system-ui,sans-serif;fill:var(--text)}`;
    root.prepend(style);
    root.setAttribute('width', String(width * 2));
    root.setAttribute('height', String(height * 2));

    return new Blob([new XMLSerializer().serializeToString(drawing)], { type: 'image/svg+xml' });
}

/** The drawing as it looks on this page, as a PNG that a thread can show and Claude can read. */
export async function pngOfDrawing(picture: AskPicture): Promise<Blob> {
    const url = URL.createObjectURL(await paintedDrawing(picture));

    try {
        const image = new Image();
        image.src = url;
        await image.decode();
        const canvas = document.createElement('canvas');
        const scale = Math.min(2, 1600 / picture.width);
        canvas.width = Math.round(picture.width * scale);
        canvas.height = Math.round(picture.height * scale);
        canvas.getContext('2d')?.drawImage(image, 0, 0, canvas.width, canvas.height);

        return await new Promise((resolve, reject) => canvas.toBlob((blob) => (blob === null ? reject(new Error('empty')) : resolve(blob)), 'image/png'));
    } finally {
        URL.revokeObjectURL(url);
    }
}
