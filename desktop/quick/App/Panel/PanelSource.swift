import AppKit
import Observation
import QuickCore
import YakKit

/// What the window shows and does. `TaskPanelModel` is the real one; `FixedPanelSource` holds plain values for the
/// debug gallery and the measurement, so the views never need a Yak.
@MainActor
protocol PanelSource: AnyObject {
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
}
