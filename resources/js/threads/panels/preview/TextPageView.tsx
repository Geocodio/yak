import { cn } from '@geocodio/console-ui';
import hljs from 'highlight.js/lib/core';
import json from 'highlight.js/lib/languages/json';
import markdown from 'highlight.js/lib/languages/markdown';
import plaintext from 'highlight.js/lib/languages/plaintext';
import xml from 'highlight.js/lib/languages/xml';
import yaml from 'highlight.js/lib/languages/yaml';
import { useEffect, useMemo, useState } from 'react';
import { highlightedLines } from './highlightedLines';
import { PreviewFrame } from './PreviewFrame';
import { TEXT_PAGE_MAX_BYTES, widthFor, type DeviceWidth } from './previewState';

hljs.registerLanguage('json', json);
hljs.registerLanguage('markdown', markdown);
hljs.registerLanguage('plaintext', plaintext);
hljs.registerLanguage('xml', xml);
hljs.registerLanguage('yaml', yaml);

type Props = { src: string; language: string; device: DeviceWidth; reloadKey: number; title: string; isRaw: boolean };

type Body = { state: 'loading' } | { state: 'ready'; text: string } | { state: 'failed' };

/**
 * A text page of the running app, such as `/pricing.md`, highlighted with line numbers. The body is read through the
 * preview proxy, which lets the dashboard read it. When that read fails (the proxy or the app refuses it, the page is
 * HTML after all, or it is too large) and when the person picks Raw, the page shows in the plain frame instead.
 */
export function TextPageView({ src, language, device, reloadKey, title, isRaw }: Props) {
    const [body, setBody] = useState<Body>({ state: 'loading' });

    useEffect(() => {
        const controller = new AbortController();
        setBody({ state: 'loading' });

        fetch(src, { credentials: 'include', cache: 'no-store', signal: controller.signal, headers: { Accept: 'text/plain, */*' } })
            .then(async (response) => {
                const type = response.headers.get('Content-Type') ?? '';
                const length = Number(response.headers.get('Content-Length') ?? 0);

                if (!response.ok || type.includes('text/html') || length > TEXT_PAGE_MAX_BYTES) {
                    throw new Error('not a readable text page');
                }

                const text = await response.text();

                if (text.length > TEXT_PAGE_MAX_BYTES) {
                    throw new Error('text page too large');
                }

                setBody({ state: 'ready', text });
            })
            .catch(() => {
                if (!controller.signal.aborted) {
                    setBody({ state: 'failed' });
                }
            });

        return () => controller.abort();
    }, [src, reloadKey]);

    const lines = useMemo(() => (body.state === 'ready' ? highlightedLines(highlight(body.text, language)) : []), [body, language]);

    if (isRaw || body.state === 'failed') {
        return <PreviewFrame src={src} device={device} reloadKey={reloadKey} title={title} />;
    }

    return (
        <div className={cn('flex min-h-0 flex-1 justify-center overflow-auto bg-app', device !== 'desktop' && 'bg-panel-2 p-4')} data-testid="preview-text-page" data-state={body.state}>
            {body.state === 'ready' && (
                <pre className={cn('m-0 h-fit min-h-full max-w-full bg-app py-3 font-mono text-[12px] leading-[1.7] text-body', device !== 'desktop' && 'rounded-card border border-hair')} style={{ width: widthFor(device) }}>
                    <code className="block">
                        {lines.map((line, index) => (
                            <span key={index} className="flex">
                                <span className="w-12 shrink-0 select-none pr-4 text-right text-faint" aria-hidden>
                                    {index + 1}
                                </span>
                                {/* hljs escapes the page's text; only its own spans are markup. */}
                                <span className="min-w-0 whitespace-pre-wrap break-words" dangerouslySetInnerHTML={{ __html: line === '' ? ' ' : line }} />
                            </span>
                        ))}
                    </code>
                </pre>
            )}
        </div>
    );
}

const FRONT_MATTER = /^---\r?\n[\s\S]*?\r?\n---(?:\r?\n|$)/;

/** Highlights the page; the YAML front matter of a Markdown page is highlighted as YAML, which Markdown alone reads as a heading. */
function highlight(text: string, language: string): string {
    const frontMatter = language === 'markdown' ? (FRONT_MATTER.exec(text)?.[0] ?? '') : '';
    const highlighted = hljs.highlight(text.slice(frontMatter.length), { language, ignoreIllegals: true }).value;

    return frontMatter === '' ? highlighted : hljs.highlight(frontMatter, { language: 'yaml', ignoreIllegals: true }).value + highlighted;
}
