/** One value to pick: of its section exactly one, or as many as the person likes. */
export type MenuChoice = {
    kind: 'choice';
    key: string;
    label: string;
    isPicked: boolean;
    onSelect: () => void;
    /** Close the menu after the pick. Without it the menu stays, so the person can pick more and see the list change. */
    closes?: boolean;
    count?: number;
    /** A quiet word after the label, such as "Team". */
    note?: string;
    isMono?: boolean;
    /** Work is going on behind this value now. */
    isWorking?: boolean;
    testId?: string;
};

export type MenuSubmenu = { kind: 'submenu'; key: string; label: string; value?: string; sections: MenuSection[]; isColumns?: boolean; testId?: string };

export type MenuAction = { kind: 'action'; key: string; label: string; onSelect: () => void; isDanger?: boolean; testId?: string };

export type MenuEntry = MenuChoice | MenuSubmenu | MenuAction;

export type MenuSection = { key: string; title?: string; picks?: 'one' | 'many'; entries: MenuEntry[] };

export type Option = Pick<MenuChoice, 'key' | 'label' | 'count' | 'isMono' | 'isWorking'>;

export function toggled<T>(picked: readonly T[], value: T): T[] {
    return picked.includes(value) ? picked.filter((item) => item !== value) : [...picked, value];
}

/** One field to filter on. A picked value that the list no longer offers stays in the menu, so it can be taken off. */
export function filterField({ key, label, options, picked, onChange, isSingle = false, testId = `filter-${key}` }: { key: string; label: string; options: Option[]; picked: string[]; onChange: (next: string[]) => void; isSingle?: boolean; testId?: string }): MenuSubmenu {
    const known = new Set(options.map((option) => option.key));
    const all = [...options, ...picked.filter((value) => !known.has(value)).map((value): Option => ({ key: value, label: value, count: 0 }))];
    const nameOf = (value: string) => all.find((option) => option.key === value)?.label ?? value;
    const choices = all.map((option): MenuChoice => ({
        kind: 'choice',
        ...option,
        isPicked: picked.includes(option.key),
        onSelect: () => onChange(isSingle ? [option.key] : toggled(picked, option.key)),
        testId: `${testId}-${option.key}`,
    }));
    const any: MenuChoice = { kind: 'choice', key: '__any__', label: 'Any', isPicked: picked.length === 0, onSelect: () => onChange([]), testId: `${testId}-any` };

    return {
        kind: 'submenu',
        key,
        label,
        value: picked.length === 0 ? 'Any' : picked.length === 1 ? nameOf(picked[0]) : `${picked.length} picked`,
        sections: [{ key: 'values', picks: isSingle ? 'one' : 'many', entries: isSingle ? [any, ...choices] : choices }],
        testId,
    };
}

/** The Filter entry: the fields, the filters that are only on or off, and a way to take all of them off. */
export function filterSubmenu({ fields, switches = [], active, onClear }: { fields: MenuSubmenu[]; switches?: MenuChoice[]; active: string[]; onClear: () => void }): MenuSubmenu {
    const sections: MenuSection[] = [{ key: 'fields', entries: fields }];

    if (switches.length > 0) {
        sections.push({ key: 'switches', picks: 'many', entries: switches });
    }
    if (active.length > 0) {
        sections.push({ key: 'clear', entries: [{ kind: 'action', key: 'clear', label: 'Clear filters', onSelect: onClear, testId: 'clear-filters' }] });
    }

    return { kind: 'submenu', key: 'filter', label: 'Filter', value: active.length === 0 ? 'None' : active.length === 1 ? active[0] : `${active.length} on`, sections, testId: 'view-filter' };
}

/** The Group entry: the first level on the left and, once there is one, the second level on the right. */
export function groupSubmenu<T extends string>({ options, group, subgroup, onChange }: { options: { key: T; label: string }[]; group: T | null; subgroup: T | null; onChange: (next: { group: T | null; subgroup: T | null }) => void }): MenuSubmenu {
    const labelOf = (key: T) => options.find((option) => option.key === key)?.label ?? key;
    const level = (name: 'group' | 'subgroup', picked: T | null, offered: { key: T; label: string }[], onPick: (key: T | null) => void): MenuChoice[] => [
        ...offered.map((option): MenuChoice => ({ kind: 'choice', key: option.key, label: option.label, isPicked: picked === option.key, onSelect: () => onPick(option.key), testId: `view-${name}-${option.key}` })),
        { kind: 'choice', key: 'none', label: 'None', isPicked: picked === null, onSelect: () => onPick(null), testId: `view-${name}-none` },
    ];
    const sections: MenuSection[] = [{ key: 'group', title: 'Group by', picks: 'one', entries: level('group', group, options, (key) => onChange({ group: key, subgroup: key === null || key === subgroup ? null : subgroup })) }];

    if (group !== null) {
        sections.push({ key: 'subgroup', title: 'Then by', picks: 'one', entries: level('subgroup', subgroup, options.filter((option) => option.key !== group), (key) => onChange({ group, subgroup: key })) });
    }

    return { kind: 'submenu', key: 'group', label: 'Group', value: group === null ? 'None' : [labelOf(group), ...(subgroup === null ? [] : [labelOf(subgroup).toLowerCase()])].join(', '), sections, isColumns: true, testId: 'view-group' };
}

export function sortSubmenu({ options, picked, onChange }: { options: Option[]; picked: string; onChange: (key: string) => void }): MenuSubmenu {
    return {
        kind: 'submenu',
        key: 'sort',
        label: 'Sort',
        value: options.find((option) => option.key === picked)?.label ?? 'Custom',
        sections: [{ key: 'sort', picks: 'one', entries: options.map((option) => ({ kind: 'choice', ...option, isPicked: option.key === picked, onSelect: () => onChange(option.key), testId: `view-sort-${option.key}` })) }],
        testId: 'view-sort',
    };
}

/** What a list shows of each row: the columns of a table, or the parts of a sidebar row. */
export function detailsSubmenu<T extends string>({ label, options, shown, onChange }: { label: string; options: { key: T; label: string }[]; shown: readonly T[]; onChange: (shown: T[]) => void }): MenuSubmenu {
    return {
        kind: 'submenu',
        key: 'details',
        label,
        value: `${options.filter((option) => shown.includes(option.key)).length} of ${options.length}`,
        sections: [{ key: 'details', picks: 'many', entries: options.map((option) => ({ kind: 'choice', ...option, isPicked: shown.includes(option.key), onSelect: () => onChange(toggled(shown, option.key)), testId: `view-detail-${option.key}` })) }],
        testId: 'view-details',
    };
}

/** The submenu that a path of keys leads to, or null when an entry on the way is gone. */
export function submenuAt(sections: MenuSection[], path: string[]): MenuSubmenu | null {
    let found: MenuSubmenu | null = null;

    for (const key of path) {
        const next = (found?.sections ?? sections).flatMap((section) => section.entries).find((entry) => entry.kind === 'submenu' && entry.key === key);
        if (next === undefined) {
            return null;
        }
        found = next as MenuSubmenu;
    }

    return found;
}
