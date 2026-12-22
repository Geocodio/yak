import { Accessibility, Binoculars, BookOpenCheck, Braces, Dna, FileDiff, FlagOff, Footprints, Gauge, Inbox, KeyRound, ListChecks, ListTodo, MessagesSquare, Newspaper, PackageOpen, PencilRuler, ReceiptText, RotateCcw, ScrollText, ShieldAlert, Siren, SpellCheck, Sprout, Tag, Terminal, Timer, Turtle, Umbrella, Unplug, UserPlus, VolumeX, type LucideIcon } from 'lucide-react';

export type TemplateGroup = 'health' | 'campaigns' | 'user' | 'reliability' | 'team' | 'yak';

/** A start for the describe box. `text` is what a person might write; Yak reads the repositories and draws the rest. */
export type Template = { key: string; icon: LucideIcon; group: TemplateGroup; label: string; hint: string; text: string; when: string; needs: string | null };

export const TEMPLATE_GROUPS: { key: TemplateGroup; label: string }[] = [
    { key: 'health', label: 'Keep the code healthy' },
    { key: 'campaigns', label: 'Long campaigns' },
    { key: 'user', label: 'Act like a user' },
    { key: 'reliability', label: 'Reliability and cost' },
    { key: 'team', label: 'Keep the team in the loop' },
    { key: 'yak', label: 'Help Yak work better' },
];

/** The library of ideas. Each is generic, so it fits any team and any stack, and none repeats a job that is built into Yak. */
export const TEMPLATES: Template[] = [
    { key: 'ci-run-time', icon: Gauge, group: 'health', label: 'CI run-time', hint: 'Keeps chipping away at a CI that gets slower', when: 'Weekdays', needs: null, text: 'Our CI keeps getting slower. Measure the slowest jobs, and keep chipping away at them, one idea at a time.' },
    { key: 'security-advisories', icon: ShieldAlert, group: 'health', label: 'Security advisories', hint: 'Fixes a dependency with a known advisory', when: 'Daily', needs: null, text: 'Tell me when one of our dependencies has a security advisory, and fix it with the smallest update that clears it.' },
    { key: 'dependency-upgrades', icon: PackageOpen, group: 'health', label: 'Dependency upgrades', hint: 'Takes one major upgrade at a time and remembers what blocks it', when: 'Weekly', needs: null, text: 'Every week, take one major dependency upgrade we are behind on and do it. Remember what blocked an upgrade and which ones we said no to.' },
    { key: 'dead-code', icon: FlagOff, group: 'health', label: 'Stale flags and dead code', hint: 'Removes feature flags and code nothing uses, after asking', when: 'Monthly', needs: null, text: 'Once a month, find feature flags that are always on or always off, and code nothing calls anymore. Ask me before removing each one.' },
    { key: 'old-todos', icon: ListTodo, group: 'health', label: 'Old TODOs', hint: 'Fixes or deletes workarounds and TODOs older than a year', when: 'Monthly', needs: null, text: 'Find TODOs and workarounds older than a year. Fix the ones that still matter, and delete the rest with the reason.' },
    { key: 'log-noise', icon: VolumeX, group: 'health', label: 'Log noise', hint: 'Removes or demotes the log lines that say the least, most often', when: 'Weekly', needs: null, text: 'Find the log lines we write most often that help the least, and remove them or lower their level.' },
    { key: 'migration', icon: Footprints, group: 'campaigns', label: 'Migration, one step a day', hint: 'Moves one more area to the new pattern until none is left', when: 'Weekdays', needs: null, text: 'We are moving to a new pattern. Each weekday, move one more area over, and keep track of what is done, what is next and the traps you hit, until none is left.' },
    { key: 'coverage', icon: Umbrella, group: 'campaigns', label: 'Coverage climber', hint: 'Writes tests for the file that changes most and is tested least', when: 'Nightly', needs: null, text: 'Each night, find the file that changes most and is tested least, and write good tests for it.' },
    { key: 'mutation', icon: Dna, group: 'campaigns', label: 'Mutation hunter', hint: 'Writes the test that catches a change nothing caught', when: 'Nightly', needs: null, text: 'Run mutation testing on one module a night. Where a change to the code goes unnoticed by the tests, write the test that catches it.' },
    { key: 'performance', icon: Timer, group: 'campaigns', label: 'Performance ratchet', hint: 'Keeps a best time per benchmark and looks into anything slower', when: 'Nightly', needs: null, text: 'Keep the best time of each of our benchmarks. When one gets slower than its best, find the commit that did it and look into why.' },
    { key: 'accessibility', icon: Accessibility, group: 'campaigns', label: 'Accessibility sweep', hint: 'Fixes one kind of accessibility issue per run, across every page', when: 'Weekly', needs: null, text: 'Check every page for accessibility issues in light mode, dark mode and on a phone. Fix one kind of issue per run.' },
    { key: 'copy-rules', icon: SpellCheck, group: 'campaigns', label: 'Copy rules', hint: 'Checks the text people see against your writing rules', when: 'Weekly', needs: null, text: 'Read the text people see in the app against our writing rules, and fix what breaks them in small pull requests.' },
    { key: 'new-user', icon: UserPlus, group: 'user', label: 'First-day user', hint: 'Signs up on a preview, follows onboarding and reports each snag', when: 'Daily', needs: null, text: 'Every morning, sign up on a preview as a brand new user and follow onboarding in a browser. Tell me each moment of friction with a screenshot, and fix the clear ones.' },
    { key: 'docs-to-the-letter', icon: BookOpenCheck, group: 'user', label: 'Docs, to the letter', hint: 'Follows one guide exactly in a fresh sandbox and fixes what fails', when: 'Daily', needs: null, text: 'Each day, take one guide from our docs and do exactly what it says in a fresh sandbox. A step that fails becomes a fix in the docs or in the code.' },
    { key: 'known-answers', icon: ListChecks, group: 'user', label: 'Known answers', hint: 'Runs a fixed set of tricky inputs and flags any answer that changes', when: 'Nightly', needs: null, text: 'Keep a set of tricky inputs with their known answers. Run them every night and tell me when an answer changes, with the commit that changed it.' },
    { key: 'api-contract', icon: Braces, group: 'user', label: 'API contract', hint: 'Calls each public endpoint with the documented examples and flags changed shapes', when: 'Daily', needs: null, text: 'Call each public API endpoint with the examples from our docs, and tell me when a response no longer matches what the docs show.' },
    { key: 'readme-setup', icon: Terminal, group: 'user', label: 'README setup', hint: 'Sets the project up from scratch using only the README', when: 'Monthly', needs: null, text: 'Once a month, set the project up from scratch using only the README, and fix whatever the README got wrong.' },
    { key: 'docs-drift', icon: FileDiff, group: 'user', label: 'Docs drift', hint: 'Compares routes, config and settings with the docs', when: 'Weekly', needs: null, text: 'Compare our routes, config and settings with the docs, and fix the pages that no longer match.' },
    { key: 'slow-endpoints', icon: Turtle, group: 'reliability', label: 'Slow endpoints', hint: 'Looks into the slowest endpoints first, then fixes them', when: 'When a check finds one', needs: 'a metrics connection', text: 'When an endpoint gets slow, find out why first, then fix it. Remember the endpoints that are slow on purpose.' },
    { key: 'postmortem', icon: Siren, group: 'reliability', label: 'Postmortem', hint: 'Writes the timeline and cause when an error spike ends', when: 'When a spike ends', needs: 'an error tracker', text: 'When an error spike ends, write down the timeline and the cause, and start a fix for each thing we should change.' },
    { key: 'chaos', icon: Unplug, group: 'reliability', label: 'Failure rehearsal', hint: 'Breaks one dependency on a preview and reports what fell over', when: 'Weekly', needs: null, text: 'Once a week, make one dependency fail on a preview, like the cache, the queue or an outside API, and tell me what broke and how badly.' },
    { key: 'cloud-bill', icon: ReceiptText, group: 'reliability', label: 'Cloud bill', hint: 'Finds idle or oversized resources and proposes changes', when: 'Weekly', needs: 'cloud billing', text: 'Every week, read our cloud bill and usage, find idle or oversized resources, and propose changes. Ask me before changing anything.' },
    { key: 'permissions', icon: KeyRound, group: 'reliability', label: 'Permission probe', hint: 'Tries to get past permissions on a preview and fixes what it finds, privately', when: 'Nightly', needs: null, text: 'Each night, try to get past our permissions on a preview, like seeing data that belongs to someone else. Keep what you find private and fix it.' },
    { key: 'weekly-digest', icon: Newspaper, group: 'team', label: 'Weekly digest', hint: 'What was merged this week and what is stuck', when: 'Fridays', needs: null, text: 'Every Friday afternoon, sum up what we merged this week and which pull requests are stuck, and tell me.' },
    { key: 'support-themes', icon: MessagesSquare, group: 'team', label: 'Support themes', hint: 'Counts the themes in support messages and looks into growing ones', when: 'Weekly', needs: 'a support inbox', text: 'Every week, read our support messages and count the themes. When a theme grows, look into what causes it.' },
    { key: 'backlog', icon: Inbox, group: 'team', label: 'Backlog groomer', hint: 'Picks up small, old or duplicate issues', when: 'Weekly', needs: 'an issue tracker', text: 'Every week, go through our issues. Close duplicates, and fix the small ones that have waited longest.' },
    { key: 'release-notes', icon: Tag, group: 'team', label: 'Release notes', hint: 'Writes the changelog entry for what was merged, for a person to approve', when: 'Fridays', needs: null, text: 'Every Friday, write the changelog entry for what we merged this week, for me to approve.' },
    { key: 'request-mockup', icon: PencilRuler, group: 'team', label: 'Request to mockup', hint: 'Draws a mockup when a feature request gets enough votes', when: 'On an event', needs: 'an issue tracker', text: 'When a feature request gets enough votes, draw a mockup of it so the discussion starts from something we can see.' },
    { key: 'thread-retro', icon: RotateCcw, group: 'yak', label: 'Thread retro', hint: 'Learns from threads that went the wrong way', when: 'Weekly', needs: null, text: 'Look back at the threads Yak worked on this week. Tell me where it got stuck or went the wrong way, and what we could add to AGENTS.md to help it next time.' },
    { key: 'review-rules', icon: ScrollText, group: 'yak', label: 'Review rules', hint: 'Turns review comments that keep coming back into AGENTS.md rules', when: 'Weekly', needs: null, text: 'Find review comments we keep making on pull requests, and turn each one into a rule in AGENTS.md.' },
    { key: 'automation-gardener', icon: Sprout, group: 'yak', label: 'Automation gardener', hint: 'Points out automations whose work nobody merges, and limits always hit', when: 'Weekly', needs: null, text: 'Look at our other automations. Point out the ones whose work nobody merges, memories that contradict their prompt, and limits they always hit.' },
    { key: 'automation-spotter', icon: Binoculars, group: 'yak', label: 'Automation spotter', hint: 'Notices work people keep asking for by hand and proposes an automation', when: 'Weekly', needs: null, text: 'Notice work people keep asking Yak for by hand, and propose an automation for it.' },
];

/** The ideas of a group, or of all of them, whose name, hint or sentence holds every word of the search. */
export function findTemplates(search: string, group: TemplateGroup | null = null): Template[] {
    const words = search.toLowerCase().split(/\s+/).filter((word) => word !== '');

    return TEMPLATES.filter((template) => {
        const haystack = `${template.label} ${template.hint} ${template.text}`.toLowerCase();

        return (group === null || template.group === group) && words.every((word) => haystack.includes(word));
    });
}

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
