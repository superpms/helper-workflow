<?php

namespace pms\helper\workflow\validator;

use InvalidArgumentException;
use pms\helper\fetch\EnvelopeTemplate;
use pms\helper\fetch\ParamRules;
use pms\helper\workflow\expression\Formula;
use pms\helper\workflow\expression\Reference;
use pms\program\condition\ConditionExpression;

/**
 * 工作流 JSON 校验：结构、节点连接、字段规则、hook、请求信封模板、条件判定与审批配置。
 * server 设计时与调度网关运行时共用。
 */
final class WorkflowValidator
{
    public const VERSION = 1;
    public const TYPES = ['action', 'condition', 'approval', 'wire'];
    public const HOOKS = ['enter_check', 'enter_notify', 'advance', 'leave_check', 'leave_notify'];
    public const MODES = ['code', 'assert', 'envelope'];
    public const APPROVAL_MODES = ['sequence', 'counter-sign', 'or-sign', 'vote'];
    public const APPROVALS_FIELD = 'approvals';
    /** 审批节点 input.approvals 的字段规则 */
    public const APPROVALS_RULE = [
        'type' => 'packages',
        'desc' => '审批记录',
        'package' => [
            'uuid' => ['required' => true, 'type' => 'string', 'desc' => '审批者'],
            'approval' => ['required' => true, 'type' => 'enum', 'enum' => [0, 1], 'desc' => '0 拒绝，1 同意'],
        ],
    ];
    public const BRANCHES = ['condition' => ['matched', 'unmatched'], 'approval' => ['approved', 'rejected']];
    /** 条件节点判定在 hook 校验中使用的阶段名 */
    public const CONDITION_STAGE = 'condition';

    /** 不需要计算值的操作符 */
    private const VALUELESS = ['is-empty', 'is-not-empty', 'is-null', 'is-not-null'];

    /** @var list<array{node: string|null, path: string, message: string}> */
    private array $errors = [];
    /** @var array<string, true> 模板引用的凭据名 */
    private array $credentials = [];
    /** @var array<string, array> 节点 uuid => 节点 */
    private array $nodes = [];
    /** 运行上下文的字段规则，单节点校验时为 null */
    private ?ParamRules $runtime = null;

    /**
     * @param list<string> $namedNodes 已登记的具名节点名，为空时不检查 code 模式引用
     * @param bool $standalone 单节点校验，不检查指向其他节点的引用与运行上下文声明
     */
    private function __construct(private readonly array $namedNodes, private readonly bool $standalone = false)
    {
    }

    /**
     * 校验工作流。
     *
     * @param array $workflow 工作流 JSON 解码后的数组
     * @param list<string> $namedNodes 已登记的具名节点名；网关运行时传入，server 设计时省略
     * @return list<array{node: string|null, path: string, message: string}> 错误列表，空数组为通过
     */
    public static function validate(array $workflow, array $namedNodes = []): array
    {
        $validator = new self($namedNodes);
        $validator->run($workflow);
        return $validator->errors;
    }

    /**
     * 校验单个节点自身的声明：uuid、名称、类型、input/output 字段规则、hook、模板、断言与引用范围、推进映射、
     * 条件判定、审批配置，以及后继列表与接线映射的格式。
     * 后继与接线下游是否存在、下游 input 是否声明字段、接线节点归属、环、起始节点与运行上下文引用依赖完整工作流，由 validate() 校验。
     *
     * @param array $node 节点 JSON 解码后的数组
     * @param list<string> $namedNodes 已登记的具名节点名；为空时不检查 code 模式引用
     * @return list<array{node: string|null, path: string, message: string}> 错误列表，空数组为通过
     */
    public static function validateNode(array $node, array $namedNodes = []): array
    {
        $validator = new self($namedNodes, true);
        $uuid = $node['uuid'] ?? null;
        if (!is_string($uuid) || $uuid === '' || str_contains($uuid, '.')) {
            $validator->error(null, 'uuid', '须为不含 . 的非空字符串');
            return $validator->errors;
        }
        $validator->node($uuid, $node);
        return $validator->errors;
    }

    /**
     * 工作流模板中引用的全部凭据名，运行时由 credentials 提供。
     *
     * @param array $workflow 已通过校验的工作流
     * @return list<string>
     */
    public static function credentialNames(array $workflow): array
    {
        $validator = new self([]);
        $validator->run($workflow);
        return array_map('strval', array_keys($validator->credentials));
    }

    /**
     * 非接线节点的后继：action 为 next，condition、approval 为两组分支按顺序合并。
     *
     * @return list<string>
     */
    public static function successors(array $node): array
    {
        if (isset(self::BRANCHES[$node['type']])) {
            $list = [];
            foreach (self::BRANCHES[$node['type']] as $branch) {
                array_push($list, ...($node['branches'][$branch] ?? []));
            }
            return $list;
        }
        return $node['next'] ?? [];
    }

    /**
     * 接线节点的下游，按 maps 指向次数从多到少，次数相同按首次出现顺序。
     *
     * @return list<string>
     */
    public static function wireTargets(array $wire): array
    {
        $counts = [];
        foreach ($wire['maps'] as $map) {
            $node = Reference::parse($map['output'])->node;
            $counts[$node] = ($counts[$node] ?? 0) + 1;
        }
        $order = array_flip(array_keys($counts));
        uksort($counts, static fn(string $a, string $b) => [$counts[$b], $order[$a]] <=> [$counts[$a], $order[$b]]);
        return array_map('strval', array_keys($counts));
    }

    private function run(array $workflow): void
    {
        if (($workflow['version'] ?? null) !== self::VERSION) {
            $this->error(null, 'version', '须为 ' . self::VERSION);
        }
        if (!is_string($workflow['uuid'] ?? null) || $workflow['uuid'] === '') {
            $this->error(null, 'uuid', '须为非空字符串');
        }
        try {
            $this->runtime = ParamRules::fromArray($workflow['runtime'] ?? [], 'runtime');
        } catch (InvalidArgumentException $e) {
            $this->error(null, 'runtime', $e->getMessage());
            $this->runtime = ParamRules::fromArray([]);
        }
        $nodes = $workflow['nodes'] ?? null;
        if (!is_array($nodes) || !array_is_list($nodes) || $nodes === []) {
            $this->error(null, 'nodes', '须为非空节点列表');
            return;
        }
        foreach ($nodes as $index => $node) {
            $uuid = is_array($node) ? ($node['uuid'] ?? null) : null;
            if (!is_string($uuid) || $uuid === '' || str_contains($uuid, '.')) {
                $this->error(null, "nodes[{$index}].uuid", '须为不含 . 的非空字符串');
                continue;
            }
            if (isset($this->nodes[$uuid])) {
                $this->error($uuid, "nodes[{$index}].uuid", '重复');
                continue;
            }
            $this->nodes[$uuid] = $node;
        }
        foreach ($this->nodes as $uuid => $node) {
            $this->node($uuid, $node);
        }
        $this->wireOwners();
        $starts = $workflow['starts'] ?? null;
        if (!is_array($starts) || !array_is_list($starts) || $starts === []) {
            $this->error(null, 'starts', '须为非空节点 uuid 列表');
        } else {
            foreach ($starts as $index => $start) {
                if (!is_string($start) || !isset($this->nodes[$start])) {
                    $this->error(null, "starts[{$index}]", '指向的节点不存在');
                } elseif ($this->nodes[$start]['type'] === 'wire') {
                    $this->error($start, "starts[{$index}]", '接线节点不能作为起始节点');
                }
            }
        }
        $this->cycles();
    }

    private function node(string $uuid, array $node): void
    {
        if (!is_string($node['name'] ?? null) || $node['name'] === '') {
            $this->error($uuid, 'name', '须为非空字符串');
        }
        $type = $node['type'] ?? null;
        if (!in_array($type, self::TYPES, true)) {
            $this->error($uuid, 'type', '须为 ' . implode('、', self::TYPES));
            return;
        }
        if ($type === 'wire') {
            $this->wire($uuid, $node);
            return;
        }
        $input = $this->rules($uuid, $node, 'input');
        $output = $this->rules($uuid, $node, 'output');
        if ($type === 'approval' && $input !== null) {
            $expected = ParamRules::fromArray([self::APPROVALS_FIELD => self::APPROVALS_RULE]);
            if (!$input->has(self::APPROVALS_FIELD) || !ParamRules::sameType($input, self::APPROVALS_FIELD, $expected, self::APPROVALS_FIELD)) {
                $this->error($uuid, 'input.' . self::APPROVALS_FIELD, '审批节点须声明字段 approvals，类型为 packages{uuid: string, approval: 0|1}');
            }
        }
        $props = $node['props'] ?? [];
        if (!is_array($props) || ($props !== [] && array_is_list($props))) {
            $this->error($uuid, 'props', '须为对象');
        }
        $scope = $input === null || $output === null ? null : new HookScope($type, $input, $output, $this->runtime);
        $hooks = $node['hooks'] ?? [];
        if (!is_array($hooks) || ($hooks !== [] && array_is_list($hooks))) {
            $this->error($uuid, 'hooks', '须为对象');
        } elseif ($scope !== null) {
            foreach ($hooks as $event => $hook) {
                if (!in_array($event, self::HOOKS, true)) {
                    $this->error($uuid, "hooks.{$event}", '未知事件，须为 ' . implode('、', self::HOOKS));
                    continue;
                }
                $this->hook($uuid, $node, (string)$event, $hook, "hooks.{$event}", $scope);
            }
        }
        if ($type === 'condition') {
            if ($scope !== null) {
                $this->hook($uuid, $node, self::CONDITION_STAGE, $node['judge'] ?? null, 'judge', $scope);
            }
        } elseif (array_key_exists('judge', $node)) {
            $this->error($uuid, 'judge', '只用于条件节点');
        }
        if ($type === 'approval') {
            $this->approval($uuid, $node, $scope);
        } else {
            foreach (['mode', 'vote_percent', 'approvers'] as $key) {
                if (array_key_exists($key, $node)) {
                    $this->error($uuid, $key, '只用于审批节点');
                }
            }
        }
        $this->links($uuid, $node);
    }

    private function rules(string $uuid, array $node, string $key): ?ParamRules
    {
        try {
            return ParamRules::fromArray($node[$key] ?? [], $key);
        } catch (InvalidArgumentException $e) {
            $this->error($uuid, $key, $e->getMessage());
            return null;
        }
    }

    private function links(string $uuid, array $node): void
    {
        $lists = [];
        if (isset(self::BRANCHES[$node['type']])) {
            $branches = $node['branches'] ?? null;
            if (!is_array($branches)) {
                $this->error($uuid, 'branches', '须包含 ' . implode('、', self::BRANCHES[$node['type']]));
                return;
            }
            foreach (self::BRANCHES[$node['type']] as $branch) {
                $lists["branches.{$branch}"] = $branches[$branch] ?? null;
            }
        } else {
            $lists['next'] = $node['next'] ?? [];
        }
        foreach ($lists as $path => $list) {
            if (!is_array($list) || !array_is_list($list)) {
                $this->error($uuid, $path, '须为节点 uuid 列表');
                continue;
            }
            foreach ($list as $index => $target) {
                if (!is_string($target) || $target === '' || (!$this->standalone && !isset($this->nodes[$target]))) {
                    $this->error($uuid, "{$path}[{$index}]", '指向的节点不存在');
                } elseif ($target === $uuid) {
                    $this->error($uuid, "{$path}[{$index}]", '不能指向自身');
                }
            }
        }
    }

    private function wire(string $uuid, array $node): void
    {
        $from = $node['from'] ?? null;
        if (!is_string($from) || $from === '' || $from === $uuid
            || (!$this->standalone && (!isset($this->nodes[$from]) || ($this->nodes[$from]['type'] ?? null) === 'wire'))) {
            $this->error($uuid, 'from', '须指向一个非接线节点');
            return;
        }
        $maps = $node['maps'] ?? null;
        if (!is_array($maps) || !array_is_list($maps) || $maps === []) {
            $this->error($uuid, 'maps', '须为非空映射列表');
            return;
        }
        foreach ($maps as $index => $map) {
            $path = "maps[{$index}]";
            if (!is_array($map) || !is_string($map['input'] ?? null) || !is_string($map['output'] ?? null)) {
                $this->error($uuid, $path, '须包含 input 与 output 引用');
                continue;
            }
            try {
                $input = Reference::parse($map['input']);
                $output = Reference::parse($map['output']);
            } catch (InvalidArgumentException $e) {
                $this->error($uuid, $path, $e->getMessage());
                continue;
            }
            if ($input->root !== 'node' || $input->node !== $from) {
                $this->error($uuid, "{$path}.input", "须引用上游节点 \${$from}");
            }
            if ($output->root !== 'node' || $output->node === $from || $output->node === $uuid
                || (!$this->standalone && (!isset($this->nodes[$output->node]) || in_array($this->nodes[$output->node]['type'] ?? null, ['wire', null], true)))) {
                $this->error($uuid, "{$path}.output", '须引用一个存在的非接线下游节点');
                continue;
            }
            if ($this->standalone) {
                continue;
            }
            $declared = $this->nodes[$output->node]['input'] ?? [];
            if (!array_key_exists($output->field(), is_array($declared) ? $declared : (array)$declared)) {
                $this->error($uuid, "{$path}.output", "下游节点 {$output->node} 的 input 未声明字段 {$output->field()}");
            }
        }
    }

    /** 接线节点只被 from 节点的后继列表引用一次。 */
    private function wireOwners(): void
    {
        $owners = [];
        foreach ($this->nodes as $uuid => $node) {
            if (!in_array($node['type'] ?? null, ['action', 'condition', 'approval'], true)) {
                continue;
            }
            foreach (self::successorsOf($node) as $target) {
                if (is_string($target) && ($this->nodes[$target]['type'] ?? null) === 'wire') {
                    $owners[$target][] = (string)$uuid;
                }
            }
        }
        foreach ($this->nodes as $uuid => $node) {
            if (($node['type'] ?? null) !== 'wire') {
                continue;
            }
            $list = $owners[$uuid] ?? [];
            if ($list !== [(string)($node['from'] ?? '')]) {
                $this->error($uuid, 'from', '接线节点须且只能出现在 from 节点的后继中');
            }
        }
    }

    private function hook(string $uuid, array $node, string $event, mixed $hook, string $path, HookScope $scope): void
    {
        if (!is_array($hook)) {
            $this->error($uuid, $path, '须为对象');
            return;
        }
        $check = in_array($event, ['enter_check', 'leave_check', self::CONDITION_STAGE], true);
        $notify = in_array($event, ['enter_notify', 'leave_notify'], true);
        $mode = $hook['mode'] ?? null;
        $modes = $check ? self::MODES : ['code', 'envelope'];
        if (!in_array($mode, $modes, true)) {
            $this->error($uuid, "{$path}.mode", '须为 ' . implode('、', $modes));
            return;
        }
        $roots = ['input', 'props', 'runtime', 'caller'];
        if ($node['type'] === 'approval') {
            $roots[] = 'approvers';
        }
        if (in_array($event, ['leave_check', 'leave_notify'], true)) {
            $roots[] = 'output';
        }
        $request = $mode === 'envelope';
        $async = array_key_exists('async', $hook);
        $context = false;
        if ($request) {
            $context = $this->template($uuid, $hook['template'] ?? null, "{$path}.template", $roots, $scope, $notify ? 'discard' : ($async ? 'first' : 'read'));
            $roots[] = 'response';
        } elseif (array_key_exists('template', $hook)) {
            $this->error($uuid, "{$path}.template", '只用于 envelope 模式');
        }
        if ($async) {
            $query = $hook['async'];
            if (!$request || $event !== 'advance' || !is_array($query)) {
                $this->error($uuid, "{$path}.async", '仅信封推进支持异步查询对象');
            } else {
                foreach (['interval_seconds', 'timeout_seconds'] as $key) {
                    if (!is_int($query[$key] ?? null) || $query[$key] <= 0) {
                        $this->error($uuid, "{$path}.async.{$key}", '须为正整数秒');
                    }
                }
                if (is_int($query['interval_seconds'] ?? null) && is_int($query['timeout_seconds'] ?? null)
                    && $query['timeout_seconds'] <= $query['interval_seconds']) {
                    $this->error($uuid, "{$path}.async.timeout_seconds", '须大于查询间隔');
                }
                $unknown = array_diff(array_keys($query), ['interval_seconds', 'timeout_seconds', 'template']);
                if ($unknown !== []) {
                    $this->error($uuid, "{$path}.async", '包含未定义的字段：' . implode('、', $unknown));
                }
                $context = $this->template($uuid, $query['template'] ?? null, "{$path}.async.template", $roots, $scope, 'query') || $context;
            }
        }
        $this->payload($uuid, $hook, $path, $context);
        if ($mode === 'code') {
            $this->named($uuid, $node, $path);
        }
        if ($mode === 'assert') {
            $this->expression($uuid, $hook['expression'] ?? null, "{$path}.expression", $roots, $scope);
        } elseif (array_key_exists('expression', $hook)) {
            $this->error($uuid, "{$path}.expression", '只用于 assert 模式');
        }
        if ($check && $request) {
            $judge = $hook['judge'] ?? null;
            $type = $judge['type'] ?? null;
            if ($type === 'assert') {
                $this->expression($uuid, $judge['expression'] ?? null, "{$path}.judge.expression", $roots, $scope);
            } elseif ($type === 'code') {
                $this->named($uuid, $node, "{$path}.judge");
            } else {
                $this->error($uuid, "{$path}.judge", 'type 须为 assert、code');
            }
        } elseif (array_key_exists('judge', $hook)) {
            $this->error($uuid, "{$path}.judge", '只用于信封预检与条件判定');
        }
        if (array_key_exists('output_map', $hook)) {
            if ($event !== 'advance' || !$request) {
                $this->error($uuid, "{$path}.output_map", '只用于 envelope 模式的推进 hook');
            } else {
                $this->outputMap($uuid, $hook['output_map'], "{$path}.output_map", $roots, $scope);
            }
        }
    }

    /**
     * 校验嵌入的请求信封模板：不写 params，占位符的根须在本处可用并符合声明，响应声明与用途一致。
     *
     * @param string $use read 读取返回，first 异步首次请求，query 异步查询，discard 通知
     * @return bool 是否引用阶段上下文 workflow
     */
    private function template(string $uuid, mixed $template, string $path, array $roots, HookScope $scope, string $use): bool
    {
        if (!is_array($template)) {
            $this->error($uuid, $path, '须为请求信封模板');
            return false;
        }
        if (array_key_exists('params', $template)) {
            $this->error($uuid, "{$path}.params", '工作流模板的参数来自节点声明，不写 params');
            return false;
        }
        try {
            $parsed = EnvelopeTemplate::fromArray($template);
        } catch (InvalidArgumentException $e) {
            $this->error($uuid, $path, $e->getMessage());
            return false;
        }
        $context = false;
        $available = [...$roots, 'credentials', 'workflow', ...($use === 'query' ? ['response'] : [])];
        foreach ($parsed->references as $reference) {
            $label = "{$path} 占位符 {{$reference['ref']}}";
            try {
                $parsedRef = Reference::parse($reference['ref']);
            } catch (InvalidArgumentException $e) {
                $this->error($uuid, $path, $e->getMessage());
                continue;
            }
            if (!in_array($parsedRef->root, $available, true)) {
                $this->error($uuid, $path, "{$label} 此处只能引用 " . implode('、', $available));
                continue;
            }
            if ($parsedRef->root === 'workflow') {
                $context = true;
            }
            if ($parsedRef->root === 'credentials') {
                $this->credentials[$parsedRef->field()] = true;
            }
            try {
                $scope->check($parsedRef, $reference['position'], $label, $this->standalone);
            } catch (InvalidArgumentException $e) {
                $this->error($uuid, $path, $e->getMessage());
            }
        }
        $response = $parsed->response;
        if ($use === 'discard') {
            if ($response['mode'] !== 'discard') {
                $this->error($uuid, "{$path}.response.mode", '通知不读取返回，须为 discard');
            }
            return $context;
        }
        if ($response['mode'] !== 'buffer' || !isset($response['cases'])) {
            $this->error($uuid, "{$path}.response", '读取返回须使用 buffer 并声明 cases');
            return $context;
        }
        $results = array_column($response['cases'], 'result');
        $allowed = $use === 'read' ? ['complete', 'fail'] : ['complete', 'fail', 'wait'];
        if (array_diff($results, $allowed)) {
            $this->error($uuid, "{$path}.response.cases", 'result 只能为 ' . implode('、', $allowed));
        }
        if ($use === 'first' && !in_array('wait', $results, true)) {
            $this->error($uuid, "{$path}.response.cases", '首次请求须有 wait 分支');
        }
        if ($use === 'query' && !in_array('complete', $results, true)) {
            $this->error($uuid, "{$path}.response.cases", '查询须有 complete 分支');
        }
        return $context;
    }

    private function expression(string $uuid, mixed $expression, string $path, array $roots, HookScope $scope): void
    {
        $groups = is_array($expression) ? ($expression['groups'] ?? null) : null;
        if (($expression['logic'] ?? null) !== 'or' || !is_array($groups) || !array_is_list($groups)) {
            $this->error($uuid, $path, '须为 {logic: or, groups: []}');
            return;
        }
        $logic = count($groups) > 1 ? ['and'] : ['and', 'or'];
        foreach ($groups as $groupIndex => $group) {
            $groupPath = "{$path}.groups[{$groupIndex}]";
            $rules = is_array($group) ? ($group['rules'] ?? null) : null;
            if (!in_array($group['logic'] ?? null, $logic, true) || !is_array($rules) || !array_is_list($rules)) {
                $this->error($uuid, $groupPath, '须有 ' . implode('、', $logic) . ' 逻辑与 rules 列表');
                continue;
            }
            foreach ($rules as $ruleIndex => $rule) {
                $this->rule($uuid, $rule, "{$groupPath}.rules[{$ruleIndex}]", $roots, $scope);
            }
        }
    }

    private function rule(string $uuid, mixed $rule, string $path, array $roots, HookScope $scope): void
    {
        if (!is_array($rule)) {
            $this->error($uuid, $path, '须为对象');
            return;
        }
        $left = array_values(array_intersect(['item', 'formula'], array_keys($rule)));
        if (count($left) !== 1) {
            $this->error($uuid, $path, '计算数据须写 item、formula 二者之一');
        } else {
            $this->operand($uuid, $left[0], $rule[$left[0]], "{$path}.{$left[0]}", $roots, $scope);
        }
        $operator = $rule['operator'] ?? null;
        if (!is_string($operator) || !isset(ConditionExpression::OPERATORS[$operator])) {
            $this->error($uuid, "{$path}.operator", '未知的操作符');
            return;
        }
        $right = array_values(array_intersect(['value', 'ref', 'value_formula'], array_keys($rule)));
        if (in_array($operator, self::VALUELESS, true)) {
            return;
        }
        if (count($right) > 1) {
            $this->error($uuid, $path, '计算值只能写 value、ref、value_formula 之一');
        } elseif ($right === []) {
            $this->error($uuid, $path, '操作符 ' . $operator . ' 需要计算值');
        } elseif ($right[0] !== 'value') {
            $this->operand($uuid, $right[0] === 'ref' ? 'item' : 'formula', $rule[$right[0]], "{$path}.{$right[0]}", $roots, $scope);
        }
    }

    /** 校验引用、公式操作数：根须在本处可用，input、output、runtime 的路径须已声明。 */
    private function operand(string $uuid, string $kind, mixed $value, string $path, array $roots, HookScope $scope): void
    {
        if (!is_string($value)) {
            $this->error($uuid, $path, '须为字符串');
            return;
        }
        try {
            $references = $kind === 'formula' ? Formula::references($value) : [Reference::parse($value)];
        } catch (InvalidArgumentException $e) {
            $this->error($uuid, $path, $e->getMessage());
            return;
        }
        foreach ($references as $reference) {
            if (!in_array($reference->root, $roots, true)) {
                $this->error($uuid, $path, '此处只能引用 ' . implode('、', $roots));
                continue;
            }
            if ($reference->root === 'response' && !in_array($reference->field(), ['result', 'output'], true)) {
                $this->error($uuid, $path, '响应引用须从 response.result、response.output 取值');
                continue;
            }
            try {
                $scope->check($reference, null, $path, $this->standalone);
            } catch (InvalidArgumentException $e) {
                $this->error($uuid, $path, $e->getMessage());
            }
        }
    }

    private function outputMap(string $uuid, mixed $maps, string $path, array $roots, HookScope $scope): void
    {
        if (!is_array($maps) || !array_is_list($maps)) {
            $this->error($uuid, $path, '须为映射列表');
            return;
        }
        foreach ($maps as $index => $map) {
            $itemPath = "{$path}[{$index}]";
            if (!is_array($map) || !is_string($map['output'] ?? null) || $map['output'] === '') {
                $this->error($uuid, $itemPath, '须包含 output 字段路径');
                continue;
            }
            $field = explode('.', $map['output'])[0];
            if (!$scope->output->has($field)) {
                $this->error($uuid, "{$itemPath}.output", "节点 output 未声明字段 {$field}");
            }
            $source = array_values(array_intersect(['input', 'formula', 'value'], array_keys($map)));
            if (count($source) !== 1) {
                $this->error($uuid, $itemPath, '须写 input、formula、value 其中一项');
                continue;
            }
            if ($source[0] === 'value') {
                continue;
            }
            $this->operand($uuid, $source[0] === 'input' ? 'item' : 'formula', $map[$source[0]], "{$itemPath}.{$source[0]}", $roots, $scope);
        }
    }

    /** payload 决定阶段上下文中的 stage.fixed、stage.props，只在模板引用 workflow 时声明。 */
    private function payload(string $uuid, array $hook, string $path, bool $context): void
    {
        if (!array_key_exists('payload', $hook)) {
            return;
        }
        $payload = $hook['payload'];
        $path .= '.payload';
        if (!$context) {
            $this->error($uuid, $path, '只在模板引用 {workflow} 时声明');
            return;
        }
        if (!is_array($payload)) {
            $this->error($uuid, $path, '须为对象');
            return;
        }
        if (array_key_exists('fixed', $payload) && (!is_array($payload['fixed']) || ($payload['fixed'] !== [] && array_is_list($payload['fixed'])))) {
            $this->error($uuid, "{$path}.fixed", '须为对象');
        }
        $props = $payload['props'] ?? [];
        if (!is_array($props) || !array_is_list($props) || array_filter($props, static fn($name) => !is_string($name)) !== []) {
            $this->error($uuid, "{$path}.props", '须为节点属性名列表');
        }
    }

    private function approval(string $uuid, array $node, ?HookScope $scope): void
    {
        $mode = $node['mode'] ?? null;
        if (!in_array($mode, self::APPROVAL_MODES, true)) {
            $this->error($uuid, 'mode', '须为 ' . implode('、', self::APPROVAL_MODES));
        }
        if ($mode === 'vote') {
            $percent = $node['vote_percent'] ?? null;
            if (!is_int($percent) || $percent < 1 || $percent > 100) {
                $this->error($uuid, 'vote_percent', '投票须为 1 至 100 的整数');
            }
        } elseif (array_key_exists('vote_percent', $node)) {
            $this->error($uuid, 'vote_percent', '只用于投票');
        }
        $approvers = $node['approvers'] ?? null;
        $source = is_array($approvers) ? ($approvers['source'] ?? null) : null;
        if ($source === 'fixed') {
            $list = $approvers['list'] ?? null;
            if (!is_array($list) || !array_is_list($list) || $list === [] || array_filter($list, static fn($item) => !is_string($item) || $item === '') !== []) {
                $this->error($uuid, 'approvers.list', '须为非空审批者 uuid 列表');
            }
            return;
        }
        if ($source !== 'envelope') {
            $this->error($uuid, 'approvers.source', '须为 fixed、envelope');
            return;
        }
        if ($scope === null) {
            return;
        }
        $context = $this->template($uuid, $approvers['template'] ?? null, 'approvers.template', ['input', 'runtime', 'props', 'caller'], $scope, 'read');
        $this->payload($uuid, $approvers, 'approvers', $context);
        $judge = $approvers['judge'] ?? null;
        if (!in_array($judge, ['plain', 'code'], true)) {
            $this->error($uuid, 'approvers.judge', '须为 plain、code');
        } elseif ($judge === 'code') {
            $this->named($uuid, $node, 'approvers.judge');
        }
    }

    private function named(string $uuid, array $node, string $path): void
    {
        if ($this->namedNodes !== [] && !in_array($node['name'] ?? null, $this->namedNodes, true)) {
            $this->error($uuid, $path, "使用硬编码时具名节点 {$node['name']} 须已在网关登记");
        }
    }

    private function cycles(): void
    {
        $state = [];
        $visit = function (string $uuid) use (&$visit, &$state): bool {
            $state[$uuid] = 1;
            foreach ($this->edges($uuid) as $target) {
                if (($state[$target] ?? 0) === 1) {
                    $this->error($uuid, 'next', "经 {$target} 形成环");
                    return false;
                }
                if (!isset($state[$target]) && !$visit($target)) {
                    return false;
                }
            }
            $state[$uuid] = 2;
            return true;
        };
        foreach (array_keys($this->nodes) as $uuid) {
            if (!isset($state[$uuid]) && !$visit((string)$uuid)) {
                return;
            }
        }
    }

    /** @return list<string> 校验图使用的边，只含存在的节点 */
    private function edges(string $uuid): array
    {
        $node = $this->nodes[$uuid];
        $targets = [];
        if (($node['type'] ?? null) === 'wire') {
            foreach (is_array($node['maps'] ?? null) ? $node['maps'] : [] as $map) {
                if (is_string($map['output'] ?? null) && str_starts_with($map['output'], '$')) {
                    $targets[] = explode('.', substr($map['output'], 1))[0];
                }
            }
        } elseif (in_array($node['type'] ?? null, ['action', 'condition', 'approval'], true)) {
            $targets = self::successorsOf($node);
        }
        return array_values(array_filter(array_unique($targets), fn($target) => is_string($target) && isset($this->nodes[$target])));
    }

    /** 结构尚未校验的节点也能读取的后继列表。 */
    private static function successorsOf(array $node): array
    {
        if (isset(self::BRANCHES[$node['type']])) {
            $list = [];
            foreach (self::BRANCHES[$node['type']] as $branch) {
                $items = $node['branches'][$branch] ?? [];
                array_push($list, ...(is_array($items) ? array_values($items) : []));
            }
            return $list;
        }
        $next = $node['next'] ?? [];
        return is_array($next) ? array_values($next) : [];
    }

    private function error(?string $node, string $path, string $message): void
    {
        $this->errors[] = ['node' => $node, 'path' => $path, 'message' => $message];
    }
}
