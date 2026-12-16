import AppKit
import QuickCore
import ServiceManagement
import SwiftUI
import YakKit

/// The login item of the app: what `SMAppService.mainApp` says, read each time.
@MainActor
struct MainAppLoginItem: LoginItemControl {
    var state: LoginItemState {
        switch SMAppService.mainApp.status {
        case .enabled: .enabled
        case .requiresApproval: .needsApproval
        default: .disabled
        }
    }

    func enable() throws { try SMAppService.mainApp.register() }
    func disable() throws { try SMAppService.mainApp.unregister() }
}

/// The Settings window of board "Settings": the hotkey, open at login and the installations.
struct SettingsView: View {
    static let width: CGFloat = 600

    @Bindable var model: SettingsModel
    let addInstallation: () -> Void

    var body: some View {
        VStack(spacing: 20) {
            card {
                row(title: "New task hotkey", detail: "Opens the window over any app", problem: model.hotkeyMessage) {
                    HotkeyField(hotkey: model.hotkey, choose: model.chooseHotkey)
                }
                Divider().overlay(Color(nsColor: Theme.quickHairline))
                row(title: "Open at login", detail: "Keeps the hotkey ready. The main window stays closed.") {
                    Toggle(
                        "Open at login",
                        isOn: Binding(get: { model.opensAtLogin }, set: { model.setOpensAtLogin($0) })
                    )
                    .labelsHidden()
                    .toggleStyle(.switch)
                    .tint(Theme.accent)
                }
                if let message = model.loginItemMessage {
                    Text(message)
                        .font(.system(size: 12.5))
                        .foregroundStyle(Theme.warning)
                        .frame(maxWidth: .infinity, alignment: .leading)
                        .padding(.horizontal, 14)
                        .padding(.bottom, 10)
                }
            }
            if model.notificationsAreOff { notificationsOff }
            installations
        }
        .padding(.horizontal, 24)
        .padding(.top, 10)
        .padding(.bottom, 24)
        .frame(width: Self.width)
        .background(Theme.background)
        .onReceive(NotificationCenter.default.publisher(for: NSApplication.didBecomeActiveNotification)) { _ in
            model.refreshLoginItem()
            Task { await model.refreshNotifications() }
        }
        .task { await model.refreshNotifications() }
        .onChange(of: model.notice) { _, text in announce(text) }
        .onChange(of: model.hotkeyMessage) { _, text in announce(text) }
        .alert(
            alertTitle, isPresented: questionIsShown,
            presenting: model.signOutQuestion
        ) { question in
            Button("Sign out", role: .destructive) { Task { await model.confirmSignOut(question) } }
            Button("Cancel", role: .cancel) { model.cancelSignOut() }
        } message: { question in
            Text(question.message)
        }
    }

    private func announce(_ text: String?) {
        if let text { AccessibilityNotification.Announcement(text).post() }
    }

    private var alertTitle: Text {
        let name = model.signOutQuestion?.name ?? ""
        return Text("Sign out of \(name)?")
    }

    private var questionIsShown: Binding<Bool> {
        Binding(get: { model.signOutQuestion != nil }, set: { if !$0 { model.cancelSignOut() } })
    }

    private var notificationsOff: some View {
        card {
            row(title: "Notifications are off", detail: "Turn them on to hear when a thread needs you") {
                Button("Open System Settings") { model.openNotificationSettings() }
            }
        }
    }

    private var installations: some View {
        card {
            HStack {
                Text("Installations").font(.system(size: 13.5, weight: .semibold))
                Spacer()
                Button(action: addInstallation) {
                    Label("Add", systemImage: "plus").font(.system(size: 13, weight: .medium))
                }
            }
            .padding(.horizontal, 14)
            .padding(.vertical, 10)
            ForEach(model.installations) { installation in
                Divider().overlay(Color(nsColor: Theme.quickHairline))
                installationRow(installation)
            }
            if let notice = model.notice {
                Divider().overlay(Color(nsColor: Theme.quickHairline))
                Text(notice)
                    .font(.system(size: 13))
                    .foregroundStyle(Theme.textMuted)
                    .frame(maxWidth: .infinity, alignment: .leading)
                    .padding(14)
                    .accessibilityAddTraits(.updatesFrequently)
            }
        }
    }

    private func installationRow(_ installation: Instance) -> some View {
        HStack(spacing: 12) {
            Text(InstanceInitial.make(name: installation.name, host: installation.url.host()))
                .font(.system(size: 13.5, weight: .semibold))
                .foregroundStyle(.white)
                .frame(width: 32, height: 32)
                .background(Theme.installationTint(installation.tint?.rawValue), in: RoundedRectangle(cornerRadius: 9))
                .accessibilityHidden(true)
            VStack(alignment: .leading, spacing: 0) {
                Text(installation.name).font(.system(size: 13.5, weight: .semibold))
                Text(installation.url.host() ?? installation.url.absoluteString)
                    .font(.system(size: 13.5))
                    .foregroundStyle(Theme.textMuted)
            }
            Spacer()
            if installation.id == model.defaultInstallation, model.installations.count > 1 {
                Text("Default for hotkey")
                    .font(.system(size: 13, weight: .medium))
                    .foregroundStyle(Theme.textMuted)
                    .padding(.horizontal, 8)
                    .padding(.vertical, 3)
                    .background(Color(nsColor: Theme.quickBadgeFill), in: RoundedRectangle(cornerRadius: 6))
            }
            Button("Sign out") { Task { await model.signOut(installation.id) } }
                .font(.system(size: 13, weight: .medium))
                .accessibilityLabel(Text("Sign out of \(installation.name)"))
        }
        .padding(.horizontal, 14)
        .padding(.vertical, 12)
    }

    private func card<Content: View>(@ViewBuilder _ content: () -> Content) -> some View {
        VStack(spacing: 0, content: content)
            .background(Theme.panel, in: RoundedRectangle(cornerRadius: 11))
            .overlay(RoundedRectangle(cornerRadius: 11).stroke(Color(nsColor: Theme.quickHairline)))
            .foregroundStyle(Theme.text)
    }

    private func row<Trailing: View>(
        title: LocalizedStringKey, detail: LocalizedStringKey, problem: String? = nil,
        @ViewBuilder trailing: () -> Trailing
    ) -> some View {
        VStack(alignment: .leading, spacing: 6) {
            HStack(spacing: 16) {
                VStack(alignment: .leading, spacing: 0) {
                    Text(title).font(.system(size: 13.5, weight: .semibold))
                    Text(detail).font(.system(size: 13.5)).foregroundStyle(Theme.textMuted)
                }
                Spacer()
                trailing()
            }
            if let problem {
                Text(problem).font(.system(size: 12.5)).foregroundStyle(Theme.failure)
                    .frame(maxWidth: .infinity, alignment: .trailing)
            }
        }
        .padding(.horizontal, 14)
        .padding(.vertical, 12)
    }
}

/// The Settings window. Command-W closes it.
final class SettingsWindow: NSWindow {
    override var canBecomeKey: Bool { true }

    override func performKeyEquivalent(with event: NSEvent) -> Bool {
        guard CommandKey.shortcut(for: event) == .closeWindow else { return super.performKeyEquivalent(with: event) }
        close()
        return true
    }
}

/// One Settings window at a time: opening it again brings the open one to the front.
@MainActor
final class SettingsWindowController: NSObject, NSWindowDelegate {
    let model: SettingsModel
    private let addInstallation: () -> Void
    private var window: SettingsWindow?

    init(model: SettingsModel, addInstallation: @escaping () -> Void) {
        self.model = model
        self.addInstallation = addInstallation
    }

    func show() {
        model.refreshLoginItem()
        if let window {
            NSApplication.shared.activate()
            window.makeKeyAndOrderFront(nil)
            return
        }
        let window = SettingsWindow(
            contentRect: NSRect(x: 0, y: 0, width: SettingsView.width, height: 300),
            styleMask: [.titled, .closable], backing: .buffered, defer: false)
        window.title = String(localized: "Settings")
        window.isReleasedWhenClosed = false
        window.delegate = self
        let host = NSHostingController(rootView: SettingsView(model: model, addInstallation: addInstallation))
        host.sizingOptions = [.preferredContentSize]
        window.contentViewController = host
        window.center()
        self.window = window
        NSApplication.shared.activate()
        window.makeKeyAndOrderFront(nil)
    }

    func windowWillClose(_ notification: Notification) { window = nil }
}
