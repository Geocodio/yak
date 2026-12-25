import { expect, it } from 'vitest';
import { shortTitle } from '../shortTitle';

it.each([
    ['Add team invites · Yak', 'Add team invites'],
    ['Add team invites - Yak', 'Add team invites'],
    ['Feed the Yak', 'Feed the Yak'],
    ['Yak', 'Yak'],
])('the title %s reads %s in a tab', (title, short) => expect(shortTitle(title)).toBe(short));
