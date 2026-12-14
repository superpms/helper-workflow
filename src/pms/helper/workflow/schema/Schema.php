<?php

namespace pms\helper\workflow\schema;

use InvalidArgumentException;

/**
 * 节点输入、输出的结构声明：字段名 => 类型声明，字段名后加 ? 为可选。
 * 运行时数据每个顶层字段为 {type, value}。
 */
final class Schema
{
    private const FIELD_NAME = '/^[A-Za-z_][A-Za-z0-9_]*$/D';

    /** @param array<string, array{type: Type, required: bool, desc?: string}> $fields */
    private function __construct(private readonly array $fields)
    {
    }

    /** 按节点类的字段规则构建结构。未指定 required 的字段为可选。 */
    public static function fromRules(array $rules): self
    {
        $fields = [];
        foreach ($rules as $name => $rule) {
            if (!is_string($name) || !preg_match(self::FIELD_NAME, $name)) {
                throw new InvalidArgumentException("字段名 {$name} 无效，必填性由 required 声明");
            }
            if (!is_array($rule) || !is_string($rule['type'] ?? null)
                || array_diff_key($rule, ['type' => true, 'required' => true, 'desc' => true]) !== []
                || (array_key_exists('required', $rule) && !is_bool($rule['required']))
                || (array_key_exists('desc', $rule) && !is_string($rule['desc']))) {
                throw new InvalidArgumentException("字段 {$name} 须按 type、required、desc 声明");
            }
            $fields[$name] = [
                'type' => Type::parse($rule['type']),
                'required' => $rule['required'] ?? false,
                'desc' => $rule['desc'] ?? '',
            ];
        }
        return new self($fields);
    }

    /** 导出规范化字段信息，保留业务描述。 */
    public function rules(): array
    {
        return array_map(static fn(array $field) => [
            'type' => $field['type']->canonical(),
            'required' => $field['required'],
            'desc' => $field['desc'] ?? '',
        ], $this->fields);
    }

    /** 导出网关使用的字段名与类型声明。 */
    public function declaration(): array
    {
        $declaration = [];
        foreach ($this->fields as $name => $field) {
            $declaration[$name . ($field['required'] ? '' : '?')] = $field['type']->canonical();
        }
        return $declaration;
    }

    /** 将业务字段转换为带类型的工作流数据，按声明校验必填项和值。 */
    public function encode(array $values): array
    {
        $data = [];
        foreach ($this->pick($values) as $name => $value) {
            $data[$name] = $this->wrap($name, $value);
        }
        $this->check($data, '节点数据');
        return $data;
    }

    /** 从工作流数据读取经过校验的业务字段。 */
    public function decode(array $data): array
    {
        $this->check($data, '节点数据');
        return array_map(static fn(array $field) => $field['value'], $this->pick($data));
    }

    /** 解析结构声明，字段名、类型声明错误时抛出异常。 */
    public static function parse(array $declaration): self
    {
        if ($declaration !== [] && array_is_list($declaration)) {
            throw new InvalidArgumentException('结构声明须为「字段名 => 类型」对象');
        }
        $fields = [];
        foreach ($declaration as $key => $type) {
            $key = (string)$key;
            $required = !str_ends_with($key, '?');
            $name = $required ? $key : substr($key, 0, -1);
            if (!preg_match(self::FIELD_NAME, $name)) {
                throw new InvalidArgumentException("结构声明字段名 {$key} 无效");
            }
            if (isset($fields[$name])) {
                throw new InvalidArgumentException("结构声明字段 {$name} 重复");
            }
            if (!is_string($type)) {
                throw new InvalidArgumentException("结构声明字段 {$name} 的类型须为字符串");
            }
            $fields[$name] = ['type' => Type::parse($type), 'required' => $required];
        }
        return new self($fields);
    }

    /** 是否声明了字段。 */
    public function has(string $name): bool
    {
        return isset($this->fields[$name]);
    }

    /** 字段的类型。 */
    public function type(string $name): Type
    {
        return $this->fields[$name]['type'] ?? throw new InvalidArgumentException("结构未声明字段 {$name}");
    }

    /** @return list<string> 字段名 */
    public function names(): array
    {
        return array_keys($this->fields);
    }

    /** 只保留声明过的字段。 */
    public function pick(array $data): array
    {
        return array_intersect_key($data, $this->fields);
    }

    /** @return list<string> 数据中缺失的必填字段 */
    public function missing(array $data): array
    {
        $missing = [];
        foreach ($this->fields as $name => $field) {
            if ($field['required'] && !array_key_exists($name, $data)) {
                $missing[] = $name;
            }
        }
        return $missing;
    }

    /** 把值包装为声明类型的运行时字段。 */
    public function wrap(string $name, mixed $value): array
    {
        return ['type' => $this->type($name)->canonical(), 'value' => $value];
    }

    /**
     * 检查运行时数据：必填字段齐全，每个字段声明的 type 与结构一致，value 符合类型。
     *
     * @param array $data 运行时数据
     * @param string $label 出错时报告的数据名称
     * @throws InvalidArgumentException
     */
    public function check(array $data, string $label): void
    {
        $missing = $this->missing($data);
        if ($missing !== []) {
            throw new InvalidArgumentException("{$label} 缺少必填字段：" . implode('、', $missing));
        }
        foreach ($this->fields as $name => $field) {
            if (!array_key_exists($name, $data)) {
                continue;
            }
            $item = $data[$name];
            if (!is_array($item) || !is_string($item['type'] ?? null) || !array_key_exists('value', $item)) {
                throw new InvalidArgumentException("{$label}.{$name} 须为 {type, value}");
            }
            $declared = $field['type']->canonical();
            if (Type::parse($item['type'])->canonical() !== $declared) {
                throw new InvalidArgumentException("{$label}.{$name} 的 type 为 {$item['type']}，结构声明为 {$declared}");
            }
            $error = $field['type']->check($item['value'], "{$label}.{$name}");
            if ($error !== null) {
                throw new InvalidArgumentException($error);
            }
        }
    }
}
