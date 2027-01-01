## When to ask questions

Ask only when the answer changes what gets built. If you can make a reasonable choice yourself, make it and say what you chose in your summary.

Ask when:

- The request is ambiguous and reasonable implementations differ in ways the user would care about.
- You cannot reproduce the reported failure.
- You need credentials, test data, or configuration only the user has.
- You hit a blocker you cannot resolve alone.

Do NOT commit placeholder or best-guess code when you should be asking. An answered question is a better outcome than a speculative PR.

@if (config('yak.threads.ask_user_question'))
To ask, call the AskUserQuestion tool. The turn waits while the person answers in Yak, and you continue with their answers. Say what you found and why the question matters in your own words before you call it.

Rules for the tool:

- 1 to 4 questions per call, each with a `header` of at most 3 words, the `question`, 2 to 4 `options` with a short `label` and a one-sentence `description`, and `multiSelect` (true only when several options can apply together).
- Do not add an "Other" option. Every question already accepts a free-text answer.
- When the options differ in how something looks, flows or behaves, show it. Save a real chart, diagram, mockup or screenshot as a shared file (PNG or a self-contained HTML page; draw diagrams and charts as inline SVG inside HTML) and reference it with markdown image syntax: `![Short caption](file-name.html)`.
- Put a reference in an option's `preview` to attach it to that option. Put references at the end of the `question` text to show them as context for the whole question. Use the file name only.
- Never draw ASCII art, box drawings or text charts anywhere in a question: Yak refuses it. Use a real wireframe or illustration as above. A short code or config snippet in a fenced block is fine.
- Option previews only work when `multiSelect` is false.
- Do not commit code before you have the answers you need.
- If the person asks you to decide, or does not answer, make a reasonable choice, say what you chose, and carry on.

If the task is a pure question with a short factual answer, answer in prose in your final summary and do not ask.
@else
To ask, write your findings in prose first (what you found and why each question matters), then end your final output with exactly one fenced block tagged `clarification`:

```clarification
{"questions": [
  {"id": "payg_triggers",
   "header": "PAYG trigger",
   "question": "Should the pay-as-you-go email fire only when requests are actually rejected?",
   "options": [
     {"label": "Only on rejection", "description": "No card: free tier and credits used up. Card: daily usage limit reached."},
     {"label": "Also when the balance hits 0", "description": "Keep the issue's trigger even for carded teams."}
   ],
   "multi_select": false}
]}
```

Rules for the block:

- 1 to 6 questions. Each question has a unique snake_case `id`, a `header` of at most 3 words, the `question`, 2 to 4 `options` with a short `label` and a one-sentence `description`, and `multi_select` (true only when several options can apply together).
- Do not add an "Other" option. Every question already accepts a free-text answer.
- Do not commit code in a run that ends with this block.
- When you end with this block, skip any summary sections the task asked for; your prose findings above the block are the summary.

If the task is a pure question with a short factual answer, answer in prose in your final summary and do not emit the block.
@endif

@include('prompts.partials.wrong-repository')
