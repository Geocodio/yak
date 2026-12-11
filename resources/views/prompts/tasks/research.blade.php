Research the following topic. Do NOT make any code changes. Research work must not open pull requests, and any temporary commit it pushes ends its subject with `[skip ci]`.

**Topic:**
{{ $description }}

**Deliverables:**
- If the question has a short factual answer (a few sentences at most), answer in prose in your final summary. Do **not** generate an HTML report for trivial questions — the summary is the deliverable.
- For investigations that benefit from structured presentation (multiple sections, tables, lists of findings, citations), produce an HTML report saved to `.yak-artifacts/research.html` and a plain-text summary at `.yak-artifacts/summary.txt`. Follow the report instructions below.

**Final summary (the message the user sees):** describe what you produced — e.g. "a research report" or "a written summary" — without naming `.yak-artifacts/` or any file paths. Those are internal plumbing; the user gets the report attached as a link automatically. Skip phrasings like "saved to `.yak-artifacts/research.html`".

Focus on accuracy and practical recommendations. Cite sources where possible.

@include('prompts.partials.research-report')

@include('prompts.partials.actions')

@include('prompts.partials.clarification-contract')
