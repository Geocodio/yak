import SwiftUI
import WebKit
import YakKit

/// A Yak's page, or what covers it while it cannot show.
struct ShellScreen: View {
    let app: AppModel
    let model: ShellModel
    let instance: Instance

    /// The width from which the web app shows two panes and keeps clear of the sides by itself.
    private static let twoPaneWidth: CGFloat = 900
    @State private var isNarrow = true

    /// A folded Duo puts the clock and the battery in a strip beside the page. The narrow page would lie under it.
    private var pageEdges: Edge.Set {
        if model.kind == .over { return [.horizontal, .bottom] }
        return isNarrow ? .vertical : .all
    }

    private var background: Color {
        guard model.notice == nil, let color = model.pageColor else { return .yakBackground }
        return Color(cgColor: color)
    }

    var body: some View {
        ZStack {
            ShellWebView(model: model, dataStore: WebStorage.store(for: instance.id))
                .ignoresSafeArea(.container, edges: pageEdges)
                .ignoresSafeArea(.keyboard)
                .accessibilityHidden(model.notice != nil)
                .overlay(alignment: .topTrailing) {
                    if model.showsUpdatePage, model.notice == nil, model.kind == .yak, model.pane == nil {
                        settingsButton
                    }
                }
            if let notice = model.notice {
                NoticeView(
                    notice: notice,
                    name: model.links.isPreview(model.address) ? model.address.host() ?? "" : instance.name,
                    onTryAgain: model.tryAgain, onPairAgain: { app.pairAgain(instance) },
                    onRemove: { Task { await app.remove(instance) } }
                )
                .overlay(alignment: .topTrailing) {
                    if model.kind == .yak, model.pane == nil { settingsButton }
                }
                .transition(.opacity)
            }
        }
        .background(background.ignoresSafeArea())
        .onGeometryChange(for: CGFloat.self) {
            $0.size.width + $0.safeAreaInsets.leading + $0.safeAreaInsets.trailing
        } action: {
            isNarrow = $0 < Self.twoPaneWidth
        }
        .animation(.easeInOut(duration: 0.2), value: model.notice == nil)
    }

    /// The menu of the web app has the settings too, but it is gone while the page cannot show or Yak is updating.
    private var settingsButton: some View {
        Button {
            app.showsSettings = true
        } label: {
            Image(systemName: "slider.horizontal.3")
                .font(.system(size: 17, weight: .semibold))
                .foregroundStyle(.primary)
                .frame(width: 44, height: 44)
                .background(Color.yakFill, in: .circle)
        }
        .buttonStyle(.plain)
        .padding(16)
        .accessibilityLabel(Text("shell.settings"))
        .accessibilityIdentifier("shell.settings")
    }
}

/// Why the page does not show, and what the person can do.
struct NoticeView: View {
    let notice: ShellModel.Notice
    let name: String
    let onTryAgain: () -> Void
    let onPairAgain: () -> Void
    let onRemove: () -> Void

    @State private var isConfirmingRemoval = false
    @State private var showsOpening = false

    var body: some View {
        GeometryReader { frame in
            ScrollView {
                content
                    .frame(maxWidth: 320)
                    .padding(24)
                    .frame(maxWidth: .infinity, minHeight: frame.size.height)
            }
            .scrollBounceBehavior(.basedOnSize)
        }
        .background(Color.yakBackground.ignoresSafeArea())
        .accessibilityElement(children: .contain)
        .accessibilityIdentifier("shell.notice")
    }

    @ViewBuilder private var content: some View {
        if notice == .opening(isSlow: false), !showsOpening {
            // A page that opens at once shows no message on the way.
            Color.clear.frame(height: 1).task {
                do { try await Task.sleep(for: .milliseconds(400)) } catch { return }
                showsOpening = true
            }
        } else {
            VStack(spacing: 24) {
                if case .opening = notice { ProgressView().controlSize(.large).accessibilityHidden(true) }
                VStack(spacing: 8) {
                    Text(title).font(.yak(.title2, .bold)).accessibilityAddTraits(.isHeader)
                    if let detail {
                        Text(detail).foregroundStyle(Color.yakMuted).monospacedDigit()
                            .contentTransition(.numericText())
                    }
                }
                .multilineTextAlignment(.center)
                actions
            }
        }
    }

    private var title: LocalizedStringKey {
        switch notice {
        case .opening: "notice.opening \(name)"
        case .doesNotAnswer: "notice.doesNotAnswer \(name)"
        case .offline: "notice.offline"
        case .couldNotSignIn: "notice.couldNotSignIn \(name)"
        case .signedOut: "notice.signedOut \(name)"
        case .yakTooOld: "notice.yakTooOld \(name)"
        case .appTooOld: "notice.appTooOld \(name)"
        case .stopped: "notice.stopped \(name)"
        }
    }

    private var detail: LocalizedStringKey? {
        switch notice {
        case .opening(isSlow: true): "notice.slow"
        case .doesNotAnswer(let seconds?): "notice.tryingIn \(seconds)"
        case .doesNotAnswer(nil): "notice.trying"
        case .offline: "notice.offline.detail \(name)"
        case .yakTooOld: "notice.yakTooOld.detail"
        case .appTooOld: "notice.appTooOld.detail"
        default: nil
        }
    }

    @ViewBuilder private var actions: some View {
        switch notice {
        case .doesNotAnswer(let seconds):
            Button("notice.tryNow", action: onTryAgain).buttonStyle(PrimaryButtonStyle()).disabled(seconds == nil)
        case .opening(isSlow: true), .couldNotSignIn, .stopped, .yakTooOld:
            Button("notice.tryAgain", action: onTryAgain).buttonStyle(PrimaryButtonStyle())
        case .signedOut:
            VStack(spacing: 12) {
                Button("notice.pairAgain", action: onPairAgain).buttonStyle(PrimaryButtonStyle())
                Button("notice.remove \(name)") { isConfirmingRemoval = true }.buttonStyle(SecondaryButtonStyle())
                    .removalConfirmation(name: name, isPresented: $isConfirmingRemoval, onRemove: onRemove)
            }
        case .opening(isSlow: false), .offline, .appTooOld: EmptyView()
        }
    }
}

extension View {
    func removalConfirmation(name: String, isPresented: Binding<Bool>, onRemove: @escaping () -> Void) -> some View {
        confirmationDialog(Text("signedIn.removeTitle \(name)"), isPresented: isPresented, titleVisibility: .visible) {
            Button("signedIn.removeConfirm", role: .destructive, action: onRemove)
        }
    }
}

/// A preview, or a page that asked for its own window, over the Yak.
struct OverScreen: View {
    let app: AppModel
    let model: ShellModel
    let instance: Instance
    let onClose: () -> Void

    var body: some View {
        NavigationStack {
            ShellScreen(app: app, model: model, instance: instance)
                .navigationBarTitleDisplayMode(.inline)
                .toolbar {
                    ToolbarItem(placement: .cancellationAction) {
                        Button("common.done", action: onClose).accessibilityIdentifier("over.done")
                    }
                    ToolbarItem(placement: .principal) {
                        Text(verbatim: model.address.host() ?? "")
                            .font(.yak(.footnote, isMonospaced: true)).foregroundStyle(Color.yakMuted)
                            .lineLimit(1).truncationMode(.middle)
                    }
                    ToolbarItemGroup(placement: .primaryAction) {
                        Button("over.reload", systemImage: "arrow.clockwise") { model.tryAgain() }
                            .disabled(model.isLoading)
                        ShareLink(item: model.address)
                    }
                }
        }
        .tint(Color.yakAction)
    }
}

/// The web data of each Yak in a store of its own, so two Yaks never share a session.
@MainActor
enum WebStorage {
    static func store(for instance: UUID) -> WKWebsiteDataStore { WKWebsiteDataStore(forIdentifier: instance) }

    /// Erases what a removed Yak left behind, also in the stores that the native versions of the app made. The data goes
    /// first, because the store itself can only go once no web view uses it.
    static func erase(_ instance: UUID) async {
        await erase([instance])
        await eraseOldStores(of: instance)
    }

    /// The stores that the native versions of the app made for previews and thread pages.
    static func eraseOldStores(of instance: UUID) async { await erase(PreviewDataStoreID.allStores(for: instance)) }

    private static func erase(_ identifiers: [UUID]) async {
        for identifier in identifiers {
            await store(for: identifier).removeData(
                ofTypes: WKWebsiteDataStore.allWebsiteDataTypes(), modifiedSince: .distantPast)
            try? await WKWebsiteDataStore.remove(forIdentifier: identifier)
        }
    }
}
