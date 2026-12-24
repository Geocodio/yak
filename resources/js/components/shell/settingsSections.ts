import type { SettingsNavSection } from '@geocodio/console-ui';
import { Activity, Bell, Bot, FileText, Gauge, GitPullRequestArrow, Inbox, KeyRound, Monitor, Palette, Plug, Puzzle, Type, User, UserRound, Users, Vault, Video as VideoIcon } from 'lucide-react';
import { createElement } from 'react';
import { channels, prompts, skills, system } from '@/routes';
import { index as connections } from '@/routes/connections';
import { edit as profileEdit } from '@/routes/profile';
import { agentsMd, limits, look, notifications, onePassword, prReview, video } from '@/routes/settings';

export type SettingsSlug = 'profile' | 'look' | 'claude-accounts' | 'devices' | 'people' | 'ssh-keys' | '1password' | 'notifications' | 'agents-md' | 'prompts' | 'skills' | 'connections' | 'video' | 'channels' | 'limits' | 'pr-review' | 'automations' | 'system';

const icon = (component: typeof User) => createElement(component, { size: 15 });

/** Later tracks add their items here (Notifications, SSH keys and Devices under Account). */
export const SETTINGS_SECTIONS: SettingsNavSection[] = [
    {
        title: 'Account',
        items: [
            {
                slug: 'profile',
                href: profileEdit.url(),
                label: 'Profile',
                icon: icon(User),
                description: 'Update your name, email address, and Slack direct messages.',
                keywords: ['name', 'email'],
            },
            {
                slug: 'look',
                href: look.url(),
                label: 'Look',
                icon: icon(Palette),
                description: 'The colors and the font. It is the same on all your devices, and your teammates keep their own.',
                keywords: ['theme', 'dark', 'light', 'font', 'appearance', 'colors'],
            },
            {
                slug: 'claude-accounts',
                // Route owned by W1-ACCOUNTS, so the href is a literal rather than a Wayfinder import.
                href: '/settings/claude-accounts',
                label: 'Claude accounts',
                icon: icon(UserRound),
                description: 'The Claude accounts Yak runs sessions on.',
                keywords: ['subscription', 'login'],
            },
            {
                slug: 'devices',
                // Route owned by W2-DEVICES, so the href is a literal rather than a Wayfinder import.
                href: '/settings/devices',
                label: 'Devices',
                icon: icon(Monitor),
                description: 'The computers, phones and Mac apps paired with Yak.',
                keywords: ['teleport', 'login', 'token', 'phone'],
            },
            {
                slug: 'notifications',
                href: notifications.url(),
                label: 'Notifications',
                icon: icon(Bell),
                description: 'Yak can tap your phone or desktop when a thread needs you, but not for the thread you have open.',
                keywords: ['push', 'install', 'phone'],
            },
            {
                slug: 'ssh-keys',
                // Route owned by W3-SSH, so the href is a literal rather than a Wayfinder import.
                href: '/settings/ssh-keys',
                label: 'SSH keys',
                icon: icon(KeyRound),
                description: 'The keys that can open a shell in the sandboxes of threads you drive.',
                keywords: ['ssh', 'github', 'terminal', 'public key'],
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
                description: "Rules Yak follows in every thread, so you don't have to repeat them. It works like the CLAUDE.md or AGENTS.md on your computer.",
                keywords: ['claude.md', 'instructions', 'rules', 'memory', 'preferences', 'style'],
            },
            { slug: 'prompts', href: prompts.url(), label: 'Prompts', icon: icon(Type), description: 'The prompt templates Yak builds sessions from.' },
            { slug: 'skills', href: skills.url(), label: 'Skills', icon: icon(Puzzle), description: 'Skills installed for Yak sessions.' },
            { slug: 'connections', href: connections.url(), label: 'Connections', icon: icon(Plug), description: 'Tools and data Yak can read in your threads.', keywords: ['mcp', 'servers', 'sign in', 'tools', 'sensitive'] },
        ],
    },
    {
        title: 'Workspace',
        items: [
            {
                slug: 'video',
                href: video.url(),
                label: 'Video walkthroughs',
                icon: icon(VideoIcon),
                description: 'How the walkthrough attached to every PR looks. Changes apply to the next render.',
                keywords: ['theme', 'fonts', 'logo', 'voiceover'],
            },
            {
                slug: 'people',
                href: '/settings/people',
                label: 'People',
                icon: icon(Users),
                description: 'Who can sign in to this Yak, and who is an admin.',
                keywords: ['admin', 'role', 'members', 'users'],
            },
            { slug: 'channels', href: channels.url(), label: 'Channels', icon: icon(Inbox), description: 'Slack, Linear, Sentry, and email inputs.' },
            {
                slug: 'limits',
                href: limits.url(),
                label: 'Limits',
                icon: icon(Gauge),
                description: 'How much Yak runs at once, how long things are kept, and how much it may spend. Only admins see this page. Changes apply to the next sandbox, task or cleanup run.',
                keywords: ['capacity', 'sandboxes', 'budget', 'retention', 'memory', 'cap'],
            },
            {
                slug: 'pr-review',
                href: prReview.url(),
                label: 'PR review',
                icon: icon(GitPullRequestArrow),
                description: 'When a pull request gets a deep review, and which specialists run it. Only admins see this page. A repository can override these on its own PR review settings.',
                keywords: ['deep review', 'specialists', 'threshold', 'models'],
            },
            {
                slug: 'automations',
                href: '/settings/automations',
                label: 'Automations',
                icon: icon(Bot),
                description: 'The limits that automations follow, and when you get your daily digest of them.',
                keywords: ['guardrails', 'ceilings', 'digest', 'limits'],
            },
            { slug: 'system', href: system.url(), label: 'System', icon: icon(Activity), description: 'Health and logs of the Yak installation.' },
        ],
    },
];
