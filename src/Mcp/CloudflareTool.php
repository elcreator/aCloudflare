<?php

namespace Elcreator\aCloudflare\Mcp;

use Elcreator\aCloudflare\Manager\ActionException;
use Elcreator\aCloudflare\Manager\Actions;
use EvolutionCMS\eMCP\Contracts\RequiresPermission;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * An eMCP tool over {@see Operations}. eMCP runs the call as the token owner's manager session,
 * so the permission checks in `Manager\Actions` see that manager. A refusal becomes a
 * validation error, the form the protocol layer shows the agent. {@see permission()} lets eMCP
 * hide the tool from managers who could not use it.
 */
abstract class CloudflareTool extends Tool implements RequiresPermission
{
    /** One permission, or a list where any one is enough. */
    protected const PERMISSION = Actions::VIEW;

    public static function permission(): string|array
    {
        return static::PERMISSION;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     * @throws ActionException
     */
    abstract protected function run(array $args): array;

    public function handle(Request $request): ResponseFactory
    {
        try {
            return Response::structured($this->run($request->all()));
        } catch (ActionException $e) {
            throw ValidationException::withMessages(Operations::explain($e));
        }
    }
}
