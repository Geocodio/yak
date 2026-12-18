import React from 'react';
import { AbsoluteFill, Easing, Freeze, Img, OffthreadVideo, interpolate, staticFile, useCurrentFrame, useVideoConfig } from 'remotion';
import { classifySrc, isImageSrc } from '../../lib/v3/assets';
import { TIMING, outputSeconds, sourceSeconds } from '../../lib/v3/blocks';
import type { ShotBlock } from '../../lib/v3/blocks';
import { IDENTITY, focusCamera, project, towards } from '../../lib/v3/camera';
import { CAPTION_EDGE_MARGIN, captionPlacement } from '../../lib/v3/captions';
import type { Manifest, Theme } from '../../lib/v3/types';
import { BROWSER_BAR_HEIGHT, framing, isDarkWindow } from '../../lib/v3/types';
import { publicUrl } from '../../lib/v3/urls';
import { BrowserBar } from './BrowserBar';
import { Caption } from './Caption';
import { ClickRipples, KeyHints } from './Interactions';
import type { ClickMark, KeyMark } from './Interactions';
import { WindowBar } from './WindowBar';
import { Spotlight } from './Spotlight';
import type { ResolvedFonts } from './useThemeFonts';

export type ShotSceneProps = {
  block: ShotBlock;
  manifest: Manifest;
  theme: Theme;
  fonts: ResolvedFonts;
  publicOrigin: string | null;
};

/**
 * One shot: the window bar, the footage played with its idle stretches sped
 * up, then a hold on the result while the camera eases onto the focus and
 * the page around it dims. Clicks and key presses are drawn over the footage.
 */
export const ShotScene: React.FC<ShotSceneProps> = ({ block, manifest, theme, fonts, publicOrigin }) => {
  const frame = useCurrentFrame();
  const { fps, width, height } = useVideoConfig();

  const source = classifySrc(block.clip);
  const src = source.kind === 'static' ? staticFile(source.value) : source.value;
  const still = isImageSrc(block.clip);

  // Seconds into the action: the crossfade shows the opening frame, then the clip plays.
  const seconds = frame / fps - block.transitionInSeconds;
  const clipAt = sourceSeconds(block.segments, Math.max(0, seconds), block.manifestShot.start);

  const rect = block.manifestShot.rect ?? null;
  const ease = { extrapolateLeft: 'clamp', extrapolateRight: 'clamp', easing: Easing.inOut(Easing.cubic) } as const;
  const zoomIn = interpolate(seconds, [block.playSeconds, block.playSeconds + TIMING.zoomSeconds], [0, 1], ease);
  // When the next shot carries on this take, the camera eases back out so the cut runs straight on.
  const lastSecond = block.durationSeconds - block.transitionInSeconds;
  const zoomOut = block.runsOn
    ? interpolate(seconds, [lastSecond - TIMING.zoomSeconds, lastSecond], [0, 1], ease)
    : 0;
  const zoom = Math.min(zoomIn, 1 - zoomOut);
  const target = rect ? focusCamera(rect, manifest.width, manifest.height) : IDENTITY;
  const camera = towards(target, zoom);

  const captionIn = interpolate(
    frame / fps,
    [block.transitionInSeconds, block.transitionInSeconds + TIMING.captionFadeSeconds],
    [0, 1],
    { extrapolateLeft: 'clamp', extrapolateRight: 'clamp' },
  );
  // With no crossfade to carry it away, a running-on shot fades its own caption out before the next one comes in.
  const captionOut = block.runsOn
    ? interpolate(seconds, [lastSecond - TIMING.captionFadeSeconds, lastSecond], [0, 1], { extrapolateLeft: 'clamp', extrapolateRight: 'clamp' })
    : 0;
  const captionOpacity = Math.min(captionIn, 1 - captionOut);
  const captionOffset = (1 - captionOpacity) * 12;
  const placement = captionPlacement(block.shot.say, rect ? project(rect, target) : null, {
    width,
    height,
    topInset: BROWSER_BAR_HEIGHT,
  });

  const clicks: ClickMark[] = [];
  const keys: KeyMark[] = [];
  for (const event of block.manifestShot.events ?? []) {
    const at = outputSeconds(block.segments, event.at);
    if (at === null) continue;
    if (event.kind === 'click') clicks.push({ at, x: event.x, y: event.y });
    else keys.push({ at, label: event.label });
  }

  const footage = still ? (
    <Img src={src} alt="" style={{ width: manifest.width, height: manifest.height, objectFit: 'cover' }} />
  ) : (
    <Freeze frame={Math.round(clipAt * fps)}>
      <OffthreadVideo src={src} muted style={{ width: manifest.width, height: manifest.height, objectFit: 'cover' }} />
    </Freeze>
  );

  return (
    <AbsoluteFill style={{ background: theme.colors.ink }}>
      <AbsoluteFill style={{ top: BROWSER_BAR_HEIGHT, height: manifest.height, overflow: 'hidden' }}>
        <div
          style={{
            position: 'absolute',
            inset: 0,
            transformOrigin: '0 0',
            transform: `translate(${camera.x}px, ${camera.y}px) scale(${camera.scale})`,
          }}
        >
          {footage}
          <ClickRipples clicks={clicks} seconds={seconds} />
          {rect ? <Spotlight rect={rect} accent={theme.colors.accent} scale={camera.scale} progress={zoom} /> : null}
        </div>
        <KeyHints keys={keys} seconds={seconds} fonts={fonts} bottom={CAPTION_EDGE_MARGIN} />
      </AbsoluteFill>
      {framing(block.manifestShot.kind) === 'browser' ? (
        <BrowserBar url={publicUrl(block.manifestShot.url, publicOrigin)} width={manifest.width} theme={theme} fonts={fonts} />
      ) : (
        <WindowBar
          title={block.manifestShot.kind === 'visual' ? null : (block.manifestShot.title ?? '')}
          dark={isDarkWindow(block.manifestShot.kind)}
          width={manifest.width}
          fonts={fonts}
          background={theme.colors.background}
        />
      )}
      <Caption
        text={block.shot.say}
        theme={theme}
        fonts={fonts}
        opacity={captionOpacity}
        translateY={placement === 'top' ? -captionOffset : captionOffset}
        placement={placement}
        topInset={BROWSER_BAR_HEIGHT}
      />
    </AbsoluteFill>
  );
};
