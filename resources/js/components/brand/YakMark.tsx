import { useId, type SVGProps } from 'react';
import { MARK_FACE_VIEW_BOX, MARK_MARKUP, MARK_VIEW_BOX } from './markArtwork';

type MarkProps = Omit<SVGProps<SVGSVGElement>, 'viewBox' | 'children' | 'dangerouslySetInnerHTML'> & {
    /** Accessible name. Without it the mark is decorative and hidden from assistive tech. */
    title?: string;
};

/** Each drawing has gradients of its own: a gradient of a hidden drawing does not paint another one. */
function Drawing({ title, viewBox, ...props }: MarkProps & { viewBox: string }) {
    const id = useId();

    return <svg xmlns="http://www.w3.org/2000/svg" viewBox={viewBox} role={title ? 'img' : undefined} aria-label={title} aria-hidden={title ? undefined : true} {...props} dangerouslySetInnerHTML={{ __html: MARK_MARKUP.replaceAll('yak-mark-', `${id}-`) }} />;
}

/** The full yak. */
export function YakMark(props: MarkProps) {
    return <Drawing viewBox={MARK_VIEW_BOX} {...props} />;
}

/** The head only, transparent, for small leading avatars. */
export function YakMarkFace(props: MarkProps) {
    return <Drawing viewBox={MARK_FACE_VIEW_BOX} {...props} />;
}
