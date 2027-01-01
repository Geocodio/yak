import AuthenticationServices
import SwiftUI
import UIKit
import YakKit

/// The typed-address route: check the address, then sign in with Google on the instance and
/// approve this device.
struct EnterAddressView: View {
    let model: AppModel
    var initialAddress = ""
    var onDone: (() -> Void)?

    @State private var pairingModel: PairingModel?
    @State private var address = ""
    @State private var sessionTask: Task<Void, Never>?
    @State private var showsChecking = false
    @FocusState private var isFocused: Bool
    @Environment(\.dynamicTypeSize) private var dynamicTypeSize
    @Environment(\.webAuthenticationSession) private var webAuthenticationSession

    var body: some View {
        Group {
            if let pairingModel {
                content(pairingModel)
            } else {
                Color.clear
            }
        }
        .navigationBarTitleDisplayMode(.inline)
        .onAppear {
            if pairingModel == nil {
                pairingModel = model.makePairingModel()
                address = initialAddress
            }
            isFocused = true
        }
        .onDisappear {
            sessionTask?.cancel()
            pairingModel?.cancel()
        }
    }

    private func content(_ pairingModel: PairingModel) -> some View {
        Group {
            switch pairingModel.state {
            case .problem(let problem):
                PairingProblemView(problem: problem, address: address, isTypedAddress: true) {
                    Button("problem.tryAgain") { pairingModel.reset() }.buttonStyle(PrimaryButtonStyle())
                }
            case .waitingForApproval: waiting(pairingModel)
            case .paired: LandPage(isPassing: true) { EmptyView() }
            default: form(pairingModel)
            }
        }
        .onChange(of: pairingModel.state) { _, newState in handle(newState, pairingModel) }
        .onChange(of: model.network.isOnline) { _, isOnline in
            guard isOnline else { return }
            // The connection is back: run again what the lost connection stopped.
            if pairingModel.state == .problem(.unreachable) {
                pairingModel.reset()
                start(pairingModel)
            } else if pairingModel.checkProblem == .unreachable {
                Task { await pairingModel.check(address: address) }
            }
        }
        .task(id: pairingModel.state == .checking) {
            // Nothing for the first 300 ms, then the progress state.
            guard pairingModel.state == .checking else {
                showsChecking = false
                return
            }
            do { try await Task.sleep(for: .milliseconds(300)) } catch { return }
            showsChecking = true
        }
        .sensoryFeedback(.success, trigger: isPaired(pairingModel.state))
        .sensoryFeedback(.error, trigger: isProblem(pairingModel.state))
    }

    private func form(_ pairingModel: PairingModel) -> some View {
        let isChecking = pairingModel.state == .checking
        return ActionPage {
            Text("address.title").font(.yak(.title, .bold)).accessibilityAddTraits(.isHeader)
            // The prefix goes above the field at accessibility sizes, where both would not fit on one line.
            let layout =
                dynamicTypeSize.isAccessibilitySize
                ? AnyLayout(VStackLayout(alignment: .leading)) : AnyLayout(HStackLayout(spacing: 0))
            layout {
                Text("address.prefix").foregroundStyle(Color.yakMuted)
                TextField("address.placeholder", text: $address)
                    .textContentType(.URL)
                    .keyboardType(.URL)
                    .textInputAutocapitalization(.never)
                    .autocorrectionDisabled()
                    .submitLabel(.go)
                    .focused($isFocused)
                    .disabled(isChecking)
                    .onSubmit { start(pairingModel) }
            }
            .font(.yak(.body))
            .padding(14)
            .frame(minHeight: 44)
            .background(Color.yakFill, in: .rect(cornerRadius: 14))
            .task(id: address) {
                do { try await Task.sleep(for: .milliseconds(600)) } catch { return }
                await pairingModel.check(address: address)
            }
            if !model.network.isOnline {
                Label("common.offline", systemImage: "wifi.slash")
                    .font(.yak(.subheadline)).foregroundStyle(Color.yakMuted)
            } else if let problem = pairingModel.checkProblem, !isChecking {
                Text(LocalizedStringKey(problem.titleKey)).font(.yak(.subheadline)).foregroundStyle(Color.yakMuted)
            }
            if let info = pairingModel.confirmation, !isChecking {
                YakCard(
                    name: info.name, url: InstanceAddress.normalize(address), detail: String(localized: "address.found")
                ) {
                    Image(systemName: "checkmark").font(.yak(.headline)).foregroundStyle(.green)
                        .accessibilityHidden(true)
                }
                .transition(.opacity.combined(with: .move(edge: .top)))
            }
        } actions: {
            Button {
                start(pairingModel)
            } label: {
                if isChecking && showsChecking {
                    HStack(spacing: 10) {
                        ProgressView().tint(Color.yakOnRust).accessibilityHidden(true)
                        Text("address.checking")
                    }
                } else {
                    Text("address.continue")
                }
            }
            .buttonStyle(PrimaryButtonStyle())
            if isChecking {
                SlowHint { retry(pairingModel) }
            }
        }
        .animation(.spring, value: pairingModel.confirmation != nil)
        .animation(.spring, value: pairingModel.checkProblem)
    }

    private func waiting(_ pairingModel: PairingModel) -> some View {
        LandPage(isPassing: true) {
            VStack(spacing: 22) {
                LandMessage(title: "address.waiting", detail: "address.waitingDetail")
                Button("address.cancel") { pairingModel.cancel() }.buttonStyle(LandButtonStyle())
            }
        }
    }

    private func retry(_ pairingModel: PairingModel) {
        pairingModel.cancel()
        start(pairingModel)
    }

    private func start(_ pairingModel: PairingModel) {
        guard pairingModel.state == .idle else { return }
        isFocused = false
        Task { await pairingModel.submit(address: address) }
    }

    private func handle(_ state: PairingModel.State, _ pairingModel: PairingModel) {
        switch state {
        case .waitingForApproval(let url):
            sessionTask?.cancel()
            sessionTask = Task {
                do {
                    _ = try await webAuthenticationSession.authenticate(
                        using: url, callbackURLScheme: "yak", preferredBrowserSession: .shared)
                } catch {
                    // A pairing that already succeeded cancelled this task, which must not undo it.
                    guard !Task.isCancelled else { return }
                    if let sessionError = error as? ASWebAuthenticationSessionError,
                        sessionError.code == .canceledLogin
                    {
                        pairingModel.cancel()
                    } else {
                        pairingModel.report(.other("web_session_failed"))
                    }
                }
            }
        case .paired:
            sessionTask?.cancel()
            onDone?()
        case .problem:
            // A problem found while the sign-in sheet is open closes it, and closing it does not undo the problem.
            sessionTask?.cancel()
        default:
            break
        }
    }

    private func isPaired(_ state: PairingModel.State) -> Bool {
        if case .paired = state { return true }
        return false
    }

    private func isProblem(_ state: PairingModel.State) -> Bool {
        if case .problem = state { return true }
        return false
    }
}

/// After 8 seconds of waiting, says the connection is slow and offers an action, a retry unless told otherwise.
struct SlowHint: View {
    var actionTitle: LocalizedStringKey = "common.retry"
    let retry: () -> Void
    @State private var isSlow = false

    var body: some View {
        VStack(alignment: .leading, spacing: 8) {
            if isSlow {
                Text("common.slow").font(.yak(.footnote)).foregroundStyle(Color.yakMuted)
                Button(actionTitle, action: retry).buttonStyle(SecondaryButtonStyle())
            }
        }
        .task {
            do {
                try await Task.sleep(for: .seconds(8))
                withAnimation(.spring) { isSlow = true }
            } catch {}
        }
    }
}
