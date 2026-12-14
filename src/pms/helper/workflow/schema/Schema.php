<?php

namespace pms\helper\workflow\schema;

use InvalidArgumentException;

/**
 * 节点输入、输出的结构声明：字段名 => 类型声明，字段名后加 ? 为可选。
 * 运行时数据每个顶层字段为 {type, value}。
 */
final class Schema
{
    /** @param array<string, array{type: Type, required: bool}> $fields */
    private function __construct(private readonly array $fields)
    {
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
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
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
