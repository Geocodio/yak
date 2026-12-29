import type { CommandPaletteItem } from '@geocodio/console-ui';

const ignore = () => {};

/** What stands in place of the results while the search has none: placeholder rows while it runs, or that it failed. */
export function searchStatusSection({ isPending, hasFailed }: { isPending: boolean; hasFailed: boolean }): { title: string; items: CommandPaletteItem[] }[] {
    if (hasFailed) {
        const label = <span role="alert"><span className="text-fail">The search did not answer.</span> Change the text to try again.</span>;

        return [{ title: 'Threads', items: [{ id: 'search-failed', label, disabled: true, onSelect: ignore }] }];
    }
    if (!isPending) {
        return [];
    }

    return [
        {
            title: 'Threads',
            items: ['w-72', 'w-52', 'w-60'].map((width, index) => ({
                id: `search-pending-${index}`,
                label: (
                    <span className="flex items-start gap-2.5">
                        <span aria-hidden className="mt-0.5 size-3.5 rounded-pill bg-hair" />
                        <span aria-hidden className="flex h-9 flex-col justify-center gap-2">
                            <span className={`block h-2 max-w-[60vw] rounded-chip bg-hair ${width}`} />
                            <span className="block h-2 w-32 rounded-chip bg-hair" />
                        </span>
                        {index === 0 ? <span className="sr-only" role="status">Searching</span> : null}
                    </span>
                ),
                disabled: true,
                onSelect: ignore,
            })),
        },
    ];
}
