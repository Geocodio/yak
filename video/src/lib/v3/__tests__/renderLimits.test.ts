import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

// Renders share the host with the sandboxes; without these two lines Remotion takes half the free memory.
describe('remotion.config.ts', () => {
  const config = readFileSync(resolve(__dirname, '../../../../remotion.config.ts'), 'utf8');

  it('caps how many frames render at once', () => {
    expect(config).toMatch(/Config\.setConcurrency\(2\)/);
  });

  it('caps the video frame cache at 512 MB', () => {
    expect(config).toMatch(/Config\.setOffthreadVideoCacheSizeInBytes\(512 \* 1024 \* 1024\)/);
  });
});
