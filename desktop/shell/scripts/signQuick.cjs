// afterPack hook: signs the embedded Yak Quick with only the hardened runtime, no entitlements.
// electron-builder would otherwise sign it with the main app's inherited entitlements; mac.signIgnore
// keeps it out of that pass, and this signature is in place before the outer app is sealed.
const { execFileSync } = require('node:child_process');
const path = require('node:path');

exports.default = async function signQuick(context) {
    const identity = process.env.YAK_SIGNING_IDENTITY;
    if (context.electronPlatformName !== 'darwin' || !identity) return;

    const quick = path.join(context.appOutDir, `${context.packager.appInfo.productFilename}.app`, 'Contents/Library/LoginItems/Yak Quick.app');
    execFileSync('codesign', ['--force', '--options', 'runtime', '--timestamp', '--sign', identity, quick], { stdio: 'inherit' });
};
