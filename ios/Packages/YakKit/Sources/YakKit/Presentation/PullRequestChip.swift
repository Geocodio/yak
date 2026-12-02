import Foundation

/// The pull request chip on the header's second line: the thread's first pull request, and "+N" for the others.
public struct PullRequestChip: Equatable, Sendable {
    /// What the chip says. A state this build does not know is `neutral`: the number alone.
    public enum Kind: String, Equatable, Sendable, CaseIterable {
        case open, draft, merged, closed, checksFailing, neutral
    }

    public let number: Int
    public let url: String
    public let repository: String
    public let kind: Kind
    /// The state alone, whatever the checks say: what VoiceOver reads before "checks failing".
    public let stateKind: Kind
    /// How many more pull requests the thread has.
    public let extraCount: Int
    /// The server's own word for a state this build does not know ("Auto merge" for `auto_merge`); nil for a known
    /// state or an empty one.
    public let unknownStateWord: String?

    /// "+1", "+2": nil when the thread has one pull request.
    public var extraLabel: String? { extraCount > 0 ? "+\(extraCount)" : nil }
    /// A tap opens the Overview's list when there are several, and also when the one pull request has no link the
    /// browser may open; otherwise it opens the pull request itself.
    public var opensList: Bool { extraCount > 0 || WebLinkRule.safeURL(url) == nil }

    /// Nil hides the chip: an older server sent no list, or the thread has no pull request.
    public static func make(_ pullRequests: [ShownPullRequest]?) -> PullRequestChip? {
        guard let first = pullRequests?.first else { return nil }
        return PullRequestChip(
            number: first.number, url: first.url, repository: first.repository,
            kind: kind(state: first.state, checks: first.checks), stateKind: kind(state: first.state, checks: nil),
            extraCount: (pullRequests?.count ?? 1) - 1,
            unknownStateWord: kind(state: first.state, checks: nil) == .neutral ? word(first.state) : nil)
    }

    /// "auto_merge" reads "Auto merge"; an empty state has no word.
    static func word(_ state: String) -> String? {
        let words = state.replacingOccurrences(of: "_", with: " ").trimmingCharacters(in: .whitespaces)
        guard let first = words.first else { return nil }
        return first.uppercased() + words.dropFirst()
    }

    /// Failing checks only matter while the pull request can still change; a merged or closed one keeps its state.
    static func kind(state: String, checks: String?) -> Kind {
        switch state {
        case "open": checks == "failing" ? .checksFailing : .open
        case "draft": checks == "failing" ? .checksFailing : .draft
        case "merged": .merged
        case "closed": .closed
        default: .neutral
        }
    }
}

/// How full the model's context is, and what the ring and its sheet say about it.
public struct ContextRing: Equatable, Sendable {
    public enum Tone: Equatable, Sendable { case normal, near, full }

    /// What stands beside the ring: the percent, or a word once the context is nearly full.
    public enum Caption: Equatable, Sendable {
        case percent(Int)
        case nearlyFull
        case full
    }

    /// The web's thresholds: amber from 80 percent, "nearly full" from 95.
    public static let nearPercent = 80
    public static let fullPercent = 95

    /// 0...1, what the ring's arc covers.
    public let fraction: Double
    /// Whole percent, 0...100.
    public let percent: Int
    /// What colours the ring: the context's tone, or near when the turn's steps are near their limit.
    public let tone: Tone
    /// The context's own tone, which alone decides the words.
    public let contextTone: Tone
    public let usage: ContextUsage?
    public let window: Int
    /// The step meter when no context was measured yet: the ring then follows the steps of a limited turn.
    public let isFromSteps: Bool

    /// "Nearly full" and "Full" are about the context; a ring that follows the steps always says its percent.
    public var caption: Caption {
        guard !isFromSteps else { return .percent(percent) }
        if percent >= 100 { return .full }
        return contextTone == .full ? .nearlyFull : .percent(percent)
    }

    /// Nil hides the ring: nothing measured, and no limited turn to follow.
    public static func make(composer: Composer) -> ContextRing? {
        let window = windowFor(composer)
        let stepsAreNear = composer.turn.map(isNearLimit) ?? false
        if let usage = composer.context, usage.tokens > 0, window > 0 {
            let exact = Double(usage.tokens) / Double(window) * 100
            let contextTone: Tone =
                exact >= Double(fullPercent) ? .full : exact >= Double(nearPercent) ? .near : .normal
            let percent = min(100, Int(exact.rounded()))
            return ContextRing(
                fraction: Double(percent) / 100, percent: percent,
                tone: contextTone == .normal && stepsAreNear ? .near : contextTone, contextTone: contextTone,
                usage: usage, window: window, isFromSteps: false)
        }
        if let turn = composer.turn, let limit = turn.limit, limit > 0 {
            let percent = min(100, Int((Double(turn.steps) / Double(limit) * 100).rounded()))
            let tone: Tone = stepsAreNear ? .near : .normal
            return ContextRing(
                fraction: Double(percent) / 100, percent: percent, tone: tone, contextTone: tone, usage: nil, window: 0,
                isFromSteps: true)
        }
        return nil
    }

    private static func isNearLimit(_ turn: ComposerTurn) -> Bool {
        guard let limit = turn.limit, limit > 0 else { return false }
        return Double(turn.steps) / Double(limit) * 100 >= Double(nearPercent)
    }

    /// The window of the model in use; a model the page does not know falls back to the default.
    static func windowFor(_ composer: Composer) -> Int {
        (composer.model.flatMap { composer.contextWindows[$0] }) ?? composer.contextWindows["default"] ?? 0
    }
}

/// The failures of "Add steps", each a sentence the sheet shows beside Try again where trying again can help.
public enum StepLimitFailure: String, Equatable, Sendable, CaseIterable {
    /// No connection, or the request timed out.
    case offline
    /// 401: the device is not signed in any more.
    case signedOut
    /// 403: the person may read the thread but not drive it.
    case forbidden
    /// 404: the thread is not there.
    case unavailable
    /// 409 `no_step_limit`: the turn ended or has no limit, so there is nothing to raise.
    case noStepLimit
    /// 429, once the wait the server asked for was too long to take silently.
    case tooManyRequests
    /// A 5xx answer, or anything else the app cannot say better.
    case serverProblem

    public init(_ outcome: ThreadActionOutcome) {
        switch outcome {
        case .failed(.offline): self = .offline
        case .failed(.needsPairing): self = .signedOut
        case .failed(.notFound): self = .unavailable
        case .failed: self = .serverProblem
        case .refused(let code, _, _, _):
            switch code {
            case "forbidden": self = .forbidden
            case "not_found": self = .unavailable
            case "no_step_limit": self = .noStepLimit
            case "rate_limited": self = .tooManyRequests
            default: self = .serverProblem
            }
        case .done, .alreadySent: self = .serverProblem
        }
    }

    /// Whether Try again can change the outcome.
    public var isRetryable: Bool {
        switch self {
        case .offline, .tooManyRequests, .serverProblem: true
        case .signedOut, .forbidden, .unavailable, .noStepLimit: false
        }
    }
}

/// The steps part of the sheet and the "Add steps" request behind it. The thread show feeds it; a successful request
/// keeps the answer's numbers until the next show. Pure state: the sheet's model and view only ask it.
public struct StepLimitState: Equatable, Sendable {
    public enum Phase: Equatable, Sendable {
        case idle
        /// The request is on its way to the server.
        case requesting
        case failed(StepLimitFailure)
    }

    public private(set) var turn: ComposerTurn?
    public private(set) var phase: Phase = .idle

    public init() {}

    /// The composer of a thread show. Ignored while a request runs, so a page read from before the raise cannot take the
    /// new numbers back. A turn that ended leaves nothing to raise, so a failure about it goes too.
    public mutating func showReported(_ turn: ComposerTurn?) {
        guard phase != .requesting else { return }
        self.turn = turn
        if turn == nil || (turn?.canAddSteps == true && phase == .failed(.noStepLimit)) { phase = .idle }
    }

    /// Whether a request may start now.
    public var canRequest: Bool {
        guard turn?.canAddSteps == true else { return false }
        if case .failed(let failure) = phase { return failure.isRetryable }
        return phase == .idle
    }

    /// The person pressed the button. False when a request already runs or there is nothing to raise, so a second tap
    /// sends nothing.
    public mutating func begin() -> Bool {
        guard canRequest else { return false }
        phase = .requesting
        return true
    }

    public mutating func finish(_ result: StepLimitResult) {
        guard phase == .requesting else { return }
        switch result.outcome {
        case .done:
            phase = .idle
            if let next = result.turn { turn = next }
        default:
            phase = .failed(StepLimitFailure(result.outcome))
        }
    }

    /// The device went online: a failure that only said there was no connection is gone.
    public mutating func connectivityChanged(isOffline: Bool) {
        if !isOffline, phase == .failed(.offline) { phase = .idle }
    }
}

/// What the sheet's steps part draws, from the state and from what the screen knows about the person.
public struct StepsPart: Equatable, Sendable {
    public enum Explanation: Equatable, Sendable {
        /// Yak started the turn, so it pauses at this many steps.
        case pausesAt(Int)
        /// A person started it, so Claude keeps going until it is done.
        case runsUntilDone
    }

    public let taken: Int
    public let limit: Int?
    /// 0...1; nil without a limit.
    public let fraction: Double?
    public let isNearLimit: Bool
    public let explanation: Explanation
    /// "Add N steps" is drawn: the server says steps can be added and the person may drive the thread.
    public let showsAddButton: Bool
    public let stepsToAdd: Int
    public let isRequesting: Bool
    public let failure: StepLimitFailure?
    /// The button needs the server and the device is offline: it is disabled and the sheet says why.
    public let needsConnection: Bool

    public var showsRetry: Bool { failure?.isRetryable == true }
    public var buttonIsEnabled: Bool { showsAddButton && !isRequesting && !needsConnection }

    /// Nil hides the steps part: no turn runs.
    public static func make(state: StepLimitState, canDrive: Bool, isOffline: Bool) -> StepsPart? {
        guard let turn = state.turn else { return nil }
        let failure: StepLimitFailure? = if case .failed(let reason) = state.phase { reason } else { nil }
        let fraction = turn.limit.flatMap { $0 > 0 ? min(1, Double(turn.steps) / Double($0)) : nil }
        let showsButton =
            canDrive && turn.canAddSteps && turn.stepsToAdd > 0 && failure != .forbidden && failure != .noStepLimit
        return StepsPart(
            taken: turn.steps, limit: turn.limit, fraction: fraction,
            isNearLimit: (fraction ?? 0) >= Double(ContextRing.nearPercent) / 100,
            explanation: turn.limit.map { .pausesAt($0) } ?? .runsUntilDone,
            showsAddButton: showsButton, stepsToAdd: turn.stepsToAdd,
            isRequesting: state.phase == .requesting, failure: failure,
            needsConnection: showsButton && isOffline && state.phase != .requesting)
    }
}
