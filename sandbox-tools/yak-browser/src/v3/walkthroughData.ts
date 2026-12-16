import { existsSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { DEFAULT_THEME, type Theme } from './views/frame.ts';

export type ExportedResponse = {
  status: number | null;
  state: string;
  headers: { name: string; value: string }[];
  body: string | null;
  bodyBytes: number;
  isBodyCut: boolean;
  contentType: string | null;
  durationMs: number | null;
  codeFingerprint: string | null;
  codeLabel: string;
  sentAt: string;
  shownPaths: string[];
};

export type ExportedRequest = {
  name: string;
  method: string;
  path: string;
  parameters: { name: string; value: string; isOn: boolean }[];
  keyLabel: string | null;
  newest: ExportedResponse;
  previous: ExportedResponse | null;
};

export type WalkthroughData = { requests: ExportedRequest[]; theme: Theme };

function readJson<T>(file: string): T | null {
  return existsSync(file) ? (JSON.parse(readFileSync(file, 'utf8')) as T) : null;
}

/** Reads requests.json and theme.json (a partial theme) from the export directory; missing files give defaults. */
export function readWalkthroughData(dir: string = process.env.YAK_WALKTHROUGH_DIR ?? '/home/yak/.yak/walkthrough'): WalkthroughData {
  const theme = readJson<Partial<Theme>>(join(dir, 'theme.json'));
  return {
    requests: readJson<ExportedRequest[]>(join(dir, 'requests.json')) ?? [],
    theme: {
      colors: { ...DEFAULT_THEME.colors, ...theme?.colors },
      fonts: { ...DEFAULT_THEME.fonts, ...theme?.fonts },
    },
  };
}
