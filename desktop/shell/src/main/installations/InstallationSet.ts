import type { Installation, InstallationsAnswer } from '../quick/QuickLink';

/** The installations Yak Quick knows, which one the window shows, and what changed with each answer. */
export class InstallationSet {
    private installations: Installation[] = [];
    private defaultId: string | null = null;
    private activeId: string | null = null;

    get active(): string | null {
        return this.activeId;
    }

    get all(): Installation[] {
        return this.installations;
    }

    get(id: string | null): Installation | null {
        return id === null ? null : (this.installations.find((installation) => installation.id === id) ?? null);
    }

    /** The installation whose origin the url shares, if any. */
    forOrigin(url: string): Installation | null {
        try {
            const origin = new URL(url).origin;
            return this.installations.find((installation) => new URL(installation.url).origin === origin) ?? null;
        } catch {
            return null;
        }
    }

    /** An error answer changes nothing: an unreachable Yak Quick does not remove installations. */
    apply(answer: InstallationsAnswer): { added: string[]; removed: string[] } {
        if ('error' in answer) {
            return { added: [], removed: [] };
        }
        const before = new Set(this.installations.map((installation) => installation.id));
        const after = new Set(answer.installations.map((installation) => installation.id));
        this.installations = answer.installations;
        this.defaultId = after.has(answer.defaultInstallation ?? '') ? answer.defaultInstallation : null;
        if (this.activeId === null || !after.has(this.activeId)) {
            this.activeId = this.defaultId ?? answer.installations[0]?.id ?? null;
        }
        return {
            added: [...after].filter((id) => !before.has(id)),
            removed: [...before].filter((id) => !after.has(id)),
        };
    }

    /** False when the id is not known. */
    switchTo(id: string): boolean {
        if (this.get(id) === null) {
            return false;
        }
        this.activeId = id;
        return true;
    }
}

/** Installations whose tabs, saved tabs and stored data go: the ones just removed and any id still in use that is no longer listed. */
export function goneInstallations(removed: string[], knownIds: string[], inUseIds: (string | null)[]): string[] {
    const gone = new Set(removed);
    for (const id of inUseIds) {
        if (id !== null && !knownIds.includes(id)) gone.add(id);
    }
    return [...gone];
}
