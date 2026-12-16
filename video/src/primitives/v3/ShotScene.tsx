import React from 'react';
import { AbsoluteFill, Freeze, Img, OffthreadVideo, interpolate, staticFile, useCurrentFrame, useVideoConfig } from 'remotion';
import { classifySrc, isImageSrc } from '../../lib/v3/assets';
import { TIMING } from '../../lib/v3/blocks';
import { captionPlacement } from '../../lib/v3/captions';
import type { ShotBlock } from '../../lib/v3/blocks';
import type { Manifest, Theme } from '../../lib/v3/types';
import { BROWSER_BAR_HEIGHT, framing, isDarkWindow } from '../../lib/v3/types';
import { publicUrl } from '../../lib/v3/urls';
import { BrowserBar } from './BrowserBar';
import { Caption } from './Caption';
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

/** One shot: browser bar, footage (or its frozen last frame), spotlight, caption. */
export const ShotScene: React.FC<ShotSceneProps> = ({ block, manifest, theme, fonts, publicOrigin }) => {
  const frame = useCurrentFrame();
  const { fps, width, height } = useVideoConfig();

  const source = classifySrc(block.clip);
  const src = source.kind === 'static' ? staticFile(source.value) : source.value;
  const still = isImageSrc(block.clip);

  const clipFrames = Math.max(1, Math.round(block.clipSeconds * fps));
  const trimBefore = Math.round(block.clipStartSeconds * fps);
  const blockFrames = block.durationInFrames;

  const captionIn = Math.round(block.transitionInSeconds * fps);
  const captionFade = Math.round(TIMING.captionFadeSeconds * fps);
  // interpolate() requires strictly increasing stops, so each one is built from
  // the previous rather than trusting the block's frame counts: a clip longer
  // than its own block would otherwise put the stops out of order and throw.
  const captionRise = Math.max(captionIn + 1, captionIn + captionFade);
  const captionHold = Math.max(captionRise + 1, blockFrames - captionFade);
  const captionEnd = Math.max(captionHold + 1, blockFrames);
  const captionOpacity = interpolate(frame, [captionIn, captionRise, captionHold, captionEnd], [0, 1, 1, 0], {
    extrapolateLeft: 'clamp',
    extrapolateRight: 'clamp',
  });
  const captionOffset = interpolate(frame, [captionIn, captionRise], [16, 0], {
    extrapolateLeft: 'clamp',
    extrapolateRight: 'clamp',
  });

  const placement = captionPlacement(block.shot.say, block.manifestShot.rect, {
    width,
    height,
    topInset: BROWSER_BAR_HEIGHT,
  });
  // A top caption drops into place from above, mirroring the lower third.
  const captionTranslate = placement === 'top' ? -captionOffset : captionOffset;

  const spotlightFade = Math.round(TIMING.spotlightFadeSeconds * fps);
  const spotlightStart = Math.max(0, Math.min(clipFrames, blockFrames) - spotlightFade);
  const spotlightFull = Math.max(spotlightStart + 1, Math.min(clipFrames, blockFrames - captionFade));
  const spotlightHold = Math.max(spotlightFull + 1, blockFrames - captionFade);
  const spotlightEnd = Math.max(spotlightHold + 1, blockFrames);
  const spotlightProgress = block.manifestShot.rect
    ? interpolate(frame, [spotlightStart, spotlightFull, spotlightHold, spotlightEnd], [0, 1, 1, 0], {
        extrapolateLeft: 'clamp',
        extrapolateRight: 'clamp',
      })
    : 0;

  const footage = still ? (
    <Img src={src} alt="" style={{ width: manifest.width, height: manifest.height, objectFit: 'cover' }} />
  ) : (
    <OffthreadVideo
      src={src}
      trimBefore={trimBefore}
      trimAfter={trimBefore + clipFrames}
      muted
      style={{ width: manifest.width, height: manifest.height, objectFit: 'cover' }}
    />
  );

  const playing = still || frame < clipFrames;

  return (
    <AbsoluteFill style={{ background: theme.colors.ink }}>
      {framing(block.manifestShot.kind) === 'browser' ? (
        <BrowserBar
          url={publicUrl(block.manifestShot.url, publicOrigin)}
          width={manifest.width}
          theme={theme}
          fonts={fonts}
        />
      ) : (
        <WindowBar
          title={block.manifestShot.kind === 'visual' ? null : (block.manifestShot.title ?? '')}
          dark={isDarkWindow(block.manifestShot.kind)}
          width={manifest.width}
          fonts={fonts}
          background={theme.colors.background}
        />
      )}
      <AbsoluteFill style={{ top: BROWSER_BAR_HEIGHT, height: manifest.height }}>
        {playing ? footage : <Freeze frame={clipFrames - 1}>{footage}</Freeze>}
      </AbsoluteFill>
      {block.manifestShot.rect ? (
        <Spotlight
          rect={block.manifestShot.rect}
          offsetY={BROWSER_BAR_HEIGHT}
          accent={theme.colors.accent}
          progress={spotlightProgress}
        />
      ) : null}
      <Caption
        text={block.shot.say}
        theme={theme}
        fonts={fonts}
        opacity={captionOpacity}
        translateY={captionTranslate}
        placement={placement}
        topInset={BROWSER_BAR_HEIGHT}
      />
    </AbsoluteFill>
  );
};
