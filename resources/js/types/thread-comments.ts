import type { PersonRef } from '@/types/people';

/** One person the `@` menu offers: the shape `GET threads/{thread}/people` answers (`ThreadMentionPeopleData`). */
export type MentionPerson = PersonRef;

export type MentionPeopleResponse = { people: MentionPerson[] };
