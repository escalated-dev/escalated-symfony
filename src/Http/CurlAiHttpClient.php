<?php

declare(strict_types=1);

namespace Escalated\Symfony\Http;

/**
 * ext-curl implementation of {@see AiHttpClientInterface}, in the style of
 * {@see CurlWebhookHttpClient}: http and https only, no redirects, a total
 * and a connect timeout.
 *
 * Unlike webhooks, AI provider URLs are set by an admin and may point at a
 * server on the local network (Ollama, LM Studio), so private addresses are
 * allowed here.
 */
final class CurlAiHttpClient implements AiHttpClientInterface
{
    public function request(string $method, string $url, array $headers, ?string $body, int $timeout, int $connectTimeout): array
    {
        $scheme = strtolower((string) parse_url($url, \PHP_URL_SCHEME));
        if (!\in_array($scheme, ['http', 'https'], true)) {
            throw new AiTransportException('Only http and https URLs are allowed.');
        }

        $handle = curl_init();
        if (false === $handle) {
            throw new AiTransportException('Unable to initialise curl.');
        }

        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }

        $options = [
            \CURLOPT_URL => $url,
            \CURLOPT_HTTPHEADER => $lines,
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_TIMEOUT => max(1, $timeout),
            \CURLOPT_CONNECTTIMEOUT => max(1, min($connectTimeout, $timeout)),
            \CURLOPT_FOLLOWLOCATION => false,
            \CURLOPT_PROTOCOLS => \CURLPROTO_HTTP | \CURLPROTO_HTTPS,
            \CURLOPT_REDIR_PROTOCOLS => \CURLPROTO_HTTP | \CURLPROTO_HTTPS,
        ];
        if ('POST' === $method) {
            $options[\CURLOPT_POST] = true;
            $options[\CURLOPT_POSTFIELDS] = $body ?? '';
        } else {
            $options[\CURLOPT_HTTPGET] = true;
        }
        curl_setopt_array($handle, $options);

        $response = curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        $status = (int) curl_getinfo($handle, \CURLINFO_RESPONSE_CODE);

        if (0 !== $errno || false === $response) {
            throw new AiTransportException('' !== $error ? $error : 'curl error '.$errno, \CURLE_OPERATION_TIMEDOUT === $errno);
        }

        return ['status' => $status, 'body' => (string) $response];
    }
}
