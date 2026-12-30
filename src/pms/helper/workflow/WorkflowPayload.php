<?php

declare(strict_types=1);

namespace pms\helper\workflow;

use pms\helper\fetch\JsonValue;
use stdClass;

/** 工作流声明沿用关联数组。信封的业务值保留原 JSON 形态。 */
final class WorkflowPayload
{
    public static function preserveFixed(array $workflow, mixed $wire): array
    {
        $wireNodes = $wire->nodes ?? null;
        if (!is_array($wireNodes) || !is_array($workflow['nodes'] ?? null)) {
            return $workflow;
        }
        foreach ($workflow['nodes'] as $index => &$node) {
            if (is_array($node)) {
                $node = self::node($node, $wireNodes[$index] ?? null);
            }
        }
        unset($node);
        return $workflow;
    }

    private static function node(array $node, mixed $wire): array
    {
        foreach (['judge', 'approvers'] as $name) {
            if (isset($node[$name])) {
                $node[$name] = self::hook($node[$name], $wire->{$name} ?? null);
            }
        }
        if (is_array($node['hooks'] ?? null)) {
            foreach ($node['hooks'] as $event => $hook) {
                $node['hooks'][$event] = self::hook($hook, $wire->hooks->{$event} ?? null);
            }
        }
        return $node;
    }

    private static function hook(mixed $hook, mixed $wire): mixed
    {
        $fixed = $wire->payload->fixed ?? null;
        if ($fixed instanceof stdClass && is_array($hook['payload'] ?? null)) {
            $hook['payload']['fixed'] = (array)JsonValue::forPhp($fixed);
        }
        return $hook;
    }
}
