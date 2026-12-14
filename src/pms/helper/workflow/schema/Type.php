<?php

namespace pms\helper\workflow\schema;

use InvalidArgumentException;

/**
 * 工作流数据类型声明：解析类型字符串并按类型检查值。
 *
 * 语法：int、float、double、string、boolean、data_url、http_url；字面量 0、-1、'a'；
 * 联合 A|B；对象 object<{k:T,k2?:T}>，可简写为 {k:T}；数组 array<T>。
 */
final class Type
{
    public const BASIC = ['int', 'float', 'double', 'string', 'boolean', 'data_url', 'http_url'];

    /** @var array<string, self> 已解析类型，按原字符串缓存 */
    private static array $parsed = [];

    /**
     * @param string $kind basic、literal、union、object、array
     * @param mixed $value basic 为类型名，literal 为字面量，union 为成员列表，object 为字段表，array 为元素类型
     */
    private function __construct(private readonly string $kind, private readonly mixed $value)
    {
    }

    /** 解析类型声明，语法错误时抛出异常。 */
    public static function parse(string $declaration): self
    {
        if (isset(self::$parsed[$declaration])) {
            return self::$parsed[$declaration];
        }
        $position = 0;
        $type = self::union($declaration, $position);
        self::space($declaration, $position);
        if ($position !== strlen($declaration)) {
            throw new InvalidArgumentException("类型声明 {$declaration} 在第 {$position} 个字符处无法解析");
        }
        return self::$parsed[$declaration] = $type;
    }

    /** 规范写法，用于比较两份类型声明是否一致。 */
    public function canonical(): string
    {
        return match ($this->kind) {
            'basic' => $this->value,
            'literal' => is_int($this->value) ? (string)$this->value : "'{$this->value}'",
            'union' => implode('|', array_map(static fn(self $type) => $type->canonical(), $this->value)),
            'array' => 'array<' . $this->value->canonical() . '>',
            'object' => 'object<{' . implode(',', array_map(
                static fn(string $name, array $field) => $name . ($field['required'] ? '' : '?') . ':' . $field['type']->canonical(),
                array_keys($this->value),
                $this->value,
            )) . '}>',
        };
    }

    /**
     * 按类型检查值。
     *
     * @param mixed $value 待检查的值
     * @param string $path 出错时报告的位置
     * @return string|null 不符合时返回原因
     */
    public function check(mixed $value, string $path = 'value'): ?string
    {
        switch ($this->kind) {
            case 'basic':
                return self::basic($this->value, $value) ? null : "{$path} 须为 {$this->value}";
            case 'literal':
                return $value === $this->value ? null : "{$path} 须为 " . $this->canonical();
            case 'union':
                foreach ($this->value as $type) {
                    if ($type->check($value, $path) === null) {
                        return null;
                    }
                }
                return "{$path} 须为 " . $this->canonical();
            case 'array':
                if (!is_array($value) || !array_is_list($value)) {
                    return "{$path} 须为数组";
                }
                foreach ($value as $index => $item) {
                    $error = $this->value->check($item, "{$path}[{$index}]");
                    if ($error !== null) {
                        return $error;
                    }
                }
                return null;
            case 'object':
                if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                    return "{$path} 须为对象";
                }
                foreach ($this->value as $name => $field) {
                    if (!array_key_exists($name, $value)) {
                        if ($field['required']) {
                            return "{$path}.{$name} 缺失";
                        }
                        continue;
                    }
                    $error = $field['type']->check($value[$name], "{$path}.{$name}");
                    if ($error !== null) {
                        return $error;
                    }
                }
                return null;
        }
        throw new InvalidArgumentException("未知的类型种类：{$this->kind}");
    }

    private static function basic(string $name, mixed $value): bool
    {
        return match ($name) {
            'int' => is_int($value),
            'float', 'double' => is_int($value) || is_float($value),
            'string' => is_string($value),
            'boolean' => is_bool($value),
            'data_url' => is_string($value)
                && preg_match('#^data:[^,;]*(;[^,;=]+=[^,;]*)*;base64,(.*)$#s', $value, $matches) === 1
                && base64_decode($matches[2], true) !== false,
            'http_url' => is_string($value)
                && preg_match('~^https?://[^/\s?#]+~i', $value) === 1
                && filter_var($value, FILTER_VALIDATE_URL) !== false,
        };
    }

    private static function union(string $source, int &$position): self
    {
        $members = [self::atom($source, $position)];
        while (self::accept($source, $position, '|')) {
            $members[] = self::atom($source, $position);
        }
        return count($members) === 1 ? $members[0] : new self('union', $members);
    }

    private static function atom(string $source, int &$position): self
    {
        self::space($source, $position);
        $rest = substr($source, $position);
        if (str_starts_with($rest, '{')) {
            return self::object($source, $position);
        }
        if (preg_match("/^'([^']*)'/", $rest, $matches) === 1) {
            $position += strlen($matches[0]);
            return new self('literal', $matches[1]);
        }
        if (preg_match('/^-?\d+/', $rest, $matches) === 1) {
            $position += strlen($matches[0]);
            return new self('literal', (int)$matches[0]);
        }
        if (preg_match('/^[a-z_]+/', $rest, $matches) !== 1) {
            throw new InvalidArgumentException("类型声明 {$source} 在第 {$position} 个字符处缺少类型");
        }
        $name = $matches[0];
        $position += strlen($name);
        if ($name === 'object') {
            self::expect($source, $position, '<');
            $type = self::object($source, $position);
            self::expect($source, $position, '>');
            return $type;
        }
        if ($name === 'array') {
            self::expect($source, $position, '<');
            $item = self::union($source, $position);
            self::expect($source, $position, '>');
            return new self('array', $item);
        }
        if (!in_array($name, self::BASIC, true)) {
            throw new InvalidArgumentException("类型声明 {$source} 含未知类型 {$name}");
        }
        return new self('basic', $name);
    }

    private static function object(string $source, int &$position): self
    {
        self::expect($source, $position, '{');
        $fields = [];
        if (!self::accept($source, $position, '}')) {
            do {
                self::space($source, $position);
                if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*/', substr($source, $position), $matches) !== 1) {
                    throw new InvalidArgumentException("类型声明 {$source} 在第 {$position} 个字符处缺少字段名");
                }
                $name = $matches[0];
                $position += strlen($name);
                if (isset($fields[$name])) {
                    throw new InvalidArgumentException("类型声明 {$source} 的字段 {$name} 重复");
                }
                $required = !self::accept($source, $position, '?');
                self::expect($source, $position, ':');
                $fields[$name] = ['type' => self::union($source, $position), 'required' => $required];
            } while (self::accept($source, $position, ','));
            self::expect($source, $position, '}');
        }
        return new self('object', $fields);
    }

    private static function space(string $source, int &$position): void
    {
        $position += strspn($source, " \t\r\n", $position);
    }

    private static function accept(string $source, int &$position, string $char): bool
    {
        self::space($source, $position);
        if (($source[$position] ?? null) === $char) {
            $position++;
            return true;
        }
        return false;
    }

    private static function expect(string $source, int &$position, string $char): void
    {
        if (!self::accept($source, $position, $char)) {
            throw new InvalidArgumentException("类型声明 {$source} 在第 {$position} 个字符处缺少 {$char}");
        }
    }
}
