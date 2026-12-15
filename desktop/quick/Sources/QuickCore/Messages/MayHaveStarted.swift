import YakKit

extension OutboxItem {
    /// The one rule for "Yak may already hold this task", used by the card, the menu and the window. A task that
    /// waits has been started when its request may have left the Mac, or, with files, when the upload ledger says the
    /// whole body may have gone. A task on the wire is judged by the ledger alone: its request is a new attempt that
    /// may still be stopped while no file body is all sent. A refused task was answered and is not held.
    func mayHaveStarted(bodyMayHaveBeenSent: Bool) -> Bool {
        let hasSentBody = !attachments.isEmpty && bodyMayHaveBeenSent
        switch state {
        case .sending, .slow: return hasSentBody
        case .queued, .waiting: return mayHaveReachedServer || hasSentBody
        case .refused: return false
        }
    }
}
