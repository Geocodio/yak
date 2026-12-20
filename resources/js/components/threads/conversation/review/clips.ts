import gateMp4 from '../../../../../media/review/gate.mp4?url';
import gateWebm from '../../../../../media/review/gate.webm?url';
import gateStill from '../../../../../media/review/gate.webp?url';
import onlyMp4 from '../../../../../media/review/only.mp4?url';
import onlyWebm from '../../../../../media/review/only.webm?url';
import onlyStill from '../../../../../media/review/only.webp?url';
import stampMp4 from '../../../../../media/review/stamp.mp4?url';
import stampWebm from '../../../../../media/review/stamp.webm?url';
import stampStill from '../../../../../media/review/stamp.webp?url';
import { needsMp4, type Clip } from './reviewCard';

/** The last frame of each clip. The sources are in docs/brand/source. */
export const STILLS: Record<Clip, string> = { stamp: stampStill, gate: gateStill, only: onlyStill };

/** When the stamp touches the ground, or the barrier is up, in seconds. */
export const MARKS: Record<Clip, number> = { stamp: 39 / 24, gate: 54 / 24, only: 44 / 24 };

const VIDEOS: Record<Clip, { mp4: string; webm: string }> = { stamp: { mp4: stampMp4, webm: stampWebm }, gate: { mp4: gateMp4, webm: gateWebm }, only: { mp4: onlyMp4, webm: onlyWebm } };
const loaded = new Map<Clip, Promise<string>>();

/** The address of a clip once the browser has it in its cache, so it starts at once. A clip that failed loads again the next time. */
export function loadClip(name: Clip): Promise<string> {
    const known = loaded.get(name);

    if (known !== undefined) {
        return known;
    }

    const url = VIDEOS[name][needsMp4(navigator.userAgent) ? 'mp4' : 'webm'];
    const loading = fetch(url).then(async (response) => {
        if (!response.ok) {
            throw new Error(`The clip ${name} did not load.`);
        }

        // The whole file, or the cache keeps none of it. WebKit does not play every video from a blob address.
        await response.blob();

        return url;
    });
    loaded.set(name, loading);
    loading.catch(() => loaded.delete(name));

    return loading;
}
