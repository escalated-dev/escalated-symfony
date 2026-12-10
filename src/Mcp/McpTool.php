<?php

declare(strict_types=1);

namespace Escalated\Symfony\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use Escalated\Symfony\Entity\Ticket;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * One MCP tool (docs/mcp.md), as escalated-laravel's Mcp\McpTool. Tools run
 * as the agent who owns the token: the request's ticket visibility filter
 * applies to every lookup, ticket access goes through the bundle's voters,
 * and writes go through the same services as the agent UI.
 */
abstract class McpTool
{
    /** Longest string argument unless {@see maxLengths()} says otherwise. */
    public const DEFAULT_MAX_LENGTH = 255;

    protected EntityManagerInterface $em;

    protected AuthorizationCheckerInterface $authorization;

    #[Required]
    public function setToolServices(EntityManagerInterface $em, AuthorizationCheckerInterface $authorization): void
    {
        $this->em = $em;
        $this->authorization = $authorization;
    }

    abstract public function name(): string;

    abstract public function title(): string;

    abstract public function description(): string;

    /**
     * JSON Schema properties of the arguments object. Arguments are checked
     * against these (type, enum, minLength, minimum, maximum) before
     * {@see handle()} runs; properties not listed here are dropped.
     *
     * @return array<string, array<string, mixed>>
     */
    abstract protected function properties(): array;

    /**
     * @return list<string>
     */
    protected function required(): array
    {
        return [];
    }

    /**
     * Longest value, in characters, of string arguments that allow more (or
     * less) than {@see DEFAULT_MAX_LENGTH}.
     *
     * @return array<string, int>
     */
    protected function maxLengths(): array
    {
        return [];
    }

    /**
     * Run the tool. Returns the structured result (a JSON object).
     *
     * @param array<string, mixed> $arguments validated
     *
     * @return array<string, mixed>
     *
     * @throws ToolException
     */
    abstract public function handle(array $arguments, UserInterface $user, int|string $userKey): array;

    /**
     * MCP tool annotations (readOnlyHint, destructiveHint, idempotentHint,
     * openWorldHint). Hints only: clients must not rely on them.
     *
     * @return array<string, bool>
     */
    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'openWorldHint' => false];
    }

    /** Whether the admin settings offer this tool. Off: not listed, and a call fails with disabledMessage(). */
    public function enabled(): bool
    {
        return true;
    }

    public function disabledMessage(): string
    {
        return "The {$this->name()} tool is turned off by your Escalated admin.";
    }

    /**
     * The permission slugs a call with these arguments needs while roles &
     * permissions is on.
     *
     * @param array<string, mixed> $arguments
     *
     * @return list<string>
     */
    public function permissionsFor(array $arguments): array
    {
        return ['ticket.view'];
    }

    /**
     * Whether tools/list shows the tool to an agent with these permissions.
     *
     * @param list<string> $granted
     */
    public function visibleWith(array $granted): bool
    {
        return [] === array_diff($this->permissionsFor([]), $granted);
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $properties = $this->properties();
        $schema = [
            'type' => 'object',
            'properties' => [] === $properties ? new \stdClass() : $properties,
            'additionalProperties' => false,
        ];

        if ([] !== $this->required()) {
            $schema['required'] = $this->required();
        }

        return [
            'name' => $this->name(),
            'title' => $this->title(),
            'description' => $this->description(),
            'inputSchema' => $schema,
            'annotations' => ['title' => $this->title(), ...$this->annotations()],
        ];
    }

    /**
     * The arguments this tool knows, checked against its schema, or a list
     * of what is wrong with them.
     *
     * @param array<string, mixed> $arguments
     *
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    public function validate(array $arguments): array
    {
        $valid = [];
        $errors = [];
        $max = $this->maxLengths();

        foreach ($this->properties() as $name => $schema) {
            $field = str_replace('_', ' ', $name);
            if (!\array_key_exists($name, $arguments) || null === $arguments[$name]) {
                if (\in_array($name, $this->required(), true)) {
                    $errors[] = "The {$field} field is required.";
                }
                continue;
            }
            $value = $arguments[$name];

            switch ($schema['type'] ?? 'string') {
                case 'boolean':
                    $bool = match (true) {
                        true === $value, 1 === $value, '1' === $value => true,
                        false === $value, 0 === $value, '0' === $value => false,
                        default => null,
                    };
                    if (null === $bool) {
                        $errors[] = "The {$field} field must be true or false.";
                        continue 2;
                    }
                    $value = $bool;
                    break;

                case 'integer':
                    if (\is_bool($value) || false === filter_var($value, \FILTER_VALIDATE_INT)) {
                        $errors[] = "The {$field} field must be an integer.";
                        continue 2;
                    }
                    $value = (int) $value;
                    $minimum = $schema['minimum'] ?? null;
                    $maximum = $schema['maximum'] ?? null;
                    if ((null !== $minimum && $value < $minimum) || (null !== $maximum && $value > $maximum)) {
                        $errors[] = "The {$field} field must be between {$minimum} and {$maximum}.";
                        continue 2;
                    }
                    break;

                default:
                    if (!\is_string($value)) {
                        $errors[] = "The {$field} field must be a string.";
                        continue 2;
                    }
                    if (\in_array($name, $this->required(), true) && '' === trim($value)) {
                        $errors[] = "The {$field} field is required.";
                        continue 2;
                    }
                    $minLength = $schema['minLength'] ?? null;
                    if (null !== $minLength && mb_strlen($value) < $minLength) {
                        $errors[] = "The {$field} field must be at least {$minLength} characters.";
                        continue 2;
                    }
                    $maxLength = $max[$name] ?? self::DEFAULT_MAX_LENGTH;
                    if (mb_strlen($value) > $maxLength) {
                        $errors[] = "The {$field} field must not be greater than {$maxLength} characters.";
                        continue 2;
                    }
                    if (isset($schema['enum']) && !\in_array($value, $schema['enum'], true)) {
                        $errors[] = "The selected {$field} is invalid.";
                        continue 2;
                    }
            }

            $valid[$name] = $value;
        }

        return [$valid, $errors];
    }

    /**
     * The ticket with this reference (ESC-1042) or id, if the agent may see
     * it. A ticket that does not exist and one the agent may not see get the
     * same answer, so a call cannot tell them apart.
     *
     * @throws ToolException
     */
    protected function findTicket(string $reference): Ticket
    {
        $reference = ltrim(trim($reference), '#');
        $ticket = null;

        if ('' !== $reference) {
            $repository = $this->em->getRepository(Ticket::class);
            $ticket = $repository->findOneBy(['reference' => $reference])
                ?? (strtoupper($reference) !== $reference ? $repository->findOneBy(['reference' => strtoupper($reference)]) : null)
                ?? (ctype_digit($reference) ? $repository->find((int) $reference) : null);
        }

        if (!$ticket instanceof Ticket || null !== $ticket->getDeletedAt() || !$this->authorization->isGranted('ESCALATED_TICKET_VIEW', $ticket)) {
            throw new ToolException("Ticket {$reference} was not found, or you do not have access to it.");
        }

        return $ticket;
    }

    /**
     * @throws ToolException
     */
    protected function authorize(string $attribute, Ticket $ticket, string $message): void
    {
        if (!$this->authorization->isGranted($attribute, $ticket)) {
            throw new ToolException($message);
        }
    }
}
