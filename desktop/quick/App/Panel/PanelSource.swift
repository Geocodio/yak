import AppKit
import Observation
import QuickCore
import YakKit

/// What the window shows and does. `TaskPanelModel` is the real one; `FixedPanelSource` holds plain values for the
/// debug gallery and the measurement, so the views never need a Yak.
@MainActor
protocol PanelSource: AnyObject, PanelFileSink {
    var text: String { get set }
    var form: NewThreadForm { get set }
    var options: NewThreadOptions? { get }
    var notice: PanelNotice? { get }
    var startLabel: StartLabel { get }
    var canStart: Bool { get }
    var isLocked: Bool { get }
    var installation: Instance { get }
    var installations: [Instance] { get }
    func opened() async
    func closed() async
    func flush() async
    func choose(installation: Instance) async
    func start() async -> StartResult
    func retry() async
    func checkAgain() async
    /// The question about the open pull requests and branches of a repository.
    func workLoader(repo: String) -> (String, Int?) async throws(APIFailure) -> OpenWorkList
    func attachmentData(_ attachment: OutboxAttachment) -> Data?
}

extension TaskPanelModel: PanelSource {}

/// A source with fixed values. Typing and picking change them; Start and the notice buttons do nothing.
@MainActor @Observable
final class FixedPanelSource: PanelSource {
    var text: String
    var form: NewThreadForm
    var options: NewThreadOptions?
    var notice: PanelNotice?
    var startLabel: StartLabel
    var canStart: Bool
    var isLocked = false
    var installation: Instance
    var installations: [Instance]

    init(
        text: String = "", options: NewThreadOptions?, form: NewThreadForm? = nil, notice: PanelNotice? = nil,
        startLabel: StartLabel = .start, canStart: Bool = true, installations: [Instance]
    ) {
        self.text = text
        self.options = options
        self.form = form ?? NewThreadForm(options: options, saved: nil, lastUsedRepo: nil, linkRepo: nil)
        self.notice = notice
        self.startLabel = startLabel
        self.canStart = canStart
        self.installations = installations
        installation = installations[0]
    }

    func opened() async {}
    func closed() async {}
    func flush() async {}
    func choose(installation: Instance) async { self.installation = installation }
    func start() async -> StartResult { .stayedOpen }
    func retry() async {}
    func checkAgain() async {}

    var attachments: [OutboxAttachment] = []
    /// What the list of work answers; nil never answers, for a state that shows the wait.
    var workList: OpenWorkList?
    var workFailure: APIFailure?
    var fileLimits = FileLimits(maxFiles: 8, maxFileBytes: 10_485_760)
    /// Files of these names never finish preparing, for the state that shows the ring.
    var heldFileNames: Set<String> = []

    func workLoader(repo: String) -> (String, Int?) async throws(APIFailure) -> OpenWorkList {
        let list = workList
        let failure = workFailure
        return { _, _ throws(APIFailure) in
            if let failure { throw failure }
            guard let list else {
                try? await Task.sleep(for: .seconds(3600))
                throw .network(.cancelled)
            }
            return list
        }
    }

    func attachmentLimits() async -> FileLimits? { fileLimits }

    func attach(
        _ data: Data, fileName: String, contentType: String, isImage: Bool,
        stored: @escaping @MainActor (OutboxAttachment) -> Void
    ) async -> AttachResult {
        if heldFileNames.contains(fileName) { try? await Task.sleep(for: .seconds(3600)) }
        let attachment = OutboxAttachment(
            reference: "\(isImage ? "Image" : "File") #\(attachments.count + 1)", fileName: fileName,
            contentType: contentType, path: "fixed/\(UUID().uuidString)")
        attachments.append(attachment)
        stored(attachment)
        return .stored
    }

    func removeAttachment(_ attachment: OutboxAttachment) async { attachments.removeAll { $0 == attachment } }
    func attachmentData(_ attachment: OutboxAttachment) -> Data? { nil }
}
