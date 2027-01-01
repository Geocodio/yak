import Foundation
import Observation
import YakKit
import os

/// What push does for the app: the permission, the registration of this phone with every Yak that can push to this
/// build, the badge, the Live Activities, and where a tap goes.
@MainActor @Observable
final class PushController {
    private(set) var authorization: NotificationAuthorization = .notDetermined
    /// Opens what a tap points at.
    @ObservationIgnored var open: @MainActor (PushDestination) async -> Void = { _ in }
    /// The thread the person looks at. A push about it stays silent.
    @ObservationIgnored var visibleThread: @MainActor () -> VisibleThread? = { nil }

    @ObservationIgnored let registrar: PushRegistrar
    @ObservationIgnored private let instances: InstanceStore
    @ObservationIgnored private let permission: any NotificationPermission
    @ObservationIgnored private let center: any NotificationCenterClient
    @ObservationIgnored private let activities: any ActivityHost
    @ObservationIgnored private var hasStarted = false
    @ObservationIgnored private var isReconciling = false
    @ObservationIgnored private var needsAnotherReconcile = false

    init(
        instances: InstanceStore, registrar: PushRegistrar,
        permission: any NotificationPermission = SystemNotificationPermission(),
        center: any NotificationCenterClient = SystemNotificationCenter(),
        activities: any ActivityHost = SystemActivityHost()
    ) {
        self.instances = instances
        self.registrar = registrar
        self.permission = permission
        self.center = center
        self.activities = activities
    }

    // MARK: Registration

    func start() async {
        guard !hasStarted else { return }
        hasStarted = true
        await registrar.start()
        let changes = activities.changes()
        Task { [weak self] in for await _ in changes { await self?.reconcileActivities() } }
        let tokens = activities.pushToStartTokens()
        Task { [registrar] in
            for await token in tokens { await registrar.setToken(PushRegistrar.hex(token), kind: .liveActivityStart) }
        }
        await reconcileActivities()
        await registerIfAllowed()
        await refreshBadge()
    }

    /// The person can change the permission in iOS Settings while the app is away.
    func registerIfAllowed() async {
        authorization = await permission.authorization()
        if authorization.allowsRegistration { permission.registerForRemoteNotifications() }
        await registrar.sync()
    }

    func turnOn() async {
        await permission.request()
        await registerIfAllowed()
    }

    /// True when the app should offer notifications: the Yak can push, and iOS, which asks a person only one time, has
    /// not asked yet.
    func paired(_ yak: Instance) async -> Bool {
        authorization = await permission.authorization()
        switch NotificationOnboarding.afterPairing(availability: yak.push, authorization: authorization) {
        case .explain: return true
        case .register, .skip:
            await registerIfAllowed()
            return false
        }
    }

    func didRegister(deviceToken: Data) async {
        await registrar.setToken(PushRegistrar.hex(deviceToken), kind: .alert)
    }

    /// The Yaks told the app their counts and whether they can push.
    func yaksRefreshed() async {
        await registrar.sync()
        await reconcileActivities()
        await refreshBadge()
    }

    /// Takes everything of a Yak off the phone: its notifications, its Live Activities and its registration. The Yak
    /// drops its own side when it learns that the phone is gone.
    func forget(_ yak: Instance, id: UUID? = nil) async {
        // A push names its Yak by an address that the server claims, so the Yaks that stay are asked first.
        let paired = await instances.all()
        let known = paired.contains { $0.id == yak.id } ? paired : paired + [yak]
        for activity in await running(among: known) where activity.instance == yak.url {
            await activities.end(activity.activityID)
        }
        let identifiers = PushCleanup.identifiers(in: await center.delivered(), from: yak, among: known)
        if !identifiers.isEmpty { center.remove(identifiers) }
        await registrar.forget(id ?? yak.id)
        // shortcut: a Yak that could not be told keeps pushing while other Yaks are paired, until the phone is removed
        // in its settings; keep the sign-in and try the unpairing again when that turns out to matter.
        if paired.isEmpty { permission.unregisterForRemoteNotifications() }
        await refreshBadge()
    }

    // MARK: Notifications

    /// How a push shows while the app is in front; nil when no paired Yak sent it.
    func foreground(for payload: PushPayload) async -> PushForeground? {
        let paired = await instances.all()
        await applyCount(of: payload, among: paired)
        if let sender = payload.yak {
            guard let address = URL(string: sender.instance), InstanceMatch.instance(for: address, in: paired) != nil
            else { return nil }
        }
        return PushForeground.make(payload, visible: Set([visibleThread()].compactMap(\.self)), instances: paired)
    }

    func didTap(_ payload: PushPayload) async {
        let paired = await instances.all()
        await applyCount(of: payload, among: paired)
        guard let destination = PushDestination.make(payload, instances: paired) else { return }
        await open(destination)
    }

    private func applyCount(of payload: PushPayload, among paired: [Instance]) async {
        if let yak = payload.yak, let count = yak.needsYouCount, let address = URL(string: yak.instance),
            let match = InstanceMatch.instance(for: address, in: paired)
        {
            do { try await instances.setNeedsYouCount(match.id, count) } catch {
                Logger(subsystem: "Yak", category: "Push").error("The count was not stored")
            }
        }
        await refreshBadge()
    }

    /// The badge counts what waits on all Yaks together.
    private func refreshBadge() async { await center.setBadge(await instances.badgeCount()) }

    // MARK: Live Activities

    /// A Yak starts an activity by push. Two Yaks can start more than the phone should show, and one thread can get
    /// two, so the extra ones end here, and each Yak learns which of its threads the phone shows.
    private func reconcileActivities() async {
        guard !isReconciling else {
            needsAnotherReconcile = true
            return
        }
        isReconciling = true
        defer { isReconciling = false }
        repeat {
            needsAnotherReconcile = false
            let paired = await instances.all()
            let eligible = paired.filter { $0.push == .available }
            let plan = LiveActivityPlanner.reconcile(
                running: await running(among: paired), instances: eligible.map(\.url))
            for activityID in plan.endActivityIDs { await activities.end(activityID) }
            for yak in eligible { await registrar.reportActivities(plan.reports[yak.url] ?? [], instance: yak.id) }
        } while needsAnotherReconcile
    }

    /// A push names the Yak by the address the server knows, which can differ from the paired one.
    private func running(among paired: [Instance]) async -> [RunningActivity] {
        await activities.running().map { activity in
            RunningActivity(
                activityID: activity.activityID,
                instance: InstanceMatch.instance(for: activity.instance, in: paired)?.url ?? activity.instance,
                threadID: activity.threadID, startedAt: activity.startedAt)
        }
    }
}
