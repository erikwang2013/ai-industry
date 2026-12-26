<?php

namespace App\Domain\Agent;

use App\Domain\Audit\OperationLogger;
use App\Domain\Auth\Rbac\RbacAccessDeniedException;
use App\Domain\Config\DictionaryException;
use App\Domain\Feature\FeatureFlagService;
use App\Domain\Query\QueryException;
use App\Domain\Record\RecordException;
use InvalidArgumentException;
use Throwable;

/**
 * Unified agent tool entry point (P3-BE-23).
 *
 * ToolGateway::invoke() never throws to the caller (LLM/AgentRunner): every
 * failure returns a structured safe error ['ok' => false, 'tool', 'error' =>
 * ['code', 'message', 'errors']] and is written to B12 audit with safe
 * metadata only (no argument values, secrets or sensitive field values).
 */
class ToolGateway
{
    public function __construct(
        private readonly ToolRegistry $registry,
        private readonly ToolReadHandler $reads,
        private readonly ToolWriteHandler $writes,
        private readonly OperationLogger $logger,
    ) {}

    /**
     * @param  array<mixed>  $arguments
     * @return array{ok: true, tool: string, data: array<string, mixed>}|array{ok: false, tool: string, error: array{code: string, message: string, errors: array<string, mixed>}}
     */
    public function invoke(string $tool, array $arguments, ToolContext $context): array
    {
        if ($context->tenantId <= 0) {
            return $this->error($tool, 'INVALID_CONTEXT', 'Tool context tenant is invalid.');
        }

        if (! app(FeatureFlagService::class)->enabled('tools', $context->tenantId)) {
            return $this->error($tool, 'FEATURE_DISABLED', 'Feature [tools] is disabled.');
        }

        $user = $context->user;
        if ($user !== null && (int) $user->tenant_id !== $context->tenantId) {
            $this->deny($tool, $arguments, $context, 'cross_tenant', 'CROSS_TENANT');

            return $this->error($tool, 'CROSS_TENANT', 'Tenant access denied.');
        }

        $safeTool = $this->safeLabel($tool);
        if (! $this->registry->isKnown($tool)) {
            $this->deny($tool, $arguments, $context, 'unknown_tool', 'unknown_tool');

            return $this->error($safeTool, 'TOOL_NOT_FOUND', "Tool [{$safeTool}] is not available.");
        }

        try {
            $data = $this->registry->isReadTool($tool)
                ? $this->reads->execute($tool, $arguments, $context)
                : $this->writes->execute($tool, $arguments, $context);

            return ['ok' => true, 'tool' => $tool, 'data' => $data];
        } catch (ToolException $exception) {
            $this->deny($tool, $arguments, $context, $exception->reason ?? $exception->errorCode, $exception->errorCode);

            return $this->error($tool, $exception->errorCode, $exception->getMessage(), $exception->errors);
        } catch (QueryException $exception) {
            $code = $exception->errorCode === 'VALIDATION_FAILED' ? 'INVALID_ARGUMENTS' : $exception->errorCode;
            $this->deny($tool, $arguments, $context, $code, $code);

            return $this->error($tool, $code, $exception->getMessage(), $exception->errors);
        } catch (RecordException $exception) {
            $code = $exception->errorCode === 'VALIDATION_FAILED' ? 'INVALID_ARGUMENTS' : $exception->errorCode;
            $this->deny($tool, $arguments, $context, $code, $code);

            return $this->error($tool, $code, $exception->getMessage(), $exception->errors);
        } catch (DictionaryException $exception) {
            $this->deny($tool, $arguments, $context, $exception->errorCode, $exception->errorCode);

            return $this->error($tool, $exception->errorCode, $exception->getMessage());
        } catch (RbacAccessDeniedException $exception) {
            $this->deny($tool, $arguments, $context, $exception->reason, 'FORBIDDEN');

            return $this->error($tool, 'FORBIDDEN', $exception->getMessage());
        } catch (InvalidArgumentException) {
            $this->deny($tool, $arguments, $context, 'invalid_arguments', 'INVALID_ARGUMENTS');

            return $this->error($tool, 'INVALID_ARGUMENTS', 'Invalid tool arguments.');
        } catch (Throwable) {
            $this->logFailure($tool, $arguments, $context, 'error', 'TOOL_INTERNAL_ERROR');

            return $this->error($tool, 'TOOL_INTERNAL_ERROR', 'Tool execution failed.');
        }
    }

    /**
     * @param  array<string, list<string>>  $errors
     * @return array{ok: false, tool: string, error: array{code: string, message: string, errors: array<string, list<string>>}}
     */
    private function error(string $tool, string $code, string $message, array $errors = []): array
    {
        return [
            'ok' => false,
            'tool' => $tool,
            'error' => [
                'code' => $code,
                'message' => $message,
                'errors' => $errors,
            ],
        ];
    }

    /**
     * @param  array<mixed>  $arguments
     */
    private function deny(string $tool, array $arguments, ToolContext $context, string $reason, string $errorCode): void
    {
        $this->logFailure($tool, $arguments, $context, 'denied', mb_substr($reason, 0, 255));
    }

    /**
     * @param  array<mixed>  $arguments
     */
    private function logFailure(string $tool, array $arguments, ToolContext $context, string $result, string $reason): void
    {
        $overrides = [
            'tenant_id' => $context->tenantId,
            'actor_type' => 'ai_agent',
            'actor_id' => null,
        ];
        if ($context->requestId !== null && $context->requestId !== '') {
            $overrides['request_id'] = $context->requestId;
        }

        $after = $this->auditMeta($tool, $arguments, $context);

        if ($result === 'error') {
            $this->logger->error(
                action: 'tool.invoke',
                objectType: 'agent_tool',
                objectId: $this->safeLabel($tool),
                reason: mb_substr($reason, 0, 255),
                after: $after,
                overrides: $overrides,
            );

            return;
        }

        $this->logger->denied(
            action: 'tool.invoke',
            objectType: 'agent_tool',
            reason: mb_substr($reason, 0, 255),
            objectId: $this->safeLabel($tool),
            after: $after,
            overrides: $overrides,
        );
    }

    /**
     * @param  array<mixed>  $arguments
     * @return array<string, mixed>
     */
    private function auditMeta(string $tool, array $arguments, ToolContext $context): array
    {
        $meta = [
            'tool' => $this->safeLabel($tool),
            'agent_code' => $this->safeLabel($context->agentCode),
        ];
        if ($context->agentRunId !== null) {
            $meta['agent_run_id'] = $context->agentRunId;
        }
        $sourceRef = $context->effectiveSourceRef();
        if ($sourceRef !== null) {
            $meta['source_ref'] = mb_substr($sourceRef, 0, 64);
        }
        if ($context->user !== null) {
            $meta['user_id'] = (int) $context->user->id;
        }

        $entity = $arguments['entity'] ?? null;
        if (is_string($entity) && preg_match(ToolArguments::IDENTIFIER_PATTERN, $entity) === 1) {
            $meta['entity'] = $entity;
        }
        $field = $arguments['field'] ?? null;
        if (is_string($field) && preg_match(ToolArguments::IDENTIFIER_PATTERN, $field) === 1) {
            $meta['field'] = $field;
        }
        $id = $arguments['id'] ?? null;
        if (is_int($id) && $id > 0) {
            $meta['id'] = $id;
        }
        $dictCode = $arguments['dict_code'] ?? null;
        if (is_string($dictCode) && preg_match('/^[A-Za-z][A-Za-z0-9_.-]{0,63}$/', $dictCode) === 1) {
            $meta['dict_code'] = $dictCode;
        }

        return $meta;
    }

    private function safeLabel(string $value, int $max = 64): string
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,'.($max - 1).'}$/', $value) !== 1) {
            return 'unknown';
        }

        return $value;
    }
}
