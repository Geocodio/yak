export type TemplateKey = 'ci-run-time' | 'flaky-tests' | 'security-advisories' | 'weekly-digest' | 'thread-retro';

/** A start for the describe box. `text` is what a person might write; Yak reads the repositories and draws the rest. */
export type Template = { key: TemplateKey; label: string; hint: string; text: string };

export const TEMPLATES: Template[] = [
    {
        key: 'ci-run-time',
        label: 'CI run-time',
        hint: 'Chips away at a CI that keeps getting slower',
        text: 'Our CI keeps getting slower. Measure the slowest jobs, and keep chipping away at them, one idea at a time.',
    },
    {
        key: 'flaky-tests',
        label: 'Flaky tests',
        hint: 'Finds tests that fail and then pass on a re-run',
        text: 'Some of our tests fail and then pass on a re-run. Find the flaky ones and fix them, without skipping or retrying them.',
    },
    {
        key: 'security-advisories',
        label: 'Security advisories',
        hint: 'Fixes a dependency with a known advisory',
        text: 'Tell me when one of our dependencies has a security advisory, and fix it with the smallest update that clears it.',
    },
    {
        key: 'weekly-digest',
        label: 'Weekly digest',
        hint: 'What was merged and what is stuck',
        text: 'Every Friday afternoon, sum up what we merged this week and which pull requests are stuck, and tell me.',
    },
    {
        key: 'thread-retro',
        label: 'Thread retro',
        hint: 'Learns from threads that went the wrong way',
        text: 'Look back at the threads Yak worked on this week. Tell me where it got stuck or went the wrong way, and what we could add to AGENTS.md to help it next time.',
    },
];

/** The placeholder of the describe box, and the line under it. */
export const DESCRIBE_PLACEHOLDER = 'Our CI keeps getting slower';
export const MIN_LENGTH = 3;
export const MAX_LENGTH = 2000;

/** Whether the box holds enough to send. */
export function canDraw(text: string, isBusy: boolean): boolean {
    return !isBusy && text.trim().length >= MIN_LENGTH && text.length <= MAX_LENGTH;
}

/** How many characters are left, shown only when it is close. */
export function charactersLeft(text: string): number | null {
    return text.length > MAX_LENGTH - 200 ? MAX_LENGTH - text.length : null;
}
