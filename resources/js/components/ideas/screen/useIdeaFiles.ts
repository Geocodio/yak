import { usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { formatBytes } from '@/lib/format';
import { raw } from '@/routes/shared-files';
import type { SharedProps } from '@/types/shared';
import type { SharedFile } from '@/types/threads';

const NO_FILES: SharedFile[] = [];

/**
 * Attaches the files that a request names to the New thread form, as if the person had picked them, under the same
 * limits. A file that cannot come along is named with its reason.
 */
export function useIdeaFiles(files: SharedFile[] = NO_FILES, attach: (files: File[]) => Promise<void>): { isLoading: boolean; left: string[] } {
    const { attachmentLimits: { maxFiles, maxFileBytes } } = usePage<SharedProps>().props;
    const hasStarted = useRef(false);
    const [isLoading, setIsLoading] = useState(files.length > 0);
    const [left, setLeft] = useState<string[]>([]);

    useEffect(() => {
        if (hasStarted.current || files.length === 0) {
            return;
        }

        hasStarted.current = true;
        const tooLarge = `over ${formatBytes(maxFileBytes)}`;
        const load = async (file: SharedFile, index: number): Promise<File | string> => {
            if (index >= maxFiles) {
                return `${file.name} (up to ${maxFiles} files per message)`;
            }

            if ((file.versions.at(-1)?.sizeBytes ?? file.sizeBytes ?? 0) > maxFileBytes) {
                return `${file.name} (${tooLarge})`;
            }

            try {
                const response = await fetch(raw.url({ publicId: file.id }, { query: { download: 1 } }));

                if (!response.ok) {
                    return `${file.name} (could not be loaded)`;
                }

                const content = await response.blob();

                return content.size > maxFileBytes ? `${file.name} (${tooLarge})` : new File([content], file.name, { type: content.type.split(';')[0] });
            } catch {
                return `${file.name} (could not be loaded)`;
            }
        };

        void Promise.all(files.map(load)).then(async (loaded) => {
            await attach(loaded.filter((entry) => entry instanceof File));
            setLeft(loaded.filter((entry) => typeof entry === 'string'));
            setIsLoading(false);
        });
        // oxlint-disable-next-line react-hooks/exhaustive-deps -- the files come along once, when the form opens
    }, []);

    return { isLoading, left };
}
