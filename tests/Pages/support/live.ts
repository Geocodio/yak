import type { Page, WebSocketRoute } from 'playwright/test';

// eslint-disable-next-line @typescript-eslint/no-explicit-any
type Json = any;
type Member = { id: number | string; [key: string]: Json };
type Socket = { id: string; route: WebSocketRoute; channels: Map<string, Member | null> };

/**
 * The live server (Reverb) of one test: it speaks the Pusher protocol, passes whispers on between the browsers, and
 * sends what the test tells it to.
 */
export class LiveHub {
    /** Every whisper that a browser sent. */
    readonly whispers: Array<{ channel: string; event: string; data: Json }> = [];
    private readonly sockets = new Set<Socket>();
    private isDown = false;

    async attach(page: Page): Promise<void> {
        await page.routeWebSocket(/\/app\//, (route) => {
            if (this.isDown) {
                void route.close({ code: 1006 });

                return;
            }

            const socket: Socket = { id: `${this.sockets.size + 1}.${Math.trunc(Math.random() * 1e9)}`, route, channels: new Map() };
            this.sockets.add(socket);
            route.onMessage((message) => this.receive(socket, JSON.parse(String(message))));
            route.onClose(() => this.leave(socket));
            this.deliver(socket, 'pusher:connection_established', JSON.stringify({ socket_id: socket.id, activity_timeout: 30 }));
        });
    }

    /** Sends an event of the server to everybody in the channel. */
    send(channel: string, event: string, data: Json): void {
        for (const socket of this.sockets) {
            if (socket.channels.has(channel)) {
                this.deliver(socket, event, JSON.stringify(data), channel);
            }
        }
    }

    /** Cuts the connection of every browser; new connections fail until `comeBack()`. */
    async goDown(): Promise<void> {
        this.isDown = true;
        await Promise.all([...this.sockets].map((socket) => socket.route.close({ code: 1006 }).then(() => this.leave(socket))));
    }

    comeBack(): void {
        this.isDown = false;
    }

    hasSubscriber(channel: string): boolean {
        return [...this.sockets].some((socket) => socket.channels.has(channel));
    }

    /** Answers the app's question whether this person may join the channel. */
    authorize(channel: string, props: Json): Json {
        const user = props?.auth?.user as { id: number; name: string; initials: string } | undefined;
        const person = (props?.thread?.people as Member[] | undefined)?.find((candidate) => candidate.id === user?.id) ?? { id: user?.id ?? 0, name: user?.name, firstName: user?.name?.split(' ')[0], initials: user?.initials, avatarUrl: null, colour: null };

        return channel.startsWith('presence-') ? { auth: 'key:signature', channel_data: JSON.stringify({ user_id: String(person.id), user_info: person }) } : { auth: 'key:signature' };
    }

    private receive(socket: Socket, message: { event: string; channel?: string; data?: Json }): void {
        if (message.event === 'pusher:ping') {
            return this.deliver(socket, 'pusher:pong', '{}');
        }

        if (message.event === 'pusher:subscribe') {
            return this.subscribe(socket, message.data.channel, message.data.channel_data);
        }

        if (message.event === 'pusher:unsubscribe') {
            return this.unsubscribe(socket, message.data.channel);
        }

        if (message.event.startsWith('client-') && message.channel !== undefined) {
            this.whispers.push({ channel: message.channel, event: message.event.slice('client-'.length), data: message.data });

            for (const other of this.sockets) {
                if (other !== socket && other.channels.has(message.channel)) {
                    this.deliver(other, message.event, message.data, message.channel, socket.channels.get(message.channel)?.id);
                }
            }
        }
    }

    private subscribe(socket: Socket, channel: string, channelData: string | undefined): void {
        const member = channelData === undefined ? null : (JSON.parse(channelData).user_info as Member);
        const isNew = member !== null && !this.members(channel).has(String(member.id));
        socket.channels.set(channel, member);
        const members = this.members(channel);
        const presence = { presence: { count: members.size, ids: [...members.keys()], hash: Object.fromEntries(members) } };
        this.deliver(socket, 'pusher_internal:subscription_succeeded', JSON.stringify(member === null ? {} : presence), channel);

        if (isNew) {
            this.tellOthers(socket, channel, 'pusher_internal:member_added', { user_id: String(member.id), user_info: member });
        }
    }

    private unsubscribe(socket: Socket, channel: string): void {
        const member = socket.channels.get(channel);
        socket.channels.delete(channel);

        if (member && !this.members(channel).has(String(member.id))) {
            this.tellOthers(socket, channel, 'pusher_internal:member_removed', { user_id: String(member.id) });
        }
    }

    private leave(socket: Socket): void {
        if (this.sockets.delete(socket)) {
            [...socket.channels.keys()].forEach((channel) => this.unsubscribe(socket, channel));
        }
    }

    private members(channel: string): Map<string, Member> {
        return new Map([...this.sockets].flatMap((socket) => {
            const member = socket.channels.get(channel);

            return member ? [[String(member.id), member] as [string, Member]] : [];
        }));
    }

    private tellOthers(socket: Socket, channel: string, event: string, data: Json): void {
        [...this.sockets].filter((other) => other !== socket && other.channels.has(channel)).forEach((other) => this.deliver(other, event, JSON.stringify(data), channel));
    }

    /** `senderId` is what Reverb adds to a whisper on a presence channel: the app trusts who sent it from that, never from the payload. */
    private deliver(socket: Socket, event: string, data: Json, channel?: string, senderId?: number | string): void {
        socket.route.send(JSON.stringify({ event, data, ...(channel === undefined ? {} : { channel }), ...(senderId === undefined ? {} : { user_id: String(senderId) }) }));
    }
}
