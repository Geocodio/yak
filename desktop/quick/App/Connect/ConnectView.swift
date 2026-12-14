import QuickCore
import SwiftUI

/// What the buttons of the Connect window do.
struct ConnectActions {
    var primary: () -> Void = {}
    var cancel: () -> Void = {}
}

/// The Connect window drawn from plain values, so the debug renderer can show every state without a model.
struct ConnectView: View {
    @Binding var address: String
    let state: ConnectState
    let isStarting: Bool
    let isFieldLocked: Bool
    let actions: ConnectActions

    @FocusState private var isFieldFocused: Bool

    var body: some View {
        VStack(spacing: 0) {
            Image("walker")
                .resizable()
                .frame(width: 120, height: 120)
                .padding(.top, 44 + 20 - 22)
                .padding(.bottom, -8)
                .accessibilityHidden(true)
            Text("Connect to your Yak")
                .font(.system(size: 26, weight: .semibold))
                .tracking(-0.5)
                .foregroundStyle(Theme.text)
                .padding(.top, 17)
                .padding(.bottom, 11)
                .accessibilityAddTraits(.isHeader)
            Text("Enter the address you open in the browser.")
                .font(.system(size: 14.5))
                .foregroundStyle(Theme.textMuted)
                .padding(.bottom, 26)
            field
            message
            buttons
            if showsFooter {
                Text("Your browser opens, you approve this Mac, and you come back here signed in.")
                    .font(.system(size: 13.5))
                    .foregroundStyle(Theme.textMuted)
                    .multilineTextAlignment(.center)
                    .lineSpacing(3)
                    .padding(.top, 14)
            }
            Spacer(minLength: 0)
        }
        .padding(.horizontal, 60)
        .frame(width: 520, height: 480)
        .background(Theme.background)
        .onChange(of: state) { _, new in announce(new) }
    }

    // MARK: Field

    private var field: some View {
        VStack(alignment: .leading, spacing: 6) {
            Text("Yak address")
                .font(.system(size: 13.5, weight: .semibold))
                .foregroundStyle(Theme.text)
            TextField(text: $address) { Text("Yak address") }
                .labelsHidden()
                .textFieldStyle(.plain)
                .font(.system(size: 15))
                .foregroundStyle(Theme.text)
                .padding(.horizontal, 13)
                .frame(height: 42)
                .background(Theme.panel, in: RoundedRectangle(cornerRadius: 9))
                .overlay(RoundedRectangle(cornerRadius: 9).strokeBorder(fieldBorder, lineWidth: 1))
                .focused($isFieldFocused)
                .allowsHitTesting(!isFieldLocked)
                .focusable(!isFieldLocked)
                .accessibilityLabel("Yak address")
                .onAppear { isFieldFocused = true }
        }
    }

    private var fieldBorder: Color {
        switch state {
        case .notYak, .insecureAddress: Theme.failure
        default: Theme.fieldBorder
        }
    }

    // MARK: Message

    @ViewBuilder private var message: some View {
        let row = messageRow
        if let row {
            HStack(alignment: .firstTextBaseline, spacing: 7) {
                row.icon
                row.text
                    .font(.system(size: 13.5))
                    .lineSpacing(2)
                    .fixedSize(horizontal: false, vertical: true)
                Spacer(minLength: 0)
            }
            .foregroundStyle(row.color)
            .padding(.top, 9)
            .padding(.bottom, 20)
            .frame(maxWidth: .infinity, alignment: .leading)
            .accessibilityElement(children: .combine)
        } else {
            Spacer().frame(height: 20)
        }
    }

    private struct MessageRow {
        var icon: AnyView
        var text: Text
        var color: Color
    }

    private var messageRow: MessageRow? {
        switch state {
        case .empty: nil
        case .checking: row(spinner, Text("Looking for Yak"), Theme.textMuted)
        case .found: row(symbol("checkmark"), Text("Found Yak. This app works with it."), Theme.ok)
        case .noAnswer:
            row(
                symbol("wifi.slash"), Text("No answer from this address. Check your connection or VPN."),
                Theme.warning)
        case .notYak:
            row(
                symbol("exclamationmark.triangle"),
                Text("There is no Yak at this address. Use the address you open in the browser."), Theme.failure)
        case .insecureAddress:
            row(symbol("exclamationmark.triangle"), Text("Use an address that starts with https."), Theme.failure)
        case .tooOld:
            row(
                symbol("exclamationmark.triangle"),
                Text("This Yak needs an update before the Mac app works with it. Ask the person who runs it."),
                Theme.warning)
        case .appTooOld:
            row(
                symbol("exclamationmark.triangle"),
                Text("This app is too old for this Yak. Update the app, then try again."), Theme.warning)
        case .waiting(let code):
            row(
                spinner, Text("Approve this Mac in your browser. The code there must be **\(code)**."),
                Theme.textMuted)
        case .ended:
            row(
                symbol("clock"), Text("The sign-in was not approved in time. Start again when you are ready."),
                Theme.warning)
        case .failed:
            row(symbol("exclamationmark.triangle"), Text("The sign-in did not finish. Try again."), Theme.warning)
        case .connected(let instance):
            row(symbol("checkmark"), Text("Connected to \(instance.name)."), Theme.ok)
        }
    }

    private func row(_ icon: some View, _ text: Text, _ color: Color) -> MessageRow {
        MessageRow(icon: AnyView(icon), text: text, color: color)
    }

    private func symbol(_ name: String) -> some View {
        Image(systemName: name)
            .font(.system(size: 12, weight: .semibold))
            .frame(width: 15, height: 15)
            .accessibilityHidden(true)
    }

    private var spinner: some View { ConnectSpinner() }

    private var showsFooter: Bool {
        switch state {
        case .empty, .checking, .found, .notYak, .insecureAddress: true
        default: false
        }
    }

    // MARK: Buttons

    @ViewBuilder private var buttons: some View {
        switch state {
        case .empty, .checking, .notYak, .insecureAddress:
            primaryButton("Sign in with your browser", isEnabled: false)
        case .found:
            primaryButton("Sign in with your browser", isEnabled: !isStarting, showsLink: true)
        case .noAnswer:
            primaryButton("Try again")
        case .tooOld, .appTooOld:
            primaryButton("Check again")
        case .waiting:
            HStack(spacing: 8) {
                primaryButton("Open the browser again")
                Button(action: actions.cancel) { Text("Cancel") }
                    .buttonStyle(ConnectSecondaryButtonStyle())
                    .keyboardShortcut(.cancelAction)
            }
        case .ended, .failed:
            primaryButton("Start again")
        case .connected:
            EmptyView()
        }
    }

    private func primaryButton(_ title: LocalizedStringKey, isEnabled: Bool = true, showsLink: Bool = false)
        -> some View
    {
        Button(action: actions.primary) {
            HStack(spacing: 8) {
                Text(title)
                if showsLink && isEnabled {
                    Image(systemName: "arrow.up.right.square").font(.system(size: 13, weight: .semibold))
                }
            }
            .frame(maxWidth: .infinity)
        }
        .buttonStyle(ConnectPrimaryButtonStyle())
        .disabled(!isEnabled)
        .keyboardShortcut(.defaultAction)
    }

    // MARK: Announcements

    private func announce(_ new: ConnectState) {
        let text: String? =
            switch new {
            case .empty, .connected: nil
            case .checking: String(localized: "Looking for Yak")
            case .found: String(localized: "Found Yak. This app works with it.")
            case .noAnswer: String(localized: "No answer from this address. Check your connection or VPN.")
            case .notYak:
                String(localized: "There is no Yak at this address. Use the address you open in the browser.")
            case .insecureAddress: String(localized: "Use an address that starts with https.")
            case .tooOld:
                String(
                    localized: "This Yak needs an update before the Mac app works with it. Ask the person who runs it.")
            case .appTooOld: String(localized: "This app is too old for this Yak. Update the app, then try again.")
            case .waiting(let code):
                String(localized: "Approve this Mac in your browser. The code there must be \(code).")
            case .ended: String(localized: "The sign-in was not approved in time. Start again when you are ready.")
            case .failed: String(localized: "The sign-in did not finish. Try again.")
            }
        if let text { AccessibilityNotification.Announcement(text).post() }
    }
}

/// The spinner of the board: a quarter arc on a faint ring. It stands still when the Mac reduces motion.
private struct ConnectSpinner: View {
    @Environment(\.accessibilityReduceMotion) private var reducesMotion
    @State private var angle = 0.0

    var body: some View {
        ZStack {
            Circle().stroke(lineWidth: 2).opacity(0.25)
            Circle().trim(from: 0, to: 0.25).stroke(style: StrokeStyle(lineWidth: 2, lineCap: .round))
                .rotationEffect(.degrees(-90))
        }
        .frame(width: 13, height: 13)
        .padding(1)
        .rotationEffect(.degrees(angle))
        .accessibilityHidden(true)
        .onAppear {
            guard !reducesMotion else { return }
            withAnimation(.linear(duration: 1).repeatForever(autoreverses: false)) { angle = 360 }
        }
    }
}

private struct ConnectPrimaryButtonStyle: ButtonStyle {
    @Environment(\.isEnabled) private var isEnabled

    func makeBody(configuration: Configuration) -> some View {
        configuration.label
            .font(.system(size: 14.5, weight: .semibold))
            .foregroundStyle(isEnabled ? Theme.accentInk : Theme.disabledText)
            .frame(height: 42)
            .background(isEnabled ? Theme.accent : Theme.disabledFill, in: RoundedRectangle(cornerRadius: 9))
            .opacity(configuration.isPressed ? 0.85 : 1)
            .contentShape(RoundedRectangle(cornerRadius: 9))
    }
}

private struct ConnectSecondaryButtonStyle: ButtonStyle {
    func makeBody(configuration: Configuration) -> some View {
        configuration.label
            .font(.system(size: 13, weight: .medium))
            .foregroundStyle(Theme.text)
            .padding(.horizontal, 12)
            .frame(height: 42)
            .background(Theme.panel, in: RoundedRectangle(cornerRadius: 9))
            .overlay(RoundedRectangle(cornerRadius: 9).strokeBorder(Theme.secondaryButtonBorder, lineWidth: 1))
            .opacity(configuration.isPressed ? 0.85 : 1)
    }
}

/// The view over a live model.
struct ConnectScreen: View {
    @Bindable var model: ConnectModel
    let close: () -> Void
    @State private var closeTask: Task<Void, Never>?

    var body: some View {
        ConnectView(
            address: $model.address, state: model.state, isStarting: model.isStarting,
            isFieldLocked: model.isFieldLocked,
            actions: ConnectActions(primary: model.primaryAction, cancel: model.cancel)
        )
        .onChange(of: model.state) { _, new in
            guard case .connected = new else { return }
            NSApplication.shared.activate()
            closeTask = Task {
                try? await Task.sleep(for: .seconds(1.6))
                if !Task.isCancelled { close() }
            }
        }
        .onDisappear { closeTask?.cancel() }
    }
}
