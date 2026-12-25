import { toast } from '@geocodio/console-ui';
import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import { openNewThread } from '@/components/Sidebar';
import { raw } from '@/routes/shared-files';
import { currentVersion } from '@/threads/output/outputTargets';
import type { PageProps } from '@/types/shared';
import type { ThreadPageData } from '@/types/threads';
import { requestOf } from './ideaScreen';

/** Opens the New thread form with the text of a request. Nothing starts by itself, and a private idea gives a private thread. */
export function openBuildForm(text: string, isPrivate: boolean): void {
    openNewThread({ prompt: text, mode: 'fix', idea: { isPrivate } });
}

/** "Build it": the form when the text is there, else the step that asks for the text. */
export function useBuildIdea(onTextMissing: () => void): { build: () => void; isPending: boolean } {
    const { thread, sharedFiles } = usePage<PageProps<ThreadPageData>>().props;
    const [isPending, setIsPending] = useState(false);

    const build = (): void => {
        const file = requestOf(sharedFiles);

        if (file === null) {
            onTextMissing();

            return;
        }

        setIsPending(true);
        fetch(raw.url({ publicId: file.id }, { query: { source: 1, version: currentVersion(file) } }))
            .then((response) => (response.ok ? response.text() : Promise.reject(new Error(String(response.status)))))
            .then((text) => openBuildForm(text, thread.visibility === 'private'))
            .catch(() => toast.error('Could not load the text of this idea. Try again.'))
            .finally(() => setIsPending(false));
    };

    return { build, isPending };
}
