import type { ThreadMessage } from '@/types/threads';

type Intent = NonNullable<ThreadMessage['intent']>;

const CAPTIONS: Record<Intent, string> = {
    add_preview_manifest: 'Sent from the Preview panel: set up the preview',
    fix_preview: 'Sent from the Preview panel: fix the preview',
    record_walkthrough: 'Sent from the Open PR menu: record a walkthrough',
    record_walkthrough_and_open_pr: 'Sent from the Open PR menu: record a walkthrough and open the PR',
    address_review: 'Sent from Reviews: address the review feedback',
    apply_review_fixes: 'Sent from the review card: apply the ticked fixes',
    held_step: 'From held step',
    allowed_list: 'From allowed list',
};

/** The same lines for a thread in a public repo, where the button and the pull request are called public. */
const PUBLIC_CAPTIONS: Record<Intent, string> = {
    ...CAPTIONS,
    record_walkthrough: 'Sent from the Open public pull request menu: record a walkthrough',
    record_walkthrough_and_open_pr: 'Sent from the Open public pull request menu: record a walkthrough and open the public pull request',
};

/** The line under a message that a button of the page sent. */
export function intentCaption(intent: Intent, isPublicRepo: boolean): string {
    return (isPublicRepo ? PUBLIC_CAPTIONS : CAPTIONS)[intent];
}
