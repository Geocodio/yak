import Foundation
import Observation
import YakKit

/// The steps part of the context sheet of one thread, and the "Add steps" request behind it.
@MainActor @Observable
final class ContextSheetModel {
    private(set) var steps = StepLimitState()
    /// Counts the raises that succeeded, so the sheet can tell VoiceOver once for each.
    private(set) var raisedCount = 0
    /// The steps the last success added, for what VoiceOver says.
    private(set) var lastAdded = 0

    @ObservationIgnored private let engine: @MainActor () -> ThreadEngine?

    init(engine: @escaping @MainActor () -> ThreadEngine?) {
        self.engine = engine
    }

    func showReported(_ composer: Composer?) {
        steps.showReported(composer?.turn)
    }

    func connectivityChanged(isOffline: Bool) {
        steps.connectivityChanged(isOffline: isOffline)
    }

    /// Sends "Add steps" once; a tap while the request runs sends nothing.
    func addSteps() async {
        let toAdd = steps.turn?.stepsToAdd ?? 0
        guard steps.begin() else { return }
        let result = await engine()?.addSteps() ?? StepLimitResult(outcome: .failed(.offline))
        steps.finish(result)
        if result.outcome == .done {
            lastAdded = toAdd
            raisedCount += 1
        }
    }
}
