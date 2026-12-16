import Foundation

/// What the person chose in the settings of the app, kept in `UserDefaults`.
public struct QuickSettings {
    public static let hotkeyKey = "hotkey"
    public static let lastShownInstallationKey = "lastShownInstallation"
    static let loginItemOfferedKey = "loginItemOffered"

    private let defaults: UserDefaults

    public init(defaults: UserDefaults = .standard) {
        self.defaults = defaults
    }

    /// The stored hotkey; the default when nothing is stored, the value does not read or the hotkey is not valid.
    /// A hotkey that is not valid is not stored.
    public var hotkey: Hotkey {
        get {
            guard let data = defaults.data(forKey: Self.hotkeyKey),
                let hotkey = try? JSONDecoder().decode(Hotkey.self, from: data), hotkey.isValid
            else { return .default }
            return hotkey
        }
        nonmutating set {
            guard newValue.isValid, let data = try? JSONEncoder().encode(newValue) else { return }
            defaults.set(data, forKey: Self.hotkeyKey)
        }
    }

    /// Registers the login item on the first run only. The attempt is remembered whether it worked or not, so a person
    /// who turned it off later is never registered again; the Settings switch is the only control after that.
    @MainActor
    public func registerLoginItemOnFirstRun(_ item: any LoginItemControl) {
        guard !defaults.bool(forKey: Self.loginItemOfferedKey) else { return }
        defaults.set(true, forKey: Self.loginItemOfferedKey)
        try? item.enable()
    }

    /// The installation the hotkey window showed last. It opens there again only while a text or file waits there.
    public var lastShownInstallation: UUID? {
        get { defaults.string(forKey: Self.lastShownInstallationKey).flatMap(UUID.init(uuidString:)) }
        nonmutating set { defaults.set(newValue?.uuidString, forKey: Self.lastShownInstallationKey) }
    }
}
