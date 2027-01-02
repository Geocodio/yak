/** Mirrors `PromptController::unusedVariables()`/`unknownVariables()` so the warning row updates on every keystroke, not just on page load. */
export function computeVariableWarnings(content: string, variables: string[]): { unused: string[]; unknown: string[] } {
    const unused = variables.filter((v) => !new RegExp(`\\$${v}\\b`).test(content));

    const found = new Set<string>();
    const echoPattern = /\{\{\s*\$([A-Za-z_][A-Za-z0-9_]*)\b|\{!!\s*\$([A-Za-z_][A-Za-z0-9_]*)\b/g;
    let m: RegExpExecArray | null;
    while ((m = echoPattern.exec(content)) !== null) {
        found.add(m[1] ?? m[2]);
    }
    // The template sets its own loop variables.
    const loops = new Set(Array.from(content.matchAll(/@for(?:each|else)\b.*\bas\s+(?:\$(\w+)\s*=>\s*)?\$(\w+)/g)).flatMap((loop) => [loop[1], loop[2]]));
    const unknown = Array.from(found).filter((v) => !variables.includes(v) && !loops.has(v));

    return { unused, unknown };
}
