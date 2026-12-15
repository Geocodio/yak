// Everything private (bundle id, signing identity, feed URL) comes from the environment.
module.exports = {
    appId: process.env.YAK_DESKTOP_BUNDLE_ID ?? 'build.yak.desktop.debug',
    productName: 'Yak',
    directories: { output: 'release' },
    files: ['out/**/*', 'package.json'],
    publish: [{ provider: 'generic', url: process.env.YAK_UPDATE_URL ?? 'http://127.0.0.1:8765' }],
    mac: {
        target: [
            { target: 'dmg', arch: ['arm64'] },
            { target: 'zip', arch: ['arm64'] },
        ],
        identity: process.env.YAK_SIGNING_IDENTITY ?? null,
        hardenedRuntime: true,
        gatekeeperAssess: false,
        entitlements: 'build/entitlements.mac.plist',
        entitlementsInherit: 'build/entitlements.mac.plist',
        notarize: false,
        minimumSystemVersion: '15.0',
        extraFiles: [{ from: 'build/quick/Yak Quick.app', to: 'Library/LoginItems/Yak Quick.app' }],
    },
};
