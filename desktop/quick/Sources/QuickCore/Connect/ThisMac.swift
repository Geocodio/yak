import Foundation
import SystemConfiguration
import YakKit

extension DeviceDescription {
    /// This Mac as the Yak lists it: the name from System Settings, the `hw.model` identifier, the OS version and the
    /// version of this app.
    public static func thisMac(
        name: String = computerName(), model: String = hardwareModel(), appVersion: String
    ) -> DeviceDescription {
        let version = ProcessInfo.processInfo.operatingSystemVersion
        return DeviceDescription(
            name: name, model: model,
            osVersion: "macOS \(version.majorVersion).\(version.minorVersion).\(version.patchVersion)",
            appVersion: appVersion)
    }

    /// The name a person gave this Mac. The host name is the fallback when none is set.
    public static func computerName() -> String {
        let name = SCDynamicStoreCopyComputerName(nil, nil) as String?
        return name.flatMap { $0.isEmpty ? nil : $0 } ?? ProcessInfo.processInfo.hostName
    }

    /// The `hw.model` identifier, for example `Mac16,1`.
    public static func hardwareModel() -> String {
        var size = 0
        sysctlbyname("hw.model", nil, &size, nil, 0)
        var bytes = [CChar](repeating: 0, count: size)
        sysctlbyname("hw.model", &bytes, &size, nil, 0)
        return String(decoding: bytes.prefix { $0 != 0 }.map { UInt8(bitPattern: $0) }, as: UTF8.self)
    }
}
