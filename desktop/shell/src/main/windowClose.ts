/** On macOS the window hides when it is closed and shows again on activate; a quitting app closes it for real. */
export function decideWindowClose(isQuitting: boolean, platform: string): 'hide' | 'close' {
    return platform === 'darwin' && !isQuitting ? 'hide' : 'close';
}
