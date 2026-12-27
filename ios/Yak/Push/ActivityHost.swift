import Foundation
import YakKit

#if os(iOS)
    import ActivityKit
#endif

/// The part of ActivityKit the controller uses, so its rules are tested without the system.
protocol ActivityHost: Sendable {
    func running() async -> [RunningActivity]
    func end(_ activityID: String) async
    /// Yields when an activity started (also by a push), ended or was dismissed.
    func changes() -> AsyncStream<Void>
    func pushToStartTokens() -> AsyncStream<Data>
}

#if os(iOS)
    /// The start of each running activity: the turn's start from the content, or the time the activity was first seen.
    final class ActivityStartLedger: @unchecked Sendable {
        private let lock = NSLock()
        private var firstSeen: [String: Date] = [:]

        func startedAt(of activityID: String, turnStartedAt: String, now: Date = Date()) -> Date {
            for options: ISO8601DateFormatter.Options in [
                [.withInternetDateTime, .withFractionalSeconds], [.withInternetDateTime],
            ] {
                let formatter = ISO8601DateFormatter()
                formatter.formatOptions = options
                if let date = formatter.date(from: turnStartedAt) { return date }
            }
            return lock.withLock {
                if let seen = firstSeen[activityID] { return seen }
                firstSeen[activityID] = now
                return now
            }
        }
    }

    /// `Activity<ThreadActivityAttributes>`.
    final class SystemActivityHost: ActivityHost, @unchecked Sendable {
        private let ledger = ActivityStartLedger()

        func running() async -> [RunningActivity] {
            Activity<ThreadActivityAttributes>.activities.compactMap { activity in
                guard activity.activityState == .active || activity.activityState == .stale,
                    let instance = URL(string: activity.attributes.instance)
                else { return nil }
                return RunningActivity(
                    activityID: activity.id, instance: instance, threadID: activity.attributes.threadId,
                    startedAt: ledger.startedAt(of: activity.id, turnStartedAt: activity.content.state.turnStartedAt))
            }
        }

        func end(_ activityID: String) async {
            guard let activity = Activity<ThreadActivityAttributes>.activities.first(where: { $0.id == activityID })
            else { return }
            await activity.end(activity.content, dismissalPolicy: .immediate)
        }

        func changes() -> AsyncStream<Void> {
            AsyncStream { continuation in
                let watcher = Watcher(continuation)
                for activity in Activity<ThreadActivityAttributes>.activities { watcher.watch(activity) }
                let updates = Task {
                    for await activity in Activity<ThreadActivityAttributes>.activityUpdates {
                        watcher.watch(activity)
                        continuation.yield()
                    }
                }
                continuation.onTermination = { _ in updates.cancel() }
            }
        }

        func pushToStartTokens() -> AsyncStream<Data> {
            AsyncStream { continuation in
                let updates = Task {
                    for await token in Activity<ThreadActivityAttributes>.pushToStartTokenUpdates {
                        continuation.yield(token)
                    }
                }
                continuation.onTermination = { _ in updates.cancel() }
            }
        }

        /// Reports each activity's state changes once, however many times it is seen.
        private final class Watcher: @unchecked Sendable {
            private let continuation: AsyncStream<Void>.Continuation
            private let lock = NSLock()
            private var ids: Set<String> = []

            init(_ continuation: AsyncStream<Void>.Continuation) { self.continuation = continuation }

            func watch(_ activity: Activity<ThreadActivityAttributes>) {
                guard lock.withLock({ ids.insert(activity.id).inserted }) else { return }
                nonisolated(unsafe) let watched = activity
                Task { [continuation] in
                    for await _ in watched.activityStateUpdates { continuation.yield() }
                    continuation.yield()
                }
            }
        }
    }
#else
    /// Live Activities exist on iPhone and iPad only.
    struct SystemActivityHost: ActivityHost {
        func running() async -> [RunningActivity] { [] }
        func end(_ activityID: String) async {}
        func changes() -> AsyncStream<Void> { AsyncStream { $0.finish() } }
        func pushToStartTokens() -> AsyncStream<Data> { AsyncStream { $0.finish() } }
    }
#endif
