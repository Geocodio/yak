import type { ApiTestKeyItem } from '../../types/api-requests.ts';
import type { ApiDraft } from './draft.ts';
import { splitPath } from './requestPath.ts';

/** Splits a shell line into words: single and double quotes, backslashes and line continuations. */
function words(text: string): string[] {
    const result: string[] = [];
    let current: string | null = null;
    let quote: "'" | '"' | null = null;

    for (let index = 0; index < text.length; index++) {
        const character = text[index];

        if (quote === "'") {
            if (character === "'") {
                quote = null;
            } else {
                current += character;
            }
        } else if (character === '\\' && text[index + 1] === '\n') {
            index++;
        } else if (character === '\\' && index + 1 < text.length && (quote === null || '"\\$`'.includes(text[index + 1]))) {
            current = (current ?? '') + text[++index];
        } else if (quote === '"') {
            if (character === '"') {
                quote = null;
            } else {
                current += character;
            }
        } else if (character === "'" || character === '"') {
            quote = character;
            current ??= '';
        } else if (/\s/.test(character)) {
            if (current !== null) {
                result.push(current);
                current = null;
            }
        } else {
            current = (current ?? '') + character;
        }
    }

    if (current !== null) {
        result.push(current);
    }

    return result;
}

const flagsWithValue = new Set(['-o', '--output', '-A', '--user-agent', '-e', '--referer', '-m', '--max-time', '--connect-timeout', '-b', '--cookie', '-c', '--cookie-jar', '-w', '--write-out', '--proxy', '-x', '--retry', '-F', '--form', '--cacert', '--cert', '--key']);
const dataFlags = new Set(['-d', '--data', '--data-raw', '--data-binary', '--data-ascii', '--data-urlencode']);
const shortFlagsWithValue = new Set(['X', 'H', 'd', 'u', 'o', 'A', 'e', 'm', 'b', 'c', 'w', 'x', 'F']);

/** A pasted curl command as a draft, and the host it named; null when the text is not a curl command. */
export function parseCurl(text: string): { draft: ApiDraft; host: string | null } | null {
    const tokens = words(text.trim());

    if (tokens[0] !== 'curl') {
        return null;
    }

    let method: string | null = null;
    let url: string | null = null;
    const headers: { name: string; value: string; isOn: boolean }[] = [];
    const data: string[] = [];

    for (let index = 1; index < tokens.length; index++) {
        let flag = tokens[index];
        let value: string | undefined;

        if (/^-[A-Za-z]./.test(flag) && shortFlagsWithValue.has(flag[1])) {
            value = flag.slice(2);
            flag = flag.slice(0, 2);
        } else if (flag.startsWith('--') && flag.includes('=')) {
            value = flag.slice(flag.indexOf('=') + 1);
            flag = flag.slice(0, flag.indexOf('='));
        }

        const take = () => value ?? tokens[++index] ?? '';

        if (flag === '-X' || flag === '--request') {
            method = take().toUpperCase();
        } else if (flag === '-H' || flag === '--header') {
            const header = take();
            const colon = header.indexOf(':');

            if (colon > 0) {
                headers.push({ name: header.slice(0, colon).trim(), value: header.slice(colon + 1).trim(), isOn: true });
            }
        } else if (dataFlags.has(flag)) {
            data.push(take());
        } else if (flag === '--json') {
            data.push(take());
            headers.push({ name: 'Content-Type', value: 'application/json', isOn: true }, { name: 'Accept', value: 'application/json', isOn: true });
        } else if (flag === '-u' || flag === '--user') {
            headers.push({ name: 'Authorization', value: `Basic ${btoa(String.fromCharCode(...new TextEncoder().encode(take())))}`, isOn: true });
        } else if (flag === '--url') {
            url = take();
        } else if (flagsWithValue.has(flag)) {
            take();
        } else if (!flag.startsWith('-') && url === null) {
            url = flag;
        }
    }

    if (url === null) {
        return null;
    }

    let host: string | null = null;
    let target = url;

    if (/^[a-z][a-z0-9+.-]*:\/\//i.test(url)) {
        try {
            const parsed = new URL(url);
            host = parsed.host;
            target = `${parsed.pathname}${parsed.search}`;
        } catch {
            return null;
        }
    }

    const { path, parameters } = splitPath(target);

    return {
        draft: { method: method ?? (data.length > 0 ? 'POST' : 'GET'), path, parameters, headers, body: data.join('&'), keyLabel: null },
        host,
    };
}

const quoted = (text: string) => `'${text.replace(/'/g, `'\\''`)}'`;

/** The request as a curl command for the thread's own terminal. The key is the variable `$API_KEY`, never its value. */
export function curlFor(draft: ApiDraft, port: number, key: ApiTestKeyItem | null): string {
    const encode = (row: { name: string; value: string }) => `${encodeURIComponent(row.name)}=${encodeURIComponent(row.value)}`;
    const pairs = draft.parameters.filter((row) => row.isOn).map(encode);
    const url = quoted(`http://localhost:${port}${draft.path}${pairs.length > 0 ? `?${pairs.join('&')}` : ''}`);
    const parts = ['curl -g'];

    if (draft.method !== 'GET' || draft.body !== '') {
        parts.push(`-X ${quoted(draft.method)}`);
    }

    let target = url;
    const keyed: string[] = [];

    if (key !== null && draft.keyLabel !== null) {
        if (key.placement === 'query') {
            const joiner = pairs.length > 0 ? '&' : '?';
            target = `${url.slice(0, -1)}${joiner}${encodeURIComponent(key.name ?? 'key')}='"$API_KEY"`;
        } else if (key.placement === 'bearer') {
            keyed.push(`-H ${quoted('Authorization: Bearer ')}"$API_KEY"`);
        } else if (key.placement === 'basic') {
            keyed.push('-u "$API_KEY"');
        } else {
            keyed.push(`-H ${quoted(`${key.name ?? 'X-API-Key'}: `)}"$API_KEY"`);
        }
    }

    parts.push(target);

    for (const row of draft.headers.filter((header) => header.isOn)) {
        parts.push(`-H ${quoted(`${row.name}: ${row.value}`)}`);
    }

    parts.push(...keyed);

    if (draft.body !== '') {
        parts.push(`--data-raw ${quoted(draft.body)}`);
    }

    return parts.join(' \\\n  ');
}
