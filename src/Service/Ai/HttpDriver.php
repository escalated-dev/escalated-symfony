<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service\Ai;

use Escalated\Symfony\Http\AiHttpClientInterface;
use Escalated\Symfony\Http\AiTransportException;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The parts both drivers share: the HTTP call, timeouts and error text, as
 * escalated-laravel's Services\Ai\HttpDriver.
 */
abstract class HttpDriver implements AiDriver
{
    /** Seconds to wait for the connection, within the total timeout. */
    public const CONNECT_TIMEOUT = 10;

    public function __construct(
        protected readonly AiHttpClientInterface $http,
        #[Autowire(service: 'escalated.ai.cache')]
        protected readonly CacheItemPoolInterface $cache,
        #[Autowire(param: 'escalated.ai.timeout')]
        protected readonly mixed $timeout = 60,
        #[Autowire(param: 'escalated.ai.app_name')]
        protected readonly ?string $appName = null,
        protected readonly ?RequestStack $requests = null,
    ) {
    }

    /**
     * Headers the driver sends on every request, including authentication.
     *
     * @return array<string, string>
     */
    abstract protected function headers(AiEndpoint $endpoint): array;

    protected function timeout(): int
    {
        return max(1, (int) $this->timeout);
    }

    /**
     * @param array<string, mixed>|null $body
     *
     * @throws AiProviderException on a connection failure or timeout
     */
    protected function send(AiEndpoint $endpoint, string $method, string $url, ?array $body = null): AiResponse
    {
        $headers = ['Accept' => 'application/json'] + $this->headers($endpoint);
        if (null !== $body) {
            $headers['Content-Type'] = 'application/json';
        }

        try {
            $raw = $this->http->request(
                $method,
                $url,
                $headers,
                null === $body ? null : json_encode($body, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_THROW_ON_ERROR),
                $this->timeout(),
                self::CONNECT_TIMEOUT,
            );
        } catch (AiTransportException $e) {
            $message = $e->timedOut || str_contains(strtolower($e->getMessage()), 'timed out')
                ? 'The provider did not answer within '.$this->timeout().' seconds.'
                : 'Could not connect to the provider: '.$e->getMessage();

            throw new AiProviderException($this->clean($endpoint, $message));
        }

        return new AiResponse($raw['status'], $raw['body']);
    }

    /** The provider's own error text, or a plain description of the status. */
    protected function errorMessage(AiEndpoint $endpoint, AiResponse $response): string
    {
        $json = $response->json();
        $candidates = [];

        if (\is_array($json)) {
            $first = array_is_list($json) && isset($json[0]) && \is_array($json[0]) ? $json[0] : $json;
            $candidates = [
                AiResponse::path($first, 'error.message'),
                AiResponse::path($first, 'error'),
                AiResponse::path($first, 'message'),
                AiResponse::path($first, 'detail'),
                AiResponse::path($first, 'detail.0.msg'),
            ];
        }

        foreach ($candidates as $candidate) {
            if (\is_string($candidate) && '' !== trim($candidate)) {
                return $this->clean($endpoint, 'The provider answered '.$response->status.': '.trim($candidate));
            }
        }

        return match ($response->status) {
            401, 403 => 'The provider refused the API key ('.$response->status.').',
            404 => 'The provider answered 404. Check the base URL and the model name.',
            429 => 'The provider is rate limiting this key (429). Try again shortly.',
            default => 'The provider answered '.$response->status.'.',
        };
    }

    /** Shorten provider text and make sure the key can never be echoed back. */
    protected function clean(AiEndpoint $endpoint, string $message): string
    {
        $key = (string) $endpoint->apiKey;
        if ('' !== $key) {
            $message = str_replace($key, '[api key]', $message);
        }
        $message = preg_replace('/\s+/u', ' ', $message) ?? $message;

        return mb_strlen($message) > 300 ? rtrim(mb_substr($message, 0, 300)).'...' : $message;
    }

    protected function failure(AiEndpoint $endpoint, AiResponse $response): AiProviderException
    {
        return new AiProviderException($this->errorMessage($endpoint, $response), $response->status);
    }

    /**
     * Some models refuse a `temperature` (reasoning models, the newest Claude
     * models). After one refusal the endpoint's model is remembered for a
     * day, so later requests skip the parameter instead of failing first.
     */
    protected function temperatureUnsupported(AiEndpoint $endpoint): bool
    {
        $item = $this->cache->getItem($this->temperatureCacheKey($endpoint));

        return $item->isHit() && true === $item->get();
    }

    protected function rememberTemperatureUnsupported(AiEndpoint $endpoint): void
    {
        $item = $this->cache->getItem($this->temperatureCacheKey($endpoint));
        $item->set(true);
        $item->expiresAfter(86400);
        $this->cache->save($item);
    }

    protected function refusesTemperature(AiResponse $response): bool
    {
        return 400 === $response->status && str_contains(strtolower($response->body), 'temperature');
    }

    private function temperatureCacheKey(AiEndpoint $endpoint): string
    {
        return 'escalated_ai_no_temperature_'.sha1($endpoint->driver.'|'.$endpoint->baseUrl.'|'.$endpoint->model);
    }

    /**
     * @return list<string>
     */
    protected function modelIds(mixed $data): array
    {
        $ids = [];
        foreach (\is_array($data) ? $data : [] as $model) {
            $id = \is_array($model) ? ($model['id'] ?? null) : null;
            if (\is_string($id) && '' !== $id) {
                $ids[$id] = $id;
            }
        }
        $ids = array_values($ids);
        natcasesort($ids);

        return array_values($ids);
    }

    /** The help desk's URL, for OpenRouter's attribution header. */
    protected function appUrl(): ?string
    {
        $request = $this->requests?->getMainRequest();

        return null === $request ? null : $request->getSchemeAndHttpHost();
    }

    protected function appName(): string
    {
        return null !== $this->appName && '' !== trim($this->appName) ? trim($this->appName) : 'Escalated';
    }
}
