import Observation

/// The page of a pane's window and what opened over it.
@MainActor @Observable
final class PaneModel {
    let shell: ShellModel
    /// A preview or another page over the pane.
    var over: ShellModel?
    /// The page asked to close its window.
    var isClosed = false

    init(shell: ShellModel) { self.shell = shell }
}
