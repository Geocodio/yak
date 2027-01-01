import type { PickedWork } from '@/types/existing-work';

/** An example request a chip drops into the composer. `id` changes on every click so the same example can be picked twice. */
export type StartExample = { id: number; text: string; mode: 'fix' | 'research' };

/** A pull request picked under the composer. `id` changes on every click so the same one can be picked twice. */
export type StartWork = { id: number; work: PickedWork };
