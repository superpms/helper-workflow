<?php

namespace pms\helper\workflow\validator;

use InvalidArgumentException;
use pms\helper\fetch\EnvelopeTemplate;
use pms\helper\fetch\ParamRules;
use pms\helper\workflow\expression\Reference;

/**
 * 节点内引用的声明范围：input、output 取节点字段规则，runtime 取工作流运行上下文声明。
 * 检查引用路径是否已声明，以及模板占位符的位置要求。
 */
final class HookScope
{
    private readonly ParamRules $roots;

    public function __construct(
        public readonly string $type,
        public readonly ParamRules $input,
        public readonly ParamRules $output,
        ?ParamRules $runtime,
    ) {
        $roots = [
            'input' => ['required' => true, 'type' => 'package', 'package' => $input->toArray()],
            'output' => ['required' => true, 'type' => 'package', 'package' => $output->toArray()],
        ];
        if ($runtime !== null) {
            $roots['runtime'] = ['required' => true, 'type' => 'package', 'package' => $runtime->toArray()];
        }
        $this->roots = ParamRules::fromArray($roots);
    }

    /**
     * 检查一个引用。
     *
     * @param string|null $position 模板占位符的位置，见 EnvelopeTemplate::POSITION_*；表达式、映射中为 null
     * @param bool $standalone 单节点校验，不检查运行上下文声明
     * @throws InvalidArgumentException
     */
    public function check(Reference $reference, ?string $position, string $label, bool $standalone): void
    {
        $root = $reference->root;
        if (in_array($root, ['input', 'output', 'runtime'], true)) {
            if ($root === 'runtime' && $standalone) {
                return;
            }
            $segments = [$root, ...$reference->segments];
            if ($position === null) {
                $this->roots->locate($segments, $label);
                return;
            }
            EnvelopeTemplate::checkReference($this->roots, ['ref' => implode('.', $segments), 'segments' => $segments, 'position' => $position], $label);
            return;
        }
        if ($position === null) {
            return;
        }
        if ($position === EnvelopeTemplate::POSITION_URL && $root !== 'caller') {
            throw new InvalidArgumentException("{$label} 位于 url 路径段，只能引用 caller 与已声明的必填标量字段");
        }
        if (in_array($root, ['workflow', 'approvers'], true) && $position !== EnvelopeTemplate::POSITION_JSON) {
            throw new InvalidArgumentException("{$label} 不是标量，只能用于 JSON 请求体");
        }
    }
}
