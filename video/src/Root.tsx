import { Composition, staticFile } from 'remotion';
import { Walkthrough, walkthroughCompositionDuration } from './legacy/Walkthrough';
import { FakeUI } from './compositions/FakeUI';
import exampleStoryboard from '../fixtures/example-storyboard.json';
import type { Storyboard } from './legacy/storyboard';
import { WalkthroughV3, walkthroughV3Metadata } from './compositions/WalkthroughV3';
import type { Manifest, Script } from './lib/v3/types';
import v3Manifest from '../fixtures/v3/manifest.json';
import v3Script from '../fixtures/v3/script.json';
import { SAMPLE_PROPS } from './preview/sample';
import { PrHeaderCard, type PrHeaderCardProps } from './compositions/pr/PrHeaderCard';
import { PrHeaderBanner } from './compositions/pr/PrHeaderBanner';
import { PrVerdictCard, verdictCardMetadata, type PrVerdictCardProps } from './compositions/pr/PrVerdictCard';
import prVerdictFixture from '../fixtures/pr/verdict-blocks-light.json';
import { PrLinePill, linePillMetadata, type PrLinePillProps } from './compositions/pr/PrLinePill';
import { PrPoster, type PrPosterProps } from './compositions/pr/PrPoster';
import { PrRiskMap, riskMapMetadata, type PrRiskMapProps } from './compositions/pr/PrRiskMap';
import { PrFilesMap, filesMapMetadata, type PrFilesMapProps } from './compositions/pr/PrFilesMap';
import prHeaderFixture from '../fixtures/pr/header-person-light.json';
import prPosterFixture from '../fixtures/pr/poster.json';
import prRiskFixture from '../fixtures/pr/risk-light.json';
import prFilesFixture from '../fixtures/pr/files-light.json';

const FPS = 30;

export const RemotionRoot = () => (
  <>
    <Composition
      id="FakeUI"
      component={FakeUI}
      fps={FPS}
      width={1280}
      height={720}
      durationInFrames={FPS * 15}
    />
    <Composition
      id="WalkthroughV2"
      component={Walkthrough}
      fps={FPS}
      width={1280}
      height={720}
      durationInFrames={FPS * 15}
      defaultProps={{
        videoUrl: staticFile('example-walkthrough.webm'),
        storyboard: exampleStoryboard as Storyboard,
        videoDurationSeconds: null,
        musicTrack: null,
        tier: 'reviewer',
      }}
      calculateMetadata={({ props }) => {
        const seconds = walkthroughCompositionDuration(props.storyboard, props.videoDurationSeconds);
        const withTail = Math.max(seconds, 5);
        return { durationInFrames: Math.round(withTail * FPS) };
      }}
    />
    <Composition
      id="WalkthroughV3"
      component={WalkthroughV3}
      fps={FPS}
      width={1440}
      height={952}
      durationInFrames={FPS * 30}
      defaultProps={{
        script: v3Script as Script,
        manifest: v3Manifest as Manifest,
        voiceover: null,
        theme: null,
        publicOrigin: 'https://www.example.com',
      }}
      calculateMetadata={walkthroughV3Metadata}
    />
    <Composition
      id="PreviewWalkthrough"
      component={WalkthroughV3}
      fps={FPS}
      width={1440}
      height={952}
      durationInFrames={FPS * 20}
      defaultProps={SAMPLE_PROPS}
      calculateMetadata={walkthroughV3Metadata}
    />
    <Composition
      id="PrHeaderCard"
      component={PrHeaderCard}
      fps={FPS}
      width={840}
      height={168}
      durationInFrames={1}
      defaultProps={prHeaderFixture as PrHeaderCardProps}
    />
    <Composition
      id="PrHeaderBanner"
      component={PrHeaderBanner}
      fps={FPS}
      width={974}
      height={68}
      durationInFrames={1}
      defaultProps={prHeaderFixture as PrHeaderCardProps}
    />
    <Composition
      id="PrVerdictCard"
      component={PrVerdictCard}
      fps={FPS}
      width={840}
      height={300}
      durationInFrames={1}
      defaultProps={prVerdictFixture as PrVerdictCardProps}
      calculateMetadata={verdictCardMetadata}
    />
    <Composition
      id="PrLinePill"
      component={PrLinePill}
      fps={FPS}
      width={80}
      height={40}
      durationInFrames={1}
      defaultProps={{ theme: 'light', kind: 'blocks', label: 'L88' } as PrLinePillProps}
      calculateMetadata={linePillMetadata}
    />
    <Composition
      id="PrPoster"
      component={PrPoster}
      fps={FPS}
      width={840}
      height={472}
      durationInFrames={1}
      defaultProps={prPosterFixture as PrPosterProps}
    />
    <Composition
      id="PrRiskMap"
      component={PrRiskMap}
      fps={FPS}
      width={840}
      height={424}
      durationInFrames={1}
      defaultProps={prRiskFixture as PrRiskMapProps}
      calculateMetadata={riskMapMetadata}
    />
    <Composition
      id="PrFilesMap"
      component={PrFilesMap}
      fps={FPS}
      width={840}
      height={324}
      durationInFrames={1}
      defaultProps={prFilesFixture as PrFilesMapProps}
      calculateMetadata={filesMapMetadata}
    />
  </>
);
