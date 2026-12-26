import UIKit
import UserNotifications
import YakKit
import os

/// The system's notification permission and the registration with APNs, behind a seam tests replace.
protocol NotificationPermission: Sendable {
    func authorization() async -> NotificationAuthorization
    /// Asks the system for alert, sound and badge. Only an explicit tap reaches it.
    func request() async
    @MainActor func registerForRemoteNotifications()
    @MainActor func unregisterForRemoteNotifications()
}

struct SystemNotificationPermission: NotificationPermission {
    func authorization() async -> NotificationAuthorization {
        let settings = await UNUserNotificationCenter.current().notificationSettings()
        switch settings.authorizationStatus {
        case .notDetermined: return .notDetermined
        case .denied: return .denied
        case .authorized: return .authorized
        case .provisional: return .provisional
        case .ephemeral: return .ephemeral
        @unknown default: return .denied
        }
    }

    func request() async {
        do {
            _ = try await UNUserNotificationCenter.current().requestAuthorization(options: [.alert, .sound, .badge])
        } catch {
            Logger(subsystem: "Yak", category: "Push").error("iOS did not ask for the notification permission")
        }
    }

    @MainActor func registerForRemoteNotifications() {
        UIApplication.shared.registerForRemoteNotifications()
    }

    @MainActor func unregisterForRemoteNotifications() {
        UIApplication.shared.unregisterForRemoteNotifications()
    }
}
