/** The page the shell loads: the YAK_SHELL_URL override, else a blank page. */
export function resolveAppUrl(): string {
    return (process.env.YAK_SHELL_URL ?? 'about:blank').replace(/\/+$/, '');
}

/** URL a new tab opens on. */
export function homeUrl(): string {
    const url = resolveAppUrl();
    return url === 'about:blank' ? url : `${url}/`;
}
