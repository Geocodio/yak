import type { SettingsNavSection } from '@geocodio/console-ui';
import { Activity, BarChart3, Bell, Bot, Code2, Database, DollarSign, FileText, Gauge, GitPullRequestArrow, Heart, IdCard, Inbox, KeyRound, MessageSquare, MonitorSmartphone, Palette, Plug, Puzzle, Rocket, ScrollText, SlidersHorizontal, Type, User, Users, Vault, Video as VideoIcon } from 'lucide-react';
import { createElement } from 'react';
import { analytics, channels, costs, deployments, health, prompts, prReviews, repos, skills, system, usage } from '@/routes';
import { index as connections } from '@/routes/connections';
import { edit as profileEdit } from '@/routes/profile';
import { agentsMd, claudeAccounts, datasetLogins, devices, limits, look, notifications, onePassword, people, prReview, sshKeys, video } from '@/routes/settings';
import { show as automations } from '@/routes/settings/automations';
import { log as threadLog } from '@/routes/threads';

export type SettingsSlug = 'profile' | 'look' | 'notifications' | 'claude-accounts' | 'devices' | 'ssh-keys' | '1password' | 'agents-md' | 'prompts' | 'skills' | 'connections' | 'video' | 'repositories' | 'pr-reviews' | 'pr-review' | 'deployments' | 'people' | 'channels' | 'limits' | 'dataset-logins' | 'automations' | 'analytics' | 'costs' | 'usage' | 'health' | 'system' | 'thread-log';

const icon = (component: typeof User) => createElement(component, { size: 15 });

/**
 * Every page of Settings, in the order of the list. Each page has an icon of its own. The search matches labels and
 * keywords; a row is a section of the page, and its `id` is the element that the page scrolls to.
 */
export const SETTINGS_SECTIONS: SettingsNavSection[] = [
    {
        title: 'Account',
        items: [
            {
                slug: 'profile',
                href: profileEdit.url(),
                label: 'Profile',
                icon: icon(User),
                description: 'Your name, email addresses, GitHub account and Slack direct messages.',
                keywords: ['name', 'email'],
                rows: [
                    { id: 'profile-slack', label: 'Slack direct messages' },
                    { id: 'profile-new-threads', label: 'New threads start as', keywords: ['private', 'team', 'visibility'] },
                    { id: 'profile-email-to-yak', label: 'Email to Yak', keywords: ['forward', 'address'] },
                    { id: 'profile-github', label: 'GitHub account' },
                    { id: 'profile-delete', label: 'Delete account' },
                ],
            },
            {
                slug: 'look',
                href: look.url(),
                label: 'Look',
                icon: icon(Palette),
                description: 'The colors and the font. It is the same on all your devices, and your teammates keep their own.',
                keywords: ['appearance', 'colors'],
                rows: [
                    { id: 'look-theme-heading', label: 'Theme' },
                    { id: 'look-every-heading', label: 'Light or dark, and font', keywords: ['mode'] },
                ],
            },
            {
                slug: 'notifications',
                href: notifications.url(),
                label: 'Notifications',
                icon: icon(Bell),
                description: 'Yak can tap your phone or desktop when a thread needs you, but not for the thread you have open.',
                keywords: ['push', 'phone'],
                rows: [
                    { id: 'events-heading', label: 'What to push' },
                    { id: 'devices-heading', label: 'Your devices' },
                    { id: 'install-section', label: 'Install Yak as an app' },
                ],
            },
            {
                slug: 'claude-accounts',
                href: claudeAccounts.url(),
                label: 'Claude accounts',
                icon: icon(IdCard),
                description: 'The Claude accounts Yak runs sessions on.',
                keywords: ['subscription', 'login', 'token'],
                rows: [
                    { id: 'fallback-heading', label: 'Fallback for team work' },
                    { id: 'routing-heading', label: 'Routing' },
                    { id: 'awake-heading', label: 'Awake share', keywords: ['sandboxes'] },
                ],
            },
            {
                slug: 'devices',
                href: devices.url(),
                label: 'Devices',
                icon: icon(MonitorSmartphone),
                description: 'The computers, phones and Mac apps paired with Yak.',
                keywords: ['login', 'token', 'phone'],
                rows: [
                    { id: 'add-computer', label: 'Add a computer', keywords: ['teleport', 'install', 'cli'] },
                ],
            },
            {
                slug: 'ssh-keys',
                href: sshKeys.url(),
                label: 'SSH keys',
                icon: icon(KeyRound),
                description: 'The keys that can open a shell in the sandboxes of threads you drive.',
                keywords: ['terminal', 'public key'],
                rows: [
                    { id: 'ssh-github-heading', label: 'From your GitHub account' },
                    { id: 'ssh-extra-heading', label: 'Extra keys' },
                    { id: 'ssh-config-heading', label: 'Set up your computer', keywords: ['config'] },
                ],
            },
            {
                slug: '1password',
                href: onePassword.url(),
                label: '1Password',
                icon: icon(Vault),
                description: 'The vault Yak may ask you for keys from.',
                keywords: ['key', 'secret', 'password', 'token', 'vault', 'credentials'],
            },
        ],
    },
    {
        title: 'Agent',
        items: [
            {
                slug: 'agents-md',
                href: agentsMd.url(),
                label: 'AGENTS.md',
                icon: icon(FileText),
                description: 'Rules Yak follows in every thread, so you don\'t have to repeat them. It works like the CLAUDE.md or AGENTS.md on your computer.',
                keywords: ['claude.md', 'instructions', 'rules', 'memory', 'preferences'],
                rows: [
                    { id: 'writing-style', label: 'Your writing style' },
                ],
            },
            {
                slug: 'prompts',
                href: prompts.url(),
                label: 'Prompts',
                icon: icon(Type),
                description: 'The prompt templates Yak builds sessions from.',
                keywords: ['templates'],
            },
            {
                slug: 'skills',
                href: skills.url(),
                label: 'Skills',
                icon: icon(Puzzle),
                description: 'Skills installed for Yak sessions.',
                keywords: ['plugins', 'marketplace'],
            },
            {
                slug: 'connections',
                href: connections.url(),
                label: 'Connections',
                icon: icon(Plug),
                description: 'Tools and data Yak can read in your threads.',
                keywords: ['mcp', 'sign in', 'tools', 'sensitive'],
                rows: [
                    { id: 'legacy-servers-title', label: 'Servers outside connections' },
                ],
            },
            {
                slug: 'video',
                href: video.url(),
                label: 'Video walkthroughs',
                icon: icon(VideoIcon),
                description: 'How the walkthrough attached to every PR looks. Changes apply to the next render.',
                keywords: ['theme'],
                rows: [
                    { id: 'video-colors', label: 'Colors' },
                    { id: 'video-fonts', label: 'Fonts' },
                    { id: 'video-logo', label: 'Logo' },
                    { id: 'video-voiceover', label: 'Voiceover' },
                ],
            },
        ],
    },
    {
        title: 'Code',
        items: [
            {
                slug: 'repositories',
                href: repos.url(),
                label: 'Repositories',
                icon: icon(Code2),
                description: 'The repositories Yak works in.',
                keywords: ['repos', 'github'],
            },
            {
                slug: 'pr-reviews',
                href: prReviews.url(),
                label: "Yak's comments",
                icon: icon(MessageSquare),
                description: 'The comments Yak left on pull requests, and how people reacted to them.',
                keywords: ['comments', 'suggestions', 'reviewer'],
            },
            {
                slug: 'pr-review',
                href: prReview.url(),
                label: 'Check rules',
                icon: icon(GitPullRequestArrow),
                description: 'When a pull request gets a deep check, and which specialists run it. Only admins see this page. A repository can override these on its own Yak checks settings.',
                keywords: ['pr review', 'deep review', 'review rules', 'deep check', 'specialists', 'threshold', 'models'],
            },
            {
                slug: 'deployments',
                href: deployments.url(),
                label: 'Deployments',
                icon: icon(Rocket),
                description: 'The branch previews Yak serves, and their state.',
                keywords: ['previews', 'branches'],
            },
        ],
    },
    {
        title: 'Workspace',
        items: [
            {
                slug: 'people',
                href: people.url(),
                label: 'People',
                icon: icon(Users),
                description: 'Who can sign in to this Yak, and who is an admin.',
                keywords: ['admin', 'role', 'members'],
            },
            {
                slug: 'channels',
                href: channels.url(),
                label: 'Channels',
                icon: icon(Inbox),
                description: 'Slack, Linear, Sentry, and email inputs.',
                keywords: ['slack', 'linear', 'sentry', 'email', 'drone'],
            },
            {
                slug: 'limits',
                href: limits.url(),
                label: 'Limits',
                icon: icon(SlidersHorizontal),
                description: 'How much Yak runs at once, how long things are kept, and how much it may spend. Only admins see this page. Changes apply to the next sandbox, task or cleanup run.',
                keywords: ['capacity', 'memory', 'cap'],
                rows: [
                    { id: 'limits-sandboxes', label: 'Sandboxes' },
                    { id: 'limits-sub-threads', label: 'Sub-threads' },
                    { id: 'limits-previews', label: 'Previews' },
                    { id: 'limits-spend', label: 'Tasks and spend', keywords: ['budget', 'money'] },
                    { id: 'limits-reviews', label: 'Yak checks', keywords: ['pr reviews', 'review'] },
                    { id: 'limits-retention', label: 'Keeping data', keywords: ['retention', 'cleanup'] },
                    { id: 'limits-sidebar', label: 'Sidebar' },
                ],
            },
            {
                slug: 'dataset-logins',
                href: datasetLogins.url(),
                label: 'Dataset logins',
                icon: icon(Database),
                description: 'What the download commands of datasets sign in with. Yak encrypts each value and never shows it again. Only admins see this page.',
                keywords: ['data', 'secret', 'password', 'token', 'credentials'],
            },
            {
                slug: 'automations',
                href: automations.url(),
                label: 'Automation limits',
                icon: icon(Bot),
                description: 'The limits that automations follow, and when you get your daily digest of them.',
                keywords: ['automations', 'guardrails', 'ceilings', 'digest'],
            },
        ],
    },
    {
        title: 'Insights',
        items: [
            {
                slug: 'analytics',
                href: analytics.url(),
                label: 'Analytics',
                icon: icon(BarChart3),
                description: 'How Yak performs over time.',
                keywords: ['statistics', 'charts'],
                rows: [
                    { id: 'analytics-funnel', label: 'Funnel' },
                    { id: 'analytics-throughput', label: 'Throughput' },
                    { id: 'analytics-time-to-pr', label: 'Time to PR', keywords: ['latency'] },
                    { id: 'analytics-slowest-runs', label: 'Slowest runs' },
                    { id: 'analytics-failures', label: 'Failures', keywords: ['errors'] },
                    { id: 'analytics-webhooks', label: 'Webhooks' },
                    { id: 'analytics-review-quality', label: 'Check quality', keywords: ['review quality'] },
                ],
            },
            {
                slug: 'costs',
                href: costs.url(),
                label: 'Costs',
                icon: icon(DollarSign),
                description: 'What the work of Yak costs, by day, week or month.',
                keywords: ['spend', 'budget', 'money', 'billing'],
            },
            {
                slug: 'usage',
                href: usage.url(),
                label: 'Usage',
                icon: icon(Gauge),
                description: 'How close each Claude account is to its limits.',
                keywords: ['limits', 'quota'],
                rows: [
                    { id: 'now-heading', label: 'Right now' },
                    { id: 'breakdown-heading', label: 'Where usage goes' },
                    { id: 'history-heading', label: 'Last 5 weeks', keywords: ['history'] },
                ],
            },
            {
                slug: 'health',
                href: health.url(),
                label: 'Health',
                icon: icon(Heart),
                description: 'Whether everything Yak depends on works. Yak checks in the background and shows the last answer while it checks again.',
                keywords: ['status', 'checks'],
            },
            {
                slug: 'system',
                href: system.url(),
                label: 'System',
                icon: icon(Activity),
                description: 'The servers, requests, traces and logs of this Yak.',
                keywords: ['servers', 'traces', 'logs', 'telemetry', 'queues', 'errors', 'disk'],
            },
            {
                slug: 'thread-log',
                href: threadLog.url(),
                label: 'Thread log',
                icon: icon(ScrollText),
                description: 'Every thread, whoever started it.',
                keywords: ['tasks', 'history'],
            },
        ],
    },
];

/** Settings pages only admins can open; the list hides them for members. */
const ADMIN_ONLY_SLUGS = ['people', 'limits', 'dataset-logins', 'pr-review'];

/** Sections that only admins see on a page that everyone can open. */
const ADMIN_ONLY_ROWS = ['awake-heading'];

export function settingsSectionsFor(isAdmin: boolean): SettingsNavSection[] {
    if (isAdmin) {
        return SETTINGS_SECTIONS;
    }

    return SETTINGS_SECTIONS.map((section) => ({
        ...section,
        items: section.items
            .filter((item) => !ADMIN_ONLY_SLUGS.includes(item.slug))
            .map((item) => ({ ...item, rows: item.rows?.filter((row) => !ADMIN_ONLY_ROWS.includes(row.id)) })),
    }));
}
