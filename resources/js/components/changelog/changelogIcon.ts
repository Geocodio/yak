import {
    Bell, Bot, CalendarClock, Eye, FileText, Gauge, GitBranch, GitPullRequest, LaptopMinimal, LayoutPanelTop, Lightbulb, Link, ListChecks, Lock, Mail,
    MessageCircleQuestion, Play, RefreshCw, Search, ShieldCheck, Sparkles, Terminal, Users, WandSparkles, Workflow, Zap,
    type LucideIcon,
} from 'lucide-react';

/** The icons an entry may name, mirroring App\Support\Changelog\ChangelogIcons::ALLOWED. */
const ICONS: Record<string, LucideIcon> = {
    'sparkles': Sparkles, 'layout-panel-top': LayoutPanelTop, 'lock': Lock, 'link': Link, 'git-pull-request': GitPullRequest,
    'message-circle-question': MessageCircleQuestion, 'bell': Bell, 'mail': Mail, 'zap': Zap, 'search': Search, 'shield-check': ShieldCheck,
    'users': Users, 'git-branch': GitBranch, 'eye': Eye, 'play': Play, 'file-text': FileText, 'bot': Bot, 'calendar-clock': CalendarClock,
    'gauge': Gauge, 'terminal': Terminal, 'workflow': Workflow, 'wand-sparkles': WandSparkles, 'list-checks': ListChecks, 'refresh-cw': RefreshCw, 'laptop-minimal': LaptopMinimal, 'lightbulb': Lightbulb,
};

export function changelogIcon(name: string | null): LucideIcon {
    return (name !== null && ICONS[name]) || Sparkles;
}
