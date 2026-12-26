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
        ActionPage {
            Image(systemName: "qrcode.viewfinder")
                .font(.system(size: 44, weight: .light))
                .foregroundStyle(Color.yakMuted)
                .accessibilityHidden(true)
            VStack(alignment: .leading, spacing: 12) {
                Text("connect.title").font(.yak(.largeTitle, .bold))
                Text("connect.body")
                    .font(.yak(.body)).foregroundStyle(Color.yakMuted)
            }
            VStack(alignment: .leading, spacing: 16) {
                #if os(visionOS)
                    hint(number: 1, title: "connect.typed.hint1.title", detail: "connect.typed.hint1.detail")
                    hint(number: 2, title: "connect.typed.hint2.title", detail: "connect.typed.hint2.detail")
                #else
                    hint(number: 1, title: "connect.hint1.title", detail: "connect.hint1.detail")
                    hint(number: 2, title: "connect.hint2.title", detail: "connect.hint2.detail")
                #endif
            }
        } actions: {
            // Apps on the headset cannot use its cameras, so a person types the address there.
            #if os(visionOS)
                Button("connect.enterAddress") { showsAddress = true }.buttonStyle(PrimaryButtonStyle())
            #else
                Button("connect.scan") { showsScan = true }.buttonStyle(PrimaryButtonStyle())
                Button("connect.enterAddress") { showsAddress = true }.buttonStyle(SecondaryButtonStyle())
            #endif
        }
        .onChange(of: model.wantsScanner, initial: true) {
            guard model.wantsScanner else { return }
            model.wantsScanner = false
            showsScan = true
        }
        .navigationDestination(isPresented: $showsScan) {
            ScanCodeView(
                onLink: { link in
                    // Back to the connect screen, so a failed pairing leaves a scanner that works again.
                    showsScan = false
                    Task { await model.pair(link: link) }
                },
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
        HStack(alignment: .top, spacing: 14) {
            Text(verbatim: "\(number)")
                .font(.yak(.subheadline, .bold))
                .frame(minWidth: stepSize, minHeight: stepSize)
                .overlay(Circle().stroke(Color.yakMuted, lineWidth: 1))
                .accessibilityHidden(true)
            VStack(alignment: .leading, spacing: 2) {
                Text(title).font(.yak(.headline))
                Text(detail).font(.yak(.subheadline)).foregroundStyle(Color.yakMuted)
            }
        }
        .accessibilityElement(children: .combine)
    }
}
