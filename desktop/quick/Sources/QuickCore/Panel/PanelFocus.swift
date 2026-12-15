/// The controls that Tab visits, in reading order. A control that is not on screen is skipped.
public enum PanelFocus: Int, CaseIterable, Sendable {
    case text, notice, mode, repository, branch, model, attach, start

    /// The next control that is there, wrapping around at both ends. The current one need not be there itself.
    public static func next(after current: PanelFocus, available: Set<PanelFocus>, backwards: Bool) -> PanelFocus {
        let step = backwards ? -1 : 1
        let count = allCases.count
        for offset in 1...count {
            let candidate = allCases[((current.rawValue + step * offset) % count + count) % count]
            if available.contains(candidate) { return candidate }
        }
        return current
    }
}
