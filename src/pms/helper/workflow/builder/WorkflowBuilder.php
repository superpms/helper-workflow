<?php

declare(strict_types=1);

namespace pms\helper\workflow\builder;

use InvalidArgumentException;
use pms\helper\fetch\ParamRules;
use pms\helper\workflow\validator\WorkflowValidator;

/** 组合节点实例、起点与连接，输出可交给调度网关的工作流。 */
final class WorkflowBuilder
{
    private array $nodes = [];
    private array $starts = [];
    private array $runtime = [];

    /** 指定本次工作流的标识。 */
    public function __construct(private readonly string $uuid)
    {
    }

    /** 以节点实例的 UUID 注册，允许同一节点类的多个实例。 */
    public function add(NodeBuilder $node): self
    {
        if (isset($this->nodes[$node->uuid])) {
            throw new InvalidArgumentException("节点 {$node->uuid} 重复");
        }
        $this->nodes[$node->uuid] = $node->build();
        return $this;
    }

    /** 声明运行上下文的字段规则，调用方每次运行按此提交 runtime。 */
    public function runtime(array $rules): self
    {
        $this->runtime = ParamRules::fromArray($rules, 'runtime')->toArray();
        return $this;
    }

    /** 设置工作流的起始节点。 */
    public function starts(NodeBuilder ...$nodes): self
    {
        $this->starts = array_column($nodes, 'uuid');
        return $this;
    }

    /** 连接已添加的节点。条件与审批节点须指定分支。 */
    public function connect(NodeBuilder $from, NodeBuilder $to, ?string $branch = null): self
    {
        if (!isset($this->nodes[$to->uuid])) {
            throw new InvalidArgumentException("下游节点 {$to->uuid} 未添加");
        }
        $this->link($from->uuid, $to->uuid, $branch);
        return $this;
    }

    /** 从上游节点的指定分支添加接线，按 maps 映射到各下游输入。 */
    public function wire(NodeBuilder $from, array $maps, ?string $branch = null): self
    {
        $uuid = NodeBuilder::newUuid();
        $this->link($from->uuid, $uuid, $branch);
        $this->nodes[$uuid] = ['uuid' => $uuid, 'name' => 'wire', 'type' => 'wire', 'from' => $from->uuid, 'maps' => $maps];
        return $this;
    }

    /** 更新本工作流保存的后继，保持节点实例独立。 */
    private function link(string $from, string $to, ?string $branch): void
    {
        if (!isset($this->nodes[$from])) {
            throw new InvalidArgumentException("上游节点 {$from} 未添加");
        }
        $source = &$this->nodes[$from];
        if ($branch === null && isset($source['next'])) {
            $source['next'][] = $to;
        } elseif ($branch !== null && isset($source['branches'][$branch])) {
            $source['branches'][$branch][] = $to;
        } else {
            throw new InvalidArgumentException("节点 {$from} 的分支无效");
        }
    }

    /** 校验全图及直接连接的同名字段类型。必填字段可以在停留后补交。 */
    public function build(array $namedNodes = []): array
    {
        $workflow = [
            'version' => WorkflowValidator::VERSION,
            'uuid' => $this->uuid,
            'runtime' => (object)$this->runtime,
            'starts' => $this->starts,
            'nodes' => array_values($this->nodes),
        ];
        $errors = WorkflowValidator::validate($workflow, $namedNodes);
        if ($errors !== []) {
            $error = $errors[0];
            throw new InvalidArgumentException(trim("{$error['node']} {$error['path']} {$error['message']}"));
        }
        foreach ($this->nodes as $node) {
            if ($node['type'] === 'wire') {
                continue;
            }
            $output = ParamRules::fromArray($node['output'], 'output');
            foreach (WorkflowValidator::successors($node) as $target) {
                if ($this->nodes[$target]['type'] === 'wire') {
                    continue;
                }
                $input = ParamRules::fromArray($this->nodes[$target]['input'], 'input');
                foreach (array_intersect($output->names(), $input->names()) as $name) {
                    if (!ParamRules::sameType($output, $name, $input, $name)) {
                        throw new InvalidArgumentException("节点 {$node['uuid']} → {$target} 的字段 {$name} 类型不一致");
                    }
                }
            }
        }
        return $workflow;
    }
}
