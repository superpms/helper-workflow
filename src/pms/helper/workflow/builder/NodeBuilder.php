<?php

declare(strict_types=1);

namespace pms\helper\workflow\builder;

use InvalidArgumentException;
use pms\helper\workflow\validator\WorkflowValidator;

/** 可复用的节点定义。节点实例标识与后继由编排方确定。 */
final class NodeBuilder
{
    private array $definition;

    /** 定义动作、条件、审批节点的名称与类型。 */
    public function __construct(string $name, string $type = 'action')
    {
        $this->definition = ['name' => $name, 'type' => $type, 'input' => [], 'output' => []];
        if (isset(WorkflowValidator::BRANCHES[$type])) {
            $this->definition['branches'] = array_fill_keys(WorkflowValidator::BRANCHES[$type], []);
        } else {
            $this->definition['next'] = [];
        }
    }

    /** 声明输入字段，字段名后加 ? 表示可选。 */
    public function input(array $fields): self
    {
        $node = clone $this;
        $node->definition['input'] = $fields;
        return $node;
    }

    /** 声明输出字段及其类型。 */
    public function output(array $fields): self
    {
        $node = clone $this;
        $node->definition['output'] = $fields;
        return $node;
    }

    /** 设置动作属性、条件判定及审批配置。 */
    public function props(array $props): self
    {
        $node = clone $this;
        $node->definition['props'] = $props;
        return $node;
    }

    /** 定义指定阶段的执行方式、请求与映射。 */
    public function hook(string $event, array $hook): self
    {
        $node = clone $this;
        $node->definition['hooks'][$event] = $hook;
        return $node;
    }

    /** 生成独立节点并执行标准单节点校验。 */
    public function build(string $uuid): array
    {
        $node = ['uuid' => $uuid, ...$this->definition];
        $errors = WorkflowValidator::validateNode($node);
        if ($errors !== []) {
            throw new InvalidArgumentException("节点 {$uuid} {$errors[0]['path']} {$errors[0]['message']}");
        }
        return $node;
    }
}
