import BackgroundTasks
import Foundation
import os

/// Lets iOS wake the app now and then, so the badge follows what the person did on another device.
enum BackgroundRefresh {
    /// `project.yml` permits this identifier.
    static let identifier = (Bundle.main.bundleIdentifier ?? "") + ".refresh"

    static func schedule() {
        let request = BGAppRefreshTaskRequest(identifier: identifier)
        request.earliestBeginDate = Date(timeIntervalSinceNow: 60 * 60)
        BGTaskScheduler.shared.submitTaskRequest(request) { error in
            guard error != nil else { return }
            Logger(subsystem: "Yak", category: "BackgroundRefresh").error("not scheduled")
        }
    }
}
