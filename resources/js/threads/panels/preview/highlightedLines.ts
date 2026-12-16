/** Splits highlighted HTML into lines, closing the spans open at each line end and opening them again on the next line, so every line is balanced markup. */
export function highlightedLines(html: string): string[] {
    const lines: string[] = [];
    const open: string[] = [];
    let line = '';

    for (const token of html.split(/(<span[^>]*>|<\/span>|\n)/)) {
        if (token === '\n') {
            lines.push(line + '</span>'.repeat(open.length));
            line = open.join('');
        } else {
            if (token.startsWith('<span')) {
                open.push(token);
            } else if (token === '</span>') {
                open.pop();
            }
            line += token;
        }
    }

    lines.push(line);

    return lines;
}
