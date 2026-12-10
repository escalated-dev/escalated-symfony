<?php

declare(strict_types=1);

namespace Escalated\Symfony\Tests\Kernel\Ai;

use Escalated\Symfony\Http\AiHttpClientInterface;
use Escalated\Symfony\Http\AiTransportException;

/**
 * Stands in for the provider: answers from a queue (the last answer repeats)
 * and records every request, so a test sees exactly what would have left
 * the server.
 */
final class FakeAiHttpClient implements AiHttpClientInterface
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: array<string, mixed>|null, timeout: int, connect_timeout: int}> */
    public array $calls = [];

    /** @var list<array{status: int, body: string}|\Throwable> */
    private array $answers;

    /**
     * @param list<array{status: int, body: string}|\Throwable> $answers
     */
    private function __construct(array $answers)
    {
        $this->answers = $answers;
    }

    /**
     * @param array<string, mixed>|list<mixed> ...$bodies JSON answers with status 200
     */
    public static function json(array ...$bodies): self
    {
        return new self(array_map(static fn (array $body): array => ['status' => 200, 'body' => (string) json_encode($body)], array_values($bodies)));
    }

    /**
     * @param list<array{0: int, 1: array<string, mixed>}> $answers [status, body] pairs
     */
    public static function sequence(array $answers): self
    {
        return new self(array_map(static fn (array $pair): array => ['status' => $pair[0], 'body' => (string) json_encode($pair[1])], $answers));
    }

    /** One non-JSON answer, such as a proxy's error page. */
    public static function raw(int $status, string $body): self
    {
        return new self([['status' => $status, 'body' => $body]]);
    }

    public static function throws(\Throwable $error): self
    {
        return new self([$error]);
    }

    public static function openAi(string $text = 'Hello from the model'): self
    {
        return self::json([
            'model' => 'gpt-test-2026',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => 120, 'completion_tokens' => 30],
        ]);
    }

    public function request(string $method, string $url, array $headers, ?string $body, int $timeout, int $connectTimeout): array
    {
        $this->calls[] = [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => null === $body ? null : json_decode($body, true),
            'timeout' => $timeout,
            'connect_timeout' => $connectTimeout,
        ];

        $answer = \count($this->answers) > 1 ? array_shift($this->answers) : ($this->answers[0] ?? ['status' => 200, 'body' => '{}']);
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return $answer;
    }

    /**
     * @return array<string, mixed>
     */
    public function lastBody(): array
    {
        \assert([] !== $this->calls, 'no provider request was sent');

        return end($this->calls)['body'] ?? [];
    }

    public function lastUserMessage(): string
    {
        $body = $this->lastBody();

        return (string) end($body['messages'])['content'];
    }

    public static function timeout(): AiTransportException
    {
        return new AiTransportException('Operation timed out after 60001 milliseconds', true);
    }
}
