// @ts-check
import { defineConfig } from 'astro/config';
import starlight from '@astrojs/starlight';

// Deployed to https://geocodio.github.io/yak/: the "How Yak works" page, with the docs under docs/.
// If a custom domain is added later, set `site` to the bare domain and
// remove `base`.
const site = 'https://geocodio.github.io';
const base = '/yak';

export default defineConfig({
  site,
  base,
  trailingSlash: 'always',
  integrations: [
    starlight({
      title: 'Yak',
      description: 'Yak is a coding agent for your team. It takes work from Slack, Linear, Sentry, GitHub, email and the dashboard, runs Claude in an isolated sandbox, opens pull requests for human review and serves previews.',
      logo: {
        src: './src/assets/mascot.png',
        alt: 'Yak mascot',
        replacesTitle: false,
      },
      social: [
        { icon: 'github', label: 'GitHub', href: 'https://github.com/geocodio/yak' },
      ],
      favicon: '/favicon.png',
      head: [
        {
          tag: 'meta',
          attrs: { property: 'og:image', content: `${site}${base}/og-image.png` },
        },
        {
          tag: 'meta',
          attrs: { name: 'twitter:card', content: 'summary_large_image' },
        },
      ],
      lastUpdated: true,
      customCss: [
        './src/styles/yak-theme.css',
      ],
      components: {
        // Swap Starlight's default components for Yak-themed variants
        // when needed. Keeping overrides minimal for now — the design
        // tokens handle most of the visual identity.
      },
      sidebar: [
        {
          label: 'Start here',
          items: [
            { slug: 'docs', label: 'Overview' },
            { slug: 'docs/concepts' },
          ],
        },
        {
          label: 'Work with Yak',
          items: [
            { slug: 'docs/threads' },
            { slug: 'docs/projects' },
            { slug: 'docs/multi-repo' },
            { slug: 'docs/sub-threads' },
            { slug: 'docs/public-repos' },
            { slug: 'docs/previews' },
            { slug: 'docs/teleport' },
            { slug: 'docs/ssh' },
            { slug: 'docs/keys' },
            { slug: 'docs/cli' },
            { slug: 'docs/claude-accounts' },
            { slug: 'docs/notifications' },
            { slug: 'docs/mac-app' },
            { slug: 'docs/pr-review' },
            { slug: 'docs/video-walkthroughs' },
            { slug: 'docs/dashboard' },
            { slug: 'docs/ask-yak' },
            { slug: 'docs/automations' },
          ],
        },
        {
          label: 'Configure',
          items: [
            { slug: 'docs/channels' },
            { slug: 'docs/repositories' },
            { slug: 'docs/repo-config' },
            { slug: 'docs/datasets' },
            { slug: 'docs/connections' },
            { slug: 'docs/prompting' },
          ],
        },
        {
          label: 'Run Yak',
          items: [
            { slug: 'docs/setup' },
            { slug: 'docs/upgrading' },
            { slug: 'docs/operations' },
            { slug: 'docs/architecture' },
            { slug: 'docs/troubleshooting' },
          ],
        },
        {
          label: 'Contributing',
          items: [
            { slug: 'docs/development' },
          ],
        },
      ],
    }),
  ],
});
