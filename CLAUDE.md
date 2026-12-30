<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

The Laravel Boost guidelines are specifically curated by Laravel maintainers for this application. These guidelines should be followed closely to ensure the best experience when building Laravel applications.

## Foundational Context

This application is a Laravel application and its main Laravel ecosystems package & versions are below. You are an expert with them all. Ensure you abide by these specific packages & versions.

- php - 8.5
- laravel/fortify (FORTIFY) - v1
- laravel/framework (LARAVEL) - v13
- laravel/prompts (PROMPTS) - v0
- laravel/socialite (SOCIALITE) - v5
- livewire/flux (FLUXUI_FREE) - v2
- livewire/livewire (LIVEWIRE) - v4
- larastan/larastan (LARASTAN) - v3
- laravel/boost (BOOST) - v2
- laravel/mcp (MCP) - v0
- laravel/pail (PAIL) - v1
- laravel/pint (PINT) - v1
- laravel/sail (SAIL) - v1
- pestphp/pest (PEST) - v4
- phpunit/phpunit (PHPUNIT) - v12
- tailwindcss (TAILWINDCSS) - v4

## Skills Activation

This project has domain-specific skills available. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

- `fortify-development` — ACTIVATE when the user works on authentication in Laravel. This includes login, registration, password reset, email verification, two-factor authentication (2FA/TOTP/QR codes/recovery codes), profile updates, password confirmation, or any auth-related routes and controllers. Activate when the user mentions Fortify, auth, authentication, login, register, signup, forgot password, verify email, 2FA, or references app/Actions/Fortify/, CreateNewUser, UpdateUserProfileInformation, FortifyServiceProvider, config/fortify.php, or auth guards. Fortify is the frontend-agnostic authentication backend for Laravel that registers all auth routes and controllers. Also activate when building SPA or headless authentication, customizing login redirects, overriding response contracts like LoginResponse, or configuring login throttling. Do NOT activate for Laravel Passport (OAuth2 API tokens), Socialite (OAuth social login), or non-auth Laravel features.
- `laravel-best-practices` — Apply this skill whenever writing, reviewing, or refactoring Laravel PHP code. This includes creating or modifying controllers, models, migrations, form requests, policies, jobs, scheduled commands, service classes, and Eloquent queries. Triggers for N+1 and query performance issues, caching strategies, authorization and security patterns, validation, error handling, queue and job configuration, route definitions, and architectural decisions. Also use for Laravel code reviews and refactoring existing Laravel code to follow best practices. Covers any task involving Laravel backend PHP code patterns.
- `socialite-development` — Manages OAuth social authentication with Laravel Socialite. Activate when adding social login providers; configuring OAuth redirect/callback flows; retrieving authenticated user details; customizing scopes or parameters; setting up community providers; testing with Socialite fakes; or when the user mentions social login, OAuth, Socialite, or third-party authentication.
- `fluxui-development` — Use this skill for Flux UI development in Livewire applications only. Trigger when working with <flux:*> components, building or customizing Livewire component UIs, creating forms, modals, tables, or other interactive elements. Covers: flux: components (buttons, inputs, modals, forms, tables, date-pickers, kanban, badges, tooltips, etc.), component composition, Tailwind CSS styling, Heroicons/Lucide icon integration, validation patterns, responsive design, and theming. Do not use for non-Livewire frameworks or non-component styling.
- `livewire-development` — Use for any task or question involving Livewire. Activate if user mentions Livewire, wire: directives, or Livewire-specific concepts like wire:model, wire:click, wire:sort, or islands, invoke this skill. Covers building new components, debugging reactivity issues, real-time form validation, drag-and-drop, loading states, migrating from Livewire 3 to 4, converting component formats (SFC/MFC/class-based), and performance optimization. Do not use for non-Livewire reactive UI (React, Vue, Alpine-only, Inertia.js) or standard Laravel forms without Livewire.
- `pest-testing` — Use this skill for Pest PHP testing in Laravel projects only. Trigger whenever any test is being written, edited, fixed, or refactored — including fixing tests that broke after a code change, adding assertions, converting PHPUnit to Pest, adding datasets, and TDD workflows. Always activate when the user asks how to write something in Pest, mentions test files or directories (tests/Feature, tests/Unit, tests/Browser), or needs browser testing, smoke testing multiple pages for JS errors, or architecture tests. Covers: test()/it()/expect() syntax, datasets, mocking, browser testing (visit/click/fill), smoke testing, arch(), Livewire component tests, RefreshDatabase, and all Pest 4 features. Do not use for factories, seeders, migrations, controllers, models, or non-test PHP code.
- `tailwindcss-development` — Always invoke when the user's message includes 'tailwind' in any form. Also invoke for: building responsive grid layouts (multi-column card grids, product grids), flex/grid page structures (dashboards with sidebars, fixed topbars, mobile-toggle navs), styling UI components (cards, tables, navbars, pricing sections, forms, inputs, badges), adding dark mode variants, fixing spacing or typography, and Tailwind v3/v4 work. The core use case: writing or fixing Tailwind utility classes in HTML templates (Blade, JSX, Vue). Skip for backend PHP logic, database queries, API routes, JavaScript with no HTML/CSS component, CSS file audits, build tool configuration, and vanilla CSS.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If the user doesn't see a frontend change reflected in the UI, it could mean they need to run `npm run build`, `npm run dev`, or `composer run dev`. Ask them.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

## Replies

- Be concise in your explanations - focus on what's important rather than explaining obvious details.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Always use `search-docs` before making code changes. Do not skip this step. It returns version-specific docs based on installed packages automatically.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.
- To check environment variables, read the `.env` file directly.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Use TitleCase for Enum keys: `FavoritePerson`, `BestLake`, `Monthly`.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== tests rules ===

# Test Enforcement

- Every change must be programmatically tested. Write a new test or update an existing test, then run the affected tests to make sure they pass.
- Run the minimum number of tests needed to ensure code quality and speed. Use `php artisan test --compact` with a specific filename or filter.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

## Vite Error

- If you receive an "Illuminate\Foundation\ViteException: Unable to locate file in Vite manifest" error, you can run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.

=== livewire/core rules ===

# Livewire

- Livewire allow to build dynamic, reactive interfaces in PHP without writing JavaScript.
- You can use Alpine.js for client-side interactions instead of JavaScript frameworks.
- Keep state server-side so the UI reflects it. Validate and authorize in actions as you would in HTTP requests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== pest/core rules ===

## Pest

- This project uses Pest for testing. Create tests: `php artisan make:test --pest {name}`.
- Run tests: `php artisan test --compact` or filter: `php artisan test --compact --filter=testName`.
- Do NOT delete tests without approval.

</laravel-boost-guidelines>

# Yak Project Conventions

## Project Structure

- `app/Channels/` -- one folder per integration channel; each contains the channel's entry class, drivers, webhook controllers, support classes, and health check
- `app/Channels/Contracts/` -- capability interfaces (InputDriver, NotificationDriver, CIDriver, CIBuildScanner)
- `app/Channels/ChannelRegistry.php` -- runtime lookup by channel name
- `app/Channels/Channel.php` -- interface each channel entry class implements
- `app/DataTransferObjects/` -- readonly DTOs with static factory methods
- `app/Enums/` -- TaskStatus (state machine), TaskMode, NotificationType
- `app/GitOperations.php` -- centralized git commands via Process facade
- `app/Http/Concerns/` -- HTTP traits (e.g. VerifiesWebhookSignature)
- `app/Http/Controllers/` -- grouped by area (`Tasks/`, `Repositories/`, `Deployments/`, `Settings/`, `PrReviews/`, plus top-level controllers for single-page areas); each returns `Inertia::render(...)`
- `app/Http/Requests/` -- Form Request classes per action, grouped by area
- `app/Http/Resources/` -- prop-shaping `*Data` classes whose docblock array shape is the source of truth for the matching TypeScript type
- `app/Jobs/` -- queued jobs; middleware in `app/Jobs/Middleware/`
- `app/Models/` -- Eloquent models; YakTask uses `$table = 'tasks'`
- `app/Services/` -- external API integrations and detection logic
- `app/YakPromptBuilder.php` -- Blade-based prompt rendering
- `resources/views/prompts/` -- Blade prompt templates
- `resources/js/pages/` -- Inertia pages, `<Area>/<Name>.tsx` matching the render name `Area/Name`
- `resources/js/components/` -- shared React components
- `resources/js/layouts/` -- persistent layouts (e.g. `AppLayout`, `SettingsLayout`)
- `resources/js/types/` -- TypeScript types per area, mirroring the PHP `*Data` array shapes
- `resources/js/routes` and `resources/js/actions` -- Wayfinder-generated typed route/action helpers; run `php artisan wayfinder:generate` after route changes, never hand-edit
- `docker/` -- production Docker config; root Dockerfile for builds

## Static checks

- CI runs these and fails on any error: `vendor/bin/pint --test`, `vendor/bin/phpstan analyse` (level 8 over `app/`, `bootstrap/`, `config/`, `database/`, `routes/`), `npx tsc --noEmit` (strict, plus no unused locals or parameters, no implicit returns, `override` required), and `npm run lint` (oxlint, with the React hooks rules)
- Fix the cause. Suppress an `exhaustive-deps` finding only when leaving the dependency out is deliberate, as `// oxlint-disable-next-line react-hooks/exhaustive-deps -- <why>`

## Test Patterns

- Read `tests/README.md` before you write or change a test: the rules, the tools that measure tests, and how to rewrite an area
- Run only the tests that cover your change, by file or `--filter`. CI runs the whole suite: it takes too long to run for every commit.
- Feature tests use `RefreshDatabase` globally (configured in `tests/Pest.php`)
- Put a check in the cheapest place that can fail for it:
  1. What the server sends or does: a feature test, with `assertInertia` (`Inertia\Testing\AssertableInertia`) for the props of a page
  2. A rule in TypeScript: a logic test, `*.test.mjs` beside the code, run with `node --test`. Move a rule out of a component into a `.ts` file to test it there
  3. What a page shows, or does on a click, a key, a live event or a narrow screen: a page test in `tests/Pages/`
  4. A complete journey of a person through the real server: a browser test in `tests/Browser/`. There are about 50; a detail of one screen never gets its own
- Page tests (`npm run test:pages`) open the real bundle in Playwright without PHP: the server's answers come from `tests/Fixtures/pages/*.json`. Build the bundle first with `npm run build:test`
  - `tests/Feature/Pages/*` save those pages from the real server and fail when its shape changes. `UPDATE_PAGE_FIXTURES=1 php artisan test tests/Feature/Pages` saves them again. One saved page per state that the server builds; small variants go in the `change` argument of `yak.open()`
  - `tests/Pages/support/yak.ts` is the fake server: `open`, `answer`, `sentTo`, `append` for a live event, `join` for a second person. `page.clock` moves the time
  - `tests/Pages/every-page.test.ts` checks every saved page in light, dark and phone width, with axe
  - `npm run test:pages:webkit` runs those checks and the phone tests in WebKit, the engine of the iPhone (`npx playwright install webkit` first). It finds faults that Chromium does not show
- Never wait for a time. Wait for the state: `expect(locator)` in page tests, an `assert…` step or `waitUntil…` helper in browser tests
- Browser tests use the Pest Browser plugin (Playwright) and target `data-testid` hooks. The tests of two people start Redis and Reverb themselves and need `redis-server` and the bundle of `npm run build:test`
- Use factories for model creation; check for existing states before manual setup
- `Process::fake()` patterns: specific patterns before wildcards
- `Http::fake()` with URL patterns for external API tests
- Webhook tests: use signature helpers (e.g. `signSlackPayload()`)

## Frontend

- Inertia 3 + React 19 + TypeScript on `@geocodio/console-ui` (Base UI + Tailwind v4)
- Icons come from `lucide-react` by default. Use `@tabler/icons-react` (outline icons only) as a fallback: for brand marks such as Sentry, GitHub or Slack, or when Lucide has no good icon. Brand marks are single-color line icons, never full-color logos.
- The Yak theme follows the OS unless a person fixed light or dark in their look; every other theme has one side. Colors come from tokens only, never from hex values in components. Ask `useIsDark()`, not `matchMedia`.
- Live updates use Inertia's `usePoll`; forms use `useForm`
- Markdown is rendered server-side and shown through the `Prose` component

## Private threads

A private thread is a personal preference, not a security boundary. It lets a person work with Claude without the whole team watching the conversation. Everyone in the organization is trusted, so treat its content as ordinary team information that is not on display, never as a secret or a credential. Use this when you design, build or review anything that touches thread visibility:

- Yak may use a private thread and mention it to the team: its title, its owner, a link to it, or what came out of it. This needs no redaction, warning or approval.
- Sharing is a normal, one-click step. Keep its wording neutral, and leave out risk warnings and extra confirmations.
- The owner decides who can open the conversation. Yak never switches a thread from private to shared without the owner knowing.
- When a feature is simpler or more useful if a teammate can see that a private thread exists, build it that way.

Three real boundaries are separate from this and stay strict: what reaches people outside the organization (see `docs/public-repos.md`), connections marked as sensitive data (see `docs/connections.md`), and repository access: nobody sees a thread, private or not, that works in a repository they cannot open on GitHub (see `ThreadAccess`).

Some current code and docs are stricter than this, for example by hiding the title of a private thread. That is not a precedent for new work. Loosen it when a task covers it, not as a side effect.

## Outside services

- A web request, Inertia page or shared prop never waits on GitHub, Linear, Slack, Sentry, Anthropic, Apple push or any outside HTTP API, or on slow local work (sandbox wake/start/stop, git push, `claude` CLI, session sync). It renders from cache or a loading state, queues a job, and the page picks up the result. Exceptions: fast sandbox file reads in the file browser (short timeout; an asleep sandbox answers "waking" and queues the wake) and the `pr-images` proxy (cached).
- Reads: `App\Services\Remote\RemoteRead::read($key, $freshSeconds, static fn () => ..., RemoteAudience::forUser|forRepository|forThread(...))` returns `{state, data, updatedAt, error}` for the page and queues `RefreshRemoteReadJob`. The fetcher must be a `static fn`. Jobs that already hold fresh data call `RemoteRead::put`. Never call the fetcher inline.
- Actions: the request calls `ActionRuns::start($subject, $kind, $user)` (a second click joins the pending run), queues a job, and the job calls `$run->heartbeat()`, `succeed()` or `fail()`. Pages receive `ActionRunData::for($run)`; a pending run silent for 2 minutes reads as failed. Never `dispatchSync` or call `->handle()` from a request.
- Pages: `FetchedSection`, `PendingAction` and `JobFailure` in `resources/js/components/async/`, and `useLiveProps({ channel: 'user.{id}' | 'repository.{id}' | null, props, isWaiting })` for live reloads. Thread pages reload on thread events already (`RemoteAudience::forThread` bumps the thread page revision).
- Test that the request makes no outside call (`Http::preventStrayRequests()`, `Queue::assertPushed`) and that the job does the work.

## Local development login

- Auth is Google-only. In a `local` environment, visit `/letmein` to sign in as the first user (creates one if none exists). Use it when you need to view a page in a browser during development; never in production.

## Two releases at once

- A migration must work with the previous release's code for one deploy: add a column in one release, drop or rename it a release later.
- Queued job classes and their constructor arguments must stay readable by both releases for one deploy.

## Do-Not-Touch List

- `phpstan-baseline.neon` -- never add entries; fix the error instead
- `docker/cbox-init/*.yaml`, `docker/run-logged.sh` -- production process config, do not modify without approval
- `.chief/` -- local working files, never commit

## Changelog

- A change a person using Yak sees gets an entry in `changelog/`. The rules are in the "Changelog" section of AGENTS.md.

## Writing about Yak

Yak is an end-to-end development tool. It works through whole issues, fixes and features: it reads the task, writes and tests the code, records a walkthrough, and opens a PR for human review. It also serves branch *preview* deployments. It never merges or deploys on its own, and never releases on its own initiative. It pushes the default branch or a new tag only when a person in the thread explicitly asks for that push and everyone who asked has write access to the repository. When writing any Yak copy (README, docs, landing pages, social posts, slides, PR descriptions, commit messages, marketing), describe its work with phrasings like "works the issue end to end", "develops the feature and opens a PR", "opens a PR for review", "serves a preview". Avoid:

- "does the first pass", "first draft", "drafts a PR", "paper cuts" -- Yak develops complete issues, fixes and features, not a starting point for someone else to finish
- "ships PRs", "ships code", "ships features" -- Yak stops at opening a PR; humans review and merge
- "deploys code", "deploys to production", "runs production", "replaces your deploy pipeline" -- Yak serves previews only, not production deploys
- "monitors production" -- Yak responds to Sentry alerts by opening PRs; it is not an SRE monitoring tool
- "while we sleep", "autonomous", "unattended" -- implies shipping without human review; "end-to-end" is fine when it describes the development work up to the PR

This is a deliberate positioning choice, not a limitation: PRs-for-review is the correct surface for an agent like this.
