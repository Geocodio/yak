import SwiftUI
import YakKit

/// An instance's initial on its tint. Decorative: the row's label carries the name.
struct InstanceTintTile: View {
    let name: String
    let host: String?
    let tint: InstanceTint?
    var size: CGFloat = 36

    init(name: String, host: String?, tint: InstanceTint?, size: CGFloat = 36) {
        self.name = name
        self.host = host
        self.tint = tint
        self.size = size
    }

    init(instance: Instance) {
        self.init(name: instance.name, host: instance.url.host(), tint: instance.tint)
    }

    @ScaledMetric(relativeTo: .headline) private var scale: CGFloat = 1

    var body: some View {
        let side = size * scale
        let color = Self.color(for: tint)
        Text(InstanceInitial.make(name: name, host: host))
            .font(.yak(.headline, .bold))
            .foregroundStyle(color.map { $0.mix(with: .primary, by: 0.35) } ?? Color.primary)
            .frame(width: side, height: side)
            .background(
                color?.opacity(0.2) ?? Color(.systemGray4), in: .rect(cornerRadius: side * 11 / 36, style: .continuous)
            )
    }

    /// Nil for a missing or unknown tint (the store has not loaded yet): the tile shows its neutral fill.
    static func color(for tint: InstanceTint?) -> Color? {
        guard let tint, tint.isKnown else { return nil }
        return Color("InstanceTint/\(tint.rawValue.capitalized)")
    }
}
