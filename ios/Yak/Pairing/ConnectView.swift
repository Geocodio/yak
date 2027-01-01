import SwiftUI
import YakKit

/// First run: pair this device with an instance.
struct ConnectView: View {
    let model: AppModel
    var onDone: (() -> Void)?

    @State private var showsAddress = false
    @State private var showsScan = false
    /// The address of a link for an instance this phone is not paired with.
    @State private var linkAddress = ""
    @ScaledMetric(relativeTo: .subheadline) private var stepSize: CGFloat = 28

    var body: some View {
        LandPage(isHigh: true) {
            VStack(alignment: .leading, spacing: 18) {
                Text("connect.title").font(.yak(.largeTitle, .bold)).accessibilityAddTraits(.isHeader)
                #if os(visionOS)
                    hint(number: 1, title: "connect.typed.hint1.title", detail: "connect.typed.hint1.detail")
                    hint(number: 2, title: "connect.typed.hint2.title", detail: "connect.typed.hint2.detail")
                #else
                    hint(number: 1, title: "connect.hint1.title", detail: "connect.hint1.detail")
                    hint(number: 2, title: "connect.hint2.title", detail: "connect.hint2.detail")
                #endif
                Spacer(minLength: 12)
                VStack(spacing: 10) {
                    // Apps on the headset cannot use its cameras, so a person types the address there.
                    #if os(visionOS)
                        Button("connect.enterAddress") { showsAddress = true }.buttonStyle(PrimaryButtonStyle())
                    #else
                        Button("connect.scan") { showsScan = true }.buttonStyle(PrimaryButtonStyle())
                        Button("connect.enterAddress") { showsAddress = true }.buttonStyle(LandButtonStyle())
                    #endif
                }
            }
            .frame(maxWidth: .infinity, alignment: .leading)
        }
        .onChange(of: model.wantsScanner, initial: true) {
            guard model.wantsScanner else { return }
            model.wantsScanner = false
            showsScan = true
        }
        .navigationDestination(isPresented: $showsScan) {
            ScanCodeView(
                isPaused: model.linkPairing != nil, onLink: { link in Task { await model.pair(link: link) } },
                onEnterAddress: {
                    showsScan = false
                    showsAddress = true
                })
        }
        .onChange(of: model.addressToConnect, initial: true) {
            guard let address = model.addressToConnect else { return }
            model.addressToConnect = nil
            linkAddress = address.absoluteString
            showsScan = false
            showsAddress = true
        }
        .navigationDestination(isPresented: $showsAddress) {
            EnterAddressView(model: model, initialAddress: linkAddress, onDone: onDone)
        }
    }

    private func hint(number: Int, title: LocalizedStringKey, detail: LocalizedStringKey) -> some View {
        HStack(spacing: 14) {
            Text(verbatim: "\(number)")
                .font(.yak(.subheadline, .bold))
                .frame(minWidth: stepSize, minHeight: stepSize)
                .background(Color.onLandFill, in: .circle)
                .accessibilityHidden(true)
            VStack(alignment: .leading, spacing: 2) {
                Text(title).font(.yak(.headline))
                Text(detail).font(.yak(.subheadline)).foregroundStyle(Color.onLandMuted)
            }
        }
        .accessibilityElement(children: .combine)
    }
}
