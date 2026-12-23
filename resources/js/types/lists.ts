/** How a person arranged a list page: up to two levels of groups, and the columns they hid. */
export type ListArrangement = { group: string | null; subgroup: string | null; hidden: string[] };
