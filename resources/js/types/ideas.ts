/** Mirrors `App\Enums\IdeaState`. An idea is `awake` when its day came and nobody opened it since. */
export type IdeaState = 'growing' | 'resting' | 'awake' | 'let_go';

/** `until` is the day the person picked, `YYYY-MM-DD`; null rests until they open it. */
export type IdeaRest = { until: string | null; since: string; isMine: boolean; byName: string | null };

/** Mirrors `App\Http\Resources\IdeaData`. */
export type Idea = {
    id: string;
    title: string;
    coverUrl: string | null;
    /** Null for the viewer's own idea. */
    ownerName: string | null;
    state: IdeaState;
    isWorking: boolean;
    isClosed: boolean;
    /** What the idea waits for from a person, such as "Asks you". */
    asks: string | null;
    rest: IdeaRest | null;
    touchedAt: string;
};

export type IdeaPage = { data: Idea[]; current_page: number; last_page: number };

export type IdeasPageProps = {
    awake: Idea[];
    ideas: IdeaPage;
    letGoCount: number;
    /** Loaded when the person opens the list of ideas let go. */
    letGo?: Idea[];
};
