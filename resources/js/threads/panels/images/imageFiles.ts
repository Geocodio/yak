import type { FileScope } from '@/types/thread-files';

const TYPES: Record<string, string> = { png: 'PNG', jpg: 'JPG', jpeg: 'JPEG', gif: 'GIF', webp: 'WebP', avif: 'AVIF', svg: 'SVG', ico: 'ICO', bmp: 'BMP' };

/** The label of an image file's type ("PNG"), or null when the path is not an image the server serves. */
export function imageTypeOf(path: string): string | null {
    const name = path.split('/').pop() ?? '';
    const dot = name.lastIndexOf('.');

    return dot < 0 ? null : (TYPES[name.slice(dot + 1).toLowerCase()] ?? null);
}

export function imageUrl(threadId: string, { scope, path, repo, side = 'after' }: { scope: FileScope; path: string; repo?: string | null; side?: 'before' | 'after' }): string {
    return `/threads/${threadId}/files/image?${new URLSearchParams({ scope, path, side, ...(repo ? { repo } : {}) })}`;
}

/** One decimal under 100 KB so a small image shows `2.1 KB`, whole numbers above. */
export function formatImageBytes(bytes: number): string {
    if (bytes < 1024) {
        return `${bytes} B`;
    }

    const kilobytes = bytes / 1024;

    if (kilobytes < 1024) {
        return `${kilobytes < 100 ? kilobytes.toFixed(1) : Math.round(kilobytes)} KB`;
    }

    const megabytes = kilobytes / 1024;

    return `${megabytes < 10 ? megabytes.toFixed(1) : Math.round(megabytes)} MB`;
}

export type ImageFacts = { width: number; height: number; bytes: number };

/** "PNG · 32×32 → 64×64 · 2.1 KB → 6.8 KB": each part shows one value when both sides agree or only one side exists. */
export function imageMeta(type: string, before: ImageFacts | null, after: ImageFacts | null): string {
    const sides = [before, after].filter((side): side is ImageFacts => side !== null);
    const join = (values: string[]) => (values.length === 2 && values[0] !== values[1] ? values.join(' → ') : values[values.length - 1]);

    return [type, join(sides.map((side) => `${side.width}×${side.height}`)), join(sides.map((side) => formatImageBytes(side.bytes)))].join(' · ');
}

/** Tiny images are scaled up with hard pixel edges. */
export function isTinyImage(width: number, height: number): boolean {
    return Math.max(width, height) <= 128;
}
