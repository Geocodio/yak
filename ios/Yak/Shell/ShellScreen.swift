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
    /// The notice that covers the page. It stays until the page below it shows something.
    @State private var cover: ShellModel.Notice?
    @State private var arrival: LandArrival?
    @State private var isLeaving = false
    @State private var pageOrigin = CGPoint.zero
    @State private var coverOrigin = CGPoint.zero
    @Environment(\.accessibilityReduceMotion) private var reduceMotion

    init(app: AppModel, model: ShellModel, instance: Instance) {
        self.app = app
        self.model = model
        self.instance = instance
        _cover = State(initialValue: model.notice)
    }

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
                // Measured inside the safe area modifiers: outside of them the frame is the smaller, safe one.
                .onGeometryChange(for: CGPoint.self) {
                    $0.frame(in: .global).origin
                } action: {
                    pageOrigin = $0
                }
                .ignoresSafeArea(.container, edges: pageEdges)
                .ignoresSafeArea(.keyboard)
                .accessibilityHidden(model.notice != nil)
                .overlay(alignment: .topTrailing) {
                    if model.showsUpdatePage, model.notice == nil, model.kind == .yak, model.pane == nil {
                        settingsButton(text: .primary, fill: .yakFill)
                    }
                }
            if let notice = model.notice ?? cover {
                NoticeView(
                    notice: notice, retryWait: model.retryWait,
                    name: model.links.isPreview(model.address) ? model.address.host() ?? "" : instance.name,
                    arrival: arrival, isLeaving: isLeaving, onTryAgain: model.tryAgain,
                    onPairAgain: { app.pairAgain(instance) }, onRemove: { Task { await app.remove(instance) } }
                )
                .overlay(alignment: .topLeading) {
                    if model.kind == .yak, model.pane == nil, model.notice != nil {
                        settingsButton(text: .onLand, fill: .onLandFill)
                    }
                }
                .onGeometryChange(for: CGPoint.self) {
                    let frame = $0.frame(in: .global)
                    return CGPoint(x: frame.minX - $0.safeAreaInsets.leading, y: frame.minY - $0.safeAreaInsets.top)
                } action: {
                    coverOrigin = $0
                }
                // The page below takes every tap from the moment it is there.
                .allowsHitTesting(model.notice != nil)
                .accessibilityHidden(model.notice == nil)
            }
        }
        .background(background.ignoresSafeArea())
        .onGeometryChange(for: CGFloat.self) {
            $0.size.width + $0.safeAreaInsets.leading + $0.safeAreaInsets.trailing
        } action: {
            isNarrow = $0 < Self.twoPaneWidth
        }
        .onGeometryChange(for: CGSize.self) {
            $0.size
        } action: { _ in
            // The land glides to a place that a fold or a turn has just moved.
            if isLeaving { cover = nil }
        }
        .onChange(of: model.notice, initial: true) { _, notice in
            guard let notice else { return }
            (cover, arrival, isLeaving) = (notice, nil, false)
        }
        .task(id: model.notice == nil) { await uncoverPage() }
    }

    /// The land glides to its place on the home page, and fades on every other page.
    private func uncoverPage() async {
        guard model.notice == nil, cover != nil else { return }
        var landing = await model.page?.landOfPage()
        guard !Task.isCancelled, model.notice == nil else { return }
        landing?.place.summit.x += pageOrigin.x - coverOrigin.x
        landing?.place.summit.y += pageOrigin.y - coverOrigin.y
        let glides = landing != nil && !reduceMotion
        let seconds = glides ? 0.7 : reduceMotion ? 0.15 : 0.3
        withAnimation(glides ? .smooth(duration: seconds) : .easeOut(duration: seconds)) {
            arrival = glides ? landing : nil
            isLeaving = true
        }
        do { try await Task.sleep(for: .seconds(seconds)) } catch { return }
        cover = nil
    }

    /// The menu of the web app has the settings too, but it is gone while the page cannot show or Yak is updating.
    private func settingsButton(text: Color, fill: Color) -> some View {
        Button {
            app.showsSettings = true
        } label: {
            Image(systemName: "slider.horizontal.3")
                .font(.system(size: 17, weight: .semibold))
                .foregroundStyle(text)
                .frame(width: 44, height: 44)
                .background(fill, in: .circle)
        }
        .buttonStyle(.plain)
        .padding(16)
        .accessibilityLabel(Text("shell.settings"))
        .accessibilityIdentifier("shell.settings")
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
                // The land of a notice goes up to the edge of the screen.
                .toolbarBackgroundVisibility(model.notice == nil ? .automatic : .hidden, for: .navigationBar)
                .toolbar {
                    ToolbarItem(placement: .cancellationAction) {
                        Button("common.done", systemImage: "xmark", action: onClose).accessibilityIdentifier(
                            "over.done")
                    }
                    ToolbarItem(placement: .principal) { AddressBar(model: model) }
                    ToolbarItem(placement: .primaryAction) { ShareLink(item: model.address) }
                }
        }
        .tint(Color.yakAction)
    }
}

/// The address of the page, how far it has loaded, and the button that loads it again.
private struct AddressBar: View {
    let model: ShellModel
    @Environment(\.accessibilityReduceMotion) private var reduceMotion

    var body: some View {
        HStack(spacing: 0) {
            HStack(spacing: 5) {
                if model.address.scheme == "https" {
                    Image(systemName: "lock.fill").font(.yak(.caption2)).accessibilityHidden(true)
                }
                Text(verbatim: model.address.host() ?? "").font(.yak(.footnote, isMonospaced: true))
                    .lineLimit(1).truncationMode(.middle)
            }
            .foregroundStyle(Color.yakMuted)
            .padding(.leading, 14)
            .frame(maxWidth: .infinity)
            Button("over.reload", systemImage: "arrow.clockwise") { model.tryAgain() }
                .labelStyle(.iconOnly)
                .font(.system(size: 14, weight: .semibold))
                .frame(width: 44, height: 44)
                .contentShape(.rect)
                .disabled(model.isLoading)
        }
        .frame(maxWidth: 480)
        .frame(height: 40)
        .background(Color.yakBackground.opacity(0.75))
        .overlay(alignment: .bottomLeading) {
            GeometryReader { bar in
                Color.yakRust.frame(width: bar.size.width * model.progress, height: 2)
                    .frame(maxHeight: .infinity, alignment: .bottom)
                    .animation(reduceMotion ? nil : .easeOut(duration: 0.25), value: model.progress)
            }
            .opacity(model.isLoading ? 1 : 0)
            .animation(.easeOut(duration: 0.3), value: model.isLoading)
            .accessibilityHidden(true)
        }
        .clipShape(.capsule)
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
