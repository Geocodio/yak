import type { BrandMark } from '@geocodio/console-ui';
import { MARK_FACE_VIEW_BOX, MARK_SHAPES } from '@/components/brand/markArtwork';

/**
 * Yak's head in flat colours, for the tab favicon with its status pip: a brand
 * mark is a list of shapes and has no gradients. Everywhere else on the page the
 * shaded `YakMarkFace` is the mark. Every shape carries its own fill, so the brand
 * colour does not recolour it.
 */
export const YAK_MARK: BrandMark = { viewBox: MARK_FACE_VIEW_BOX, shapes: MARK_SHAPES };

/**
 * The brand colour pair, mirrored by hand from `--brand` in `app.css`: a
 * favicon cannot read CSS custom properties. A deepened walker slate in light
 * mode (5.9:1 on the page background) and the walker slate itself in dark.
 */
export const YAK_BRAND_COLOR = { light: '#4a6580', dark: '#7f9cb4' } as const;

/** The status pip drawn on the favicon while tasks are running (`--info`). */
export const YAK_ACTIVITY_PIP = '#3d7cb8';
