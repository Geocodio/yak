/** The first letters of the first and the last word of a name, `?` without a name: the same rule as `User::initialsOf()` on the server. */
export function personInitials(name: string): string {
    const words = name.split(/\s+/).filter((word) => word !== '');

    return [...words.slice(0, 1), ...words.slice(1).slice(-1)].map((word) => word.charAt(0).toUpperCase()).join('') || '?';
}
