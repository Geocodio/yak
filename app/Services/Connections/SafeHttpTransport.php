<?php

namespace App\Services\Connections;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Laravel\Mcp\Client\Exceptions\AuthorizationRequiredException;
use Laravel\Mcp\Client\Exceptions\TransportException;
use Laravel\Mcp\Client\OAuth\WwwAuthenticateChallenge;
use Laravel\Mcp\Client\Transport\HttpTransport;
use Laravel\Mcp\Enums\ProtocolHandshake;
use Laravel\Mcp\Exceptions\SessionExpiredException;

/**
 * The streamable HTTP transport of laravel/mcp, kept on the address that SafeAddress checked: no redirects, the
 * connection pinned to that address.
 */
class SafeHttpTransport extends HttpTransport
{
    public function __construct(string $url, private readonly ResolvedAddress $address)
    {
        parent::__construct($url);
    }

    /**
     * @return array<string, mixed>
     */
    public function requestOptions(): array
    {
        return [
            'allow_redirects' => false,
            'curl' => $this->address->curlOptions(),
        ];
    }

    public function send(string $message, array $headers = []): void
    {
        $hadSession = $this->sessionId !== null;

        try {
            $response = Http::withHeaders($this->headers($headers))
                ->withBody($message, 'application/json')
                ->timeout($this->timeoutSeconds)
                ->withOptions($this->requestOptions())
                ->post($this->url);
        } catch (ConnectionException $exception) {
            $this->failWith(str_contains($exception->getMessage(), 'cURL error 28') ? 'The server did not answer in time.' : 'The server could not be reached.');
        }

        $this->captureSessionId($response);

        if ($response->status() === 403 && ! str_contains($response->header('WWW-Authenticate'), 'invalid_token')) {
            $this->reset();

            throw new TransportException('The server did not permit this call.');
        }

        if ($response->status() === 401 || $response->status() === 403) {
            $challenge = WwwAuthenticateChallenge::parse($response->header('WWW-Authenticate'));
            $this->reset();

            throw new AuthorizationRequiredException('The server asked for a sign-in.', $challenge);
        }

        if ($response->notFound() && $hadSession) {
            $this->reset();

            throw new SessionExpiredException('The session of the server ended.');
        }

        if (! $response->successful()) {
            $content = trim($response->body());

            if ($this->hasJsonRpcError($content)) {
                $this->queue[] = $content;

                return;
            }

            $this->reset();

            throw new TransportException('The server answered with status ' . $response->status() . '.');
        }

        if ($this->protocolVersion?->handshake() === ProtocolHandshake::Initialize) {
            $this->initialized = true;
        }

        if (str_contains($response->header('Content-Type'), 'text/event-stream')) {
            $this->readSseStream($response);

            return;
        }

        $content = trim($response->body());

        if ($response->accepted() || $content === '') {
            return;
        }

        $this->queue[] = $content;
    }

    /**
     * Reads a server's answer to initialize that settles on 2025-03-26 as 2025-06-18. laravel/mcp refuses 2025-03-26
     * as a client, while servers such as Metabase answer with nothing else; 2025-06-18 only adds what such a server
     * never sends (structured output, elicitation, resource links), and Yak never sends the batches it drops.
     */
    public function receive(): string
    {
        $message = parent::receive();
        $decoded = json_decode($message, true);

        if (is_array($decoded) && ($decoded['result']['protocolVersion'] ?? null) === '2025-03-26' && isset($decoded['result']['serverInfo'])) {
            $decoded['result']['protocolVersion'] = '2025-06-18';

            return (string) json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return $message;
    }

    /**
     * The session ends on the server's own timeout: a later request could not be pinned to the checked address.
     */
    protected function terminateSession(): void {}
}
