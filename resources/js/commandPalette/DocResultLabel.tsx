import type { PaletteSearchDoc } from '@/types/paletteSearch';

/** A docs result: the page and its section, and under them the text that matched. */
export function DocResultLabel({ doc }: { doc: PaletteSearchDoc }) {
    return (
        <span className="block">
            <span className="block truncate leading-[19px]">{doc.heading === '' ? doc.title : `${doc.title} › ${doc.heading}`}</span>
            {doc.snippet.length === 0 ? null : (
                <span className="block truncate text-[12px]/[17px] text-muted">
                    {doc.snippet.map((piece, index) => (piece.isMatch ? <mark key={index} className="bg-transparent font-semibold text-body">{piece.text}</mark> : piece.text))}
                </span>
            )}
        </span>
    );
}
