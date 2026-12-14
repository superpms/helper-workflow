<?php

namespace pms\helper\workflow\expression;

use InvalidArgumentException;

/**
 * 引用路径：$<节点uuid>.a.b、input.a.b、output.a.b、response.a.b、props.a、runtime.a.b、caller。
 * $uuid、input、output、runtime 的首段为字段名，取值时进入该字段的 value。
 */
final class Reference
{
    public const ROOTS = ['input', 'output', 'response', 'props', 'runtime', 'caller'];

    /** 首段为带类型字段的根 */
    private const TYPED = ['input', 'output', 'runtime', 'node'];

    /**
     * @param string $root input、output、response、props、runtime、caller、node
     * @param string|null $node root 为 node 时的节点 uuid
     * @param list<string> $segments 路径段
     */
    private function __construct(
        public readonly string $root,
        public readonly ?string $node,
        public readonly array $segments,
    ) {
    }

    /** 解析引用路径，格式错误时抛出异常。 */
    public static function parse(string $reference): self
    {
        if (str_starts_with($reference, '$')) {
            $parts = explode('.', substr($reference, 1));
            $node = array_shift($parts);
            if ($node === '' || $parts === []) {
                throw new InvalidArgumentException("引用 {$reference} 须为 \$节点uuid.字段");
            }
            return self::build('node', $node, $parts, $reference);
        }
        $parts = explode('.', $reference);
        $root = array_shift($parts);
        if (!in_array($root, self::ROOTS, true)) {
            throw new InvalidArgumentException("引用 {$reference} 的根须为 \$节点uuid、" . implode('、', self::ROOTS));
        }
        if ($root === 'caller' && $parts !== []) {
            throw new InvalidArgumentException("引用 {$reference}：caller 没有下级路径");
        }
        if (in_array($root, self::TYPED, true) && $parts === []) {
            throw new InvalidArgumentException("引用 {$reference} 须指明字段");
        }
        return self::build($root, null, $parts, $reference);
    }

    /** 首段字段名，typed 根使用。 */
    public function field(): ?string
    {
        return $this->segments[0] ?? null;
    }

    /**
     * 在数据范围内取值，路径不存在时返回 null。
     *
     * @param array $scope 键为 input、output、response、props、runtime、caller，以及 nodes（节点 uuid => 输出）
     * @return mixed
     */
    public function resolve(array $scope): mixed
    {
        $current = $this->root === 'node' ? ($scope['nodes'][$this->node] ?? null) : ($scope[$this->root] ?? null);
        foreach ($this->segments as $index => $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return null;
            }
            $current = $current[$segment];
            if ($index === 0 && in_array($this->root, self::TYPED, true)) {
                $current = $current['value'] ?? null;
            }
        }
        return $current;
    }

    /**
     * 按点路径写入，后写覆盖、修改先写的值。
     *
     * @param array $target 写入目标
     * @param list<string> $segments 路径段
     * @param mixed $value 写入值
     */
    public static function write(array &$target, array $segments, mixed $value): void
    {
        $current = &$target;
        foreach ($segments as $segment) {
            if (!is_array($current)) {
                $current = [];
            }
            $current = &$current[$segment];
        }
        $current = $value;
    }

    private static function build(string $root, ?string $node, array $parts, string $reference): self
    {
        foreach ($parts as $part) {
            if ($part === '') {
                throw new InvalidArgumentException("引用 {$reference} 含空路径段");
            }
        }
        return new self($root, $node, $parts);
    }
}
