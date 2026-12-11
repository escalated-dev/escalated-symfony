<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service\Ai;

/**
 * Anthropic's native Messages API (https://api.anthropic.com, version
 * 2023-06-01). A base URL with or without the trailing /v1 both work.
 */
class AnthropicDriver extends HttpDriver
{
    public const VERSION = '2023-06-01';

    public const DEFAULT_BASE_URL = 'https://api.anthropic.com';

    public function complete(AiEndpoint $endpoint, string $system, string $user, int $maxTokens, float $temperature): AiResult
    {
        $url = $this->url($endpoint, 'messages');
        $withTemperature = !$this->temperatureUnsupported($endpoint);
        $response = null;

        for ($attempt = 0; $attempt < 2; ++$attempt) {
            $body = [
                'model' => $endpoint->model,
                'max_tokens' => $maxTokens,
                'system' => $system,
                'messages' => [['role' => 'user', 'content' => $user]],
            ];
            if ($withTemperature) {
                $body['temperature'] = $temperature;
            }

            $response = $this->send($endpoint, 'POST', $url, $body);

            if ($response->successful()) {
                return $this->result($response->json());
            }

            if ($withTemperature && $this->refusesTemperature($response)) {
                $withTemperature = false;
                $this->rememberTemperatureUnsupported($endpoint);

                continue;
            }

            throw $this->failure($endpoint, $response);
        }

        \assert(null !== $response);

        throw $this->failure($endpoint, $response);
    }

    public function models(AiEndpoint $endpoint): array
    {
        $response = $this->send($endpoint, 'GET', $this->url($endpoint, 'models').'?limit=1000');

        if (!$response->successful()) {
            throw $this->failure($endpoint, $response);
        }

        return $this->modelIds($response->json('data'));
    }

    protected function headers(AiEndpoint $endpoint): array
    {
        $headers = ['anthropic-version' => self::VERSION];
        $key = (string) $endpoint->apiKey;

        if ('' !== $key) {
            $headers['x-api-key'] = $key;
        }

        return $headers;
    }

    private function result(mixed $json): AiResult
    {
        // Thinking blocks and any other non-text blocks are skipped.
        $text = '';
        $blocks = AiResponse::path($json, 'content');
        foreach (\is_array($blocks) ? $blocks : [] as $block) {
            if (\is_array($block) && 'text' === ($block['type'] ?? null)) {
                $text .= (string) ($block['text'] ?? '');
            }
        }
        $text = trim($text);

        if ('' === $text) {
            $stop = AiResponse::path($json, 'stop_reason');

            throw new AiProviderException(match ($stop) {
                'refusal' => 'The model declined to answer this request.', 'max_tokens' => 'The model used up the output token limit before answering. Raise "Max output tokens" in AI assist settings.', default => 'The provider returned an empty answer.',
            });
        }

        $input = AiResponse::path($json, 'usage.input_tokens');
        $output = AiResponse::path($json, 'usage.output_tokens');
        $model = AiResponse::path($json, 'model');

        return new AiResult(
            $text,
            is_numeric($input) ? (int) $input : null,
            is_numeric($output) ? (int) $output : null,
            \is_string($model) ? $model : null,
        );
    }

    private function url(AiEndpoint $endpoint, string $path): string
    {
        $base = rtrim('' !== $endpoint->baseUrl ? $endpoint->baseUrl : self::DEFAULT_BASE_URL, '/');

        return (str_ends_with($base, '/v1') ? $base : $base.'/v1').'/'.$path;
    }
}
