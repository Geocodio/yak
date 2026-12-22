// Mirrors the array shapes of app/Http/Resources/Redesign/ConnectionsPageData.php and the legacy server rows of Settings, Connections.
import type { Fetched } from './async';
import type { McpServerRow } from './settings';


export type ConnectionTool = { name: string; description: string; isAllowed: boolean; isReadOnly: boolean };

export type ConnectionUse = { id: number; person: string | null; tool: string; isInThread: boolean; threadTitle: string | null; threadUrl: string | null; at: string; isError: boolean; error: string | null };

export type ConnectionRow = {
  id: string;
  name: string;
  slug: string;
  description: string | null;
  kind: 'mcp' | 'linear' | 'telemetry';
  url: string | null;
  auth: 'none' | 'token' | 'oauth';
  accountMode: 'shared' | 'personal';
  access: 'everyone' | 'chosen';
  isSensitive: boolean;
  isActive: boolean;
  status: 'works' | 'needs_sign_in' | 'broken' | 'off';
  lastError: string | null;
  toolsCheckedAt: string | null;
  tools: ConnectionTool[];
  personIds: number[];
  isSignedIn: boolean;
  canSignIn: boolean;
  canSignOut: boolean;
  canManage: boolean;
  uses: ConnectionUse[];
};

export type ConnectionPerson = { id: number; name: string };

// A server of the host file or of the command line tool: its token is in every sandbox.
export type LegacyMcpServer = McpServerRow;

export type ConnectionsPageProps = {
  connections: ConnectionRow[];
  people: ConnectionPerson[];
  canManage: boolean;
  legacyServers: Fetched<{ servers: LegacyMcpServer[]; warning: string | null }>;
  docsUrl: string | null;
};

// Body of connections.store (every field) and connections.update (only the changed ones).
export type ConnectionForm = {
  name: string;
  description: string | null;
  url: string;
  auth: 'none' | 'token' | 'oauth';
  account_mode: 'shared' | 'personal';
  access: 'everyone' | 'chosen';
  user_ids: number[];
  is_sensitive: boolean;
  is_active: boolean;
  allowed_tools: string[];
  token: string | null;
  oauth_client_id: string | null;
  oauth_client_secret: string | null;
};
