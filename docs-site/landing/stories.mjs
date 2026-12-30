// Scenes are made-up data in the shape of the real Yak screens and system.
const pick = (name, items) => `<div class="pick" data-pick><div class="tabs" role="group" aria-label="${name}">${items.map(([label], i) => `<button type="button" data-tab="${i}" aria-pressed="${i === 0}">${label}</button>`).join('')}</div>${items.map(([, html], i) => `<div data-pane="${i}"${i ? ' hidden' : ''}>${html}</div>`).join('')}</div>`;
const msg = (who, text, cls = '') => `<div class="msg ${cls}"><b>${who}</b><p>${text}</p></div>`;
const win = (title, body, cls = '') => `<div class="win ${cls}"><div class="bar"><span>${title}</span></div><div class="body">${body}</div></div>`;
const term = (title, body) => win(title, `<pre>${body}</pre>`, 'term');
const steps = items => `<ol class="steps">${items.map(([a, b]) => `<li><b>${a}</b>${b ? `<span>${b}</span>` : ''}</li>`).join('')}</ol>`;
const st = (text, tone = '') => `<span class="st ${tone}">${text}</span>`;
const rows = items => `<div class="rows">${items.map(([a, b]) => `<div>${a}<span>${b}</span></div>`).join('')}</div>`;
const kv = items => `<dl class="kv">${items.map(([a, b]) => `<div><dt>${a}</dt><dd>${b}</dd></div>`).join('')}</dl>`;
const list = items => `<ul class="plain">${items.map(i => `<li>${i}</li>`).join('')}</ul>`;
const flow = items => `<div class="flow">${items.map(([a, b, c, cls = '']) => `<div class="node ${cls}"><b>${a}</b><p>${b}</p>${c ? `<code>${c}</code>` : ''}</div>`).join('<i aria-hidden="true"></i>')}</div>`;

export const stories = [
{ id: 'sandboxes', slides: [
  { title: 'A thread holds one piece of work', text: 'A bug, a question or a feature. The conversation, the machine it runs on, the branch and the pull request all belong to the same thread.',
    hood: 'A thread is one Claude session, on one Claude account. Each message you send starts a turn in that session, so Yak keeps the full context.',
    scene: win('Add a CSV export to orders', msg('You', 'Add a CSV export to the orders page.', 'you') + msg('Yak', 'The page has an Export button now. Large files are made in the background, so 10,000 orders do not slow the page down.') + kv([['Sandbox', '<code>yak-thread-4812</code>'], ['Branch', '<code>yak/orders-csv-export</code>'], ['Pull request', '#214']])) },
  { title: 'New sandboxes are copies of a snapshot', text: 'The environment is built once per repository and saved as a template. Every thread starts from a copy, with images pulled, packages installed and the database migrated.',
    hood: 'ZFS copies are copy-on-write. A new sandbox shares every block with the template and only stores what it changes, so a copy takes about two seconds and almost no disk.',
    scene: `<div class="win" data-clone><div class="bar"><span>Disk blocks</span></div><div class="body"><div class="clone"><code>yak-tpl-storefront</code><div class="blocks">${'<i class="own"></i>'.repeat(16)}</div></div><div data-clones></div><div class="legend"><span><i class="own"></i>Template</span><span><i></i>Shared</span><span><i class="new"></i>Changed by the thread</span></div></div></div><div class="act"><button type="button" class="tool" data-clone-button>Start a thread</button><span data-say role="status">One template, no threads yet.</span></div>` },
  { title: 'Yak works out the setup itself', text: 'Add a repository and Yak finds out how to run it. It then opens a pull request with the configuration, so the setup is reviewed and versioned like any other code.',
    hood: 'When setup succeeds, that sandbox is snapshotted and becomes the template. A change to <code>.yak/setup.sh</code> on the default branch builds a new one.',
    scene: win('Setup of acme/storefront', steps([['Read the project', 'README, CLAUDE.md, docker-compose.yml'], ['Build the environment', 'Start services, install packages, migrate and seed'], ['Verify it', 'Start the dev server and run the test suite'], ['Open a pull request', '<code>.yak/config.yml</code> and <code>.yak/preview.yml</code>']])) },
  { why: true, title: 'Sandboxes are temporary, threads are not', text: 'An idle sandbox gives back its resources step by step. A new message brings the thread back from any stage.',
    hood: 'Claude’s session is stored encrypted outside the sandbox and the code is in git. That is enough to rebuild a removed sandbox from the template.',
    scene: pick('Stage', [['Working', 'Running', 'ok', 'In use', 'In use', 'Handled right away'], ['Idle', 'Paused', '', 'Kept, frozen', 'Kept', 'Continues where it was, within seconds'], ['After 30 minutes', 'Stopped', '', 'Released', 'Kept', 'Boots the same sandbox'], ['After 3 days', 'Removed', '', 'Released', 'Released', 'New copy, same branch and conversation']].map(([l, s, t, m, d, n]) => [l, win('yak-thread-4812', kv([['State', st(s, t)], ['Memory', m], ['Disk', d], ['Your next message', n]]))])) },
  { why: true, title: 'Credentials stay out of the sandbox', text: 'The sandbox only holds a placeholder. A proxy on the host swaps it for the real credential when a request leaves.',
    hood: 'A placeholder only works for one thread and from one sandbox address. A network rule also keeps it away from the rest of the host and from private networks.',
    scene: flow([['Sandbox', 'Claude sends a request with a placeholder', 'yakph-9f2c…'], ['Auth proxy on the host', 'Checks the thread and the address, then swaps it', 'yak-broker', 'hot'], ['Anthropic API', 'Receives the real credential', '']]) + `<p class="cap">Also never in a sandbox: the GitHub App key, and Yak’s own database and Redis.</p>` },
]},
{ id: 'channels', slides: [
  { title: 'Answers return to the same place', text: 'Questions, progress and the finished pull request are posted where the work started. In Slack, a reply continues the same thread.',
    hood: 'Everything is also on the thread page in Yak, whichever tool it came from.',
    scene: win('#dev', msg('Yak', 'Should the export include archived orders?') + msg('You', 'Yes, include them.', 'you') + msg('Yak', 'Done. The pull request is open, with a walkthrough and a preview link.')) },
  { title: 'It also handles work that is not code', text: 'Yak can research a question, or read and update the tools you have connected. The result is an answer with links, not a pull request.',
    hood: 'Connections use MCP. Yak lists its plan and asks first when a request touches more than three items, deletes something, or posts where others see it.',
    scene: win('Example requests', list(['Is there an issue for slow exports? If not, file one.', 'Which errors started after yesterday’s release?', 'Turn this thread into an issue for the platform team.', 'How do refunds work for yearly plans?'])) },
  { why: true, title: 'Channels carry messages, threads do the work', text: 'Every tool leads to the same kind of thread. You can start in Slack, go on in the app and finish on GitHub, without losing context.',
    hood: 'Each channel is a small driver that turns an event into a task. A task runs as a turn in a thread, and follow-ups join the thread that is still open.',
    scene: flow([['Slack message', 'You mention Yak', ''], ['Task', 'The channel driver finds the person and the repository', '', 'hot'], ['Turn in a thread', 'Runs in the sandbox', 'yak-thread-4812'], ['Reply', 'Posted to the same Slack thread', '']]) },
]},
{ id: 'reviews', slides: [
  { title: 'Risky changes also get a deep review', text: 'The fast review posts first and never waits. Any one of these conditions starts a deep review after it.',
    hood: 'Tests, docs and generated files do not count as changed lines. Each repository lists its risky areas in <code>.yak/risk-profile.yml</code>.',
    scene: `<div class="win" data-decide><div class="bar"><span>Pull request #214</span></div><div class="body"><div class="ticks">${['The fast review found a must-fix', 'The fast review asked for a closer look', '1,000 or more changed lines of code', 'Touches a risky area, such as billing'].map(t => `<label><input type="checkbox">${t}</label>`).join('')}</div><div class="outcome"><span class="on">Fast review</span><span data-deep>Deep review</span></div><p class="note" data-say role="status">The fast review is enough.</p></div></div>` },
  { title: 'A deep review is a team of specialists', text: 'Each specialist looks for one kind of defect. A lead agent merges what they find and tries to prove every point, most severe first.',
    hood: 'The merged list is a union, not a vote. A defect that only one specialist found still counts until it has been tested.',
    scene: `<div class="win"><div class="body"><h3>Always run</h3><div class="spec">${[['Logic', 'Wrong results and wrong state'], ['Security', 'Missing checks, unsafe input'], ['Tests', 'Tests that prove nothing'], ['Conventions', 'The rules of the repository']].map(([a, b]) => `<span><b>${a}</b>${b}</span>`).join('')}</div><h3>Run when the change needs them</h3><div class="spec soft">${[['Data', 'Migrations that lock or destroy'], ['Deployment', 'Old and new code side by side'], ['Compatibility', 'Callers that were not updated'], ['Performance', 'N+1 queries, slow requests']].map(([a, b]) => `<span><b>${a}</b>${b}</span>`).join('')}</div></div></div>` },
  { title: 'Yak fixes what it can and asks the rest', text: 'When a thread holds the pull request, Yak fixes clear findings and reviews the fix. You get the questions that the code cannot answer.',
    hood: 'The loop ends when nothing is left, or after eight rounds. Nits never start a round on their own.',
    scene: win('Review of #214', rows([[st('Fixed', 'ok'), 'Empty export crashes'], [st('Fixed', 'ok'), 'Test passes without the change'], [`<span class="st hot" data-row>Question</span>`, 'Should archived orders be in the file?']]) + `<div class="answers" data-answer><button type="button" class="tool">Include them</button><button type="button" class="tool">Leave them out</button></div><p class="note" data-say role="status">1 question for you</p>`) },
  { why: true, title: 'A person decides to merge', text: 'Yak never merges on its own. Ask it to, and it merges with your GitHub account once the checks pass.',
    hood: 'The merge is tied to the commit you saw. A new comment, review or commit from somebody else pauses it, and Yak asks you again.',
    scene: win('Add a CSV export to orders', rows([[st('Done', 'ok'), 'Review, nothing open'], [st('Done', 'ok'), 'Checks passed'], [`<span class="st hot" data-row>Waiting</span>`, 'Your decision']]) + `<div class="answers" data-merge><button type="button" class="app-button">Merge</button></div><p class="note" data-say role="status">Ready to merge</p>`) },
]},
{ id: 'previews', slides: [
  { title: 'Private to the team by default', text: 'Opening a preview requires a Yak sign-in. A public link opens a single preview to people without an account.',
    hood: 'A public link ends after 7 days unless you choose another time, up to 30 days. You can revoke it sooner. Previews of private threads cannot be shared this way.',
    scene: pick('Access', [
      ['Default', win('Who can open it', rows([[st('Opens', 'ok'), 'Teammates who are signed in to Yak'], [st('Sign-in page'), 'Everybody else']]))],
      ['With a public link', win('Who can open it', rows([[st('Opens', 'ok'), 'Teammates who are signed in to Yak'], [st('Opens', 'ok'), 'Anyone with the link, until it ends']]))]]) },
  { title: 'Idle previews hibernate', text: 'Previews stop after 15 minutes without traffic, and the next request starts them again.',
    hood: 'By default, at most six previews run at once. When a seventh is opened, the one that was used least recently makes room.',
    scene: win('Life of a preview', steps([['The pull request opens', 'Yak creates the container, in up to 2 minutes'], ['15 minutes without a visitor', 'It hibernates and only uses disk'], ['Somebody opens it', 'Awake in 5 to 15 seconds'], ['The pull request closes, or 7 days without a visitor', 'It is removed']])) },
  { why: true, title: 'The recipe lives in the repository', text: 'How to start the app is written in one file on the default branch. A fix to that file reaches every preview.',
    hood: 'A pull request that changes the recipe is previewed with its own copy, so the change proves itself before it merges.',
    scene: term('.yak/preview.yml', `port: 8000\nhealth_probe_path: /up\ncold_start: |\n  cd /workspace\n  docker compose up -d\n  php artisan serve`) },
]},
{ id: 'proof', slides: [
  { title: 'Yak tests the change in a browser', text: 'Before it records anything, Yak opens the app and goes through the change step by step. Problems it finds are fixed first.',
    hood: 'This is a separate turn after the pull request opens. Yak gets up to three rounds to fix what it finds before it records.',
    scene: win('Checking the export', steps([['Open Orders, choose Export', ''], ['Problem found', 'The file has no header row'], ['Fixed', 'One commit, tests pass'], ['Try again', 'The file opens with the right columns'], ['Record the walkthrough', '']])) },
  { title: 'Reviewers find it on the pull request', text: 'The video and the screenshots are in the description, and the deployment is linked on the same page.',
    hood: '',
    scene: win('Add a CSV export to orders #214', `<div class="attach"><div class="thumb video"><b>Walkthrough</b><span>0:38</span></div><div class="thumb"><b>Before</b></div><div class="thumb"><b>After</b></div></div>${rows([[st('Passed', 'ok'), 'Tests and checks'], [st('Live', 'ok'), 'View deployment']])}`) },
  { why: true, title: 'It says what it did not show', text: 'The video closes with a recap. If part of the request is not on film, the recap names it, so a video never suggests more than it proves.',
    hood: 'Refactors, dependency updates and changes to tests or docs get no video. Tests and CI cover those.',
    scene: win('Recap card', `<b class="big">Export on Orders</b>${rows([[st('Shown', 'ok'), 'Export button on the page'], [st('Shown', 'ok'), 'A file with 10,000 orders'], [st('Not shown', 'fail'), 'A shop with no orders yet']])}`) },
]},
{ id: 'teleport', slides: [
  { title: 'From your computer to Yak', text: 'One command in the Claude Code session hands it over. The work continues in a sandbox, also when the computer is off.',
    hood: 'You can add an instruction. It becomes the first message that Yak sends to Claude in the sandbox.',
    scene: term('claude, ~/code/storefront', `<s>&gt;</s> /yak:yak teleport "finish the export"\n\n<s>  Pushed the branch\n  Uploaded the session</s>\n<u class="good">  Yak has the thread.</u>\n<u class="good">  This session is now read-only.</u>`) },
  { title: 'From Yak to your computer', text: 'This works for any thread, also one that began with a Slack message or a Sentry alert. Claude Code opens with the full conversation.',
    hood: 'If the checkout has changes, Yak offers to stash them or to apply the thread in a new git worktree.',
    scene: term('zsh, ~/code/storefront', `<s>$</s> yak teleport 4812\n\n<s>  Saved the work in the sandbox\n  Pushed the branch</s>\n<u class="good">  Thread 4812 is now on this computer.</u>\n<s>  Starting claude --resume</s>`) },
  { title: 'Code goes through git, the session through Yak', text: 'Uncommitted changes travel in a work-in-progress commit. Files that look like secrets stay where they are.',
    hood: 'Secrets are recognised by file name only, such as <code>.env</code> or <code>*.pem</code>. Yak does not read their contents to decide.',
    scene: win('What moves', `<div class="lanes"><div><b>Branch and changes</b><span>through GitHub</span></div><div><b>Conversation and memory</b><span>through Yak</span></div><div><b>Subagents that still run</b><span>paused, then continued</span></div><div class="stay"><b>.env files and keys</b><span>stay</span></div><div class="stay"><b>Running app and database</b><span>stay</span></div></div>`) },
  { why: true, title: 'One owner at a time', text: 'A thread belongs to your computer or to Yak, never to both. The other side is read-only until you move it back.',
    hood: 'Your checkout is only fast-forwarded, never merged or rebased. Failed checks and comments that arrive meanwhile are held for when the thread returns.',
    scene: win('Thread 4812', kv([['Your computer', st('Owner', 'ok') + ' You and Claude Code work here'], ['Yak', st('Read-only') + ' Runs no turns'], ['Waiting for Yak', '1 failed check, 2 comments']])) },
]},
{ id: 'automations', slides: [
  { title: 'Four kinds of triggers', text: 'A time, an event in a connected tool, a call from another tool, or a number that crosses a limit.',
    hood: 'Metric checks run without an agent. Yak only starts a thread when the rule is met, once for each incident.',
    scene: pick('Trigger', [
      ['Schedule', 'Every weekday at 8:30', 'List pull requests that wait for a review, oldest first'],
      ['GitHub', 'A pull request is merged', 'Check that the docs still match, and open a fix if not'],
      ['Linear', 'An issue is created', 'Look for duplicates and add missing details'],
      ['Sentry', 'A resolved error comes back', 'Find the change that caused it and propose a fix'],
      ['Webhook', 'Another tool calls its address', 'Turn the payload into a short report'],
      ['Metric', 'Signups drop by 30%', 'Find out what changed and tell the team'],
    ].map(([l, when, what]) => [l, win('Automation', kv([['When', when], ['Yak does', what]]))])) },
  { title: 'Describe it in a sentence', text: 'Yak turns the sentence into a draft with every setting filled in. Nothing runs until the draft is turned on.',
    hood: 'An automation is for you alone or for the team. A private one runs on your Claude account, a team one on a shared account.',
    scene: `<div class="win" data-draft><div class="body"><p class="typed">Tell me every Monday which issues have not moved in 5 days</p>${kv([['Starts', 'Mondays at 8:30'], ['Yak does', 'Finds issues with no update in 5 days'], ['Tells', 'Only you']])}<div class="row"><span data-say role="status">Draft. Nothing runs yet.</span><button type="button" class="app-button" data-on aria-pressed="false">Turn on</button></div></div></div>` },
  { title: 'Four automations are built in', text: 'They work for the whole team from the start. An admin can turn each one off, or limit it to some repositories.',
    hood: 'They open pull requests like any other thread, so a person still reviews and merges.',
    scene: win('Built in', `<div class="jobs">${[['Fix CI failures', 'When the default branch fails'], ['Fix flaky tests', 'Every 2 hours, from the CI logs'], ['Fix new Sentry issues', 'When an alert fires'], ['Repair broken previews', 'When a preview does not start']].map(([a, b]) => `<div><span><b>${a}</b>${b}</span>${st('On', 'ok')}</div>`).join('')}</div>`) },
  { why: true, title: 'Silent by default, read-only by default', text: 'A run with nothing to report opens no thread and tells nobody. To change something in a connected tool, an automation needs your permission for that tool.',
    hood: 'Two failed runs in a row pause the automation. Data that a webhook sends is treated as outside data, never as an instruction.',
    scene: win('Error rate watch, last 24 runs', `<div class="strip" role="img" aria-label="24 runs: 22 had nothing to report, 2 found something">${Array.from({ length: 24 }, (_, i) => `<i${[13, 14].includes(i) ? ' class="hit"' : ''}></i>`).join('')}</div>${rows([[st('22 runs'), 'Nothing to report, nobody told'], [st('2 runs', 'hot'), 'Found the same problem, one thread']])}`) },
]},
{ id: 'apps', slides: [
  { title: 'Yak for Mac keeps threads in tabs', text: 'The whole of Yak in its own window. A dot on a tab shows that a thread needs you.',
    hood: 'Tabs go to sleep after ten minutes to free memory. They stay awake while a thread works, or while you have unsent text.',
    scene: `<div class="win mac"><div class="bar"><div class="mtabs"><span class="on">Order export</span><span>Rate limits<u></u></span><span>Checkout test</span></div></div><div class="body">${msg('Yak', 'The export is ready to review. The preview is live and the walkthrough is on the pull request.')}${msg('You', 'Use the smaller button size, then open it for review.', 'you')}</div></div>` },
  { why: true, title: 'One interface, thin native shells', text: 'The apps show the same pages as the browser. A new feature reaches all of them with one deploy.',
    hood: 'Native code only does what a web page cannot, such as the global shortcut, push notifications and widgets.',
    scene: win('Where each part lives', kv([['Web app', 'Threads, reviews, previews, automations'], ['Mac', 'Global shortcut, menu bar, tabs'], ['iPhone and iPad', 'Push, Live Activities, widgets, share sheet']])) },
]},
];
