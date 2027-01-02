import type { ThreadEventDataMap } from '@/types/thread-events';

type Action = ThreadEventDataMap['action'];

/** What the actor did, after their name; the request's owner is named when known. */
export function actionSentence(action: Action): string {
    const owner = action.forPerson === null ? null : `${action.forPerson.firstName}'s`;
    // `text` names the sub-thread that asked; the question is for a person, not theirs.
    const question = `${action.text ?? 'Yak'}'s question${action.forPerson === null ? '' : ` for ${action.forPerson.firstName}`}`;

    switch (action.kind) {
        case 'turn.stopped':
            return 'stopped Yak';
        case 'queue.removed':
            return `removed ${owner ?? 'a'} waiting request`;
        case 'queue.steered':
            return `added ${owner ?? 'a'} waiting request to the current work`;
        case 'queue.queued':
            return `moved ${owner ?? 'a'} request back to the queue`;
        case 'queue.resumed':
            return 'resumed the queue';
        case 'queue.reordered':
            return `moved ${owner ?? 'a'} request up the queue`;
        case 'queue.started':
            return 'started the next request';
        case 'plan.started':
            return 'started the plan';
        case 'plan.part_changed':
            return `changed ${action.text ?? 'a part'} in the plan`;
        case 'plan.part_left_out':
            return `left ${action.text ?? 'a part'} out of the plan`;
        case 'plan.part_retried':
            return `started ${action.text ?? 'a part'} again`;
        case 'checklist.ticked':
            return `checked “${action.text ?? ''}”`;
        case 'checklist.cleared':
            return `unchecked “${action.text ?? ''}”`;
        case 'connection.read':
            return `let Yak read ${action.text ?? 'a connection'} with their account`;
        case 'question.answered':
            return `answered ${question}`;
        case 'question.put_away':
            return `put away ${question} without an answer`;
        case 'queue.run_next':
            return 'moved this thread to the front of the line';
        case 'stack.stopped':
            return 'stopped the sub-threads';
        case 'stack.limit':
            return `set the sub-threads at once to ${action.text === '0' ? 'as many as fit' : (action.text ?? 'a new number')}`;
        case 'stack.taken_over':
            return `took over ${action.text ?? 'a sub-thread'}`;
        case 'stack.split':
            return `asked to split ${action.text ?? 'a sub-thread'}`;
        case 'stack.dropped':
            return `dropped ${action.text ?? 'a sub-thread'}`;
        case 'stack.rerun':
            return `ran ${action.text ?? 'a sub-thread'} again`;
        case 'thread.closed':
            return 'closed this thread';
        case 'thread.owner_changed':
            return `made ${action.forPerson?.firstName ?? 'somebody else'} the owner of this thread`;
        case 'thread.renamed':
            return `renamed this thread from “${action.from ?? ''}” to “${action.text ?? ''}”`;
        case 'account.switched':
            // A person's own accounts read alike here, because only their owner sees the names.
            return action.from === action.text ? 'switched this thread to another of their Claude accounts' : `switched this thread from ${action.from ?? 'its account'} to ${action.text ?? 'another account'}`;
        case 'account.started_over':
            return `started a new conversation on ${action.text ?? 'the new account'} with a copy of the last messages, because Claude could not open the earlier one there. The files and the branch are unchanged`;
        case 'review.requested':
            return 'asked for a check';
        case 'walkthrough.requested':
            return 'asked for a walkthrough';
        case 'preview.requested':
            return 'asked for a preview';
        case 'ci.fix_requested':
            return 'asked Yak to fix CI';
        case 'conflicts.fix_requested':
            return 'asked Yak to fix the merge conflicts';
        case 'conflicts.found':
            return `found merge conflicts with ${action.text ?? 'the base branch'}`;
        case 'conflicts.none_left':
            return `found no conflicts left with ${action.text ?? 'the base branch'}`;
        case 'merge.continued':
            return `continues after the merge${action.text === null ? '' : `: ${action.text}`}`;
        case 'changes.lost':
            return `lost the changes that were not pushed, which were on ${action.text ?? 'a server that stopped answering'}`;
        case 'refresh.requested':
            return 'asked for a refresh';
        case 'automation.run':
            return `ran ${action.text ?? 'an automation'}`;
        case 'decision.chosen':
            return `chose ${action.text ?? 'an option'}`;
        case 'message.sent':
            return 'sent a message';
        case 'settings.reset':
            return 'reset the settings';
        case 'settings.accepted':
            return 'accepted the settings change';
        case 'project.moved':
            return `moved this thread to ${action.text ?? 'a project'}`;
        case 'project.left':
            return `took this thread out of ${action.text ?? 'its project'}`;
        case 'project.made':
            return `made this thread the project ${action.text ?? ''}`.trimEnd();
        case 'project.followed':
            return `moved this thread to ${action.text ?? 'a project'}, where ${action.from ?? 'its ticket'} is in Linear`;
        case 'project.unfollowed':
            return `took this thread out of ${action.text ?? 'its project'}, because ${action.from ?? 'its ticket'} left it in Linear`;
        case 'project.left-private':
            return `took this thread out of ${action.text ?? 'its project'}, because it is private now`;
        case 'project.file-added':
            return `added ${action.text ?? 'a file'} to ${action.from ?? 'the project'}`;
        case 'project.file-updated':
            return `updated ${action.text ?? 'a file'} in ${action.from ?? 'the project'}`;
        case 'project.file-kept-both':
            return `kept both versions, because another thread changed the file too. This one is ${action.text ?? 'a new file'} in ${action.from ?? 'the project'}`;
        case 'project.file-read':
            return `read ${action.text ?? 'a file'} from the project`;
    }
}
