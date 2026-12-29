import { readChartTokens } from '@/components/analytics/chartTheme';
import { isDark } from '@/look/lookStore';

export type Diagram = { url: string; width: number };

/** Also what the image falls back to on its own: an SVG in an `<img>` cannot use the fonts of the page. */
const FONT = 'system-ui, sans-serif';

let queue: Promise<unknown> = Promise.resolve();
let count = 0;
let drawnLook = '';
const drawn = new Map<string, Diagram>();

/** The SVG as an image, where a browser runs no script and loads nothing from elsewhere: the source can come from anyone. */
function asImage(svg: string): Diagram {
    const root = new DOMParser().parseFromString(svg, 'text/html').querySelector('svg');
    const [, , width, height] = (root?.getAttribute('viewBox') ?? '').split(/[\s,]+/).map(Number);

    if (root === null || !(width > 0) || !(height > 0)) {
        throw new Error('Not a diagram');
    }
    root.setAttribute('width', String(width));
    root.setAttribute('height', String(height));

    return { url: `data:image/svg+xml,${encodeURIComponent(new XMLSerializer().serializeToString(root))}`, width };
}

/** One at a time, because Mermaid keeps one theme for the whole page. */
function draw(source: string): Promise<Diagram> {
    const tokens = readChartTokens();
    const darkMode = isDark();
    const drawing = queue.then(async () => {
        const { default: mermaid } = await import('mermaid');
        mermaid.initialize({
            startOnLoad: false,
            suppressErrorRendering: true,
            securityLevel: 'strict',
            theme: 'base',
            fontFamily: FONT,
            themeVariables: {
                darkMode,
                fontFamily: FONT,
                fontSize: '14px',
                background: tokens.panel,
                mainBkg: tokens.panel2,
                primaryColor: tokens.panel2,
                primaryTextColor: tokens.text,
                primaryBorderColor: tokens.text3,
                lineColor: tokens.text2,
                textColor: tokens.text,
                noteBkgColor: tokens.panel,
                noteTextColor: tokens.text,
                noteBorderColor: tokens.text3,
            },
        });

        return asImage((await mermaid.render(`yak-diagram-${++count}`, source)).svg);
    });
    queue = drawing.catch(() => undefined);

    return drawing;
}

/**
 * Puts a drawing in place of every Mermaid block in the rendered Markdown. The text shows until its drawing is ready,
 * and stays when there is none. `look` names the colors that show, so a change of look draws again.
 */
export function showDiagrams(box: HTMLElement, look: string, onOpen: (diagram: Diagram) => void): () => void {
    let isCurrent = true;

    if (drawnLook !== look) {
        drawnLook = look;
        drawn.clear();
    }

    for (const code of box.querySelectorAll<HTMLElement>('pre > code.language-mermaid')) {
        const source = code.textContent;
        const show = (diagram: Diagram) => {
            const text = code.parentElement!;
            let button = text.nextElementSibling as HTMLButtonElement | null;

            if (button?.dataset.testid !== 'diagram') {
                button = document.createElement('button');
                button.type = 'button';
                button.dataset.testid = 'diagram';
                button.className = 'not-prose my-4 block w-full cursor-zoom-in rounded-[6px] border border-hair p-3';
                button.append(document.createElement('img'));
                text.after(button);
                text.hidden = true;
            }
            const image = button.querySelector('img')!;
            image.className = 'mx-auto block h-auto max-w-full';
            image.alt = 'Open diagram full size';
            image.src = diagram.url;
            button.onclick = (event) => {
                event.stopPropagation();
                onOpen(diagram);
            };
        };
        const ready = drawn.get(source);

        if (ready !== undefined) {
            show(ready);
            continue;
        }
        draw(source).then((diagram) => {
            if (isCurrent) {
                drawn.set(source, diagram);
                show(diagram);
            }
        }).catch(() => undefined);
    }

    return () => {
        isCurrent = false;
    };
}
