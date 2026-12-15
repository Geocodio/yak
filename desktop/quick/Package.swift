// swift-tools-version: 6.0
import PackageDescription

let package = Package(
    name: "QuickCore",
    platforms: [.macOS("15.0")],
    products: [.library(name: "QuickCore", targets: ["QuickCore"])],
    dependencies: [.package(path: "../../ios/Packages/YakKit")],
    targets: [
        .target(name: "QuickCore", dependencies: [.product(name: "YakKit", package: "YakKit")]),
        .testTarget(name: "QuickCoreTests", dependencies: ["QuickCore"]),
    ],
    swiftLanguageModes: [.v6]
)
