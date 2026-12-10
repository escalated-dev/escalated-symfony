<?php

declare(strict_types=1);

namespace Escalated\Symfony\Controller\Api;

use Escalated\Symfony\Mcp\JsonRpcException;
use Escalated\Symfony\Mcp\McpServer;
use Escalated\Symfony\Security\EnsureAgentVoter;
use Escalated\Symfony\Security\UserKeyResolver;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The MCP endpoint (docs/mcp.md), as escalated-laravel's Api\McpController:
 * Streamable HTTP, stateless, one JSON-RPC 2.0 message per POST and one JSON
 * answer (no SSE stream, no session id). GET and DELETE answer 405, as the
 * transport allows for a server that offers neither a server-to-client
 * stream nor sessions.
 *
 * Notifications and client responses are accepted with 202 and no body. A
 * body that is not JSON, not a JSON-RPC 2.0 message, or a batch answers 400
 * with a JSON-RPC error. Method errors (unknown method or tool, bad params)
 * answer 200 with the error in the body, as JSON-RPC does.
 *
 * {@see \Escalated\Symfony\EventSubscriber\McpEndpointSubscriber} runs first:
 * 404 while MCP is off, the Origin check, a bearer token and the rate limit.
 */
class McpController extends AbstractController
{
    public const JSON_FLAGS = \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE;

    public function __construct(
        private readonly McpServer $server,
        private readonly UserKeyResolver $userKeys,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    #[Route('/api/v1/mcp', name: 'escalated.api.mcp', methods: ['GET', 'POST', 'DELETE'])]
    public function __invoke(Request $request): Response
    {
        $this->denyAccessUnlessGranted(EnsureAgentVoter::ATTRIBUTE);
        $user = $this->getUser();
        $userKey = $user instanceof UserInterface ? $this->userKeys->resolve($user) : null;
        if (!$user instanceof UserInterface || null === $userKey) {
            throw $this->createAccessDeniedException();
        }

        if (!$request->isMethod('POST')) {
            return new Response('', Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
        }

        try {
            $message = json_decode((string) $request->getContent(), true, 64, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->error(null, new JsonRpcException(JsonRpcException::PARSE_ERROR, 'Parse error: the body is not valid JSON.'), 400);
        }

        if (!\is_array($message) || [] === $message || array_is_list($message)) {
            $error = \is_array($message) && [] !== $message
                ? 'Batch requests are not supported: send one JSON-RPC message per request.'
                : 'Invalid Request: expected a JSON-RPC 2.0 message object.';

            return $this->error(null, new JsonRpcException(JsonRpcException::INVALID_REQUEST, $error), 400);
        }

        $hasId = \array_key_exists('id', $message);
        $id = $message['id'] ?? null;
        $validId = \is_string($id) || \is_int($id);
        if ('2.0' !== ($message['jsonrpc'] ?? null) || ($hasId && !$validId)) {
            return $this->error($validId ? $id : null, new JsonRpcException(JsonRpcException::INVALID_REQUEST, 'Invalid Request: expected "jsonrpc": "2.0" and a string or number id.'), 400);
        }

        $method = $message['method'] ?? null;
        if (null === $method) {
            // A client's response to a server request. This server sends
            // none, so there is nothing to match it to: accept and drop it.
            if ($hasId && (\array_key_exists('result', $message) || \array_key_exists('error', $message))) {
                return new Response('', Response::HTTP_ACCEPTED);
            }

            return $this->error($validId ? $id : null, new JsonRpcException(JsonRpcException::INVALID_REQUEST, 'Invalid Request: no method.'), 400);
        }

        if (!\is_string($method) || '' === $method) {
            return $this->error($validId ? $id : null, new JsonRpcException(JsonRpcException::INVALID_REQUEST, 'Invalid Request: method must be a string.'), 400);
        }

        // A notification (no id): notifications/initialized, cancelled, ...
        if (!$hasId) {
            return new Response('', Response::HTTP_ACCEPTED);
        }

        $version = $request->headers->get('MCP-Protocol-Version');
        if ('initialize' !== $method && null !== $version && !McpServer::supportsVersion($version)) {
            return $this->error($id, new JsonRpcException(JsonRpcException::INVALID_REQUEST, "Unsupported MCP-Protocol-Version: {$version}.", [
                'supported' => McpServer::PROTOCOL_VERSIONS,
            ]), 400);
        }

        $params = $message['params'] ?? [];
        if (!\is_array($params) || ([] !== $params && array_is_list($params))) {
            return $this->error($id, new JsonRpcException(JsonRpcException::INVALID_PARAMS, 'Invalid params: params must be an object.'));
        }

        try {
            $result = $this->server->call($method, $params, $user, $userKey);
        } catch (JsonRpcException $e) {
            return $this->error($id, $e);
        } catch (\Throwable $e) {
            $this->logger?->error('Escalated MCP request failed.', ['exception' => $e]);

            return $this->error($id, new JsonRpcException(JsonRpcException::INTERNAL_ERROR, 'Internal error.'));
        }

        return new JsonResponse((string) json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], self::JSON_FLAGS), 200, [], true);
    }

    private function error(string|int|null $id, JsonRpcException $e, int $status = 200): JsonResponse
    {
        return new JsonResponse((string) json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => $e->toError()], self::JSON_FLAGS), $status, [], true);
    }
}
