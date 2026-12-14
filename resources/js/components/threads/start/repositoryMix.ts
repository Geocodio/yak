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
