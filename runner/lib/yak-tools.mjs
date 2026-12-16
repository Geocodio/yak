import { z } from 'zod';

export const TOOL_CALL_TIMEOUT_MS = 120000;

// What an ordinary piece of work uses. The other tools wait behind a tool search, which costs one extra model turn.
const LOADED_AT_START = ['update_steps', 'set_checklist', 'request_walkthrough', 'propose_plan'];

// In-process MCP server. Each tool call becomes a yak.tool_call line on stdout and waits for the
// matching tool_result command on stdin; an unanswered call resolves to an error after timeoutMs.
export function createYakTools({ write, timeoutMs = TOOL_CALL_TIMEOUT_MS, randomUuid = () => crypto.randomUUID(), tool, createSdkMcpServer }) {
  const pending = new Map();

  const textResult = (text, isError) => ({ content: [{ type: 'text', text }], ...(isError ? { isError: true } : {}) });

  const call = (name, input) => new Promise((resolve) => {
    const callId = randomUuid();
    const timer = setTimeout(() => {
      pending.delete(callId);
      resolve(textResult(`${name} timed out after ${timeoutMs} ms without an answer from Yak`, true));
    }, timeoutMs);
    timer.unref?.();
    pending.set(callId, { resolve, timer });
    write({ type: 'yak.tool_call', call_id: callId, tool: name, input });
  });

  const define = (name, description, shape) => ({ name, definition: tool(name, description, shape, (input) => call(name, input), { alwaysLoad: LOADED_AT_START.includes(name) }) });

  const tools = [
    define('spawn_thread', 'Start one sub-thread: a helper with a place of its own. Use it only when the work needs its own branch, another repository, its own pull request or its own preview. For parallel work in this checkout (research, exploring, building parts on the same branch), use your own Agent tool; for two or more pull requests side by side, use propose_plan. Kinds: `implement` gets its own sandbox and branch: without `repo` you merge its branch into yours when its result arrives, with `repo` (another repository) it opens its own pull request there. `mockup` gets its own sandbox and branch for design mockups and takes no `repo`. `research` is read-only with no branch or pull request, runs in the sandbox of this thread, and may take `repo` to look at another repository through a read-only checkout (without `repo` it sees the repositories of this thread). `general` is open-ended work without its own branch and takes no `repo`. To read another repository\'s code, start a `research` sub-thread with `repo`. The result of the sub-thread comes back to this thread as a message on its own. Do not wait or poll, and do not tell the person to go check it; end your reply and continue when the result arrives.', {
      name: z.string().describe('A short readable name in lowercase words joined by dashes, for example fix-dst-bug. It becomes the title of the sub-thread.'),
      brief: z.string(),
      kind: z.enum(['implement', 'mockup', 'research', 'general']).default('general'),
      model: z.string().optional(),
      effort: z.enum(['low', 'medium', 'high', 'xhigh', 'max']).optional(),
      repo: z.string().optional(),
    }),
    define('send_message', 'Send a message to another thread in this project.', { to: z.string(), text: z.string() }),
    define('list_threads', 'List the threads in this project.', {}),
    define('add_repository', 'Add a repository to this thread and work on it here. Use role changes when you will edit it: it gets its own branch and pull request. Use role context for one you only read.', { repo: z.string(), role: z.enum(['changes', 'context']).default('changes'), reason: z.string().optional() }),
    define('set_merge_order', 'Set the order to merge this thread\'s pull requests, first to merge first. List each repository once.', { repos: z.array(z.string()) }),
    define('request_refresh', 'Ask Yak to refresh this sandbox environment.', { reason: z.string().optional() }),
    define('raise_decision', 'Raise a decision for the team when a new request would undo or contradict a request another person completed in this thread. Nothing is changed until a person decides.', { first_request: z.string(), second_request: z.string(), reason: z.string() }),
    define('report_note_outcome', 'Report the outcome of one pinned note from a note set.', { note: z.number(), outcome: z.enum(['done', 'not_done']), summary: z.string() }),
    define('link_linear_issue', 'Link a Linear ticket to this thread. Call it right after you create a ticket for this work, or when the person names one.', { issue: z.string().describe('Identifier such as ENG-123, or the ticket link.'), created: z.boolean().describe('True when you created the ticket in this turn.') }),
    define('propose_plan', 'Split work into parts that two or more sub-threads do side by side, each with its own branch and pull request, in this thread\'s repository or another. Use it only when that is better than doing the work here: this thread can also change several repositories itself. Yak checks the plan and starts all parts at once, unless wait_for_approval is true; set that only when the person asked to see the plan first. The parts write all of that code, also in this thread\'s own repository; you stay free to talk. Call it again to correct a plan: while it waits for Start, send the whole list, because it replaces the old one. Once it runs, send every part that has not started and any new one; a part that runs keeps its brief and is never stopped, and merge_after may name it. Set needs_joint_test only when the parts must work together across repositories.', {
      headline: z.string().describe('The whole job in one short line.'),
      parts: z.array(z.object({
        key: z.string().describe('A short id for this part, such as api. merge_after names other parts by it. Keep the same key when you send the plan again.'),
        name: z.string().describe('One to three words for the card on the board, such as Export API.'),
        title: z.string().describe('What this part does, as one sentence a person reads on the board and at the top of the sub-thread.'),
        repo: z.string().describe('The repository this part changes, as owner/name.'),
        brief: z.string().describe('The full instructions. The sub-thread sees nothing else of this conversation, so name the goal, the files or pages, what the other parts provide, and how to check the result.'),
        model: z.string().optional().describe('haiku for small mechanical edits, sonnet for most work, opus for work that needs hard design or debugging. Leave it out for the default.'),
        effort: z.enum(['low', 'medium', 'high', 'xhigh', 'max']).optional().describe('Leave it out unless the part is unusually easy or hard.'),
        merge_after: z.array(z.string()).optional().describe('Keys of the parts whose pull requests must be merged before this one. It orders the merges only; all parts start at once.'),
        why: z.string().optional().describe('One line for the person on why this part merges after the others.'),
      })).min(1).max(12),
      wait_for_approval: z.boolean().optional().describe('Off by default. A correction keeps what the plan has.'),
      needs_joint_test: z.boolean().optional().describe('Off by default. A correction keeps what the plan has.'),
    }),
    define('update_steps', 'Show the person a short list of the steps of your work and where you are. Keep it when the work has more than three steps; skip it for small tasks. Send it in the same message as your other tool calls. Each call replaces the whole list (30 steps at most), so send every step each time with its state.', {
      steps: z.array(z.object({ title: z.string(), state: z.enum(['pending', 'active', 'done']) })).max(30),
    }),
    define('set_checklist', 'Set what the person should check before they merge, when the work is ready. Call it only when there is more than one pull request, or when a person must look at something that the pull request does not show by itself. Three items at most. Each item gets a button that goes to its target: preview, files, pull_request, walkthrough or question (use repo to name the repository).', {
      items: z.array(z.object({
        text: z.string(),
        target: z.enum(['preview', 'files', 'pull_request', 'walkthrough', 'question']),
        repo: z.string().optional(),
      })),
    }),
    define('report_joint_test', 'Report the result of the joint test of a plan, when Yak asked you to test all its pull requests together. passed is true only when the flow across the repositories worked; the summary says what you ran and, if it failed, what must change. When it failed, must_change has the key of each part that must change: exactly these parts go back to work. Do not call it for any other test.', {
      passed: z.boolean(),
      summary: z.string(),
      must_change: z.array(z.string()).optional().describe('The keys of the parts that must change. Empty when no part is to blame.'),
    }),
    define('request_walkthrough', 'Ask Yak to record a video walkthrough after the pull request opens. Call it once, after you commit a change that is visible in a browser. A separate turn records and the video goes into the description, so do not record one yourself. Do not call it for changes nobody can see.', { reason: z.string().optional() }),
    define('offer_choice', 'Show the person two finished designs side by side and let them pick. Make both first as shared files; path is the file name of each design. Use it only for two real alternatives that a person must look at to decide; for any other choice ask a question with options. After the call, end your reply. The pick (the first, the second, or a mix) comes back as that person\'s message.', {
      question: z.string(),
      first: z.object({ title: z.string(), path: z.string() }),
      second: z.object({ title: z.string(), path: z.string() }),
    }),
    define('find_threads', 'Find earlier threads in this project, for example to see whether the work was done before. Read only; you see only threads the person of this turn can open. query is a few words of the title, a pull request (its link or #123) or an issue key; every word must match, so use few. state is open, closed, failed or waiting. At most 20 results. Follow with read_thread for one result.', {
      query: z.string().optional().describe('Words in any order, a pull request as #123 or its URL, or an issue key such as ABC-12.'),
      state: z.enum(['open', 'closed', 'failed', 'waiting']).optional(),
      limit: z.number().int().min(1).max(20).optional(),
    }),
    define('read_thread', 'Read one thread that find_threads returned or the person named: its summary, its messages or its errors, cut at 32 KB. Read only. A private thread cannot be read unless everybody who sees this thread can also see it; then you get a short sentence instead.', {
      thread: z.string(),
      part: z.enum(['summary', 'messages', 'errors']).optional(),
    }),
    define('propose_automation', 'Draft an automation: work that Yak does again at a time, on a call from another tool, or when a check of a connection looks wrong. Use it when the person asks to keep an eye on something or to repeat a task. Nothing runs yet: the conversation shows a card, and a person turns it on there. Give schedule for time, and check for check. A check calls one read-only tool of a connection, reads one number from its answer at path, and compares it. tell lists the people to tell (email or name); without it only the person who turns it on is told. Call it again with the same name and every field to change a draft that is not turned on yet; only a person changes one that is on, on the Automations page.', {
      name: z.string(),
      what: z.string(),
      trigger: z.enum(['time', 'call', 'check']),
      schedule: z.object({
        every: z.enum(['hour', 'day', 'weekday', 'week', 'month']),
        at: z.string().regex(/^([01]\d|2[0-3]):[0-5]\d$/).default('09:00'),
        days_of_week: z.array(z.number().int().min(1).max(7)).min(1).optional().describe('For every week: the days, Monday is 1.'),
        day_of_month: z.number().int().min(1).max(28).optional(),
      }).optional(),
      timezone: z.string().optional().describe('An IANA time zone, only when the person named one. Without it the time is in their local time.'),
      check: z.object({
        connection: z.string(),
        tool: z.string(),
        arguments: z.record(z.string(), z.unknown()).default({}),
        path: z.string(),
        every_minutes: z.number().int().min(15).max(1440).default(60),
        rule: z.object({ kind: z.enum(['above', 'below', 'change']), value: z.number() }),
      }).optional(),
      repo: z.string().optional(),
      tell: z.array(z.string()).optional(),
    }),
    define('request_details', 'This thread works in a public repo, so private repositories, connections and other threads are off. When you need information from one of them, ask the person with this tool: source says where the information lives, needed says what you need from it. The person sees the request and answers in this thread. Then end your reply.', {
      source: z.string().describe('Where the information lives, in a few words.'),
      needed: z.string().describe('What you need from it.'),
    }),
    define('send_api_request', 'Send an HTTP request to the API of this thread\'s running app and read the answer. Yak starts the app when it is not running and waits up to 100 seconds. Use it to prove an API change: send the requests that cover the change before your first edit and the same names again after your last edit. Name each request by the behavior it shows, such as "rejects a bad order id" or "returns the new field". Yak compares the status of the answer with expected_status and shows the person the result; you do not need to judge it, but you read the status, headers and the first 32 KB of the body. The same name sends again and adds a response to the same request. keep true (the default) keeps the request in the list of the thread as evidence, at most 5 per turn; keep false only answers, to explore. shows lists up to 3 paths into a JSON answer, such as data.0.status, that the card shows the person. Yak adds the test key when it sends, so do not put it in the request yourself, and the answer you read has its exact value replaced. key is a label, or none for no key (the default is the first key). base_branch_port sends a GET to the default branch that you started on that port of 127.0.0.1, only while recording a walkthrough.', {
      name: z.string().describe('The behavior the request shows, in a few words.'),
      expected_status: z.number().int().min(100).max(599).describe('The status that a correct app answers with.'),
      method: z.enum(['GET', 'POST', 'PUT', 'PATCH', 'DELETE']).default('GET'),
      path: z.string().describe('Starts with one /. No host and no scheme. A {name} in the path takes the value of the parameter with that name.'),
      parameters: z.array(z.object({ name: z.string(), value: z.string() })).max(50).optional().describe('Query parameters, in order.'),
      headers: z.array(z.object({ name: z.string(), value: z.string() })).max(50).optional(),
      body: z.string().optional().describe('The request body as text, at most 1 MB.'),
      key: z.string().optional().describe('The label of a test key, or none. Default: the first key.'),
      keep: z.boolean().default(true).describe('Keep the request in the list as evidence.'),
      shows: z.array(z.string()).max(3).optional(),
      app: z.string().optional().describe('The name of the app when the preview settings declare more than one.'),
      base_branch_port: z.number().int().min(1024).max(65535).optional().describe('Only in a walkthrough recording and only for GET: send the request to the default branch that you started on this port of 127.0.0.1, so the video can show the old answer next to the new one.'),
    }),
    define('finish_run', 'End a run of an automation. Call it last, exactly once. Use outcome nothing when nothing needs a person: the thread closes quietly and nobody is told. Use outcome result when there is something to report, with a one-line headline: Yak sends it to the people who asked to be told. Do not call it in an ordinary thread.', {
      outcome: z.enum(['nothing', 'result']),
      headline: z.string().optional(),
    }),
  ];

  const settle = (callId, result) => {
    const entry = pending.get(callId);
    if (!entry) return;
    pending.delete(callId);
    clearTimeout(entry.timer);
    entry.resolve(result);
  };

  return {
    call,
    // Denying a tool through the SDK options leaves it in the list the agent reads, so a tool that has no answer in this session is not offered at all.
    createServer: (hidden = []) => createSdkMcpServer({ name: 'yak', tools: tools.filter((entry) => !hidden.includes(entry.name)).map((entry) => entry.definition) }),
    resolveToolResult(command) {
      const text = typeof command.content === 'string' ? command.content : JSON.stringify(command.content ?? '');
      settle(command.call_id, textResult(text, !!command.is_error));
    },
    rejectAll(message) {
      for (const callId of [...pending.keys()]) settle(callId, textResult(message, true));
    },
  };
}
