/** What a person sees of one waiting text: the text and revision they read, and what they typed over it. */
export type CheckView = { revision: number; text: string; typed: string | null };

/** Kept per check for as long as the page lives, so closing a row or moving to another page and back keeps a draft. */
const views = new Map<string, CheckView>();

export const rememberedCheckView = (id: string): CheckView | undefined => views.get(id);

export const rememberCheckView = (id: string, view: CheckView): void => void views.set(id, view);

export const forgetCheckView = (id: string): void => void views.delete(id);
