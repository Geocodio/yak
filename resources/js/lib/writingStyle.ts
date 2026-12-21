/**
 * Reads a Claude Code output style file: the `name` of its front matter, and the instructions after it. Yak writes the
 * front matter itself, so the text keeps only the instructions.
 */
export function readOutputStyle(content: string): { name: string | null; text: string } {
    const normalized = content.replaceAll(/\r\n?/g, '\n').trim();
    const match = /^---\n([\s\S]*?)\n---(?:\n|$)/.exec(normalized);

    if (match === null) {
        return { name: null, text: normalized };
    }

    const name = /^name:\s*["']?(.*?)["']?\s*$/m.exec(match[1])?.[1] ?? '';

    return { name: name === '' ? null : name, text: normalized.slice(match[0].length).trim() };
}
