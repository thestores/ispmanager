<?php

declare(strict_types=1);

namespace SslPlugin\Ispmanager;

use SslPlugin\Gateway\Broker;
use SslPlugin\Gateway\HttpResponse;
use SslPlugin\Gateway\Relay;
use SslPlugin\Gateway\Token;
use SslPlugin\Gateway\TransportException;

/**
 * The customer's side of the line to root (Worker): panel calls from the short list in Rights, and Gateway calls for
 * TheSSLStore tokens, which need the hosting provider's API credentials only root can read. The customer's process
 * holds no panel session and no credentials.
 */
final class Channel implements Broker, Calls
{
    /** @var resource|null */
    private $ask;
    /** @var resource|null */
    private $reply;

    public function __construct()
    {
        $this->ask   = @fopen('php://fd/3', 'wb') ?: null;
        $this->reply = @fopen('php://fd/4', 'rb') ?: null;
    }

    /**
     * @param array<string,string> $params
     * @return array<mixed>
     * @throws ApiException with the panel's reason
     */
    public function call(string $call, array $params = []): array
    {
        $answer = $this->exchange(['call' => $call, 'params' => (object)$params]);
        if ($answer === null) {
            throw new ApiException(\SslPlugin\I18n\Lang::t('ISPmanager could not be reached on this server.'));
        }
        if (($answer['ok'] ?? false) !== true) {
            $why = (string)($answer['error'] ?? '');
            throw new ApiException(in_array($why, ['', 'refused', 'not allowed'], true)
                ? \SslPlugin\I18n\Lang::t('ISPmanager refused the request without a reason.')
                : ($why === PanelApi::NOT_DONE ? \SslPlugin\I18n\Lang::t('ISPmanager did not make the change. Its licence may not be active: please ask your hosting provider.') : (in_array($why, ['no session', 'no answer'], true)
                    ? \SslPlugin\I18n\Lang::t('ISPmanager could not be reached on this server.')
                    : \SslPlugin\I18n\Lang::t('ISPmanager refused the request: {reason}.', ['reason' => rtrim($why, '.')]))));
        }

        return is_array($answer['data'] ?? null) ? $answer['data'] : [];
    }

    public function send(string $method, Token $token, string $suffix, array $headers, ?string $body, int $timeout): HttpResponse
    {
        $write  = $method !== 'GET';
        $answer = $this->exchange(['call' => 'relay', 'payload' => json_encode([
            'method' => $method, 'token' => $token->value(), 'suffix' => $suffix, 'headers' => array_values($headers), 'body' => $body, 'timeout' => $timeout,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]);
        if ($answer === null || ($answer['ok'] ?? false) !== true) {
            throw new TransportException('relay: no answer', $answer === null && $write);
        }

        return Relay::decodeAnswer((string)json_encode($answer['data'] ?? null), $write);
    }

    /** @param array<string,mixed> $request @return array<string,mixed>|null */
    private function exchange(array $request): ?array
    {
        if ($this->ask === null || $this->reply === null) {
            return null;
        }
        $line = json_encode($request, JSON_UNESCAPED_SLASHES) . "\n";
        for ($sent = 0; $sent < strlen($line); $sent += $n) {
            $n = @fwrite($this->ask, substr($line, $sent));
            if ($n === false || $n === 0) {
                return null;
            }
        }
        fflush($this->ask);
        $answer = fgets($this->reply);
        $data   = is_string($answer) ? json_decode($answer, true) : null;

        return is_array($data) ? $data : null;
    }
}
