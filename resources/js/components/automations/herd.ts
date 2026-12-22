import type { TemplateGroup } from './templateList.ts';

/** The yaks: one for each kind of work, `plain` for work that fits none of them, and `sleep` for an automation that is not on. */
export type YakKind = TemplateGroup | 'plain' | 'sleep';

const BUILT_IN: Record<string, TemplateGroup> = { 'ci-failure': 'health', 'flaky-test': 'health', sentry: 'reliability', 'preview-repair': 'reliability', 'tune-pr-reviews': 'yak' };

/** The words that tell the kind of work, the most telling kinds first. */
const WORDS: [TemplateGroup, RegExp][] = [
    ['yak', /\b(yak|threads?|automations?|review rules|agents\.md|learn)\b/i],
    ['campaigns', /\b(migrat\w+|coverage|mutation|performance|benchmarks?|accessibility|copy rules)\b/i],
    ['user', /\b(users?|onboarding|sign up|docs|readme|guides?|known answers|api contract)\b/i],
    ['reliability', /\b(slow endpoints?|postmortems?|incidents?|outages?|errors?|failure rehearsal|cloud|bill|costs?|permissions?|previews?)\b/i],
    ['health', /\b(ci|tests?|security|advisor\w+|dependenc\w+|upgrades?|flags?|dead code|todos?|logs?|lint|clean ?up)\b/i],
    ['team', /\b(digest|releases?|changelog|support|backlog|issues?|mockups?|sum up|summary|report)\b/i],
];

/**
 * Which yak does the work. The name says it best; the prompt helps when the name says nothing.
 * shortcut: the kind is read from words, so a name can get an odd yak; save the kind with the automation when people want to pick one.
 */
export function yakFor(work: { name: string; prompt?: string; builtIn: string | null }): YakKind {
    if (work.builtIn !== null) {
        return BUILT_IN[work.builtIn] ?? 'plain';
    }

    return [work.name, work.prompt ?? ''].flatMap((text) => WORDS.filter(([, words]) => words.test(text)).map(([kind]) => kind))[0] ?? 'plain';
}
