/** What Yak offers to do next, above the message box. A chip puts its words in the box, and the person sends them. */
export function SuggestionChips({ suggestions, onPick }: { suggestions: string[]; onPick: (text: string) => void }) {
    if (suggestions.length === 0) {
        return null;
    }

    return (
        <div role="group" aria-label="Next moves" className="mx-auto flex w-full max-w-[884px] shrink-0 flex-wrap gap-1.5 px-3.5 pb-2 lg:px-8" data-testid="idea-suggestions">
            {suggestions.map((suggestion) => (
                <button key={suggestion} type="button" onClick={() => onPick(suggestion)} title={suggestion} className="max-w-full cursor-pointer truncate rounded-pill border border-hair bg-panel px-3 py-1 text-[12.5px] text-body hover:bg-panel-2 max-lg:min-h-11 max-lg:text-[14px]">
                    {suggestion}
                </button>
            ))}
        </div>
    );
}
