import { Config } from '@remotion/cli/config';

Config.setVideoImageFormat('jpeg');
Config.setOverwriteOutput(true);

// Renders share the host with the sandboxes. Remotion's defaults (a frame cache of half the free
// memory, up to 8 tabs) let one render of 2x footage take gigabytes, so both are fixed here.
Config.setConcurrency(2);
Config.setOffthreadVideoCacheSizeInBytes(512 * 1024 * 1024);
