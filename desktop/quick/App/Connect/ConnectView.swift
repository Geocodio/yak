import QuickCore
import SwiftUI

/// What the buttons of the Connect window do.
struct ConnectActions {
    var primary: () -> Void = {}
    var cancel: () -> Void = {}
}

/// The Connect window drawn from plain values, so the debug renderer can show every state without a model.
struct ConnectView: View {
    /// Tall enough for the longest message (three lines) with the footer under it and the usual margin.
    static let size = CGSize(width: 520, height: 520)

    @Binding var address: String
    let state: ConnectState
    let isFieldLocked: Bool
    let actions: ConnectActions

    @FocusState private var isFieldFocused: Bool

    var body: some View {
        VStack(spacing: 0) {
            Image(state == .noAnswer ? "sleeping" : "walker")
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
        .frame(width: ConnectView.size.width, height: ConnectView.size.height)
        .background(Theme.background)
        .onChange(of: state) { _, new in
            if let text = ConnectCopy.announcement(for: new) { AccessibilityNotification.Announcement(text).post() }
        }
        .onChange(of: isFieldLocked) { _, locked in
            if !locked { isFieldFocused = true }
        }
    }

    // MARK: Field

    private var field: some View {
        VStack(alignment: .leading, spacing: 6) {
            Text("Yak address")
                .font(.system(size: 13.5, weight: .semibold))
                .foregroundStyle(Theme.text)
            fieldBox
        }
    }

    /// The field, or its text when a sign-in holds the address: a field that is open for edit cannot be locked.
    @ViewBuilder private var fieldBox: some View {
        Group {
            if isFieldLocked {
                Text(address)
                    .frame(maxWidth: .infinity, alignment: .leading)
                    .accessibilityLabel("Yak address")
                    .accessibilityValue(address)
            } else {
                TextField(
                    text: $address,
                    prompt: Text("yak.example.com").foregroundStyle(Theme.textMuted)
                ) { Text("Yak address") }
                .labelsHidden()
                .textFieldStyle(.plain)
                .focused($isFieldFocused)
                .accessibilityLabel("Yak address")
                .onAppear { isFieldFocused = true }
            }
        }
        .font(.system(size: 15))
        .foregroundStyle(Theme.text)
        .padding(.horizontal, 13)
        .frame(height: 42)
        .background(Theme.panel, in: RoundedRectangle(cornerRadius: 9))
        .overlay(RoundedRectangle(cornerRadius: 9).strokeBorder(fieldBorder, lineWidth: 1))
    }

    private var fieldBorder: Color {
        switch state {
        case .notYak, .insecureAddress: Theme.failure
        default: Theme.fieldBorder
        }
    }

    // MARK: Message

    @ViewBuilder private var message: some View {
        if let text = ConnectCopy.message(for: state) {
            HStack(alignment: .top, spacing: 7) {
                icon.frame(height: Self.messageLineHeight)
                Text(text)
                    .font(.system(size: 13.5))
                    .lineSpacing(2)
                    .fixedSize(horizontal: false, vertical: true)
                Spacer(minLength: 0)
            }
            .foregroundStyle(messageColor)
            .padding(.top, 9)
            .padding(.bottom, 20)
            .frame(maxWidth: .infinity, alignment: .leading)
            .accessibilityElement(children: .combine)
        } else {
            Spacer().frame(height: 20)
        }
    }

    /// The height of the first line of the message, so an icon sits in the middle of it.
    private static let messageLineHeight: CGFloat = 18

    @ViewBuilder private var icon: some View {
        switch state {
        case .checking, .opening, .waiting, .finishing: ConnectSpinner()
        case .found, .connected: symbol("checkmark")
        case .noAnswer: symbol("wifi.slash")
        case .ended: symbol("clock")
        case .notYak, .insecureAddress, .tooOld, .appTooOld, .failed: symbol("exclamationmark.triangle")
        case .empty: EmptyView()
        }
    }

    private var messageColor: Color {
        switch state {
        case .checking, .opening, .waiting, .finishing, .empty: Theme.textMuted
        case .found, .connected: Theme.ok
        case .notYak, .insecureAddress: Theme.failure
        case .noAnswer, .tooOld, .appTooOld, .ended, .failed: Theme.warning
        }
    }

    private func symbol(_ name: String) -> some View {
        Image(systemName: name)
            .font(.system(size: 12, weight: .semibold))
            .frame(width: 15, height: 15)
            .accessibilityHidden(true)
    }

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
        case .opening:
            HStack(spacing: 8) {
                primaryButton("Sign in with your browser", isEnabled: false)
                cancelButton
            }
        case .found:
            primaryButton("Sign in with your browser", showsLink: true)
        case .noAnswer:
            primaryButton("Try again")
        case .tooOld, .appTooOld:
            primaryButton("Check again")
        case .waiting:
            HStack(spacing: 8) {
                primaryButton("Open the browser again")
                cancelButton
            }
        case .finishing:
            primaryButton("Open the browser again", isEnabled: false)
        case .ended, .failed:
            primaryButton("Start again")
        case .connected:
            EmptyView()
        }
    }

    private var cancelButton: some View {
        Button(action: actions.cancel) { Text("Cancel") }
            .buttonStyle(ConnectSecondaryButtonStyle())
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
    let bringToFront: () -> Void
    @State private var closeTask: Task<Void, Never>?

    var body: some View {
        ConnectView(
            address: $model.address, state: model.state, isFieldLocked: model.isFieldLocked,
            actions: ConnectActions(primary: model.primaryAction, cancel: model.cancel)
        )
        .onChange(of: model.state) { _, new in
            guard case .connected = new else { return }
            bringToFront()
            closeTask = Task {
                try? await Task.sleep(for: .seconds(1.6))
                if !Task.isCancelled { close() }
            }
        }
        .onDisappear { closeTask?.cancel() }
    }
}
