import SwiftUI
import UIKit
import YakKit

/// The notification switches of one Yak and its test notification.
@MainActor @Observable
final class NotificationSettingsModel {
    enum Test: Equatable {
        case idle, sending, sent
        case failed(PushProblem)
    }

    private(set) var switches = NotificationSwitches(saved: nil)
    private(set) var test: Test = .idle
    /// Counts refused saves and tests, for one haptic each.
    private(set) var refusals = 0
    private let registrar: PushRegistrar
    private let yak: UUID
    private let sleep: @Sendable (Duration) async throws -> Void

    init(
        registrar: PushRegistrar, yak: UUID,
        sleep: @escaping @Sendable (Duration) async throws -> Void = { try await Task.sleep(for: $0) }
    ) {
        self.registrar = registrar
        self.yak = yak
        self.sleep = sleep
    }

    func load() async {
        switches = NotificationSwitches(saved: nil)
        do throws(PushProblem) { switches.loaded(try await registrar.preferences(instance: yak)) } catch {
            if !Task.isCancelled { switches.loadFailed(error) }
        }
    }

    func toggle(_ event: PushEvent, to isOn: Bool) async {
        guard switches.toggle(event, to: isOn) != nil else { return }
        do throws(PushProblem) {
            switches.saved(try await registrar.setPreference(event, isOn: isOn, instance: yak), for: event)
        } catch {
            switches.saveFailed(event, problem: error)
            refusals += 1
        }
    }

    func sendTest() async {
        guard test != .sending else { return }
        test = .sending
        do throws(PushProblem) { try await registrar.sendTestNotification(instance: yak) } catch {
            test = .failed(error)
            refusals += 1
            return
        }
        test = .sent
        do { try await sleep(.seconds(6)) } catch { return }
        if test == .sent { test = .idle }
    }
}

/// The part of the settings about notifications, with every state it can have.
struct NotificationSettings: View {
    let push: PushController
    let yak: Instance
    let model: NotificationSettingsModel
    @Environment(\.openURL) private var openURL

    var body: some View {
        if yak.push == nil || yak.push == .available {
            permission
            Section {
                rows
            } header: {
                Text("settings.notify.header \(yak.name)")
            } footer: {
                if let problem = model.switches.problem {
                    failure("settings.notify.saveFailed \(label(problem.event)) \(reason(problem.problem))")
                }
            }
            .task { await model.load() }
            .sensoryFeedback(.error, trigger: model.refusals)
            if push.authorization.allowsRegistration { testRow }
        } else {
            Section {
            } footer: {
                Text(
                    yak.push == .noKey ? "settings.notify.noKey \(yak.name)" : "settings.notify.otherBuild \(yak.name)"
                )
                .font(.yak(.footnote)).accessibilityIdentifier("settings.notify.unavailable")
            }
        }
    }

    @ViewBuilder private var permission: some View {
        switch push.authorization {
        case .notDetermined:
            Section {
                Button("settings.notify.turnOn", systemImage: "bell") { Task { await push.turnOn() } }
                    .accessibilityIdentifier("settings.notify.turnOn")
            }
        case .denied:
            Section {
                Text("settings.notify.off")
                Button("settings.notify.openSettings") {
                    if let url = URL(string: UIApplication.openNotificationSettingsURLString) { openURL(url) }
                }
                .accessibilityIdentifier("settings.notify.openSettings")
            }
        case .authorized, .provisional, .ephemeral: EmptyView()
        }
    }

    @ViewBuilder private var rows: some View {
        if case .failed(let problem) = model.switches.load {
            VStack(alignment: .leading, spacing: 4) {
                Text("settings.notify.loadFailed")
                Text(reason(problem)).font(.yak(.footnote)).foregroundStyle(Color.yakMuted)
            }
            .accessibilityElement(children: .combine)
            Button("common.retry") { Task { await model.load() } }.accessibilityIdentifier("settings.notify.retry")
        } else {
            ForEach(PushEvent.switches, id: \.rawValue) { event in
                Toggle(
                    label(event),
                    isOn: Binding(
                        get: { model.switches.isOn(event) },
                        set: { isOn in Task { await model.toggle(event, to: isOn) } })
                )
                .tint(Color.yakRust)
                .disabled(model.switches.load == .loading || model.switches.isSaving(event))
                .redacted(reason: model.switches.load == .loading ? .placeholder : [])
                .accessibilityIdentifier("settings.switch.\(event.rawValue)")
            }
        }
    }

    private var testRow: some View {
        Section {
            Button {
                Task { await model.sendTest() }
            } label: {
                switch model.test {
                case .sending:
                    HStack(spacing: 12) {
                        ProgressView().accessibilityHidden(true)
                        Text("settings.test.sending")
                    }
                case .sent: Label("settings.test.sent", systemImage: "checkmark")
                case .idle, .failed: Label("settings.test.send", systemImage: "bell")
                }
            }
            .disabled(model.test == .sending)
            .accessibilityIdentifier("settings.test")
        } footer: {
            if case .failed(let problem) = model.test { failure("\(reason(problem))") }
        }
    }

    private func failure(_ text: LocalizedStringKey) -> some View {
        Text(text).font(.yak(.footnote)).foregroundStyle(Color.yakDanger).accessibilityIdentifier(
            "settings.notify.failed")
    }

    private func label(_ event: PushEvent) -> String {
        switch event {
        case .needsYou: String(localized: "settings.switch.needsYou")
        case .turnFinished: String(localized: "settings.switch.turnFinished")
        case .pullRequest: String(localized: "settings.switch.pullRequest")
        default: String(localized: "settings.switch.stackUsage")
        }
    }

    private func reason(_ problem: PushProblem) -> String {
        switch problem {
        case .offline: String(localized: "settings.reason.offline")
        case .unavailable: String(localized: "settings.reason.busy")
        case .needsPairing: String(localized: "settings.reason.pairAgain")
        case .noPushToken: String(localized: "settings.reason.noToken")
        case .rateLimited: String(localized: "settings.reason.rateLimited")
        case .appTooOld: String(localized: "settings.reason.updateApp")
        case .serverTooOld: String(localized: "settings.reason.updateYak")
        case .rejected(_, let message), .invalid(let message), .other(let message):
            message.isEmpty ? String(localized: "settings.reason.generic") : message
        case .pushUnavailable, .environmentMismatch, .threadClosed, .notFound:
            String(localized: "settings.reason.generic")
        }
    }
}
