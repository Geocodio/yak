import fs from 'node:fs';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { QuickLink } from '../quick/QuickLink';

type Peer = { socket: net.Socket; lines: Array<Record<string, unknown>> };

describe('QuickLink', () => {
    let folder: string;
    let socketPath: string;
    let server: net.Server;
    let peers: Peer[];
    let connected: Array<() => void>;
    let links: QuickLink[];

    function link(options?: { timeoutMs?: number }): QuickLink {
        const created = new QuickLink(socketPath, options);
        links.push(created);
        return created;
    }

    /** Resolves with the next request line the server has not handed out yet. */
    async function nextRequest(peer: Peer, index: number): Promise<Record<string, unknown>> {
        await vi.waitFor(() => expect(peer.lines.length).toBeGreaterThan(index));
        return peer.lines[index]!;
    }

    async function firstPeer(): Promise<Peer> {
        await vi.waitFor(() => expect(peers.length).toBeGreaterThan(0));
        return peers[0]!;
    }

    beforeEach(async () => {
        folder = fs.mkdtempSync(path.join(os.tmpdir(), 'qlink-'));
        socketPath = path.join(folder, 'desktop.sock');
        peers = [];
        connected = [];
        links = [];
        server = net.createServer((socket) => {
            const peer: Peer = { socket, lines: [] };
            let buffer = '';
            socket.on('data', (chunk) => {
                buffer += chunk.toString('utf8');
                let newline = buffer.indexOf('\n');
                while (newline >= 0) {
                    peer.lines.push(JSON.parse(buffer.slice(0, newline)) as Record<string, unknown>);
                    buffer = buffer.slice(newline + 1);
                    newline = buffer.indexOf('\n');
                }
            });
            socket.on('error', () => {});
            peers.push(peer);
        });
        await new Promise<void>((resolve) => server.listen(socketPath, resolve));
    });

    afterEach(async () => {
        vi.useRealTimers();
        links.forEach((each) => each.close());
        peers.forEach((peer) => peer.socket.destroy());
        await new Promise<void>((resolve) => server.close(() => resolve()));
        fs.rmSync(folder, { recursive: true, force: true });
    });

    it('answersAreMatchedByIdEvenOutOfOrder', async () => {
        const quick = link();
        const code = quick.sessionCode('11111111-1111-1111-1111-111111111111', '/tasks');
        const list = quick.installations();
        const peer = await firstPeer();
        const first = await nextRequest(peer, 0);
        const second = await nextRequest(peer, 1);
        expect(first).toMatchObject({ type: 'sessionCode', installation: '11111111-1111-1111-1111-111111111111', path: '/tasks' });
        expect(second).toMatchObject({ type: 'installations' });
        peer.socket.write(`${JSON.stringify({ id: second.id, installations: [], defaultInstallation: null })}\n`);
        peer.socket.write(`${JSON.stringify({ id: first.id, redeemUrl: 'https://yak.example.test/r', code: 'abc' })}\n`);
        expect(await list).toEqual({ installations: [], defaultInstallation: null });
        expect(await code).toEqual({ redeemUrl: 'https://yak.example.test/r', code: 'abc' });
    });

    it('anUnreadableStoreFlagIsCarriedOn', async () => {
        const quick = link();
        const list = quick.installations();
        const peer = await firstPeer();
        const request = await nextRequest(peer, 0);
        peer.socket.write(`${JSON.stringify({ id: request.id, installations: [], defaultInstallation: null, isStoreReadable: false })}\n`);
        expect(await list).toEqual({ installations: [], defaultInstallation: null, isStoreReadable: false });
    });

    it('anErrorAnswerCarriesItsName', async () => {
        const quick = link();
        const code = quick.sessionCode('11111111-1111-1111-1111-111111111111', '/');
        const peer = await firstPeer();
        const request = await nextRequest(peer, 0);
        peer.socket.write(`${JSON.stringify({ id: request.id, error: 'signedOut' })}\n`);
        expect(await code).toEqual({ error: 'signedOut' });
    });

    it('openConnectResolvesOnOkAndRejectsOnError', async () => {
        const quick = link();
        const opened = quick.openConnect();
        const peer = await firstPeer();
        const request = await nextRequest(peer, 0);
        expect(request).toMatchObject({ type: 'openConnect' });
        peer.socket.write(`${JSON.stringify({ id: request.id, ok: true })}\n`);
        await expect(opened).resolves.toBeUndefined();

        const refused = quick.openConnect();
        const refusedRequest = await nextRequest(peer, 1);
        peer.socket.write(`${JSON.stringify({ id: refusedRequest.id, error: 'refused' })}\n`);
        await expect(refused).rejects.toThrow('refused');
    });

    it('quitResolvesOnTheAnswer', async () => {
        const quick = link();
        const done = quick.quit();
        const peer = await firstPeer();
        const request = await nextRequest(peer, 0);
        expect(request).toMatchObject({ type: 'quit' });
        peer.socket.write(`${JSON.stringify({ id: request.id, ok: true })}\n`);
        await expect(done).resolves.toBeUndefined();
    });

    it('quitResolvesAfterThreeSecondsWithoutAnAnswer', async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        const quick = link();
        let isDone = false;
        const done = quick.quit().then(() => {
            isDone = true;
        });
        await vi.advanceTimersByTimeAsync(2999);
        expect(isDone).toBe(false);
        await vi.advanceTimersByTimeAsync(1);
        await expect(done).resolves.toBeUndefined();
    });

    it('quitResolvesAtOnceWhenYakQuickIsNotRunning', async () => {
        const quick = new QuickLink(path.join(folder, 'missing.sock'));
        links.push(quick);
        await expect(quick.quit()).resolves.toBeUndefined();
    });

    it.each([
        ['installations', 5000, 'quickUnavailable', (quick: QuickLink) => quick.installations()],
        ['sessionCode', 20_000, 'unreachable', (quick: QuickLink) => quick.sessionCode('11111111-1111-1111-1111-111111111111', '/')],
    ])('a %s request without answer times out after %d ms with %s', async (_name, limit, error, send) => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        const quick = link();
        const answer = send(quick);
        // waitFor would advance the fake timers, so the request is awaited on the real event loop.
        while (peers[0]?.lines.length !== 1) {
            await new Promise((resolve) => setImmediate(resolve));
        }
        await vi.advanceTimersByTimeAsync(limit - 1);
        let settled = false;
        void answer.then(() => (settled = true));
        await Promise.resolve();
        expect(settled).toBe(false);
        await vi.advanceTimersByTimeAsync(1);
        expect(await answer).toEqual({ error });
    });

    it('anInstallationWithAnUnparsableUrlIsDropped', async () => {
        const quick = link();
        const list = quick.installations();
        const peer = await firstPeer();
        const request = await nextRequest(peer, 0);
        const good = { id: 'a', name: 'A', url: 'https://yak.example.test', letter: 'A', state: 'ready', previewHostSuffix: null };
        peer.socket.write(`${JSON.stringify({ id: request.id, installations: [good, { ...good, id: 'b', url: 'not a url' }, { id: 'c' }], defaultInstallation: null })}\n`);
        expect(await list).toEqual({ installations: [good], defaultInstallation: null });
    });

    it('aClosedConnectionReconnectsOnTheNextRequest', async () => {
        const quick = link();
        const first = quick.installations();
        const peer = await firstPeer();
        await nextRequest(peer, 0);
        peer.socket.destroy();
        expect(await first).toEqual({ error: 'quickUnavailable' });

        const second = quick.installations();
        await vi.waitFor(() => expect(peers.length).toBe(2));
        const request = await nextRequest(peers[1]!, 0);
        peers[1]!.socket.write(`${JSON.stringify({ id: request.id, installations: [], defaultInstallation: null })}\n`);
        expect(await second).toEqual({ installations: [], defaultInstallation: null });
    });

    it('installationsChangedReachesTheListenerUntilItIsRemoved', async () => {
        const quick = link();
        const listener = vi.fn();
        const remove = quick.onInstallationsChanged(listener);
        const pending = quick.installations();
        const peer = await firstPeer();
        const request = await nextRequest(peer, 0);
        peer.socket.write(`${JSON.stringify({ type: 'installationsChanged' })}\n`);
        await vi.waitFor(() => expect(listener).toHaveBeenCalledTimes(1));
        remove();
        peer.socket.write(`${JSON.stringify({ type: 'installationsChanged' })}\n`);
        peer.socket.write(`${JSON.stringify({ id: request.id, installations: [], defaultInstallation: null })}\n`);
        await pending;
        expect(listener).toHaveBeenCalledTimes(1);
    });

    it('aBrokenLineIsSkippedAndTheNextAnswerStillArrives', async () => {
        const quick = link();
        const pending = quick.installations();
        const peer = await firstPeer();
        const request = await nextRequest(peer, 0);
        peer.socket.write('{not json\n');
        peer.socket.write(`${JSON.stringify({ id: request.id, installations: [], defaultInstallation: null })}\n`);
        expect(await pending).toEqual({ installations: [], defaultInstallation: null });
    });

    it('aMissingSocketAnswersQuickUnavailable', async () => {
        const quick = new QuickLink(path.join(folder, 'missing.sock'));
        links.push(quick);
        expect(await quick.installations()).toEqual({ error: 'quickUnavailable' });
        expect(await quick.sessionCode('11111111-1111-1111-1111-111111111111', '/')).toEqual({ error: 'quickUnavailable' });
    });
});

describe('QuickLink connection upkeep', () => {
    let folder: string;
    let socketPath: string;
    let server: net.Server;
    let sockets: net.Socket[];

    const settle = async (): Promise<void> => {
        for (let round = 0; round < 20; round += 1) {
            await new Promise((resolve) => setImmediate(resolve));
        }
    };
    const listen = async (): Promise<void> => {
        server = net.createServer((socket) => {
            socket.on('error', () => {});
            sockets.push(socket);
        });
        await new Promise<void>((resolve) => server.listen(socketPath, resolve));
    };
    const stop = async (): Promise<void> => {
        sockets.forEach((socket) => socket.destroy());
        await new Promise<void>((resolve) => server.close(() => resolve()));
    };

    beforeEach(async () => {
        vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
        folder = fs.mkdtempSync(path.join(os.tmpdir(), 'qkeep-'));
        socketPath = path.join(folder, 'desktop.sock');
        sockets = [];
        await listen();
    });

    afterEach(async () => {
        vi.useRealTimers();
        await stop().catch(() => {});
        fs.rmSync(folder, { recursive: true, force: true });
    });

    it('aServerThatClosesAndComesBackLeadsToAReconnectAndAListenerCall', async () => {
        const quick = new QuickLink(socketPath);
        const listener = vi.fn();
        quick.onInstallationsChanged(listener);
        quick.connect();
        await settle();
        expect(sockets.length).toBe(1);
        expect(listener).not.toHaveBeenCalled();

        await stop();
        await settle();
        await vi.advanceTimersByTimeAsync(1000);
        await settle();
        expect(listener).not.toHaveBeenCalled();

        await listen();
        await vi.advanceTimersByTimeAsync(2000);
        await settle();
        expect(sockets.length).toBe(2);
        expect(listener).toHaveBeenCalledTimes(1);
        quick.close();
    });

    it('closeStopsReconnecting', async () => {
        const quick = new QuickLink(socketPath);
        quick.connect();
        await settle();
        quick.close();
        sockets[0]?.destroy();
        await settle();
        await vi.advanceTimersByTimeAsync(60_000);
        await settle();
        expect(sockets.length).toBe(1);
        expect(vi.getTimerCount()).toBe(0);
    });

    it('aRequestAfterCloseFailsAtOnce', async () => {
        const quick = new QuickLink(socketPath);
        quick.close();
        expect(await quick.installations()).toEqual({ error: 'quickUnavailable' });
        expect(sockets.length).toBe(0);
    });
});
