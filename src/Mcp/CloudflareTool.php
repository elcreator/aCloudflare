<?php

namespace Elcreator\aCloudflare\Mcp;

use Elcreator\aCloudflare\Manager\ActionException;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * An eMCP tool over {@see Operations}. eMCP runs the call as the token owner's manager session,
 * so the permission checks in `Manager\Actions` see that manager. A refusal becomes a
 * validation error, the form the protocol layer shows the agent.
 */
abstract class CloudflareTool extends Tool
{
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
