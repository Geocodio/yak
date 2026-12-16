// Everything private (bundle id, signing identity, feed URL) comes from the environment.
module.exports = {
    appId: process.env.YAK_DESKTOP_BUNDLE_ID ?? 'build.yak.desktop.debug',
    productName: 'Yak',
    directories: { output: 'release' },
    files: ['out/**/*', 'package.json'],
    // Without a feed the build ships no update configuration.
    publish: process.env.YAK_UPDATE_URL ? [{ provider: 'generic', url: process.env.YAK_UPDATE_URL }] : null,
    protocols: [{ name: 'Yak', schemes: ['yak-desktop'] }],
    // Locks the signed binary: no plain-Node mode, no inspector, and only a validated app.asar.
    electronFuses: {
        runAsNode: false,
        enableNodeOptionsEnvironmentVariable: false,
        enableNodeCliInspectArguments: false,
        enableEmbeddedAsarIntegrityValidation: true,
        onlyLoadAppFromAsar: true,
        enableCookieEncryption: true,
    },
    afterPack: 'scripts/signQuick.cjs',
    mac: {
        artifactName: '${productName}-${version}-${arch}.${ext}',
        target: [
            { target: 'dmg', arch: ['arm64'] },
            { target: 'zip', arch: ['arm64'] },
        ],
        identity: process.env.YAK_SIGNING_IDENTITY ?? null,
        hardenedRuntime: true,
        gatekeeperAssess: false,
        entitlements: 'build/entitlements.mac.plist',
        entitlementsInherit: 'build/entitlements.mac.plist',
        // Yak Quick is signed by scripts/signQuick.cjs with no entitlements.
        signIgnore: ['Yak Quick\\.app'],
        // Notarizes with the App Store Connect key (APPLE_API_KEY, APPLE_API_KEY_ID, APPLE_API_ISSUER) when it is set.
        notarize: Boolean(process.env.APPLE_API_KEY),
        minimumSystemVersion: '15.0',
        extraFiles: [{ from: 'build/quick/Yak Quick.app', to: 'Library/LoginItems/Yak Quick.app' }],
    },
};
