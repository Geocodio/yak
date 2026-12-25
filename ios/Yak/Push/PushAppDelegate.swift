import UIKit
import UserNotifications
import YakKit
import os

/// Takes the device token and the taps from iOS.
final class PushAppDelegate: NSObject, UIApplicationDelegate, UNUserNotificationCenterDelegate {
    /// `YakApp` sets it before iOS calls the delegate, also when iOS starts the app without a window.
    static var push: PushController?

    func application(
        _ application: UIApplication,
        didFinishLaunchingWithOptions launchOptions: [UIApplication.LaunchOptionsKey: Any]? = nil
    ) -> Bool {
        UNUserNotificationCenter.current().delegate = self
        return true
    }

    func application(_ application: UIApplication, didRegisterForRemoteNotificationsWithDeviceToken deviceToken: Data) {
        Task { await Self.push?.didRegister(deviceToken: deviceToken) }
    }

    func application(_ application: UIApplication, didFailToRegisterForRemoteNotificationsWithError error: any Error) {
        Logger(subsystem: "Yak", category: "Push")
            .error("APNs registration failed: \(String(describing: type(of: error)), privacy: .public)")
    }

    nonisolated func userNotificationCenter(
        _ center: UNUserNotificationCenter, willPresent notification: UNNotification,
        withCompletionHandler completionHandler: @escaping @Sendable (UNNotificationPresentationOptions) -> Void
    ) {
        let payload = PushPayload.make(userInfo: notification.request.content.userInfo)
        Task { @MainActor in
            guard let payload, let push = Self.push else { return completionHandler([.banner, .list, .sound]) }
            completionHandler(await push.foreground(for: payload)?.showsBanner == true ? [.banner, .list, .sound] : [])
        }
    }

    nonisolated func userNotificationCenter(
        _ center: UNUserNotificationCenter, didReceive response: UNNotificationResponse,
        withCompletionHandler completionHandler: @escaping @Sendable () -> Void
    ) {
        let payload = PushPayload.make(userInfo: response.notification.request.content.userInfo)
        Task { @MainActor in
            if let payload { await Self.push?.didTap(payload) }
            completionHandler()
        }
    }
}
