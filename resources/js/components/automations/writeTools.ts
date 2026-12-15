/** A tool that changes something in a connection, as the allow list offers it. `name` is `slug.tool`. */
export type WriteTool = { name: string; label: string; connection: string };

export type WriteFilter = 'all' | 'allowed' | string;

export type WriteSection = {
    connection: string;
    allowedCount: number;
    total: number;
    tools: { name: string; label: string; isAllowed: boolean; isRemoving: boolean }[];
};

/** `Slack (Mathias)` reads as `Slack` where space is short. */
export function shortConnectionName(connection: string): string {
    return connection.replace(/\s*\(.*\)\s*$/, '') || connection;
}

/** The label under its connection's heading: `Slack send message` in Slack is `Send message`. */
export function labelUnder(label: string, connection: string): string {
    const prefix = `${shortConnectionName(connection).toLowerCase()} `;

    if (!label.toLowerCase().startsWith(prefix) || label.length === prefix.length) {
        return label;
    }
    const rest = label.slice(prefix.length);

    return rest[0].toUpperCase() + rest.slice(1);
}

/** Whether the tool takes something away: these get a mark so they are not ticked by accident. */
export function isRemoving(label: string): boolean {
    return /^(delete|remove|retire|unshare|archive|merge|cancel)\b/i.test(label);
}

/** What the tool acts on, without its verb: tools on the same thing sort together. */
function objectOf(label: string): string {
    return label.split(' ').slice(1).join(' ').toLowerCase();
}

/** The tools to show, by connection, matching the search and the filter, sorted by what they act on. */
export function writeSections(tools: WriteTool[], allowed: string[], query: string, filter: WriteFilter): WriteSection[] {
    const words = query.trim().toLowerCase();
    const connections = [...new Set(tools.map((tool) => tool.connection))];

    return connections
        .filter((connection) => filter === 'all' || filter === 'allowed' || filter === connection)
        .map((connection) => {
            const ofConnection = tools.filter((tool) => tool.connection === connection);
            const shown = ofConnection
                .map((tool) => ({ name: tool.name, label: labelUnder(tool.label, connection), isAllowed: allowed.includes(tool.name) }))
                .filter((tool) => (words === '' || tool.label.toLowerCase().includes(words)) && (filter !== 'allowed' || tool.isAllowed))
                .sort((a, b) => objectOf(a.label).localeCompare(objectOf(b.label)) || a.label.localeCompare(b.label))
                .map((tool) => ({ ...tool, isRemoving: isRemoving(tool.label) }));

            return { connection, allowedCount: ofConnection.filter((tool) => allowed.includes(tool.name)).length, total: ofConnection.length, tools: shown };
        })
        .filter((section) => section.tools.length > 0);
}

/** One line for what is allowed: `Linear 2, Slack 1`, or null when nothing is. */
export function allowedSummary(tools: WriteTool[], allowed: string[]): string | null {
    const parts = [...new Set(tools.map((tool) => tool.connection))]
        .map((connection) => [connection, tools.filter((tool) => tool.connection === connection && allowed.includes(tool.name)).length] as const)
        .filter(([, count]) => count > 0)
        .map(([connection, count]) => `${shortConnectionName(connection)} ${count}`);

    return parts.length > 0 ? parts.join(', ') : null;
}
