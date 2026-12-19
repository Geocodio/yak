import type { Timeline } from './blocks';

export type ChapterShotEntry = {
  id: string;
  startSeconds: number;
  say: string;
};

export type ChapterEntry = {
  title: string;
  startSeconds: number;
  shots: ChapterShotEntry[];
};

function round(seconds: number): number {
  return Math.round(seconds * 1000) / 1000;
}

/**
 * The `chapters.json` payload: one marker per run of shots sharing a
 * `chapter`, starting where its first shot starts. The cut has no chapter
 * cards; these feed the MP4 chapter menu and the progress bar's ticks.
 */
export function buildChapters(timeline: Timeline): ChapterEntry[] {
  const chapters: ChapterEntry[] = [];
  for (const block of timeline.blocks) {
    if (block.kind !== 'shot') {
      continue;
    }
    const entry = { id: block.id, startSeconds: round(block.startSeconds), say: block.shot.say };
    const current = chapters[chapters.length - 1];
    if (current?.title === block.shot.chapter) {
      current.shots.push(entry);
    } else {
      chapters.push({ title: block.shot.chapter, startSeconds: entry.startSeconds, shots: [entry] });
    }
  }
  return chapters;
}
