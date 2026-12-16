/** Error messages whose key matches none of the given field names (or their dotted children), so no field shows them. */
export function unclaimedErrors(errors: Record<string, string>, fields: string[]): string[] {
    return Object.entries(errors)
        .filter(([key]) => !fields.some((field) => key === field || key.startsWith(`${field}.`)))
        .map(([, message]) => message);
}
