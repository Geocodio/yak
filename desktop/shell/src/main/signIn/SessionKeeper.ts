import type { Installation, SessionCodeAnswer } from '../quick/QuickLink';
import { isAbortedLoad, noticeForError, redeemRequest, type Notice } from './signInPolicy';

type RedeemTarget = {
    webContents: {
        loadURL(url: string, options: { postData: { type: 'rawData'; bytes: Buffer }[]; extraHeaders: string }): Promise<void>;
    };
};

/** Gets a single-use code from Yak Quick and redeems it in the tab, so the session cookie lands in the tab's partition. */
export class SessionKeeper {
    constructor(private readonly link: { sessionCode(installation: string, path: string): Promise<SessionCodeAnswer> }) {}

    /** Resolves with the notice to show when no sign-in started, null once the redeem was sent. */
    async redeem(view: RedeemTarget, installation: Pick<Installation, 'id' | 'url'>, path: string): Promise<Notice | null> {
        const answer = await this.link.sessionCode(installation.id, path);
        if ('error' in answer) {
            return noticeForError(answer.error);
        }
        if (new URL(answer.redeemUrl).origin !== new URL(installation.url).origin) {
            return 'couldNotSignIn';
        }
        const request = redeemRequest(answer.redeemUrl, answer.code);
        try {
            await view.webContents.loadURL(request.url, {
                postData: [{ type: 'rawData', bytes: Buffer.from(request.body) }],
                extraHeaders: request.headers,
            });
        } catch (error) {
            // A network, DNS or TLS failure ends the redeem; a load that a redirect supersedes is decided by the next navigation.
            if (!isAbortedLoad(error)) {
                return 'couldNotSignIn';
            }
        }
        return null;
    }
}
