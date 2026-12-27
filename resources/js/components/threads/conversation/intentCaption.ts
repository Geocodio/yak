import type { ThreadMessage } from '@/types/threads';

type Intent = NonNullable<ThreadMessage['intent']>;

/** A held step's answer and a change to the allowed list carry a marker beside the name instead. */
type CaptionedIntent = Exclude<Intent, 'held_step' | 'allowed_list'>;

const CAPTIONS: Record<CaptionedIntent, string> = {
    add_preview_manifest: 'Sent from the Preview panel: set up the preview',
    fix_preview: 'Sent from the Preview panel: fix the preview',
    record_walkthrough: 'Sent from the Open PR menu: record a walkthrough',
    record_walkthrough_and_open_pr: 'Sent from the Open PR menu: record a walkthrough and open the PR',
    address_review: 'Sent from Reviews: address the review feedback',
    apply_review_fixes: 'Sent from the review card: apply the ticked fixes',
    create_idea_ticket: 'Sent from Linear ticket: create the ticket from the text',
};

/** The same lines for a thread in a public repo, where the button and the pull request are called public. */
const PUBLIC_CAPTIONS: Record<CaptionedIntent, string> = {
    ...CAPTIONS,
    record_walkthrough: 'Sent from the Open public pull request menu: record a walkthrough',
    record_walkthrough_and_open_pr: 'Sent from the Open public pull request menu: record a walkthrough and open the public pull request',
};

/** The line under a message that a button of the page sent, or null for a message that carries a marker instead. */
export function intentCaption(intent: Intent, isPublicRepo: boolean): string | null {
    return intent === 'held_step' || intent === 'allowed_list' ? null : (isPublicRepo ? PUBLIC_CAPTIONS : CAPTIONS)[intent];
}
