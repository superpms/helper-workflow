<?php

declare(strict_types=1);

namespace pms\helper\workflow\builder;

use InvalidArgumentException;
use pms\helper\fetch\ParamRules;
use pms\helper\workflow\validator\WorkflowValidator;

/** 节点类以字段规则声明输入、输出，每个实例持有独立的 UUID。连接由 WorkflowBuilder 管理。 */
abstract class NodeBuilder
{
    public const NAME = '';
    protected string $type = 'action';
    protected array $input = [];
    protected array $output = [];
    protected array $props = [];
    protected array $hooks = [];

    public readonly string $uuid;
    public readonly ParamRules $inputRules;
    public readonly ParamRules $outputRules;

    /** 实例化时编译字段规则，生成本次节点标识。 */
    public function __construct()
    {
        if (trim(static::NAME) === '') {
            throw new InvalidArgumentException(static::class . ' 须声明节点 NAME');
        }
        $this->uuid = self::newUuid();
        $this->inputRules = ParamRules::fromArray($this->input, 'input');
        $this->outputRules = ParamRules::fromArray($this->output, 'output');
    }

    /** 业务节点与接线节点共用 UUID v4。 */
    final public static function newUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /** 生成网关节点声明，连接只保存在工作流内。 */
    final public function build(): array
    {
        $node = [
            'uuid' => $this->uuid,
            'name' => static::NAME,
            'type' => $this->type,
            'input' => $this->inputRules->toArray(),
            'output' => $this->outputRules->toArray(),
        ];
        if (isset(WorkflowValidator::BRANCHES[$this->type])) {
            $node['branches'] = array_fill_keys(WorkflowValidator::BRANCHES[$this->type], []);
        } else {
            $node['next'] = [];
        }
        if ($this->props !== []) {
            $node['props'] = $this->props;
        }
        if ($this->hooks !== []) {
            $node['hooks'] = $this->hooks;
        }
        $errors = WorkflowValidator::validateNode($node);
        if ($errors !== []) {
            throw new InvalidArgumentException("节点 {$this->uuid} {$errors[0]['path']} {$errors[0]['message']}");
        }
        return $node;
    }
}
