import Foundation
import OSLog
import YakKit

/// The upload session of every installation. It is a normal session: macOS may hold a background one for minutes before
/// it opens a connection, and reports nothing meanwhile. An upload that a quit or sleep stops starts again after it.
/// One link per installation: the ledger that the outbox and the progress summaries share, and the session that
/// reports to it.
final class MacUploadSessions: @unchecked Sendable {
    private let appBundleID: String
    private let files: DiskFileStore
    private let clock: any YakClock
    private let lock = NSLock()
    private var links: [UUID: UploadLink] = [:]
    /// Installations whose session is going away; a new link for one waits until the system let go of the identifier.
    private var removals: [UUID: DispatchGroup] = [:]

    init(appBundleID: String, files: DiskFileStore, clock: any YakClock) {
        self.appBundleID = appBundleID
        self.files = files
        self.clock = clock
    }

    /// The same link on every call for one installation. Waits (at most as long as a removal does) while the installation's earlier session is going away.
    // ponytail: blocks a cooperative thread for up to 5 s per re-paired session; the upgrade is an async `uploads`
    // hook in YakKit's `SessionEnvironment` that can await the removal.
    func link(for instance: UUID) -> UploadLink {
        if let removal = lock.withLock({ removals[instance] }) {
            _ = removal.wait(timeout: .now() + Self.removalSeconds)
        }
        return lock.withLock {
            if let existing = links[instance] { return existing }
            let ledger = UploadLedger(instance: instance, files: files, clock: clock)
            let identifier = UploadSessionID.app(instance: instance).identifier(appBundleID: appBundleID)
            let session = BackgroundUploadSession(
                identifier: identifier, appGroup: nil, files: files, isBackground: false
            ) {
                description in
                await ledger.owns(description) ? ledger : nil
            }
            let link = UploadLink(ledger: ledger, session: session)
            links[instance] = link
            return link
        }
    }

    /// The installation is gone: its link is dropped and every upload of it stops.
    /// Returns when the system has let go of the session identifier, so pairing the same address again starts a clean
    /// session.
    func remove(_ instance: UUID) async {
        let removal = DispatchGroup()
        removal.enter()
        let link = lock.withLock {
            removals[instance] = removal
            return links.removeValue(forKey: instance)
        }
        await (link?.session as? BackgroundUploadSession)?.cancelAllAndWait(timeout: .seconds(Self.removalSeconds))
        lock.withLock { if removals[instance] === removal { removals[instance] = nil } }
        removal.leave()
    }

    private static let removalSeconds = 5.0
}
