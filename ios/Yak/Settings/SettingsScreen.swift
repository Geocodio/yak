import SwiftUI
import YakKit

/// The Yaks of this phone and the app's own settings. Everything else is in the web app.
struct SettingsScreen: View {
    let app: AppModel

    @State private var showsAdd = false
    @State private var confirmingRemoval: Instance?
    @State private var notifications: NotificationSettingsModel?

    private var active: Instance? {
        if case .yak(let yak) = app.route { yak } else { nil }
    }

    var body: some View {
        NavigationStack {
            List {
                Section("settings.yaks") {
                    ForEach(app.yaks) { row($0) }
                    Button("settings.addYak", systemImage: "plus") { showsAdd = true }.accessibilityIdentifier(
                        "settings.addYak")
                }
                if let active, let notifications {
                    NotificationSettings(push: app.push, yak: active, model: notifications)
                }
                if let active {
                    Section {
                        Button("settings.removeYak \(active.name)", role: .destructive) { confirmingRemoval = active }
                            .foregroundStyle(Color.yakDanger)
                            .disabled(app.removing.contains(active.id))
                            .accessibilityIdentifier("settings.removeActive")
                    }
                }
                Section {
                } footer: {
                    Text(verbatim: Self.version).font(.yak(.footnote)).accessibilityIdentifier("settings.version")
                }
            }
            .environment(\.defaultMinListRowHeight, 50)
            .tint(Color.yakAction)
            .navigationTitle("settings.title")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .cancellationAction) {
                    Button(role: .close) { app.showsSettings = false }.accessibilityIdentifier("settings.close")
                }
            }
        }
        .accessibilityIdentifier("settings.screen")
        .onAppear {
            if let active { notifications = NotificationSettingsModel(registrar: app.push.registrar, yak: active.id) }
        }
        .onChange(of: app.wantsScanner) { _, wantsScanner in if wantsScanner { showsAdd = true } }
        .sheet(isPresented: $showsAdd) { ConnectSheet(app: app, sheetDepth: 2, onClose: { showsAdd = false }) }
        .removalConfirmation(
            name: confirmingRemoval?.name ?? "",
            isPresented: Binding(get: { confirmingRemoval != nil }, set: { if !$0 { confirmingRemoval = nil } })
        ) {
            guard let yak = confirmingRemoval else { return }
            Task { await app.remove(yak) }
        }
        .sensoryFeedback(.warning, trigger: confirmingRemoval?.id) { _, new in new != nil }
    }

    private func row(_ yak: Instance) -> some View {
        let isActive = yak.id == active?.id
        let isRemoving = app.removing.contains(yak.id)
        let isSignedOut = app.signedOut.contains(yak.id)
        return HStack(spacing: 8) {
            Button {
                guard !isActive else { return }
                Task {
                    await app.show(yak)
                    app.showsSettings = false
                }
            } label: {
                HStack(spacing: 12) {
                    InstanceTintTile(instance: yak)
                    VStack(alignment: .leading, spacing: 2) {
                        Text(yak.name).foregroundStyle(Color.primary)
                        Group {
                            if isRemoving {
                                Text("settings.removing")
                            } else if isSignedOut {
                                Text("settings.signedOut")
                            } else {
                                Text(verbatim: yak.url.host() ?? "")
                            }
                        }
                        .font(.yak(.footnote, .medium)).foregroundStyle(Color.yakMuted)
                    }
                    Spacer(minLength: 8)
                    if isRemoving {
                        ProgressView().accessibilityHidden(true)
                    } else if isActive || !isSignedOut {
                        Image(systemName: isActive ? "checkmark" : "chevron.right")
                            .font(.yak(isActive ? .body : .footnote, .semibold))
                            .foregroundStyle(isActive ? Color.yakAction : Color.yakMuted)
                            .accessibilityHidden(true)
                    }
                }
                .contentShape(.rect)
            }
            .buttonStyle(.plain)
            .accessibilityElement(children: .combine)
            .accessibilityAddTraits(isActive ? .isSelected : [])
            .accessibilityIdentifier("settings.yak.\(yak.url.host() ?? "")")
            if isSignedOut, !isRemoving {
                Button("notice.pairAgain") {
                    app.addressToConnect = yak.url
                    showsAdd = true
                }
                .font(.yak(.subheadline, .semibold))
                .foregroundStyle(Color.yakAction)
                .frame(minHeight: 44)
                .buttonStyle(.borderless)
                .accessibilityIdentifier("settings.pairAgain.\(yak.url.host() ?? "")")
            }
        }
        .opacity(isRemoving ? 0.5 : 1)
        .disabled(isRemoving)
        .swipeActions(edge: .trailing) {
            Button("settings.remove", role: .destructive) { confirmingRemoval = yak }
        }
    }

    private static var version: String {
        let build = Bundle.main.object(forInfoDictionaryKey: "CFBundleVersion") as? String ?? "0"
        return "Yak \(DeviceDescription.appVersion()) (\(build))"
    }
}
