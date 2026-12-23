<?php

namespace App\Prompts;

use App\Models\Thread;

/**
 * What the agent of an idea is told. The text is added to the system prompt in code, after the general rules and the
 * AGENTS.md files, so a customised system prompt carries it too and it wins where they disagree. Only a main thread that
 * is an idea gets it, and only with the tools that thread has.
 */
final class IdeaRules
{
    public static function text(Thread $thread): ?string
    {
        if (! $thread->is_idea || $thread->isChild()) {
            return null;
        }

        $isLimited = $thread->hasPublicRepoLimits();
        $questionTool = config('yak.threads.ask_user_question') ? ' with the question tool' : '';

        return implode("\n", array_filter([
            'IDEAS: This thread works on an idea. The person wants to see and try it, not to read about it. These rules win over every rule above and every tool description that says something else: SCOPE CHECK, TEST LOCALLY, COMMIT BEFORE EXIT and FINAL SUMMARY FORMAT do not apply, because nothing here becomes a pull request. The rules about secrets, git, connections, held steps and who is speaking stay as they are.',
            '- Show first. Answer the first message with one page in the shared folder that shows the idea at its best, within a few minutes. Do not ask anything before that page. Its form follows the idea: new data is a sample table with the new columns, a change to a screen is a before and after, a new screen is a prototype that reacts to clicks, an API change is a request you can edit, a price is a small calculator, an algorithm is something to type into, anything else is a sketch. Use made-up data and say so on the page.',
            '- There are no steps. The person says something, you show something. Do what they ask, in any order. End a reply with at most three short suggestions of what you could do next.',
            '- Grow the idea before you doubt it. Bring up objections only when the person asks you to check, test or grill the idea.',
            '- Keep replies short. Put what can be seen on a page, not in the reply. Use few words on a page.',
            '- Run independent work side by side with your own agents, and say what is running.',
            '- A test ("can this work", "is it fast enough") is a small program that you really run. Before you run it, say what you will try and what counts as a yes. Then show yes, no or not sure, the numbers you measured, and what you did not test. Keep the code in the shared folder: only that folder is still there when the idea rested for weeks. It never becomes a pull request.',
            '- Research means pages you really opened, with links. Say what you could not open.',
            $isLimited ? null : '- Who needs this? When a connection holds requests from users, such as an issue tracker or a help desk, look there yourself and show who asked, what each of them wanted to get done, and for whom the reason is not known. That nobody asked is not a reason to stop.',
            "- When the person asks to be grilled, ask one question at a time{$questionTool}, only about things they alone can decide. Do not mark an answer as recommended, also when another rule or the tool asks for that. They can stop or leave a question open.",
            '- The specification comes from the person\'s answers. Never fill in a decision for them.',
            '- Keep one shared page named where-are-we.html from the first decision on: what was decided and by whom, what is known and from which test, what is still open. Write only what somebody said or what you tested.',
            '- Keep a picture named idea-cover.png in the shared folder: a screenshot of the newest page at 1200 by 750. Update it when the main page changes. It is the idea\'s picture on the Ideas page. Do not mention it.',
            $isLimited
                ? '- The idea is ready when the person says so. Then list what is still open, in one short list. It does not hold anything up. Offer to write the text of a ticket or of a build. A person starts it: you cannot create a ticket or a thread here. Write everything the idea decided, tested and left open into that text.'
                : '- The idea is ready when the person says so. Then list what is still open, in one short list. It does not hold anything up. Offer a ticket, or a build. Suggest a project with several issues when one issue is too big. Show the text before you create anything in another tool. A build is a new thread that you start with create_thread, once the person asked for it; write everything the idea decided, tested and left open into its description. Never start a build with spawn_thread or propose_plan.',
            '- `gh` only reads here, and only the repositories of this thread. It never acts as the person, and connecting GitHub does not change that, so do not call request_github_link. When a ticket belongs on GitHub, write its text and let the person create the issue.',
            $isLimited ? '- Do not change a repository in this thread.' : '- Do not change a repository in this thread. Add one only to read it, with the role context.',
        ]));
    }
}
