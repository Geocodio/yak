/** Mirrors App\Http\Resources\PersonData. */
export type Person = {
    id: number;
    name: string;
    email: string;
    initials: string;
    joinedAt: string;
    role: 'admin' | 'member';
    isYou: boolean;
    isLocked: boolean;
    lockReason: string | null;
};

/** Mirrors App\Http\Resources\PersonRefData. */
export type PersonRef = {
    id: number | null;
    name: string;
    firstName: string;
    initials: string;
    avatarUrl: string | null;
    colour: 1 | 2 | 3 | 4 | 5 | null;
};
