<?php

declare(strict_types=1);

namespace Escalated\Symfony\Service\Ai;

/**
 * The OpenAI Chat Completions wire format at any base URL: OpenAI, OpenRouter,
 * Gemini's OpenAI endpoint, Mistral, Groq, DeepSeek, xAI, Azure OpenAI, and
 * local servers (Ollama, LM Studio) that need no key.
 */
class OpenAiCompatibleDriver extends HttpDriver
{
    public function complete(AiEndpoint $endpoint, string $system, string $user, int $maxTokens, float $temperature): AiResult
    {
        $url = $this->url($endpoint, 'chat/completions');
        $tokensParameter = 'api.openai.com' === $endpoint->host() ? 'max_completion_tokens' : 'max_tokens';
        $withTemperature = !$this->temperatureUnsupported($endpoint);
        $swappedTokens = false;
        $response = null;

        // At most one retry for each parameter a model may refuse.
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $body = [
                'model' => $endpoint->model,
                'messages' => [
                    ['role' => 'system', 'content' => $system],
                    ['role' => 'user', 'content' => $user],
                ],
                $tokensParameter => $maxTokens,
            ];
            if ($withTemperature) {
                $body['temperature'] = $temperature;
            }

            $response = $this->send($endpoint, 'POST', $url, $body);

            if ($response->successful()) {
                return $this->result($endpoint, $response->json());
            }

            if ($withTemperature && $this->refusesTemperature($response)) {
                $withTemperature = false;
                $this->rememberTemperatureUnsupported($endpoint);

                continue;
            }

            if (!$swappedTokens && 400 === $response->status && str_contains($response->body, 'max_completion_tokens')) {
                $tokensParameter = 'max_tokens' === $tokensParameter ? 'max_completion_tokens' : 'max_tokens';
                $swappedTokens = true;

                continue;
            }

            throw $this->failure($endpoint, $response);
        }

        \assert(null !== $response);

        throw $this->failure($endpoint, $response);
    }

    public function models(AiEndpoint $endpoint): array
    {
        $response = $this->send($endpoint, 'GET', $this->url($endpoint, 'models'));

        if (!$response->successful()) {
            throw $this->failure($endpoint, $response);
        }

        return $this->modelIds($response->json('data') ?? $response->json('models'));
    }

    protected function headers(AiEndpoint $endpoint): array
    {
        $headers = [];
        $key = (string) $endpoint->apiKey;

        if ('' !== $key) {
            $headers['Authorization'] = 'Bearer '.$key;
            // Azure OpenAI authenticates with api-key instead.
            if (str_contains($endpoint->host(), '.openai.azure.com')) {
                $headers['api-key'] = $key;
            }
        }

        // OpenRouter attributes requests to the app that sends them.
        if ('openrouter.ai' === $endpoint->host()) {
            $url = $this->appUrl();
            if (null !== $url && '' !== $url) {
                $headers['HTTP-Referer'] = $url;
            }
            $headers['X-Title'] = $this->appName();
        }

        return $headers;
    }

    private function result(AiEndpoint $endpoint, mixed $json): AiResult
    {
        $message = AiResponse::path($json, 'choices.0.message');
        $content = AiResponse::path($message, 'content');

        if (\is_array($content)) {
            $content = implode('', array_map(
                static fn (mixed $part): string => \is_array($part) ? (string) ($part['text'] ?? '') : (\is_string($part) ? $part : ''),
                $content,
            ));
        }

        $text = trim(\is_string($content) ? $content : '');

        if ('' === $text) {
            $refusal = AiResponse::path($message, 'refusal');

            throw new AiProviderException(match (true) {
                \is_string($refusal) && '' !== $refusal => $this->clean($endpoint, 'The model declined: '.$refusal), 'length' === AiResponse::path($json, 'choices.0.finish_reason') => 'The model used up the output token limit before answering. Raise "Max output tokens" in AI assist settings.', default => 'The provider returned an empty answer.',
            });
        }

        $model = AiResponse::path($json, 'model');

        return new AiResult(
            $text,
            self::int(AiResponse::path($json, 'usage.prompt_tokens')),
            self::int(AiResponse::path($json, 'usage.completion_tokens')),
            \is_string($model) ? $model : null,
        );
    }

    private function url(AiEndpoint $endpoint, string $path): string
    {
        return rtrim($endpoint->baseUrl, '/').'/'.$path;
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
