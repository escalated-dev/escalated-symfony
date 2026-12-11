<?php

declare(strict_types=1);

namespace Escalated\Symfony\Controller\Admin;

use Escalated\Symfony\Controller\UiController;
use Escalated\Symfony\Mcp\McpSettings;
use Escalated\Symfony\Rendering\UiRendererInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Admin > Settings > MCP (Escalated/Admin/Settings/Mcp, docs/mcp.md), as
 * escalated-laravel's Admin\McpSettingsController: whether agents may
 * connect AI assistants, and what those may do.
 */
#[Route('/admin/settings/mcp', name: 'escalated.admin.settings.mcp')]
class McpSettingsController extends UiController
{
    public function __construct(
        private readonly UiRendererInterface $renderer,
        private readonly McpSettings $settings,
    ) {
    }

    #[Route('', name: '', methods: ['GET'])]
    public function index(): Response
    {
        $this->denyAccessUnlessGranted('ESCALATED_ADMIN');

        return $this->renderer->render('Escalated/Admin/Settings/Mcp', [
            'settings' => $this->settings->all(),
            'mcp_url' => $this->settings->endpointUrl(),
            'connect_url' => $this->generateUrl('escalated.agent.mcp.index'),
            'update_url' => $this->generateUrl('escalated.admin.settings.mcp.update'),
        ]);
    }

    #[Route('', name: '.update', methods: ['POST', 'PUT'])]
    public function update(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ESCALATED_ADMIN');

        $payload = $this->payload($request);
        $errors = [];
        $values = [];

        foreach ([McpSettings::ENABLED, McpSettings::ALLOW_CUSTOMER_REPLIES, McpSettings::ALLOW_TICKET_UPDATES] as $key) {
            $label = str_replace('_', ' ', $key);
            $value = $payload[$key] ?? null;
            $bool = match (true) {
                true === $value, 1 === $value, '1' === $value, 'true' === $value => true,
                false === $value, 0 === $value, '0' === $value, 'false' === $value => false,
                default => null,
            };
            if (null === $value || '' === $value) {
                $errors[$key] = "The {$label} field is required.";
            } elseif (null === $bool) {
                $errors[$key] = "The {$label} field must be true or false.";
            } else {
                $values[$key] = $bool;
            }
        }

        if ([] !== $errors) {
            return $this->invalid($request, $errors, 'escalated.admin.settings.mcp');
        }

        $this->settings->save($values);
        $this->addFlash('success', 'MCP settings updated.');

        return $this->back($request, 'escalated.admin.settings.mcp');
    }
}
