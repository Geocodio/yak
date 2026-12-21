/** Mirrors `App\Http\Resources\AgentsMdData`. */
export type AgentsMdScope = 'team' | 'personal';

export interface AgentsMdFile {
    text: string;
    editedBy: string | null;
    editedAt: string | null;
}

export interface AgentsMdSettings {
    team: AgentsMdFile;
    personal: AgentsMdFile;
    canEditTeam: boolean;
    maxLength: number;
    writingStyle: WritingStyleSettings;
}

/** Mirrors `App\Enums\WritingStyle`. */
export type WritingStyleChoice = 'default' | 'concise' | 'explanatory' | 'learning' | 'custom';

export interface WritingStyleSettings {
    style: WritingStyleChoice;
    name: string;
    text: string;
    editedAt: string | null;
}
