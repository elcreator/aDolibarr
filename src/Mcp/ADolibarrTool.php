<?php

namespace Elcreator\aDolibarr\Mcp;

use Elcreator\aFina\Admin\Access;
use Elcreator\aFina\Mcp\AfinaTool;
use Elcreator\aFina\Mcp\CompatWriteGate;
use Elcreator\aFina\Security\Permissions;
use EvolutionCMS\eMCP\Contracts\HasDefinitionRevision;
use EvolutionCMS\eMCP\Contracts\RequiresPermission;
use Illuminate\Container\Container;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * An aDolibarr MCP tool: one method of {@see Operations} for the manager eMCP runs the call as,
 * gated by the aFina permissions like aFina's own tools. Write tools also implement WritesSite.
 * A refusal is aFina's ToolError result, with a code the agent can branch on.
 */
abstract class ADolibarrTool extends Tool implements RequiresPermission, HasDefinitionRevision
{
    protected const PERMISSION = Permissions::VIEW;

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    abstract protected function run(Operations $operations, array $args): array;

    public function handle(Request $request): Response|ResponseFactory
    {
        return AfinaTool::respond(fn () => $this->run(self::operations(), $request->all()));
    }

    /** The operations as the manager eMCP runs the call as, behind the eMCP write gate. */
    public static function operations(): Operations
    {
        return new Operations(Container::getInstance(), Access::current(Access::MCP), new CompatWriteGate());
    }

    public static function permission(): string|array
    {
        return static::PERMISSION;
    }

    public function definitionRevision(): string
    {
        return Operations::revision();
    }
}
