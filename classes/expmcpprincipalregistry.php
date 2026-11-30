<?php
/**
 * A tool registry that shows each caller only the tools its principal may use.
 *
 * It wraps the registry the server registers its tools in. A tool outside the
 * caller's set is not listed and cannot be called: the lookup fails with the
 * SDK's own "tool not found" exception, so the answer is the one for a name
 * that was never registered and does not reveal that the tool exists.
 *
 * The decision is made per call, not per session: $allows reads the current
 * principal at that moment. Everything that is not about tools passes through
 * unchanged.
 *
 * @copyright Copyright CJW Network - Coolscreen.de, JAC Systeme GmbH, Webmanufaktur and Exponential Foundation. All rights reserved.
 * @license GNU General Public License v2.0 (or any later version)
 * @package expmcp
 */

use Mcp\Server\Capability\Registry\PromptReference;
use Mcp\Server\Capability\Registry\ResourceReference;
use Mcp\Server\Capability\Registry\ResourceTemplateReference;
use Mcp\Server\Capability\Registry\ToolReference;
use Mcp\Server\Capability\RegistryInterface;
use Mcp\Server\Exception\InvalidCursorException;
use Mcp\Server\Exception\ToolNotFoundException;
use Mcp\Schema\Page;
use Mcp\Schema\Prompt;
use Mcp\Schema\ResourceDefinition;
use Mcp\Schema\ResourceTemplate;
use Mcp\Schema\Tool;

class expMcpPrincipalRegistry implements RegistryInterface
{
    /** @var RegistryInterface */
    private $inner;

    /** @var array<string, true> */
    private $writeTools;

    /** @var callable */
    private $allows;

    /** @var callable|null */
    private $onHiddenWrite;

    /**
     * @param RegistryInterface $inner           the registry the tools are registered in
     * @param string[]          $writeToolNames  names of the tools that write
     * @param callable          $allows          fn(string $name, bool $isWrite): bool, reads the current principal
     * @param callable|null     $onHiddenWrite   fn(string $name): void, told when a hidden write tool is called
     */
    public function __construct(RegistryInterface $inner, array $writeToolNames, callable $allows, ?callable $onHiddenWrite = null)
    {
        $this->onHiddenWrite = $onHiddenWrite;
        $this->inner      = $inner;
        $this->writeTools = array_fill_keys($writeToolNames, true);
        $this->allows     = $allows;
    }

    private function permitted(string $name): bool
    {
        return ($this->allows)($name, isset($this->writeTools[$name])) === true;
    }

    public function hasTool(string $name): bool
    {
        // Registered first: only names the registry holds are ever asked.
        return $this->inner->hasTool($name) && $this->permitted($name);
    }

    public function getTool(string $name): ToolReference
    {
        $reference = $this->inner->getTool($name);
        if (!$this->permitted($name)) {
            // Only getTool() is a call; hasTool() and listing are not reported.
            if ($this->onHiddenWrite !== null && isset($this->writeTools[$name])) {
                ($this->onHiddenWrite)($name);
            }
            throw new ToolNotFoundException($name);
        }

        return $reference;
    }

    public function hasTools(): bool
    {
        return $this->visible() !== [];
    }

    /**
     * Filters before paging, with the cursor of the SDK registry: the base64
     * of the offset of the next page within the list the caller sees.
     */
    public function getTools(?int $limit = null, ?string $cursor = null): Page
    {
        $tools = $this->visible();
        if ($limit === null) {
            return new Page($tools, null);
        }

        $offset = 0;
        if ($cursor !== null) {
            $decoded = base64_decode($cursor, true);
            if ($decoded === false || !is_numeric($decoded)) {
                throw new InvalidCursorException($cursor);
            }
            $offset = (int)$decoded;
            if ($offset < 0 || $offset > count($tools)) {
                throw new InvalidCursorException($cursor);
            }
        }

        $next = $offset + $limit;

        return new Page(
            array_values(array_slice($tools, $offset, $limit)),
            $next < count($tools) ? base64_encode((string)$next) : null
        );
    }

    /** @return array<string, Tool> name => tool, only the permitted ones */
    private function visible(): array
    {
        $tools = array();
        foreach ($this->inner->getTools()->references as $name => $tool) {
            if ($this->permitted((string)$name)) {
                $tools[$name] = $tool;
            }
        }

        return $tools;
    }

    public function registerTool(Tool $tool, callable|array|string $handler): ToolReference
    {
        return $this->inner->registerTool($tool, $handler);
    }

    public function registerResource(ResourceDefinition $resource, callable|array|string $handler): ResourceReference
    {
        return $this->inner->registerResource($resource, $handler);
    }

    public function registerResourceTemplate(ResourceTemplate $template, callable|array|string $handler, array $completionProviders = array()): ResourceTemplateReference
    {
        return $this->inner->registerResourceTemplate($template, $handler, $completionProviders);
    }

    public function registerPrompt(Prompt $prompt, callable|array|string $handler, array $completionProviders = array()): PromptReference
    {
        return $this->inner->registerPrompt($prompt, $handler, $completionProviders);
    }

    public function unregisterTool(string $name): void
    {
        $this->inner->unregisterTool($name);
    }

    public function unregisterResource(string $uri): void
    {
        $this->inner->unregisterResource($uri);
    }

    public function unregisterResourceTemplate(string $uriTemplate): void
    {
        $this->inner->unregisterResourceTemplate($uriTemplate);
    }

    public function unregisterPrompt(string $name): void
    {
        $this->inner->unregisterPrompt($name);
    }

    /** List changes are announced only if the wrapped registry delivers them. */
    public function publishesListChanges(): bool
    {
        return $this->inner->publishesListChanges();
    }

    public function hasResource(string $uri): bool
    {
        return $this->inner->hasResource($uri);
    }

    public function hasResourceTemplate(string $uriTemplate): bool
    {
        return $this->inner->hasResourceTemplate($uriTemplate);
    }

    public function hasPrompt(string $name): bool
    {
        return $this->inner->hasPrompt($name);
    }

    public function hasResources(): bool
    {
        return $this->inner->hasResources();
    }

    public function getResources(?int $limit = null, ?string $cursor = null): Page
    {
        return $this->inner->getResources($limit, $cursor);
    }

    public function getResource(string $uri, bool $includeTemplates = true): ResourceReference|ResourceTemplateReference
    {
        return $this->inner->getResource($uri, $includeTemplates);
    }

    public function hasResourceTemplates(): bool
    {
        return $this->inner->hasResourceTemplates();
    }

    public function getResourceTemplates(?int $limit = null, ?string $cursor = null): Page
    {
        return $this->inner->getResourceTemplates($limit, $cursor);
    }

    public function getResourceTemplate(string $uriTemplate): ResourceTemplateReference
    {
        return $this->inner->getResourceTemplate($uriTemplate);
    }

    public function hasPrompts(): bool
    {
        return $this->inner->hasPrompts();
    }

    public function getPrompts(?int $limit = null, ?string $cursor = null): Page
    {
        return $this->inner->getPrompts($limit, $cursor);
    }

    public function getPrompt(string $name): PromptReference
    {
        return $this->inner->getPrompt($name);
    }
}
