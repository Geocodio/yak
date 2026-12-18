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
}
