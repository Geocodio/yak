export type RepositoryMix = {
    kind: 'private' | 'public' | 'mixed' | 'several_public';
    /** The first public repo, or null when there is none. */
    publicRepo: string | null;
};

/** Mirrors `RepositoryMix::arrange` on the server, which stays the authority: a public repo is alone, joins private ones as context, and never shares a thread with another public repo. */
export function repositoryMix(chosen: { repo: string; isPublic: boolean }[]): RepositoryMix {
    const publicRepos = chosen.filter((entry) => entry.isPublic);
    const publicRepo = publicRepos[0]?.repo ?? null;

    if (publicRepos.length > 1) {
        return { kind: 'several_public', publicRepo };
    }
    if (publicRepos.length === 0) {
        return { kind: 'private', publicRepo };
    }

    return { kind: chosen.length === 1 ? 'public' : 'mixed', publicRepo };
}

/**
 * The repo the thread really runs in, as `RepositoryMix::arrange` decides it: a public one that is picked first joins
 * the first private one as context. The account and model of the thread follow this one.
 */
export function leadingRepo(primary: string, chosen: { repo: string; isPublic: boolean }[]): string {
    const isPublicFirst = chosen.some((entry) => entry.repo === primary && entry.isPublic);

    return (isPublicFirst ? chosen.find((entry) => !entry.isPublic)?.repo : undefined) ?? primary;
}
