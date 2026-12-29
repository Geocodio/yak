import { toast } from '@geocodio/console-ui';
import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import { openNewThread } from '@/components/Sidebar';
import { raw } from '@/routes/shared-files';
import { currentVersion } from '@/threads/output/outputTargets';
import type { PageProps } from '@/types/shared';
import type { SharedFile, ThreadPageData } from '@/types/threads';
import { filesNamedIn, requestsOf } from './ideaScreen';

/** Opens the New thread form with the text of a request and the files it names. Nothing starts by itself, and a private idea gives a private thread. */
export function openBuildForm(text: string, request: SharedFile, { thread, sharedFiles }: Pick<ThreadPageData, 'thread' | 'sharedFiles'>): void {
    openNewThread({ prompt: text, mode: 'fix', idea: { id: thread.id, request: request.name, version: currentVersion(request), isPrivate: thread.visibility === 'private', files: filesNamedIn(text, sharedFiles) } });
}

/** "Build it": the form when there is one text, else the step that asks for the text or lists the builds. */
export function useBuildIdea(onPickNeeded: () => void): { build: () => void; isPending: boolean } {
    const { thread, sharedFiles } = usePage<PageProps<ThreadPageData>>().props;
    const [isPending, setIsPending] = useState(false);

    const build = (): void => {
        const [file, ...others] = requestsOf(sharedFiles);

        if (file === undefined || others.length > 0) {
            onPickNeeded();

            return;
        }

        setIsPending(true);
        fetch(raw.url({ publicId: file.id }, { query: { source: 1, version: currentVersion(file) } }))
            .then((response) => (response.ok ? response.text() : Promise.reject(new Error(String(response.status)))))
            .then((text) => openBuildForm(text, file, { thread, sharedFiles }))
            .catch(() => toast.error('Could not load the text of this idea. Try again.'))
            .finally(() => setIsPending(false));
    };

    return { build, isPending };
}
